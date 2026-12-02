<?php

namespace App\Modules\Orders\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class OrderCreated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $connection = 'rabbitmq';
    public string $queue = 'broadcasts';

    public function __construct(
        public int $orderId,
        public int $userId,
        public string $status,
        public float $totalAmount,
        public ?string $requestId = null,
    ) {
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('orders.' . $this->orderId),
            new PrivateChannel('admin.orders'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'order.created';
    }

    public function broadcastWith(): array
    {
        return [
            'order_id' => $this->orderId,
            'user_id' => $this->userId,
            'status' => $this->status,
            'total_amount' => $this->totalAmount,
            'request_id' => $this->requestId,
        ];
    }
}
