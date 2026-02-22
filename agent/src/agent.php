<?php

namespace Laravel\NightwatchAgent;

use Closure;
use Laravel\NightwatchAgent\Contracts\Browser;
use Laravel\NightwatchAgent\Contracts\Clock as ClockContract;
use Laravel\NightwatchAgent\Factories\BrowserFactory;
use Psr\Http\Message\ResponseInterface;
use React\EventLoop\Loop as BaseLoop;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Socket\ServerInterface;
use React\Socket\SocketServer;
use React\Stream\WritableResourceStream;

use const SIGINT;
use const SIGTERM;

use function date;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function gethostname;
use function getmypid;
use function hash;
use function is_file;
use function posix_kill;
use function preg_replace;
use function realpath;
use function round;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function substr;
use function unlink;

require __DIR__.'/bootstrap.php';

/*
 * Testing...
 */

/** @var (Closure(float $connectionTimeout, float $timeout, array<string, string> $headers, ?string $baseUrl): Browser)|null $browserFactory */
$browserFactory ??= null;
/** @var (Closure(): ServerInterface)|null $serverResolver */
$serverResolver ??= null;
/** @var ?LoopInterface $loop */
$loop ??= null;
/** @var ?ClockContract $clock */
$clock ??= null;
/** @var ?int $maxBufferLength */
$maxBufferLength ??= null;
/** @var ?string $pidFilePath */
$pidFilePath ??= null;

/*
 * Input...
 */

/** @var ?string $refreshToken */
$refreshToken ??= $_SERVER['NIGHTWATCH_TOKEN'] ?? '';
/** @var string $refreshToken */
/** @var ?string $baseUrl */
$baseUrl ??= $_SERVER['NIGHTWATCH_BASE_URL'] ?? 'https://nightwatch.laravel.com';
/** @var string $baseUrl */
/** @var ?string $listenOn */
$listenOn ??= $_SERVER['NIGHTWATCH_INGEST_URI'] ?? '127.0.0.1:2407';
/** @var string $listenOn */
/** @var ?float $authenticationConnectionTimeout */
$authenticationConnectionTimeout ??= 5;
/** @var ?float $authenticationTimeout */
$authenticationTimeout ??= 10;
/** @var ?float $ingestConnectionTimeout */
$ingestConnectionTimeout ??= 5;
/** @var ?float $ingestTimeout */
$ingestTimeout ??= 10;
/** @var ?string $server */
$server ??= (string) gethostname();
/** @var ?bool $silent */
$silent ??= strtolower($_SERVER['NIGHTWATCH_AGENT_LOG_LEVEL'] ?? '') === 'critical'; // @phpstan-ignore argument.type
/** @var ?bool $quiet */
$quiet ??= strtolower($_SERVER['NIGHTWATCH_AGENT_LOG_LEVEL'] ?? '') === 'error'; // @phpstan-ignore argument.type
/** @var ?bool $verbose */
$verbose ??= strtolower($_SERVER['NIGHTWATCH_AGENT_LOG_LEVEL'] ?? '') === 'verbose'; // @phpstan-ignore argument.type

/*
 * Prepare loop...
 */

$loop = new Loop($loop ?? new StreamSelectLoop);
BaseLoop::set($loop);

/*
 * Logging helpers...
 */

[$asyncStdOut, $asyncStdError] = match (PHP_OS_FAMILY) {
    'Windows' => [null, null],
    default => [new WritableResourceStream(STDOUT), new WritableResourceStream(STDERR)],
};

$stdOut = new OutputWriter($loop, syncStream: STDOUT, asyncStream: $asyncStdOut);
$stdErr = new OutputWriter($loop, syncStream: STDERR, asyncStream: $asyncStdError);

$debug = static function (string $message) use ($verbose, $stdOut): void {
    if ($verbose) {
        $stdOut->write(date('Y-m-d H:i:s').' [DEBUG] '.$message.PHP_EOL);
    }
};
$info = static function (string $message) use ($silent, $quiet, $stdOut): void {
    if (! $quiet && ! $silent) {
        $stdOut->write(date('Y-m-d H:i:s').' [INFO] '.$message.PHP_EOL);
    }
};
$error = static function (string $message) use ($silent, $stdErr): void {
    if (! $silent) {
        $stdErr->write(date('Y-m-d H:i:s').' [ERROR] '.$message.PHP_EOL);
    }
};

/*
 * Internal state...
 */

$tokenHash = substr(hash('xxh128', $refreshToken), 0, 7);
/** @var ?string $basePath */
$basePath ??= str_replace(['phar://', '/agent.phar/src'], '', __DIR__);
$envoyerPath = preg_replace('#^(.*?)/releases/\d+/(.*)$#', '$1/current/$2', $basePath) ?? '';

if (is_file($envoyerPath.'/signature.txt') && realpath($envoyerPath) === $basePath) {
    $signaturePath = $envoyerPath.'/signature.txt';
} else {
    $signaturePath = $basePath.'/signature.txt';
}

$debug("Reading signature from [{$signaturePath}]");

$expectedSignature = @file_get_contents($signaturePath);

if ($expectedSignature === false) {
    $error('Unable to read the signature');

    return;
}

$debug('Found signature ['.rtrim($expectedSignature).']');

