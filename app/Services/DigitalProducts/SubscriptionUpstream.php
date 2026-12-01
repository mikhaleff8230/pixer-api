<?php

namespace App\Services\DigitalProducts;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class SubscriptionUpstream
{
    public function get(string $url, array $clientHeaders = []): ?Response
    {
        $origin = $this->trustedOrigin($url);
        if ($origin === null) {
            return null;
        }
        [$host, $port] = $origin;

        $ips = $this->resolveIpv4($host);
        foreach ($ips as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                return null;
            }
        }
        if ($ips === [] || !defined('CURLOPT_RESOLVE')) {
            return null;
        }

        $headers = ['Accept' => '*/*', 'User-Agent' => 'SANCAN-Subscription-Proxy/1.0'];
        foreach (['User-Agent', 'X-HWID', 'X-Device-OS', 'X-Ver-OS', 'X-Device-Model'] as $name) {
            $value = $clientHeaders[$name] ?? null;
            if (is_string($value) && preg_match('/^[ -~]{1,256}$/D', $value)) {
                $headers[$name] = $value;
            }
        }

        $deadline = microtime(true) + max(1, (int) config('digital_products.upstream_timeout_seconds', 10));
        for ($hop = 0; $hop <= 2; $hop++) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new ConnectionException('cURL error 28: subscription proxy time budget exceeded');
            }
            $response = Http::withOptions([
                'allow_redirects' => false,
                'connect_timeout' => min(5, $remaining),
                'timeout' => $remaining,
                'proxy' => '',
                'curl' => [CURLOPT_RESOLVE => ["$host:$port:" . $ips[0]]],
            ])
                ->withHeaders($headers)
                ->get($url);

            if (!in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                return $response;
            }

            $location = $response->header('Location');
            if ($hop === 2 || !$location) {
                return $response;
            }
            try {
                $next = UriResolver::resolve(new Uri($url), new Uri($location));
            } catch (\InvalidArgumentException) {
                return $response;
            }
            if ($next->getScheme() !== 'https' || $next->getHost() !== $host
                || ($next->getPort() ?? 443) !== $port || $next->getUserInfo() !== '' || $next->getFragment() !== '') {
                return $response;
            }
            $url = (string) $next;
        }

        return null;
    }

    public function allowsDirectUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false && $this->trustedOrigin($url) !== null;
    }

    private function trustedOrigin(string $url): ?array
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

        return [$host, $port];
    }

    public function resolveIpv4(string $host): array
    {
        return gethostbynamel($host) ?: [];
    }
}
