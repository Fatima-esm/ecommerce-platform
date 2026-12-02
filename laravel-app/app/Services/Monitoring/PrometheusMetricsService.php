<?php

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\Redis;

class PrometheusMetricsService
{
    /**
     *to calculate Histogram and P95
     *
     * @var list<float>
     */
    private const DURATION_BUCKETS = [0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0];

    public function recordHttpRequest(string $method, int $status, float $durationSeconds): void
    {
        $host = gethostname() ?: 'unknown';
        $safeDuration = max(0.0, $durationSeconds);
        $redis = Redis::connection();

        $redis->command('HINCRBY', [
            "monitoring:laravel:{$host}:http_requests",
            strtoupper($method) . ':' . $status,
            1,
        ]);

        $redis->command('HINCRBYFLOAT', [
            "monitoring:laravel:{$host}:http_duration",
            'sum',
            $safeDuration,
        ]);

        $redis->command('HINCRBY', [
            "monitoring:laravel:{$host}:http_duration",
            'count',
            1,
        ]);

        $this->recordDuration($safeDuration);
    }

    public function recordDuration(float $durationSeconds): void
    {
        $host = gethostname() ?: 'unknown';
        $safeDuration = max(0.0, $durationSeconds);
        $redis = Redis::connection();
        $bucketsKey = "monitoring:laravel:{$host}:http_duration_buckets";

        foreach (self::DURATION_BUCKETS as $le) {
            if ($safeDuration <= $le) {
                $redis->command('HINCRBY', [$bucketsKey, (string) $le, 1]);
            }
        }

        $redis->command('HINCRBY', [$bucketsKey, '+Inf', 1]);
    }

    public function render(): string
    {
        $host = gethostname() ?: 'unknown';
        $escapedHost = $this->escape($host);
        $redis = Redis::connection();

        $requests = (array) $redis->command('HGETALL', ["monitoring:laravel:{$host}:http_requests"]);
        $duration = (array) $redis->command('HGETALL', ["monitoring:laravel:{$host}:http_duration"]);
        $buckets = (array) $redis->command('HGETALL', ["monitoring:laravel:{$host}:http_duration_buckets"]);

        $output = [
            '# HELP laravel_http_requests_total Total HTTP requests handled by this Laravel instance',
            '# TYPE laravel_http_requests_total counter',
        ];

        foreach ($requests as $key => $total) {
            $parts = explode(':', (string) $key, 2);
            $method = $parts[0] ?? '';
            $status = $parts[1] ?? '';

            $output[] = sprintf(
                'laravel_http_requests_total{instance="%s",method="%s",status="%s"} %d',
                $escapedHost,
                $this->escape($method),
                $this->escape($status),
                (int) $total
            );
        }

        $totalTime = (float) ($duration['sum'] ?? 0);
        $totalCount = (int) ($duration['count'] ?? 0);

        $output[] = '# HELP laravel_http_request_duration_seconds HTTP request duration in seconds';
        $output[] = '# TYPE laravel_http_request_duration_seconds histogram';

        foreach (self::DURATION_BUCKETS as $le) {
            $leKey = (string) $le;
            $output[] = sprintf(
                'laravel_http_request_duration_seconds_bucket{instance="%s",le="%s"} %d',
                $escapedHost,
                $this->escape($leKey),
                (int) ($buckets[$leKey] ?? 0)
            );
        }

        $infCount = isset($buckets['+Inf']) ? (int) $buckets['+Inf'] : $totalCount;
        $output[] = sprintf(
            'laravel_http_request_duration_seconds_bucket{instance="%s",le="+Inf"} %d',
            $escapedHost,
            $infCount
        );

        $output[] = sprintf(
            'laravel_http_request_duration_seconds_sum{instance="%s"} %s',
            $escapedHost,
            $totalTime
        );

        $output[] = sprintf(
            'laravel_http_request_duration_seconds_count{instance="%s"} %d',
            $escapedHost,
            $totalCount
        );

        return implode("\n", $output) . "\n";
    }

    private function escape(string $text): string
    {
        return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $text);
    }
}