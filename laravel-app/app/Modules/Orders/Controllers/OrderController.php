<?php

namespace App\Modules\Orders\Controllers;

use App\Modules\Notifications\Jobs\SendOrderConfirmationEmail;
use App\Modules\Notifications\Jobs\SendOrderStatusEmail;
use App\Modules\Orders\Events\OrderCreated;
use App\Modules\Orders\Events\OrderStatusChanged;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\ProductCatalog;
use App\Services\InventoryGrpcClient;
use App\Support\ApiErrors;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;

class OrderController extends Controller
{
    public function __construct(
        private InventoryGrpcClient $inventory,
        private ProductCatalog $catalog,
    ) {
    }


    public function index(Request $request)
    {
        $userId = $request->user()->id;

        // Check whether this user recently created an order
        $primaryReadKey = 'orders:primary-read:user:' . $userId;

        $forcePrimary = Cache::get($primaryReadKey, false);

        // Force all reads on this connection to use Primary
        if ($forcePrimary) {
            DB::connection('pgsql')->useWriteConnectionWhenReading();
        }

        $orders = Order::where('user_id', $userId)
            ->with('items.product')
            ->latest()
            ->paginate(10);

        // Identify the database that served the read
        $databaseInfo = DB::connection('pgsql')->selectOne("
            SELECT
                pg_is_in_recovery() AS is_replica,
                current_setting('transaction_read_only') AS read_only
        ");

        // Log the result
        Log::channel('read_after_write')->info('MY_ORDERS_READ_TEST', [
            'user_id' => $userId,
            'orders_count' => $orders->count(),
            'order_ids' => $orders->getCollection()->pluck('id')->values()->all(),
            'primary_read_window_active' => $forcePrimary,
            'is_replica' => $databaseInfo->is_replica,
            'read_only' => $databaseInfo->read_only,
        ]);

        return ApiResponse::success($orders, 'Orders retrieved successfully');
    }

    public function adminIndex(Request $request)
    {
        if (!$request->user()->isAdmin()) {
            return ApiErrors::json(
                403,
                'FORBIDDEN',
                'Only admin can access all orders'
            );
        }
        //processing n+1 by eager loading 
        $query = Order::with(['user', 'items.product']);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $orders = $query->latest()->paginate(20);

        return ApiResponse::success(
            $orders,
            'All orders retrieved successfully'
        );
    }

    public function show(Request $request, $id)
    {
        $user = $request->user();
        //processing n+1 by eager loading
        $order = Order::with('items.product')->find($id);

        if (!$order) {
            return ApiErrors::json(404, 'NOT_FOUND', 'Order not found');
        }

        if (!$user->isAdmin() && $order->user_id !== $user->id) {
            return ApiErrors::json(403, 'FORBIDDEN', 'Unauthorized to view this order');
        }

        return ApiResponse::success($order, 'Order retrieved successfully');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'items'              => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity'   => 'required|integer|min:1',
        ]);

        $orderRef = (string) Str::uuid();
        $reserveItems = [];
        $lines = [];
        $total = 0;

        foreach ($data['items'] as $row) {
            $product = Product::findOrFail($row['product_id']);
            $qty = (int) $row['quantity'];
            $total += $product->price * $qty;

            $reserveItems[] = [
                'product_id' => (int) $product->id,
                'quantity'   => $qty,
            ];

            $lines[] = [
                'product_id' => $product->id,
                'quantity'   => $qty,
                'price'      => $product->price,
            ];
        }

        try {
            $reserve = $this->inventory->reserve($orderRef, $reserveItems);
        } catch (\Throwable $e) {
            return ApiErrors::json(503, 'INVENTORY_UNAVAILABLE', 'Inventory service unavailable');
        }

        if (empty($reserve['success'])) {
            return ApiErrors::json(
                409,
                'INSUFFICIENT_STOCK',
                $reserve['message'] ?? 'Insufficient stock',
                $reserve['failed_items'] ?? []
            );
        }

        try {
            $order = DB::transaction(function () use ($request, $orderRef, $total, $lines) {
                $order = Order::create([
                    'user_id'      => $request->user()->id,
                    'order_ref'    => $orderRef,
                    'total_amount' => $total,
                    'status'       => 'pending',
                ]);

                foreach ($lines as $line) {
                    OrderItem::create([
                        'order_id'   => $order->id,
                        'product_id' => $line['product_id'],
                        'quantity'   => $line['quantity'],
                        'price'      => $line['price'],
                    ]);
                }

                return $order->load('items.product');
            });
        } catch (\Throwable $e) {
            try {
                $this->inventory->release($orderRef);
            } catch (\Throwable $ignored) {
            }

            return ApiErrors::json(500, 'INTERNAL_ERROR', 'Failed to save order, stock released');
        }

        // Keep this user's order reads on Primary for 15 seconds
        Cache::put(
            'orders:primary-read:user:' . $order->user_id,
            true,
            now()->addSeconds(15)
        );

