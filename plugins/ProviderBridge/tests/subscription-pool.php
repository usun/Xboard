<?php

/**
 * 在发行镜像内验证真实并发与超时：php plugins/ProviderBridge/tests/subscription-pool.php。
 * 只访问临时的 127.0.0.1 服务，不使用数据库或真实上游凭证。
 */
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Plugin\ProviderBridge\Exceptions\VoxApiException;
use Plugin\ProviderBridge\Providers\Vox\VoxClient;

config(['database.default' => 'subscription_test_database_forbidden', 'logging.default' => 'null']);
Cache::swap(new Repository(new ArrayStore()));
Http::swap(new Factory());

if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
    fwrite(STDERR, '此验证需要发行镜像内的 pcntl 和 posix 扩展。' . PHP_EOL);
    exit(1);
}

$socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if (!$socket) {
    fwrite(STDERR, '无法启动本地测试服务。' . PHP_EOL);
    exit(1);
}
$address = stream_socket_get_name($socket, false);
$serverPid = pcntl_fork();
if ($serverPid === -1) {
    fclose($socket);
    fwrite(STDERR, '无法创建本地测试进程。' . PHP_EOL);
    exit(1);
}

if ($serverPid === 0) {
    $workers = [];
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$workers, $socket): void {
        foreach ($workers as $worker) {
            posix_kill($worker, SIGTERM);
            pcntl_waitpid($worker, $status);
        }
        fclose($socket);
        exit(0);
    });

    while (true) {
        // 空闲轮询超时属于正常情况。
        $connection = @stream_socket_accept($socket, 0.1);
        foreach ($workers as $key => $worker) {
            if (pcntl_waitpid($worker, $status, WNOHANG) !== 0) {
                unset($workers[$key]);
            }
        }
        if (!$connection) {
            continue;
        }

        $workerPid = pcntl_fork();
        if ($workerPid === 0) {
            pcntl_signal(SIGTERM, SIG_DFL);
            fclose($socket);
            stream_set_timeout($connection, 1);
            $line = fgets($connection);
            while (($header = fgets($connection)) !== false && trim($header) !== '') {
                // 读取请求头，随后返回可控的本地响应。
            }
            $target = explode(' ', (string) $line)[1] ?? '/';
            parse_str(parse_url($target, PHP_URL_QUERY) ?? '', $query);
            $location = $query['location'] ?? '';
            $started = microtime(true);
            usleep($location === 'slow' ? 4_500_000 : 250_000);
            $status = $location === 'bad' ? '503 Service Unavailable' : '200 OK';
            $body = json_encode($location === 'bad'
                ? ['detail' => 'temporarily_unavailable']
                : ['fixture_started' => $started, 'fixture_finished' => microtime(true), 'vless' => [
                    'address' => $location . '.example.test', 'port' => 443,
                    'uuid' => '00000000-0000-4000-8000-000000000001',
                ]]);
            // 超时用例的客户端可能已经断开。
            @fwrite($connection, "HTTP/1.1 {$status}\r\nContent-Type: application/json\r\nContent-Length: "
                . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
            fclose($connection);
            exit(0);
        }
        fclose($connection);
        if ($workerPid > 0) {
            $workers[] = $workerPid;
        }
    }
}

fclose($socket);
$exitCode = 0;
try {
    $check = static function (bool $condition, string $message): void {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    };
    $client = new VoxClient('vxk_local_fixture', 'http://' . $address . '/partner/v1');
    $ids = array_map(static fn ($n) => 'region-' . $n, range(1, 10));
    $start = microtime(true);
    $configs = $client->getSubscriptionConfigs('fixture-user', $ids, 'vless');
    $elapsed = microtime(true) - $start;
    $check(count($configs) === 10, '十地区请求必须全部返回');
    foreach ($ids as $id) {
        $check(is_array($configs[$id]) && $configs[$id]['vless']['address'] === $id . '.example.test', '地区响应发生错配');
    }
    // 按实际处理区间计算重叠请求数，避免把已响应但尚未退出的工作进程计入并发。
    $events = [];
    foreach ($configs as $config) {
        $events[] = [$config['fixture_started'], 1];
        $events[] = [$config['fixture_finished'], -1];
    }
    usort($events, static fn ($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
    $active = $peak = 0;
    foreach ($events as [, $delta]) {
        $active += $delta;
        $peak = max($peak, $active);
    }
    $check($peak > 1 && $peak <= 4, '实际并发数必须大于一且不超过四，观测值：' . $peak);
    echo sprintf('通过：十地区实际并发峰值 %d，总耗时 %.3f 秒。', $peak, $elapsed) . PHP_EOL;

    $start = microtime(true);
    $configs = $client->getSubscriptionConfigs('fixture-user', ['ok', 'bad', 'slow'], 'vless');
    $elapsed = microtime(true) - $start;
    $check(is_array($configs['ok']), '正常地区应成功');
    $check($configs['bad'] instanceof VoxApiException && $configs['bad']->httpStatus === 503, '503 应独立返回');
    $check($configs['slow'] instanceof VoxApiException && $configs['slow']->detail === 'connection_error', '慢地区应独立超时');
    $check($elapsed >= 11.5 && $elapsed < 16, '慢地区应首次请求加三次重试，每次最多三秒');
    echo sprintf('通过：成功、503、超时混合请求独立处理，异常最多重试三次，总耗时 %.3f 秒。', $elapsed) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, '验证失败：' . $e->getMessage() . PHP_EOL);
    $exitCode = 1;
} finally {
    posix_kill($serverPid, SIGTERM);
    pcntl_waitpid($serverPid, $status);
}
exit($exitCode);
