<?php

namespace App\Modules\Products\Controllers;

use App\Modules\Products\Models\Product;
use App\Support\ApiErrors;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use App\Services\InventoryGrpcClient;
use Illuminate\Support\Facades\Cache;
use App\Services\HttpEtagService;

class ProductController extends Controller
{
    // قائمة المنتجات مع Pagination + Filter
    public function index(Request $request, HttpEtagService $httpEtagService)
    {
        $filters = [
            'category' => $request->query('category'),
            'search' => trim((string) $request->query('search', '')),
            'page' => max(1, (int) $request->query('page', 1)),
            'per_page' => 20,
        ];

        $cacheKey = 'products:index:' . md5(json_encode($filters));

        $products = Cache::tags(['products'])->remember($cacheKey, now()->addSeconds(60),function () use ($filters) {

            $query = Product::query();

            if ($filters['category'] !== null && $filters['category'] !== '') {
                $query->where('category', $filters['category']);
            }

            if ($filters['search'] !== '') {
                $term = addcslashes($filters['search'],'\\%_');
                $query->where('name','ilike','%' . $term . '%');
            }

                return $query->latest()->orderByDesc('id')->paginate($filters['per_page']);
        });
        
        return $httpEtagService->respond($request, $products);
    }

    // تفاصيل منتج 
    public function show(int $product)
    {
        $model = Product::find($product);

        if (!$model) {
            return ApiErrors::json(404, 'NOT_FOUND', 'Product not found');
        }

        try {
            $stock = app(InventoryGrpcClient::class)
                ->getStock($model->id);

            $quantity = ($stock['found'] ?? false)
                ? max(0, (int) ($stock['available'] ?? 0))
                : 0;

            $model->stockQuantity = $quantity;
            $payload = $model->toArray();
            $payload['stock'] = $quantity;
            $payload['stockStatus'] = 'OK';
        } catch (\Throwable $e) {
            $model->stockQuantity = null;
            $payload = $model->toArray();
            $payload['stock'] = null;
            $payload['stockStatus'] = 'UNKNOWN';
        }

        return response()->json($payload);
    }
    // إضافة منتج مع صورة (Admin فقط)
    public function store(Request $request)
    {
        $data = $request->validate([
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
            'price'       => 'required|numeric|min:0',
            'category'    => 'nullable|string|max:100',
            'image'       => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'stock'       => 'nullable|integer|min:0',
        ]);

        if ($request->hasFile('image')) {
            $data['image_path'] = $request->file('image')->store('products', 'public');
        }

        unset($data['image']);

        $product = Product::create($data);
        Cache::tags(['products'])->flush();

        $initialStock = (int) $request->input('stock', 0);

        if ($initialStock > 0) {
            try {
                app(InventoryGrpcClient::class)
                    ->setStock($product->id, $initialStock);
            } catch (\Throwable $e) {
                return ApiErrors::json(
                    201,
                    'STOCK_SYNC_FAILED',
                    'Product created but stock sync failed',
                    ['product' => $product]
                );
            }
        }

        return response()->json([
            'message' => 'Product created successfully',
            'product' => $product,
        ], 201);
    }

    // تحديث منتج (Admin)
    public function update(Request $request, Product $product)
    {
        $data = $request->validate([
            'name'        => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'price'       => 'sometimes|numeric|min:0',
            'category'    => 'nullable|string|max:100',
            'image'       => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ]);

        if ($request->hasFile('image')) {
            if ($product->image_path) {
                Storage::disk('public')->delete($product->image_path);
            }
            $data['image_path'] = $request->file('image')->store('products', 'public');
        }

        unset($data['image']);
        $product->update($data);
        Cache::tags(['products'])->flush();

        return response()->json([
            'message' => 'Product updated successfully',
            'product' => $product->fresh(),
        ]);
    }

    // حذف منتج (Admin)
    public function destroy(Product $product)
    {
        if ($product->image_path) {
            Storage::disk('public')->delete($product->image_path);
        }

        $product->delete();
        Cache::tags(['products'])->flush();

        return response()->json(['message' => 'Product deleted successfully']);
    }

    // تعديل الكمية في المستودع (Admin)
    public function updateStock(Request $request, Product $product)
    {
        $data = $request->validate([
            'quantity' => 'required|integer|min:0',
        ]);

        try {
            $reply = app(InventoryGrpcClient::class)
                ->setStock($product->id, (int) $data['quantity']);
        } catch (\Throwable $e) {
            return ApiErrors::json(503, 'INVENTORY_UNAVAILABLE', 'Inventory service unavailable');
        }

        if (empty($reply['success'])) {
            return ApiErrors::json(422, 'VALIDATION_FAILED', 'Stock update rejected');
        }

        return response()->json([
            'message' => 'Stock updated successfully',
            'product_id' => $product->id,
            'stock' => (int) $data['quantity'],
        ]);
    }

    public function image(Product $product)
    {
        if (!$product->image_path || !Storage::disk('public')->exists($product->image_path)) {
            return ApiErrors::json(404, 'NOT_FOUND', 'Product image not found');
        }

        $path = Storage::disk('public')->path($product->image_path);

        return response()->file($path);
    }
}