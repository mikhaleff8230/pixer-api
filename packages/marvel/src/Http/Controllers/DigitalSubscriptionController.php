<?php

namespace Marvel\Http\Controllers;

use App\Services\DigitalProducts\DigitalFreeTrialService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Marvel\Database\Models\ProductKey;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\ProductSubscription;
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
        $subscriptions = ProductSubscription::query()
            ->where('user_id', $request->user()->id)
            ->with([
                'product:id,name,slug,image,subscription_data,duration_days,subscription_days',
                'order:id,tracking_number,created_at',
                'productKey:id,product_id,client_uid,status,assigned_at,activated_at,expires_at',
            ])
            ->orderByDesc('id')
            ->paginate(min(100, max(1, (int) $request->integer('limit', 20))));

        $subscriptions->getCollection()->transform(function (ProductSubscription $subscription) {
            return [
                'id' => $subscription->id,
                'status' => $this->currentStatus($subscription),
                'purchased_at' => $subscription->productKey?->assigned_at?->toIso8601String()
                    ?? $subscription->order?->created_at?->toIso8601String(),
                'starts_at' => $subscription->starts_at?->toIso8601String(),
                'activated_at' => $subscription->activated_at?->toIso8601String(),
                'expires_at' => $subscription->expires_at?->toIso8601String(),
                'client_uid' => $subscription->productKey?->client_uid,
                'public_url' => $this->publicUrl($subscription),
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

        return response()->json($subscriptions)->header('Cache-Control', 'private, no-store');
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

        if ($request->isMethod('HEAD') || in_array('text/html', $request->getAcceptableContentTypes(), true)) {
            return response('', 204)
                ->header('Cache-Control', 'private, no-store, max-age=0')
                ->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
        }

        $upstreamUrl = $subscription->productKey?->subscription_url;
        abort_unless(is_string($upstreamUrl) && $this->isAllowedUpstream($upstreamUrl), 503, 'Источник подписки недоступен.');

        try {
            $upstream = Http::connectTimeout(5)
                ->timeout(max(1, (int) config('digital_products.upstream_timeout_seconds', 10)))
                ->withOptions(['allow_redirects' => false])
                ->withHeaders(['User-Agent' => 'SANCAN-Subscription-Proxy/1.0'])
                ->get($upstreamUrl);
        } catch (ConnectionException $exception) {
            Log::warning('Digital subscription upstream connection failed', ['subscription_id' => $subscription->id]);
            abort(503, 'Источник подписки временно недоступен.');
        }

        abort_unless($upstream->successful(), 503, 'Источник подписки вернул ошибку.');
        $body = $upstream->body();
        abort_if(strlen($body) > (int) config('digital_products.max_response_bytes', 2097152), 502, 'Ответ источника слишком большой.');

        $response = response($body, 200)
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->header('Profile-Update-Interval', '12')
            ->header('Profile-Title', rawurlencode($subscription->product?->name ?: 'SANCAN'));

        if ($upstream->header('Subscription-Userinfo')) {
            $response->header('Subscription-Userinfo', $upstream->header('Subscription-Userinfo'));
        }

        return $response;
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

    private function isAllowedUpstream(string $url): bool
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower(rtrim($parts['host'], '.'));
        $allowedHosts = array_map('strtolower', config('digital_products.allowed_subscription_hosts', []));
        return ($parts['port'] ?? 443) === 443 && in_array($host, $allowedHosts, true);
    }
}