        // READ-AFTER-WRITE TEST
        $readBack = DB::connection('pgsql')
            ->table('orders')
            ->where('id', $order->id)
            ->first(['id', 'status']);

        $databaseInfo = DB::connection('pgsql')->selectOne("
            SELECT
                pg_is_in_recovery() AS is_replica,
                current_setting('transaction_read_only') AS read_only
        ");

        Log::channel('read_after_write')->info('READ_AFTER_WRITE_TEST', [
            'order_id' => $order->id,
            'order_ref' => $order->order_ref,
            'order_found' => $readBack !== null,
            'read_status' => $readBack?->status,
            'is_replica' => $databaseInfo->is_replica,
            'read_only' => $databaseInfo->read_only,
            'sticky_enabled' => config('database.connections.pgsql.sticky'),
        ]);


        try {
                $requestId = $request->attributes->get('request_id');

                SendOrderConfirmationEmail::dispatch($order->id, $requestId)
                    ->onConnection('rabbitmq')
                    ->onQueue('emails')
                    ->afterCommit();

            } catch (\Throwable $e) {
            Log::warning('Failed to dispatch SendOrderConfirmationEmail to RabbitMQ', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
            ]);
        }

        try {
            Event::dispatch(new OrderCreated(
                userId: (int) $order->user_id,
                orderId: (int) $order->id,
                status: (string) $order->status,
                totalAmount: (float) $order->total_amount,
                requestId: $requestId,
            ));
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch OrderCreated event', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
            ]);
        }

        return ApiResponse::success($order, 'Order placed successfully', 201);
    }

    public function cancel(Request $request, $id)
    {
        $user = $request->user();
        $order = Order::find($id);

        if (!$order) {
            return ApiErrors::json(404, 'NOT_FOUND', 'Order not found');
        }

        if (!$user->isAdmin() && $order->user_id !== $user->id) {
            return ApiErrors::json(403, 'FORBIDDEN', 'Unauthorized to cancel this order');
        }

        if ($order->status === 'cancelled') {
            return ApiErrors::json(409, 'CONFLICT', 'Already cancelled');
        }

        try {
            $this->inventory->release($order->order_ref);
        } catch (\Throwable $e) {
            return ApiErrors::json(503, 'INVENTORY_UNAVAILABLE', 'Failed to release stock');
        }

        $from = $order->status;
        $order->update(['status' => 'cancelled']);
        $requestId = $request->attributes->get('request_id');
        try {
            Event::dispatch(new OrderStatusChanged(
                userId: (int) $order->user_id,
                orderId: (int) $order->id,
                from: $from,
                to: 'cancelled',
                requestId: $requestId,
            ));
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch OrderStatusChanged event on cancel', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
            ]);
        }

        return ApiResponse::success($order, 'Order cancelled and stock restored');
    }

    public function updateStatus(Request $request, $id)
    {
        $user = $request->user();

        $data = $request->validate([
            'status' => 'required|in:pending,confirmed,cancelled',
        ]);

        $order = Order::find($id);
        if (!$order) {
            return ApiErrors::json(404, 'NOT_FOUND', 'Order not found');
        }

        if (!$user->isAdmin()) {
            return ApiErrors::json(403, 'FORBIDDEN', 'Only admin can change order status');
        }

        $currentStatus = $order->status;
        $newStatus = $data['status'];

        $allowedTransitions = [
            'pending'   => ['confirmed', 'cancelled'],
            'confirmed' => ['cancelled'],
            'cancelled' => [],
        ];

        if (!in_array($newStatus, $allowedTransitions[$currentStatus] ?? [])) {
            return ApiErrors::json(
                422,
                'INVALID_TRANSITION',
                "Cannot transition order status from '{$currentStatus}' to '{$newStatus}'"
            );
        }

        if ($newStatus === 'cancelled' && $currentStatus !== 'cancelled') {
            try {
                $this->inventory->release($order->order_ref);
            } catch (\Throwable $e) {
                return ApiErrors::json(503, 'INVENTORY_UNAVAILABLE', 'Failed to release stock');
            }
        }

        $order->update(['status' => $newStatus]);
        $requestId = $request->attributes->get('request_id');

        try {
            Event::dispatch(new OrderStatusChanged(
                userId: (int) $order->user_id,
                orderId: (int) $order->id,
                from: $currentStatus,
                to: $newStatus,
                requestId: $requestId,
            ));
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch OrderStatusChanged event', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
            ]);
        }

        try {
            SendOrderStatusEmail::dispatch($order->id, $newStatus, $requestId)
                ->onConnection('rabbitmq')
                ->onQueue('emails')
                ->afterCommit();
                
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch SendOrderStatusEmail to RabbitMQ', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
            ]);
        }

        return ApiResponse::success($order->fresh('items.product'), 'Status updated successfully');
    }
}