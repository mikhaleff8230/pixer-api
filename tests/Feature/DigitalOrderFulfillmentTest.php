<?php

namespace Tests\Feature;

use App\Services\DigitalAccessGrantService;
use App\Services\DigitalProducts\DigitalInventoryService;
use App\Services\DigitalProducts\DigitalKeyReissueService;
use App\Services\DigitalProducts\DigitalOrderFulfillmentService;
use App\Services\DigitalProducts\SubscriptionUpstream;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\DigitalKeyReissue;
use Marvel\Database\Models\ProductKey;
use Marvel\Database\Models\ProductSubscription;
use Marvel\Enums\PaymentStatus;
use Marvel\Notifications\DigitalSubscriptionExpiringNotification;
use Marvel\Notifications\DigitalKeysLowStockNotification;
use Marvel\Notifications\DigitalFulfillmentFailedNotification;
use Marvel\Listeners\ProductInventoryDecrement;
use Marvel\Listeners\ProductInventoryRestore;
use Tests\TestCase;

class DigitalOrderFulfillmentTest extends TestCase
{
    use DatabaseTransactions;

    public function test_public_product_card_uses_pool_only_for_pooled_types_and_hides_secrets(): void
    {
        [, $productId] = $this->seedOrder(quantity: 1);
        $slug = DB::table('products')->where('id', $productId)->value('slug');
        DB::table('products')->where('id', $productId)->update([
            'language' => 'ru',
            'is_digital' => false,
            'is_external' => true,
            'external_product_url' => 'https://example.test/physical-product',
            'subscription_data' => '{"url":"https://example.test/synthetic-secret"}',
        ]);
        $url = '/api/element/' . $slug . '?language=ru';

        $this->getJson($url)->assertOk()->assertJsonPath('data.quantity', 50)
            ->assertJsonPath('data.external_product_url', 'https://example.test/physical-product');
        DB::table('products')->where('id', $productId)->update(['is_digital' => true]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.quantity', 0)
            ->assertJsonPath('data.is_external', false)
            ->assertJsonPath('data.external_product_url', null)
            ->assertJsonStructure(['data' => ['images', 'gallery'], 'meta' => ['product_price']])
            ->assertJsonMissingPath('data.subscription_data')->assertDontSee('synthetic-secret');
        $this->seedKeys($productId, 1);
        DB::table('products')->where('id', $productId)->update(['external_product_url' => null]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.quantity', 1)
            ->assertJsonPath('data.is_external', false);

        DB::table('products')->where('id', $productId)->update(['digital_product_type' => 'file']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.quantity', 50);
        DB::table('products')->where('id', $productId)->update(['is_digital' => false]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.quantity', 50)
            ->assertJsonMissingPath('data.subscription_data');
    }

    public function test_paid_order_assigns_each_unit_once_and_repeated_webhook_is_idempotent(): void
    {
        [$orderId, $productId, $orderItemId] = $this->seedOrder(quantity: 2);
        $this->seedKeys($productId, 3);

        $service = app(DigitalOrderFulfillmentService::class);
        $first = $service->fulfillPaidOrder(Order::query()->withoutGlobalScopes()->findOrFail($orderId));
        $second = $service->fulfillPaidOrder(Order::query()->withoutGlobalScopes()->findOrFail($orderId));

        $this->assertSame(DigitalOrderFulfillmentService::STATUS_FULFILLED, $first['status']);
        $this->assertSame(2, $first['assigned']);
        $this->assertSame(DigitalOrderFulfillmentService::STATUS_FULFILLED, $second['status']);
        $this->assertSame(0, $second['assigned']);
        $this->assertSame(2, ProductKey::where('order_id', $orderId)->count());
        $this->assertSame(1, \Marvel\Database\Models\Product::findOrFail($productId)->quantity);
        $this->assertSame(2, ProductKey::where('order_item_id', $orderItemId)->distinct('unit_index')->count('unit_index'));
        $this->assertSame(2, ProductSubscription::where('order_id', $orderId)->count());
        $this->assertSame(2, ProductSubscription::where('order_id', $orderId)->where('status', ProductSubscription::STATUS_PENDING_ACTIVATION)->count());
        $this->assertSame(2, ProductSubscription::where('order_id', $orderId)->whereNull('expires_at')->count());
        $this->assertSame(DigitalOrderFulfillmentService::STATUS_FULFILLED, DB::table('orders')->where('id', $orderId)->value('digital_fulfillment_status'));
    }

    public function test_pooled_subscriptions_cannot_use_the_direct_seller_transfer(): void
    {
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $buyerId = DB::table('orders')->where('id', $orderId)->value('customer_id');
        $buyer = \Marvel\Database\Models\User::findOrFail($buyerId);

        $this->getJson("/api/second-life/products/{$productId}/payment-options")
            ->assertOk()
            ->assertJsonPath('direct_sbp.available', false)
            ->assertJsonPath('site_payment.available', true);
        $this->actingAs($buyer, 'api')
            ->postJson('/api/second-life/orders', ['product_id' => $productId])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product');
        $this->assertDatabaseMissing('second_life_orders', ['product_id' => $productId]);
    }

    public function test_pool_exhaustion_rolls_back_assignment_and_keeps_paid_order_recoverable(): void
    {
        Notification::fake();
        [$orderId, $productId] = $this->seedOrder(quantity: 2);
        $this->seedKeys($productId, 1);
        $order = Order::query()->withoutGlobalScopes()->findOrFail($orderId);
        $owner = $order->shop->owner;

        $result = app(DigitalOrderFulfillmentService::class)
            ->fulfillPaidOrder($order);
        app(DigitalOrderFulfillmentService::class)->fulfillPaidOrder($order->fresh());

        $this->assertSame(DigitalOrderFulfillmentService::STATUS_FAILED, $result['status']);
        $this->assertSame('pool_exhausted', $result['error_code']);
        $this->assertSame(1, ProductKey::where('product_id', $productId)->where('status', ProductKey::STATUS_AVAILABLE)->count());
        $this->assertSame(0, ProductKey::where('order_id', $orderId)->count());
        $this->assertSame(0, ProductSubscription::where('order_id', $orderId)->count());
        $this->assertSame(PaymentStatus::SUCCESS, DB::table('orders')->where('id', $orderId)->value('payment_status'));
        $this->assertSame(DigitalOrderFulfillmentService::STATUS_FAILED, DB::table('orders')->where('id', $orderId)->value('digital_fulfillment_status'));
        $this->assertSame('pool_exhausted', DB::table('orders')->where('id', $orderId)->value('digital_fulfillment_error_code'));
        Notification::assertSentToTimes($owner, DigitalFulfillmentFailedNotification::class, 1);
        $this->artisan('digital-orders:retry', ['order-id' => $orderId])->assertFailed();
        $this->seedKeys($productId, 1);
        $this->artisan('digital-orders:retry', ['order-id' => $orderId])->assertSuccessful();
        $this->assertSame(2, ProductKey::where('order_id', $orderId)->count());
        $this->artisan('digital-orders:retry', ['order-id' => $orderId])->assertFailed();
        $this->assertSame(2, ProductSubscription::where('order_id', $orderId)->count());
    }

    public function test_upstream_connection_failure_does_not_expose_subscription_url(): void
    {
        Notification::fake();
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($productId, 1);
        $order = Order::query()->withoutGlobalScopes()->findOrFail($orderId);
        app(DigitalOrderFulfillmentService::class)->fulfillPaidOrder($order);
        $subscription = ProductSubscription::where('order_id', $orderId)->firstOrFail();
        $source = $subscription->productKey->subscription_url;
        config()->set('digital_products.allowed_subscription_hosts', ['example.test']);
        $this->partialMock(SubscriptionUpstream::class)->shouldReceive('resolveIpv4')->twice()
            ->with('example.test')->andReturn(['93.184.215.14']);
        $attempt = 0;
        Http::fake(function () use (&$attempt, $source) {
            $message = ++$attempt === 1 ? $source : 'cURL error 28: ' . $source;
            throw new \Illuminate\Http\Client\ConnectionException($message);
        });

        $this->getJson(route('digital-subscriptions.public', ['token' => $subscription->public_token]))
            ->assertStatus(503)
            ->assertDontSee($source)
            ->assertDontSee($subscription->public_token);

        $this->getJson(route('digital-subscriptions.public', ['token' => $subscription->public_token]))
            ->assertStatus(504)->assertDontSee($source)->assertDontSee($subscription->public_token);
    }

    public function test_parent_order_tree_fulfills_only_per_shop_child(): void
    {
        [$parentId, $productId] = $this->seedOrder(quantity: 1);
        $parent = DB::table('orders')->where('id', $parentId)->first();
        $now = now();
        $childId = DB::table('orders')->insertGetId([
            'tracking_number' => 'DIGITAL-CHILD-' . uniqid(),
            'customer_id' => $parent->customer_id,
            'customer_contact' => $parent->customer_contact,
            'customer_name' => $parent->customer_name,
            'shop_id' => $parent->shop_id,
            'parent_id' => $parentId,
            'amount' => 100,
            'paid_total' => 100,
            'total' => 100,
            'payment_gateway' => 'yookassa',
            'payment_status' => PaymentStatus::SUCCESS,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $childItemId = DB::table('order_product')->insertGetId([
            'order_id' => $childId,
            'product_id' => $productId,
            'order_quantity' => 1,
            'unit_price' => 100,
            'subtotal' => 100,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->seedKeys($productId, 1);

        app(DigitalOrderFulfillmentService::class)
            ->fulfillPaidOrderTree(Order::query()->withoutGlobalScopes()->findOrFail($parentId));

        $this->assertSame(1, ProductKey::where('order_id', $childId)->where('order_item_id', $childItemId)->count());
        $this->assertSame(0, ProductKey::where('order_id', $parentId)->count());
        $this->assertSame(1, ProductSubscription::where('order_id', $childId)->count());
    }

    public function test_pre_payment_guard_rejects_quantity_above_pool(): void
    {
        [, $productId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($productId, 1);

        $this->expectException(ValidationException::class);
        app(DigitalInventoryService::class)->assertAvailable([
            ['product_id' => $productId, 'order_quantity' => 2],
        ]);
    }

    public function test_public_subscription_fetch_never_changes_activation_dates(): void
    {
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($productId, 1);
        app(DigitalOrderFulfillmentService::class)
            ->fulfillPaidOrder(Order::query()->withoutGlobalScopes()->findOrFail($orderId));

        $subscription = ProductSubscription::where('order_id', $orderId)->firstOrFail();
        $this->assertSame(ProductSubscription::STATUS_PENDING_ACTIVATION, $subscription->status);
        $this->assertNull($subscription->expires_at);

        config()->set('digital_products.allowed_subscription_hosts', ['example.test']);
        $this->partialMock(SubscriptionUpstream::class)->shouldReceive('resolveIpv4')
            ->with('example.test')->andReturn(['1.1.1.1']);
        Http::fake([
            'https://example.test/*' => Http::response('vless://test-configuration', 200, [
                'Content-Type' => 'text/plain',
                'Subscription-Userinfo' => 'upload=0; download=0; total=0',
            ]),
        ]);

        $url = route('digital-subscriptions.public', ['token' => $subscription->public_token]);
        $this->head($url)->assertNoContent();
        $this->withHeader('Accept', 'text/html')->get($url)->assertNoContent();
        Http::assertNothingSent();
        $this->withHeader('Accept', 'text/plain');

        $response = $this->withHeader('User-Agent', 'TelegramBot (link preview)')
            ->get(route('digital-subscriptions.public', ['token' => $subscription->public_token]));

        $response->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $subscription->refresh();
        $this->assertSame(ProductSubscription::STATUS_PENDING_ACTIVATION, $subscription->status);
        $this->assertNull($subscription->activated_at);

        $response = $this->withHeader('User-Agent', 'HiddifyNext/2.5.7')
            ->get(route('digital-subscriptions.public', ['token' => $subscription->public_token]));

        $response->assertOk()->assertSeeText('vless://test-configuration');
        $subscription->refresh();
        $this->assertSame(ProductSubscription::STATUS_PENDING_ACTIVATION, $subscription->status);
        $this->assertNull($subscription->activation_source);
        $this->assertNull($subscription->activated_at);
        $this->assertNull($subscription->expires_at);

        $this->get(route('digital-subscriptions.public', ['token' => str_repeat('Z', 64)]))->assertNotFound();
        $subscription->update(['expires_at' => now()->subMinute()]);
        $this->get(route('digital-subscriptions.public', ['token' => $subscription->public_token]))->assertStatus(410);

        $subscription->update(['status' => ProductSubscription::STATUS_SUSPENDED, 'expires_at' => null]);
        $this->get(route('digital-subscriptions.public', ['token' => $subscription->public_token]))
            ->assertStatus(410);
    }

    public function test_subscription_proxy_preserves_hwid_and_does_not_expose_provider_urls(): void
    {
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($productId, 1);
        app(DigitalOrderFulfillmentService::class)->fulfillPaidOrder(Order::findOrFail($orderId));
        $subscription = ProductSubscription::where('order_id', $orderId)->firstOrFail();
        $source = $subscription->productKey->subscription_url;
        config()->set('digital_products.allowed_subscription_hosts', ['example.test']);
        $this->partialMock(SubscriptionUpstream::class)->shouldReceive('resolveIpv4')->with('example.test')
            ->andReturn(['1.1.1.1']);
        $body = base64_encode('vless://synthetic');
        Http::fake([
            $source => Http::sequence()
                ->push('', 404, ['X-Hwid-Active' => 'true', 'X-Hwid-Not-Supported' => 'true'])
                ->push('', 302, ['Location' => '/confirmed-subscription'])
                ->push('', 302, ['Location' => 'https://outside.example.test/private'])
                ->push('', 429, ['Retry-After' => '15'])
                ->push('<!doctype html><title>Expired</title>', 200, ['Content-Type' => 'text/html']),
            'https://example.test/confirmed-subscription' => Http::response($body, 200),
        ]);
        $url = route('digital-subscriptions.public', ['token' => $subscription->public_token]);
        $this->get($url)->assertForbidden()->assertHeader('X-Hwid-Not-Supported', 'true')
            ->assertDontSee($source)->assertDontSee($subscription->public_token);
        $this->get($url, ['X-HWID' => 'device-synthetic', 'User-Agent' => 'HiddifyNext/2.5.7', 'Cookie' => 'secret=discard'])
            ->assertOk()->assertSeeText($body)->assertHeader('Referrer-Policy', 'no-referrer');
        Http::assertSent(fn ($request) => $request->url() === 'https://example.test/confirmed-subscription'
            && $request->hasHeader('X-HWID', 'device-synthetic')
            && $request->hasHeader('User-Agent', 'HiddifyNext/2.5.7') && !$request->hasHeader('Cookie'));
        $this->get($url)->assertStatus(502)->assertDontSee('outside.example.test');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'outside.example.test'));
        $this->get($url)->assertStatus(429)->assertHeader('Retry-After', '15');
        $this->get($url)->assertStatus(502)->assertDontSee('Expired');
    }

    public function test_digital_access_requires_paid_order_owner_and_authenticated_route(): void
    {
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $order = DB::table('orders')->where('id', $orderId)->first();
        DB::table('orders')->where('id', $orderId)->update(['payment_status' => PaymentStatus::PENDING]);
        $service = app(DigitalAccessGrantService::class);

        $pending = $service->grant((int) $order->customer_id, $productId, $order->tracking_number);
        $this->assertFalse($pending['granted']);

        DB::table('orders')->where('id', $orderId)->update(['payment_status' => PaymentStatus::SUCCESS]);
        $paid = $service->grant((int) $order->customer_id, $productId, $order->tracking_number);
        $this->assertTrue($paid['granted']);

        $otherUserId = DB::table('users')->insertGetId([
            'name' => 'Other Buyer',
            'email' => 'other-buyer-' . uniqid() . '@example.test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $foreign = $service->grant($otherUserId, $productId, $order->tracking_number);
        $this->assertFalse($foreign['granted']);

        $this->getJson("/products/{$productId}/access")->assertUnauthorized();
    }

    public function test_reissue_keeps_current_access_until_manual_revocation_confirmation(): void
    {
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($productId, 2);
        app(DigitalOrderFulfillmentService::class)
            ->fulfillPaidOrder(Order::query()->withoutGlobalScopes()->findOrFail($orderId));
        $subscription = ProductSubscription::where('order_id', $orderId)->firstOrFail();
        $oldKeyId = $subscription->product_key_id;
        $token = $subscription->public_token;
        $actorId = $subscription->user_id;
        $service = app(DigitalKeyReissueService::class);

        $prepared = $service->prepare($subscription, $actorId, 'Устройство покупателя скомпрометировано', null);
        $subscription->refresh();
        $this->assertSame(DigitalKeyReissue::STATUS_PENDING_REVOCATION, $prepared->status);
        $this->assertSame($oldKeyId, $subscription->product_key_id);
        $this->assertSame(ProductKey::STATUS_ASSIGNED, ProductKey::findOrFail($oldKeyId)->status);
        $this->assertSame('reissue_reserved', ProductKey::findOrFail($prepared->new_product_key_id)->sync_status);

        $cancelled = $service->cancel($prepared, $actorId, 'Отзыв в панели не выполнен');
        $this->assertSame(DigitalKeyReissue::STATUS_CANCELLED, $cancelled->status);
        $this->assertSame(ProductKey::STATUS_AVAILABLE, ProductKey::findOrFail($prepared->new_product_key_id)->status);
        $this->assertSame($oldKeyId, $subscription->fresh()->product_key_id);

        $preparedAgain = $service->prepare($subscription->fresh(), $actorId, 'Повторная безопасная попытка', null);
        $completed = $service->confirm($preparedAgain, $actorId, 'Старый UID отозван вручную в 3x-ui');
        $subscription->refresh();
        $this->assertSame(DigitalKeyReissue::STATUS_COMPLETED, $completed->status);
        $this->assertSame(ProductKey::STATUS_REVOKED, ProductKey::findOrFail($oldKeyId)->status);
        $this->assertSame($preparedAgain->new_product_key_id, $subscription->product_key_id);
        $this->assertSame($token, $subscription->public_token);
        $this->assertSame('manual_reissue_confirmed', $subscription->activation_source);
    }

    public function test_expiry_command_warns_once_and_marks_elapsed_subscription_expired(): void
    {
        Notification::fake();
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($productId, 1);
        app(DigitalOrderFulfillmentService::class)
            ->fulfillPaidOrder(Order::query()->withoutGlobalScopes()->findOrFail($orderId));

        $subscription = ProductSubscription::where('order_id', $orderId)->firstOrFail();
        $subscription->update([
            'status' => ProductSubscription::STATUS_ACTIVE,
            'starts_at' => now()->subDays(27),
            'activated_at' => now()->subDays(27),
            'expires_at' => now()->addDays(3),
        ]);

        $this->artisan('digital-subscriptions:expire')->assertSuccessful();
        $subscription->refresh();
        $this->assertNotNull($subscription->expiry_warning_sent_at);
        Notification::assertSentToTimes($subscription->user, DigitalSubscriptionExpiringNotification::class, 1);

        $this->artisan('digital-subscriptions:expire')->assertSuccessful();
        Notification::assertSentToTimes($subscription->user, DigitalSubscriptionExpiringNotification::class, 1);

        $subscription->update(['expires_at' => now()->subMinute()]);
        $this->artisan('digital-subscriptions:expire')->assertSuccessful();
        $this->assertSame(ProductSubscription::STATUS_EXPIRED, $subscription->fresh()->status);
    }

    public function test_low_stock_notification_is_sent_once_at_threshold(): void
    {
        Notification::fake();
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($productId, 16);
        $order = Order::query()->withoutGlobalScopes()->findOrFail($orderId);
        $owner = $order->shop->owner;

        $service = app(DigitalOrderFulfillmentService::class);
        $service->fulfillPaidOrder($order);
        $service->fulfillPaidOrder($order->fresh());

        $this->assertSame(15, ProductKey::where('product_id', $productId)->where('status', ProductKey::STATUS_AVAILABLE)->count());
        Notification::assertSentToTimes($owner, DigitalKeysLowStockNotification::class, 1);
    }

    public function test_widget_checkout_rejects_empty_pool_and_digital_guest_before_payment(): void
    {
        [, $productId] = $this->seedOrder(quantity: 1);
        $orders = DB::table('orders')->count();
        $payload = ['products' => [['product_id' => $productId, 'order_quantity' => 1]], 'amount' => 100];
        $url = '/api/custom-yookassa-order';

        $this->postJson($url, $payload)->assertUnprocessable();
        $this->seedKeys($productId, 1);
        $this->postJson($url, $payload)->assertUnauthorized();
        $this->assertSame($orders, DB::table('orders')->count());
    }

    public function test_widget_checkout_prices_digital_and_mixed_orders_from_catalog(): void
    {
        \Illuminate\Support\Facades\Event::fake([
            \Marvel\Events\OrderCreated::class, \Marvel\Events\OrderReceived::class,
        ]);
        [$fixtureId, $digitalId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($digitalId, 1);
        $buyerId = DB::table('orders')->where('id', $fixtureId)->value('customer_id');
        \Laravel\Sanctum\Sanctum::actingAs(\Marvel\Database\Models\User::query()->findOrFail($buyerId));
        $physical = (array) DB::table('products')->find($digitalId);
        unset($physical['id']);
        $physicalId = DB::table('products')->insertGetId(array_replace($physical, [
            'slug' => 'physical-qa-' . uniqid(), 'sku' => 'PHYSICAL-QA',
            'is_digital' => false, 'digital_product_type' => 'file', 'price' => 75,
        ]));
        config()->set('services.yookassa', ['shop_id' => 'test-shop', 'secret_key' => 'test-key', 'is_test' => true]);
        $provider = \Mockery::mock(\App\Services\YooKassa\YooKassaService::class);
        $provider->shouldReceive('createPaymentForWidget')->once()
            ->withArgs(fn ($id, $amount, $description, $url, $receipt) => $amount === 100.0
                && $receipt['items'][0]['amount']['value'] === '100.00')
            ->andReturn(['id' => 'qa-digital', 'confirmation_token' => 'qa-widget']);
        $provider->shouldReceive('createPaymentForWidget')->once()
            ->withArgs(fn ($id, $amount, $description, $url, $receipt) => $amount === 175.0
                && $receipt['items'][1]['amount']['value'] === '75.00')
            ->andReturn(['id' => 'qa-mixed', 'confirmation_token' => 'qa-widget']);
        $this->app->bind(\App\Services\YooKassa\YooKassaService::class, fn () => $provider);

        $payload = [
            'amount' => 1,
            'products' => [['product_id' => $digitalId, 'order_quantity' => 1, 'unit_price' => 1, 'subtotal' => 1]],
            'shipping_address' => ['delivery_type' => 'pvz', 'address' => 'Test pickup', 'phone' => '+70000000000', 'name' => 'Buyer'],
        ];
        $url = '/api/custom-yookassa-order';
        $digital = $this->postJson($url, $payload)->assertOk()->assertJsonPath('payment_id', 'qa-digital');
        $payload['products'][] = ['product_id' => $physicalId, 'order_quantity' => 1, 'unit_price' => 1, 'subtotal' => 1];
        $mixed = $this->postJson($url, $payload)->assertOk()->assertJsonPath('payment_id', 'qa-mixed');

        $digitalOrder = Order::query()->where('tracking_number', $digital->json('order_id'))->firstOrFail();
        $mixedOrder = Order::query()->where('tracking_number', $mixed->json('order_id'))->firstOrFail();
        $this->assertSame('digital', $digitalOrder->shipping_address['delivery_type']);
        $this->assertArrayNotHasKey('address', $digitalOrder->shipping_address);
        $this->assertSame('pvz', $mixedOrder->shipping_address['delivery_type']);
        $this->assertSame('Test pickup', $mixedOrder->shipping_address['address']);
        $this->assertSame((int) $buyerId, (int) $digitalOrder->customer_id);
        $this->assertSame(2, $mixedOrder->products()->count());
        $this->assertSame(1, ProductKey::where('product_id', $digitalId)->where('status', ProductKey::STATUS_AVAILABLE)->count());
    }

    public function test_subscription_listing_returns_original_https_url_only_for_the_paid_buyer(): void
    {
        Notification::fake();
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($productId, 1);
        $order = Order::query()->withoutGlobalScopes()->findOrFail($orderId);
        app(DigitalOrderFulfillmentService::class)->fulfillPaidOrder($order);
        $subscription = ProductSubscription::where('order_id', $orderId)->firstOrFail();
        $owner = $subscription->user;
        $other = new \Marvel\Database\Models\User();
        $other->id = $owner->id + 1000000;

        $controller = app(\Marvel\Http\Controllers\DigitalSubscriptionController::class);
        $request = \Illuminate\Http\Request::create('/my-subscriptions');
        config()->set('digital_products.allowed_subscription_hosts', ['example.test:8443']);
        $source = 'https://example.test:8443/custom-path/synthetic-sub-id';
        $subscription->productKey->update(['subscription_url' => $source]);
        $request->setUserResolver(fn () => $owner);
        $response = $controller->index($request);
        $this->assertSame($source, $response->getData(true)['data'][0]['public_url']);
        $this->assertStringNotContainsString($subscription->public_token, $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $request->setUserResolver(fn () => $other);
        $this->assertSame([], $controller->index($request)->getData(true)['data']);

        $request->setUserResolver(fn () => $owner);
        DB::table('orders')->where('id', $orderId)->update(['payment_status' => PaymentStatus::PENDING]);
        $this->assertNull($controller->index($request)->getData(true)['data'][0]['public_url']);
        DB::table('orders')->where('id', $orderId)->update(['payment_status' => PaymentStatus::SUCCESS]);
        $subscription->productKey->update(['buyer_user_id' => null]);
        $this->assertNull($controller->index($request)->getData(true)['data'][0]['public_url']);
        $subscription->productKey->update(['buyer_user_id' => $owner->id, 'subscription_url' => 'http://example.test:8443/unsafe']);
        $this->assertNull($controller->index($request)->getData(true)['data'][0]['public_url']);
        $this->assertSame(1, ProductSubscription::where('order_id', $orderId)->count());
        $this->assertSame(1, ProductKey::where('order_id', $orderId)->count());
    }

    public function test_yookassa_webhook_only_issues_after_verified_success_and_replay_is_safe(): void
    {
        Notification::fake();
        if (!DB::table('settings')->exists()) {
            DB::table('settings')->insert(['options' => json_encode(['currency' => 'RUB'])]);
        }
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($productId, 1);
        DB::table('orders')->where('id', $orderId)->update(['payment_status' => PaymentStatus::PENDING]);
        $order = DB::table('orders')->find($orderId);
        $paymentId = 'sandbox-payment-' . $orderId;
        $provider = \Mockery::mock(\App\Services\YooKassa\YooKassaService::class);
        $verified = [
            'id' => $paymentId, 'status' => 'succeeded', 'paid' => true, 'amount' => '100.00',
            'currency' => 'RUB', 'metadata' => ['orderId' => $order->tracking_number],
        ];
        $provider->shouldReceive('checkPayment')->with($paymentId)->times(5)->andReturn(
            array_replace($verified, ['amount' => '99.99']),
            array_replace($verified, ['status' => 'waiting_for_capture']),
            $verified,
            $verified,
            array_replace($verified, ['status' => 'canceled', 'paid' => false])
        );
        $gateway = new \Marvel\Payments\YooKassa($provider);
        $send = function (string $event) use ($gateway, $verified) {
            $gateway->handleWebHooks(\Illuminate\Http\Request::create(
                '/api/webhooks/yookassa', 'POST', [], [], [], [],
                json_encode(['event' => $event, 'object' => $verified], JSON_THROW_ON_ERROR)
            ));
        };

        $send('payment.succeeded');
        $this->assertSame(PaymentStatus::PENDING, DB::table('orders')->where('id', $orderId)->value('payment_status'));
        $send('payment.waiting_for_capture');
        $this->assertSame(PaymentStatus::PROCESSING, DB::table('orders')->where('id', $orderId)->value('payment_status'));
        $this->assertSame(0, ProductKey::where('order_id', $orderId)->count());
        $send('payment.succeeded');
        $send('payment.succeeded');
        $send('payment.canceled');
        $this->assertSame(PaymentStatus::SUCCESS, DB::table('orders')->where('id', $orderId)->value('payment_status'));
        $this->assertSame(1, ProductKey::where('order_id', $orderId)->count());
        $this->assertSame(1, ProductSubscription::where('order_id', $orderId)->count());
    }

    public function test_pending_digital_checkout_is_reconciled_when_webhook_is_missing(): void
    {
        Notification::fake();
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($productId, 1);
        DB::table('orders')->where('id', $orderId)->update([
            'payment_gateway' => 'YOOKASSA',
            'payment_status' => PaymentStatus::PENDING,
            'order_status' => 'order-pending',
            'created_at' => now()->subMinutes(2),
        ]);
        $order = Order::findOrFail($orderId);
        $paymentId = 'synthetic-reconciliation-' . $orderId;
        \Marvel\Database\Models\PaymentIntent::create([
            'order_id' => $orderId,
            'tracking_number' => $order->tracking_number,
            'payment_gateway' => 'YOOKASSA',
            'payment_intent_info' => ['payment_id' => $paymentId],
        ]);

        $verified = [
            'id' => $paymentId, 'status' => 'succeeded', 'paid' => true, 'amount' => '100.00',
            'currency' => 'RUB', 'metadata' => ['orderId' => $order->tracking_number],
        ];
        $provider = \Mockery::mock(\App\Services\YooKassa\YooKassaService::class);
        $provider->shouldReceive('checkPayment')->with($paymentId)->times(3)->andReturn(
            array_replace($verified, ['amount' => '99.99']), $verified, $verified
        );
        $this->app->instance(\Marvel\Payments\YooKassa::class, new \Marvel\Payments\YooKassa($provider));
        $this->artisan('digital-orders:reconcile-yookassa')->assertSuccessful();
        $this->assertSame(PaymentStatus::PENDING, $order->fresh()->payment_status);
        $this->artisan('digital-orders:reconcile-yookassa --dry-run')->assertSuccessful();
        $this->assertSame(0, ProductSubscription::where('order_id', $orderId)->count());
        $this->artisan('digital-orders:reconcile-yookassa')->assertSuccessful();
        $this->artisan('digital-orders:reconcile-yookassa')->assertSuccessful();
        $this->assertSame(PaymentStatus::SUCCESS, $order->fresh()->payment_status);
        $this->assertSame(1, ProductSubscription::where('order_id', $orderId)->count());
    }

    public function test_reconciliation_recovers_a_paid_order_after_keys_are_restocked(): void
    {
        Notification::fake();
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        DB::table('orders')->where('id', $orderId)->update(['payment_gateway' => 'YOOKASSA', 'order_status' => 'order-completed']);
        $order = Order::findOrFail($orderId);
        $paymentId = 'synthetic-restocking-' . $orderId;
        \Marvel\Database\Models\PaymentIntent::create([
            'order_id' => $orderId, 'payment_gateway' => 'YOOKASSA',
            'tracking_number' => $order->tracking_number, 'payment_intent_info' => ['payment_id' => $paymentId],
        ]);
        $provider = \Mockery::mock(\App\Services\YooKassa\YooKassaService::class);
        $provider->shouldReceive('checkPayment')->with($paymentId)->once()->andReturn([
            'id' => $paymentId, 'status' => 'succeeded', 'paid' => true, 'amount' => '100.00',
            'currency' => 'RUB', 'metadata' => ['orderId' => $order->tracking_number],
        ]);
        $this->app->instance(\Marvel\Payments\YooKassa::class, new \Marvel\Payments\YooKassa($provider));
        app(DigitalOrderFulfillmentService::class)->fulfillPaidOrder($order);
        $this->assertSame('pool_exhausted', $order->fresh()->digital_fulfillment_error_code);
        $this->artisan('digital-orders:reconcile-yookassa')->assertSuccessful();
        $this->seedKeys($productId, 1);
        $this->artisan('digital-orders:reconcile-yookassa')->assertSuccessful();
        $this->artisan('digital-orders:reconcile-yookassa')->assertSuccessful();
        $this->assertSame('fulfilled', $order->fresh()->digital_fulfillment_status);
        $this->assertSame(1, ProductSubscription::where('order_id', $orderId)->count());
    }

    public function test_two_paid_orders_compete_for_the_last_key(): void
    {
        $database = DB::connection()->getDatabaseName();
        if (DB::connection()->getDriverName() !== 'mysql' || !str_ends_with($database, '_test') || !function_exists('proc_open')) {
            $this->markTestSkipped('Requires a disposable MySQL test database and proc_open.');
        }

        Notification::fake();
        [$firstId, $productId, $itemId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($productId, 1);
        $product = DB::table('products')->find($productId);
        $order = (array) DB::table('orders')->find($firstId);
        $originalBuyer = $order['customer_id'];
        $otherBuyer = DB::table('users')->insertGetId([
            'name' => 'Concurrent Test Buyer',
            'email' => 'concurrent-' . uniqid() . '@example.test',
        ]);
        unset($order['id']);
        $order['tracking_number'] = 'DIGITAL-CONCURRENT-' . uniqid();
        $order['customer_id'] = $otherBuyer;
        $secondId = DB::table('orders')->insertGetId($order);
        $item = (array) DB::table('order_product')->find($itemId);
        unset($item['id']);
        $item['order_id'] = $secondId;
        DB::table('order_product')->insert($item);
        DB::commit();

        $worker = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Illuminate\Support\Facades\Notification::fake();
            $order = Marvel\Database\Models\Order::query()->withoutGlobalScopes()->findOrFail((int) $argv[1]);
            echo "ready\n";
            $result = $app->make(App\Services\DigitalProducts\DigitalOrderFulfillmentService::class)->fulfillPaidOrder($order);
            echo json_encode($result), "\n";
            PHP, (string) $secondId], base_path(), ['DB_DATABASE' => $database, 'APP_ENV' => 'testing']);
        $worker->setTimeout(45);

        try {
            DB::beginTransaction();
            ProductKey::query()->where('product_id', $productId)->lockForUpdate()->firstOrFail();
            $worker->start();
            $this->assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, "ready\n")));
            $this->assertTrue($worker->isRunning());
            $winner = app(DigitalOrderFulfillmentService::class)
                ->fulfillPaidOrder(Order::query()->withoutGlobalScopes()->findOrFail($firstId));
            DB::commit();
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $output = explode("\n", trim($worker->getOutput()));
            $loser = json_decode(end($output), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('fulfilled', $winner['status']);
            $this->assertSame('pool_exhausted', $loser['error_code']);
            $this->assertSame(1, ProductSubscription::where('product_id', $productId)->count());
            $this->assertSame($firstId, (int) ProductKey::where('product_id', $productId)->value('order_id'));
            $this->assertSame(PaymentStatus::SUCCESS, DB::table('orders')->where('id', $secondId)->value('payment_status'));
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $worker->stop();
            DB::table('subscriptions')->where('product_id', $productId)->delete();
            DB::table('product_keys')->where('product_id', $productId)->delete();
            DB::table('order_product')->whereIn('order_id', [$firstId, $secondId])->delete();
            DB::table('orders')->whereIn('id', [$firstId, $secondId])->delete();
            DB::table('products')->where('id', $productId)->delete();
            DB::table('shops')->where('id', $product->shop_id)->delete();
            DB::table('types')->where('id', $product->type_id)->delete();
            DB::table('users')->whereIn('id', [$originalBuyer, $otherBuyer])->delete();
            DB::beginTransaction();
        }
    }

    public function test_trial_requires_verified_inventory_and_can_only_be_claimed_once(): void
    {
        Notification::fake();
        config()->set('digital_products.free_trial_enabled', true);
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $this->seedKeys($productId, 1);
        $order = Order::query()->withoutGlobalScopes()->findOrFail($orderId);
        $buyer = \Marvel\Database\Models\User::query()->findOrFail($order->customer_id);
        $product = \Marvel\Database\Models\Product::query()->findOrFail($productId);
        $product->forceFill([
            'status' => 'publish', 'price' => 0, 'duration_days' => 1,
            'subscription_data' => [
                'free_trial_enabled' => true, 'traffic_limit_bytes' => 1073741824, 'device_limit' => 1,
            ],
        ])->save();
        $service = app(\App\Services\DigitalProducts\DigitalFreeTrialService::class);

        try {
            $service->claim($product, $buyer);
            $this->fail('Unverified inventory was assigned');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('pool', $exception->errors());
        }

        $key = ProductKey::where('product_id', $productId)->firstOrFail();
        $key->update([
            'traffic_limit_bytes' => 1073741824, 'device_limit' => 1,
            'server_limits_verified_at' => now(), 'server_limits_verified_by' => $buyer->id,
        ]);
        $subscription = $service->claim($product, $buyer);
        $this->assertNull($subscription->order_id);
        $this->assertSame(ProductSubscription::STATUS_PENDING_ACTIVATION, $subscription->status);
        $this->assertSame(ProductKey::STATUS_ASSIGNED, $key->fresh()->status);

        try {
            $service->claim($product, $buyer);
            $this->fail('The same account received the trial twice');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('trial', $exception->errors());
        }
        $this->assertSame(1, ProductSubscription::where('product_id', $productId)->count());
    }

    public function test_legacy_inventory_keeps_physical_behavior_and_ignores_pooled_digital_counter(): void
    {
        [$orderId, $productId] = $this->seedOrder(quantity: 1);
        $event = (object) ['order' => Order::query()->withoutGlobalScopes()->findOrFail($orderId)];

        app(ProductInventoryDecrement::class)->handle($event);
        $this->assertSame(50, (int) DB::table('products')->where('id', $productId)->value('quantity'));
        $product = \Marvel\Database\Models\Product::query()->findOrFail($productId);
        $this->assertSame(0, $product->quantity);
        $this->seedKeys($productId, 1);
        $this->assertSame(1, $product->quantity);

        DB::table('products')->where('id', $productId)->update([
            'is_digital' => false,
            'digital_product_type' => null,
        ]);
        $event = (object) ['order' => Order::query()->withoutGlobalScopes()->findOrFail($orderId)];
        app(ProductInventoryDecrement::class)->handle($event);
        $this->assertSame(49, (int) DB::table('products')->where('id', $productId)->value('quantity'));

        $event = (object) ['order' => Order::query()->withoutGlobalScopes()->findOrFail($orderId)];
        app(ProductInventoryRestore::class)->handle($event);
        $this->assertSame(50, (int) DB::table('products')->where('id', $productId)->value('quantity'));
    }

    private function seedOrder(int $quantity): array
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => 'Digital Test Buyer',
            'email' => 'digital-buyer-' . uniqid() . '@example.test',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $typeId = DB::table('types')->insertGetId([
            'name' => 'Digital Test Type',
            'slug' => 'digital-test-' . uniqid(),
            'language' => 'ru',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $shopId = DB::table('shops')->insertGetId([
            'owner_id' => $userId,
            'name' => 'Digital Test Shop',
            'slug' => 'digital-test-shop-' . uniqid(),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $productId = DB::table('products')->insertGetId([
            'name' => 'Test Subscription',
            'slug' => 'test-subscription-' . uniqid(),
            'type_id' => $typeId,
            'shop_id' => $shopId,
            'price' => 100,
            'sku' => 'TEST-SUB-30',
            'quantity' => 50,
            'unit' => '1',
            'is_digital' => true,
            'digital_product_type' => 'subscription',
            'duration_days' => 30,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $orderId = DB::table('orders')->insertGetId([
            'tracking_number' => 'DIGITAL-TEST-' . uniqid(),
            'customer_id' => $userId,
            'customer_contact' => '+70000000000',
            'customer_name' => 'Digital Test Buyer',
            'shop_id' => $shopId,
            'amount' => 100 * $quantity,
            'paid_total' => 100 * $quantity,
            'total' => 100 * $quantity,
            'payment_gateway' => 'yookassa',
            'payment_status' => PaymentStatus::SUCCESS,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $orderItemId = DB::table('order_product')->insertGetId([
            'order_id' => $orderId,
            'product_id' => $productId,
            'order_quantity' => $quantity,
            'unit_price' => 100,
            'subtotal' => 100 * $quantity,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$orderId, $productId, $orderItemId];
    }

    private function seedKeys(int $productId, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            ProductKey::create([
                'product_id' => $productId,
                'key' => 'test-key-' . uniqid() . '-' . $i,
                'provider' => 'test',
                'client_uid' => 'test-client-' . uniqid(),
                'identity_hash' => hash('sha256', uniqid('identity-', true)),
                'subscription_url' => 'https://example.test/sub/' . uniqid(),
                'subscription_url_hash' => hash('sha256', uniqid('url-', true)),
                'status' => ProductKey::STATUS_AVAILABLE,
                'sync_status' => 'manual',
            ]);
        }
    }
}
