<?php

require __DIR__ . '/../vendor/autoload.php';

use Plugin\ProviderBridge\Providers\Vox\DTO\TrafficDTO;
use Plugin\ProviderBridge\Providers\Vox\VoxWebhookVerifier;

$secret = 'whsec_test';
$body = '{"id":"evt_1","type":"user.created"}';
$t = time();
$sig = static fn (int $ts, string $payload) => 't=' . $ts . ',v1=' . hash_hmac('sha256', $ts . '.' . $payload, $secret);

$verifier = new VoxWebhookVerifier($secret);

echo 'valid=' . var_export($verifier->verify($body, $sig($t, $body)), true) . PHP_EOL;
echo 'tampered=' . var_export($verifier->verify($body . 'x', $sig($t, $body)), true) . PHP_EOL;
echo 'stale=' . var_export($verifier->verify($body, $sig($t - 400, $body)), true) . PHP_EOL;
echo 'no_header=' . var_export($verifier->verify($body, null), true) . PHP_EOL;
echo 'no_secret=' . var_export((new VoxWebhookVerifier(''))->verify($body, $sig($t, $body)), true) . PHP_EOL;

$traffic = TrafficDTO::fromArray([
    'external_id' => 'x',
    'days' => 3,
    'daily' => [
        ['date' => '2026-11-29', 'up_bytes' => 40, 'down_bytes' => 60, 'total_bytes' => 100],
        ['date' => '2026-11-30', 'up_bytes' => 80, 'down_bytes' => 120, 'total_bytes' => 200],
        ['date' => '2026-12-01', 'up_bytes' => 160, 'down_bytes' => 240, 'total_bytes' => 400],
    ],
    'month' => ['up_bytes' => 280, 'down_bytes' => 420, 'total_bytes' => 700, 'total_gb' => 0.0000007],
]);

echo 'sum_since_1130=' . $traffic->sumBetween('2026-11-30') . PHP_EOL;
echo 'sum_full_range=' . $traffic->sumBetween('2026-11-29', '2026-12-02') . PHP_EOL;
echo 'sum_before_window=' . var_export($traffic->sumBetween('2026-11-01'), true) . PHP_EOL;
