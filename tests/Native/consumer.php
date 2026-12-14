<?php

declare(strict_types=1);

use Testcontainers\Container\GenericContainer;
use Testcontainers\Container\RuntimeState;
use Testcontainers\Container\StartedGenericContainer;
use Testcontainers\Container\StartedTestContainer;
use Testcontainers\ContainerClient\PodmanSession;
use Testcontainers\Exception\ContainerWaitingTimeoutException;
use Testcontainers\Wait\WaitForExec;
use Testcontainers\Wait\WaitForHealthCheck;
use Testcontainers\Wait\WaitForHttp;
use Testcontainers\Wait\WaitForLog;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

const NGINX = 'docker.io/library/nginx@sha256:15306c4d74667b1bc983f3683fd35331b2eceb1325c860df6905b568b3a0ebbb';

// The recorder harness never needs exception messages, headers or registry data.
set_exception_handler(static function (Throwable $e): void {
    echo 'FAIL ' . $e::class . ' ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    exit(1);
});

function check(bool $ok, string $test): void
{
    echo ($ok ? 'PASS ' : 'FAIL ') . $test . "\n";
    if (!$ok) {
        throw new LogicException($test);
    }
}

function fixture(string $name, string $image = NGINX): GenericContainer
{
    return (new GenericContainer($image))->withName($name)->withLabels(['php.acceptance' => $name]);
}

function readinessProbes(string $name): void
{
    $health = fixture("$name-health")
        ->withHealthCheckCommand('test -f /tmp/ready && wget -qO- http://127.0.0.1/ >/dev/null', retries: 20)
        ->withWait(new class (15000, 200) extends WaitForHealthCheck {
            public function wait(StartedTestContainer $container): void
            {
                // Keep the health probe gated until the initial state has been observed.
                check($container instanceof RuntimeState && $container->getHealthStatus() === 'starting', 'health starting');
                $container->exec(['touch', '/tmp/ready']);
                parent::wait($container);
            }
        })
        ->start();
    check($health instanceof RuntimeState && $health->getHealthStatus() === 'healthy', 'health wait reached healthy');
    $health->stop();

    $attempts = [];
    $exec = fixture("$name-exec")->withWait(new WaitForExec(
        ['sh', '-c', 'if test -f /tmp/probed; then printf ready; else touch /tmp/probed; printf pending; exit 17; fi'],
        static function (?int $exit, string $output) use (&$attempts): bool {
            $attempts[] = [$exit, $output];
            return $exit === 0 && $output === 'ready';
        }
    ))->start();
    check($attempts === [[17, 'pending'], [0, 'ready']], 'exec wait retried with matching exit codes and output');
    $exec->stop();

    try {
        fixture("$name-exec-timeout")->withWait(new WaitForExec(['false'], timeout: 500, pollInterval: 100))->start();
        check(false, 'nonzero exec should time out');
    } catch (ContainerWaitingTimeoutException) {
        check(true, 'nonzero exec readiness timeout');
    }
}

function httpProbe(StartedGenericContainer $server): void
{
    (new WaitForHttp(80))->wait($server);
    $port = $server->getMappedPort(80);
    check(in_array($server->getHost(), ['127.0.0.1', 'localhost'], true)
        && $port > 1023 && $port === $server->getFirstMappedPort(), "dynamic localhost port $port");
    $curl = curl_init("http://127.0.0.1:$port/");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_PROXY => '']);
    $body = curl_exec($curl);
    check(is_string($body) && str_contains($body, 'Welcome to nginx!'), 'stock nginx HTTP response');
    (new WaitForLog('GET / HTTP/'))->wait($server);
    check(!str_contains($server->logs(), "\0"), 'decoded access log');
}

if (!isset($argv) || count($argv) !== 5 || getenv('TESTCONTAINERS_PROVIDER') !== 'podman') {
    throw new LogicException('Run via tests/Native/run.py');
}
[, $name, $external, $directory, $pull] = $argv;
$session = PodmanSession::getInstance();
$network = $session->createNetwork();
$volume = $session->createVolume();
echo 'ALLOCATED ' . getmypid() . " $name $network $volume\n";
fflush(STDOUT);
$read = [STDIN];
$write = $except = null;
if (stream_select($read, $write, $except, 120) !== 1 || fgets(STDIN) !== "start\n") {
    throw new RuntimeException('Missing concurrent fixture');
}
$server = fixture($name)
    ->withNetwork($network)->withAliases(['web'])
    ->withVolume($volume, '/data')
    ->withExposedPorts(80)->withWait(new WaitForHttp(80))
    ->start();