$packageVersion = rtrim(file_get_contents($basePath.'/../../version.txt') ?: '');

/*
 * Initialize services...
 */
$clock ??= new Clock;

$browserFactory ??= new BrowserFactory;

$ingestDetailsBrowser = $browserFactory(
    connectionTimeout: $authenticationConnectionTimeout,
    timeout: $authenticationTimeout,
    headers: [
        'accept' => 'application/json',
        'authorization' => "Bearer {$refreshToken}",
        'content-type' => 'application/json',
        'nightwatch-server' => $server,
        'user-agent' => 'NightwatchAgent/'.$packageVersion,
    ],
    baseUrl: rtrim($baseUrl, '/'),
);

$ingestDetails = new IngestDetailsRepository(
    loop: $loop,
    browser: $ingestDetailsBrowser,
    clock: $clock,
    onAuthenticationSuccess: static fn (IngestDetails $ingestDetails, float $duration) => $info('Authentication successful ['.round($duration, 3).'s]'),
    onAuthenticationError: static fn (string $message, float $duration) => $error('Authentication failed ['.round($duration, 3).'s]: '.$message),
    onUnderQuota: static function () use (&$ingest) {
        /** @var Ingest $ingest */
        $ingest->resumeIngestion();
    },
);

$ingestBrowser = $browserFactory(
    connectionTimeout: $ingestConnectionTimeout,
    timeout: $ingestTimeout,
    headers: [
        'accept' => 'application/json',
        'content-encoding' => 'gzip',
        'content-type' => 'application/json',
        'nightwatch-server' => $server,
    ],
);

$ingest = new Ingest(
    loop: $loop,
    browser: $ingestBrowser,
    ingestDetails: $ingestDetails,
    clock: $clock,
    buffer: new StreamBuffer($maxBufferLength ?? 6_000_000),
    concurrentRequestLimit: 5,
    maxBufferDurationInSeconds: 10,
    onIngestSuccess: static fn (ResponseInterface $response, float $duration) => $info('Ingest successful ['.round($duration, 3).'s]'),
    onIngestError: static fn (string $message, float $duration) => $error('Ingest failed ['.round($duration, 3).'s]: '.$message),
    onOverQuota: static fn (string $message, float $duration) => $error('Ingest attempted ['.round($duration, 3).'s]: '.$message),
);

$server = new Server(
    serverResolver: $serverResolver ?? static fn (): ServerInterface => new SocketServer($listenOn),
    tokenHash: $tokenHash,
    onServerStarted: static fn () => $info("Nightwatch agent initiated: Listening on [{$listenOn}]"),
    onServerError: static fn (string $message) => $error("Server error: {$message}"),
    onConnectionError: static fn (string $message) => $error("Connection error: {$message}"),
    onPayloadReceived: $ingest->write(...),
    onInvalidPayloadVersion: static function () use ($info, $loop, $ingest) {
        $info('Incoming payload version has changed');

        $ingest->forceDigest()->finally(static function () use ($info, $loop) {
            $loop->stop();

            $info('Shutting down');
        });
    },
    onInvalidTokenHash: static fn () => $error('Incoming token hash mismatch! Check your application/agent configuration.'),
);

$checkSignature = new CheckSignature(
    loop: $loop,
    signaturePath: $signaturePath,
    expectedSignature: $expectedSignature,
    shutdownDelayInMinutes: 5,
    onCheckSignature: static function ($signature) use ($debug) {
        $debug('Signature checked: ['.rtrim($signature).']');
    },
    onShutdownInitiated: static function ($shuttingDownIn) use ($info) {
        $info('Agent signature changed: shutting down in '.$shuttingDownIn.' minutes');
    },
    onShutdown: static function () use ($info, $loop, $ingest) {
        $ingest->forceDigest()->finally(static function () use ($info, $loop) {
            $loop->stop();

            $info('Shutting down');
        });
    },
);

/*
 * Unix socket cleanup...
 */

$socketPath = null;

if (str_starts_with($listenOn, 'unix://')) {
    $socketPath = substr($listenOn, 7);

    if (file_exists($socketPath)) {
        $alive = false;

        if ($pidFilePath !== null && file_exists($pidFilePath)) {
            $pid = (int) file_get_contents($pidFilePath);

            if ($pid > 0 && posix_kill($pid, 0)) {
                $alive = true;
            }
        }

        if ($alive) {
            $error("Another agent is already running (PID: {$pid})");

            return;
        }

        @unlink($socketPath);
        $debug("Cleaned up stale socket [{$socketPath}]");
    }
}

/*
 * Get things rolling...
 */

$server->start();

$agentPid = (string) getmypid();

if ($pidFilePath !== null) {
    file_put_contents($pidFilePath, $agentPid);
}

$shutdown = static function () use ($info, $loop, $ingest): void {
    $info('Signal received');

    $ingest->forceDigest()->finally(static function () use ($info, $loop) {
        $loop->stop();

        $info('Shutting down');
    });
};

$loop->addSignal(SIGINT, $shutdown);
$loop->addSignal(SIGTERM, $shutdown);

$ingestDetails->hydrate();

$checkSignature->start();

$loop->run();

if ($pidFilePath !== null) {
    @unlink($pidFilePath);
}

if ($socketPath !== null) {
    @unlink($socketPath);
}
