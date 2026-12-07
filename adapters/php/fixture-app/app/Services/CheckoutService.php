<?php

namespace FixtureApp\Services;

use FixtureApp\Models\Order;
use FixtureApp\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class CheckoutService
{
    /**
     * The shared business operation. Web controllers, the console command
     * and the queued job all end up assembling this same flow.
     */
    public function placeOrder(array $data): Order
    {
        $product = Product::find((int) $data['product_id']);
        if ($product !== null) {
            $product->decrementStock(1);
        }

        $order = new Order();
        $order->status = 'pending';
        $order->save();

        DB::table('order_events')->insert([
            'order_id' => 1,
            'event' => 'placed',
        ]);

        Cache::put('order:last_placed', $order->status, 3600);

        Http::post('https://hooks.example.com/order-placed', [
            'status' => $order->status,
        ]);

        return $order;
    }

    public function cancelOrder(Order $order): void
    {
        $order->cancel();

        DB::table('order_events')->insert([
            'order_id' => 1,
            'event' => 'cancelled',
        ]);

        Cache::forget('order:last_placed');
    }

    public function findProductBySku(string $sku): mixed
    {
        // Magic static call: Product has no where() method; this is routed
        // through Model::__callStatic at runtime.
        return Product::where('sku', $sku);
    }

    public function lastPlacedStatus(): ?string
    {
        $status = Cache::get('order:last_placed');

        return is_string($status) ? $status : null;
    }
}
