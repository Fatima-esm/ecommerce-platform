<?php

namespace App\Http\Controllers;

use App\Services\Monitoring\PrometheusMetricsService;
use Illuminate\Http\Response;

class MetricsController extends Controller
{
    public function __invoke(PrometheusMetricsService $metrics): Response
    {
        $body = $metrics->render();

        return response($body, 200)
            ->header('Content-Type', 'text/plain; version=0.0.4; charset=utf-8')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }
}