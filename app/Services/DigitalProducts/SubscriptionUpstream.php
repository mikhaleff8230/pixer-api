<?php

namespace App\Services\DigitalProducts;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class SubscriptionUpstream
{
    public function get(string $url): ?Response
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? 443;
        $allowed = array_map('strtolower', config('digital_products.allowed_subscription_hosts', []));
        if (strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*$/D', $host)
            || preg_match('/\.(?:local|localhost|internal|home|lan)$/D', $host)
            || (!in_array("$host:$port", $allowed, true) && ($port !== 443 || !in_array($host, $allowed, true)))) {
            return null;
        }

        $ips = $this->resolveIpv4($host);
        foreach ($ips as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                return null;
            }
        }
        if ($ips === [] || !defined('CURLOPT_RESOLVE')) {
            return null;
        }

        return Http::connectTimeout(5)
            ->timeout(max(1, (int) config('digital_products.upstream_timeout_seconds', 10)))
            ->withOptions([
                'allow_redirects' => false,
                'proxy' => '',
                'curl' => [CURLOPT_RESOLVE => ["$host:$port:" . $ips[0]]],
            ])
            ->withHeaders(['User-Agent' => 'SANCAN-Subscription-Proxy/1.0'])
            ->get($url);
    }

    public function resolveIpv4(string $host): array
    {
        return gethostbynamel($host) ?: [];
    }
}
