<?php

namespace Marvel\Http\Controllers;

use App\Services\DigitalProducts\DigitalFreeTrialService;
use App\Services\DigitalProducts\SubscriptionUpstream;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Marvel\Database\Models\ProductKey;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\ProductSubscription;
use Marvel\Enums\OrderStatus;
use Marvel\Enums\PaymentStatus;
use Symfony\Component\HttpFoundation\Response;

class DigitalSubscriptionController extends CoreController
{
    public function claimTrial(Request $request, int $product, DigitalFreeTrialService $trials)
    {
        $subscription = $trials->claim(Product::query()->findOrFail($product), $request->user());

        return response()->json(['id' => $subscription->id, 'status' => $subscription->status], 201);
    }

    public function index(Request $request)
    {
        $buyerId = (int) $request->user()->id;
        $subscriptions = ProductSubscription::query()
            ->where('user_id', $buyerId)
            ->with([
                'product:id,name,slug,image,subscription_data,duration_days,subscription_days',
                'order' => fn ($query) => $query->withoutEagerLoads()
                    ->select(['id', 'customer_id', 'tracking_number', 'created_at', 'payment_status', 'order_status']),
                'productKey:id,product_id,buyer_user_id,order_id,status,subscription_url,assigned_at',
            ])
            ->orderByDesc('id')
            ->paginate(min(100, max(1, (int) $request->integer('limit', 20))));

        $subscriptions->getCollection()->transform(function (ProductSubscription $subscription) use ($buyerId) {
            $status = $this->currentStatus($subscription);
            return [
                'id' => $subscription->id,
                'status' => $status,
                'purchased_at' => $subscription->productKey?->assigned_at?->toIso8601String()
                    ?? $subscription->order?->created_at?->toIso8601String(),
                'starts_at' => $subscription->starts_at?->toIso8601String(),
                'activated_at' => $subscription->activated_at?->toIso8601String(),
                'expires_at' => $subscription->expires_at?->toIso8601String(),
                'public_url' => $this->dashboardUrl($subscription, $buyerId, $status),
                'order' => $subscription->order ? [
                    'id' => $subscription->order->id,
                    'tracking_number' => $subscription->order->tracking_number,
                ] : null,
                'product' => $subscription->product ? [
                    'id' => $subscription->product->id,
                    'name' => $subscription->product->name,
                    'slug' => $subscription->product->slug,
                    'image' => $subscription->product->image,
                    'instructions' => $subscription->product->subscription_data['instructions']
                        ?? $subscription->product->subscription_data['connection_instructions']
                        ?? null,
                ] : null,
            ];
        });

        return response()->json($subscriptions)->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function dashboardUrl(ProductSubscription $subscription, int $buyerId, string $status): ?string
    {
        $key = $subscription->productKey;
        if (!in_array($status, [ProductSubscription::STATUS_ACTIVE, ProductSubscription::STATUS_PENDING_ACTIVATION], true)
            || $key?->status !== ProductKey::STATUS_ASSIGNED || (int) $key->buyer_user_id !== $buyerId
            || (int) $key->product_id !== (int) $subscription->product_id) {
            return null;
        }
        if (!$subscription->order_id && $subscription->claim_type === DigitalFreeTrialService::CLAIM_TYPE) {
            return $this->publicUrl($subscription);
        }

        $order = $subscription->order;
        if (!$order || (int) $key->order_id !== (int) $order->id
            || (int) $order->customer_id !== $buyerId || $order->payment_status !== PaymentStatus::SUCCESS
            || in_array($order->order_status, [OrderStatus::CANCELLED, OrderStatus::REFUNDED, OrderStatus::FAILED], true)) {
            return null;
        }

        $url = $key->subscription_url;

        return is_string($url) && app(SubscriptionUpstream::class)->allowsDirectUrl($url) ? $url : null;
    }

    public function showPublic(Request $request, string $token)
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{64}$/', $token) === 1, 404);

        $subscription = ProductSubscription::query()
            ->where('public_token_hash', hash('sha256', $token))
            ->with(['productKey.product', 'product'])
            ->firstOrFail();

        $status = $this->currentStatus($subscription);
        abort_if(in_array($status, [
            ProductSubscription::STATUS_EXPIRED,
            ProductSubscription::STATUS_SUSPENDED,
            ProductSubscription::STATUS_REVOKED,
            ProductSubscription::STATUS_CANCELLED,
        ], true), Response::HTTP_GONE, 'Подписка недоступна.');
        abort_if($subscription->productKey?->status === ProductKey::STATUS_REVOKED, Response::HTTP_GONE, 'Доступ отозван.');

        if ($request->isMethod('HEAD') || (!$request->hasHeader('X-HWID')
            && in_array('text/html', $request->getAcceptableContentTypes(), true))) {
            return $this->subscriptionResponse('', 204);
        }

        $upstreamUrl = $subscription->productKey?->subscription_url;
        abort_unless(is_string($upstreamUrl), 503, 'Источник подписки недоступен.');

        try {
            $clientHeaders = [];
            foreach (['User-Agent', 'X-HWID', 'X-Device-OS', 'X-Ver-OS', 'X-Device-Model'] as $name) {
                $clientHeaders[$name] = $request->header($name);
            }
            $upstream = app(SubscriptionUpstream::class)->get($upstreamUrl, $clientHeaders);
        } catch (ConnectionException $exception) {
            $timeout = str_contains($exception->getMessage(), 'cURL error 28');
            Log::warning('Digital subscription upstream connection failed', [
                'subscription_id' => $subscription->id, 'timeout' => $timeout,
            ]);
            return $this->subscriptionResponse('Источник подписки временно недоступен.', $timeout ? 504 : 503);
        }

        $deviceHeaders = [];
        foreach (['X-Hwid-Active', 'X-Hwid-Not-Supported', 'X-Hwid-Blocked', 'X-Hwid-Limit', 'X-Hwid-Max-Devices-Reached'] as $name) {
            if (strtolower($upstream?->header($name) ?? '') === 'true') {
                $deviceHeaders[$name] = 'true';
            }
        }
        if (!$upstream?->successful()) {
            $status = $upstream?->status();
            if (in_array($status, [403, 404], true) && $deviceHeaders !== []) {
                return $this->subscriptionResponse('Источник ограничивает доступ по идентификатору устройства.', 403)
                    ->withHeaders($deviceHeaders);
            }
            if ($status === 429) {
                $response = $this->subscriptionResponse('Источник ограничил частоту обновлений.', 429);
                $retryAfter = $upstream->header('Retry-After');
                return preg_match('/^\d{1,5}$/D', $retryAfter)
                    ? $response->header('Retry-After', $retryAfter) : $response;
            }
            return $this->subscriptionResponse('Источник подписки недоступен.', $status === 404 ? 404 : 502);
        }

        $body = $upstream->body();
        $type = strtolower(trim(explode(';', $upstream->header('Content-Type'), 2)[0]));
        if (trim($body) === '' || $type === 'text/html' || preg_match('/^\s*<(?:!doctype|html)\b/i', $body)
            || strlen($body) > (int) config('digital_products.max_response_bytes', 2097152)) {
            return $this->subscriptionResponse('Источник вернул некорректную конфигурацию.', 502);
        }
        $type = in_array($type, ['application/json', 'application/yaml', 'text/yaml'], true) ? $type : 'text/plain';
        $response = $this->subscriptionResponse($body, 200)
            ->header('Content-Type', $type . '; charset=utf-8')
            ->header('Profile-Update-Interval', '12')
            ->header('Profile-Title', 'base64:' . base64_encode($subscription->product?->name ?: 'SANCAN'))
            ->withHeaders($deviceHeaders);

        if ($upstream->header('Subscription-Userinfo')) {
            $response->header('Subscription-Userinfo', $upstream->header('Subscription-Userinfo'));
        }

        return $response;
    }

    private function subscriptionResponse(string $body, int $status)
    {
        return response($body, $status)
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    private function currentStatus(ProductSubscription $subscription): string
    {
        if ($subscription->expires_at?->isPast()
            && !in_array($subscription->status, [ProductSubscription::STATUS_REVOKED, ProductSubscription::STATUS_CANCELLED], true)) {
            return ProductSubscription::STATUS_EXPIRED;
        }

        return $subscription->status;
    }

    private function publicUrl(ProductSubscription $subscription): ?string
    {
        $token = $subscription->public_token;
        if (!$token) {
            return null;
        }

        return rtrim((string) config('digital_products.public_subscription_base_url'), '/')
            . route('digital-subscriptions.public', ['token' => $token], false);
    }

}
