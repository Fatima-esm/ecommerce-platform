<?php

namespace App\Infrastructure\Queue;

use PhpAmqpLib\Wire\AMQPTable;
use Illuminate\Support\Str;
use VladimirYuldashev\LaravelQueueRabbitMQ\Queue\RabbitMQQueue;

class TracingRabbitMQQueue extends RabbitMQQueue
{
    protected function createMessage($payload, int $attempts = 0): array
    {
        [$message, $correlationId] = parent::createMessage($payload, $attempts);

        $requestId = null;

        if (app()->bound('request')) {
            $requestId = request()->attributes->get('request_id');
        }

        if (is_string($requestId) && Str::isUuid($requestId)) {
            $properties = $message->get_properties();

            $headers = $properties['application_headers'] ?? null;

            $nativeHeaders = $headers instanceof AMQPTable
                ? $headers->getNativeData()
                : [];

            $nativeHeaders['x-request-id'] = $requestId;

            $message->set(
                'application_headers',
                new AMQPTable($nativeHeaders)
            );
        }

        return [$message, $correlationId];
    }
}