check($server->getName() === $name && $server->getExitCode() === null, 'running');
$shared = fixture("$name-shared")
    ->withNetwork($external)->withVolume($external, '/shared')
    ->start();
check(
    in_array($external, $shared->getNetworkNames(), true)
    && $shared->exec(['sh', '-c', 'echo "$1" >"/shared/$1" && cat "/shared/$1"', 'sh', $name]) === $name,
    'external mounts'
);

function operationProbes(StartedGenericContainer $server, string $name, string $network, string $volume, string $directory, string $pull): void
{
    httpProbe($server);
    check($server->getLabels()['php.acceptance'] === $name && in_array($network, $server->getNetworkNames(), true)
        && $server->getNetworkId($network) !== '' && $server->getIpAddress($network) !== '', 'inspect network and labels');
    $server->exec(['sh', '-c', 'printf named >/data/probe']);
    $peer = fixture("$name-peer")->withNetwork($network)->withVolume($volume, '/data')
        ->withMount($directory, '/bind')->withTmpfs('/scratch')
        ->withCopyContentToContainer([['content' => 'inline', 'target' => '/tmp/content']])
        ->withCopyFilesToContainer([['source' => "$directory/file", 'target' => '/tmp/file']])
        ->withCopyDirectoriesToContainer([['source' => $directory, 'target' => '/tmp/copied']])
        ->withEntryPoint('/bin/sh')->withCommand(['-c', 'while ! test -e /tmp/done; do sleep 1; done; exit 23'])
        ->start();
    check($peer->exec(['stat', '-f', '-c', '%T', '/scratch']) === 'tmpfs', 'tmpfs mount');
    check(str_contains($peer->exec(['wget', '-T', '4', '-qO-', 'http://web/']), 'Welcome to nginx!'), 'alias DNS');
    check($peer->exec(['cat', '/data/probe', '/bind/file', '/tmp/content', '/tmp/file', '/tmp/copied/file'])
        === 'namedboundinlineboundbound', 'named volume, bind and three copy APIs');
    $output = $peer->exec(['sh', '-c', 'printf "out\\000bin"; printf "err" >&2; exit 17']);
    check(in_array($output, ["out\0binerr", "errout\0bin"], true) && $peer->getLastExecId() !== null
        && $peer->getLastExecExitCode() === 17, 'binary stdout, stderr and exec exit 17');
    $peer->exec(['touch', '/tmp/done']);
    $deadline = microtime(true) + 10;
    while ($peer->getExitCode() === null && microtime(true) < $deadline) {
        usleep(100000);
    }
    check($peer->getExitCode() === 23, 'container exit 23');
    $peer->stop();
    httpProbe($server->restart());
    readinessProbes($name);
    $temporary = fixture("$name-auto")->withAutoRemove(true)->withEntryPoint('/bin/sh')
        ->withCommand(['-c', 'while ! test -e /tmp/done; do sleep 1; done'])->start();
    $temporary->exec(['touch', '/tmp/done']);
    try {
        fixture("$name-failed")->withWait(new WaitForLog('never-ready', false, 500, 100))->start();
        check(false, 'wait should fail');
    } catch (ContainerWaitingTimeoutException) {
        check(true, 'expected readiness timeout');
    }
    try {
        fixture("$name-lost")->start();
        check(false, 'lost create reply must not silently succeed');
    } catch (RuntimeException) {
        check(true, 'create transport error surfaced');
    }
    if ($pull !== '-') {
        foreach (['cold', 'hot'] as $phase) {
            $box = fixture("$name-$phase", $pull)->withCommand(['sleep', '90'])->start();
            check($box->exec(['echo', 'ok']) === 'ok', "$phase image");
            $box->stop();
        }
    }
}

operationProbes($server, $name, $network, $volume, $directory, $pull);
echo 'READY ' . getmypid() . " $name " . $server->getId() . "\n";
fflush(STDOUT);
$read = [STDIN];
$write = $except = null;
if (stream_select($read, $write, $except, 150) === 1 && fgets(STDIN) === "close\n") {
    $other = str_replace('-live', '-kill', $name);
    check($shared->exec(['cat', "/shared/$other"]) === $other, 'shared data survived');
    httpProbe($server);
    $server->stop();
}
$session->close();
$session->close();
echo 'CLOSED ' . getmypid() . " $name\n";
fflush(STDOUT);
$read = [STDIN];
if (stream_select($read, $write, $except, 30) === 1) {
    fgets(STDIN);
}
