<?php

namespace App\Http\Middleware;

use App\Services\Monitoring\PrometheusMetricsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PrometheusMetricsMiddleware
{
    public function __construct(
        private readonly PrometheusMetricsService $metricsService
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/metrics')) {
            return $next($request);
        }

        $startTime = hrtime(true);

        /** @var Response $response */
        $response = $next($request);

        $durationSeconds = max(0.0, (hrtime(true) - $startTime) / 1e9);

        $this->metricsService->recordHttpRequest(
            method: $request->getMethod(),
            status: $response->getStatusCode(),
            durationSeconds: $durationSeconds
        );

        return $response;
    }
}