<?php

namespace App\Services\DigitalProducts;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\ProductKey;

class DigitalKeyImportService
{
    /**
     * @return array{rows: array<int, array<string, mixed>>, errors: array<int, array<string, mixed>>, duplicates_in_batch: int, duplicates_in_database: int}
     */
    public function preview(Product $product, string $raw, string $provider, ?string $serverId, ?string $panelId = null): array
    {
        $parsed = [];
        $errors = [];
        $seen = [];
        $duplicatesInBatch = 0;

        foreach (preg_split('/\r\n|\n|\r/', trim($raw)) ?: [] as $index => $line) {
            $lineNumber = $index + 1;
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $columns = str_contains($line, '|')
                ? array_map('trim', explode('|', $line, 2))
                : array_map('trim', str_getcsv($line));

            if ($lineNumber === 1 && $this->looksLikeHeader($columns)) {
                continue;
            }

            [$url, $clientUid] = array_pad($columns, 2, null);
            $rowErrors = [];

            if (!$this->isHttpsUrl($url)) {
                $rowErrors[] = 'Требуется корректный HTTPS URL.';
            }
            if (!$this->isValidClientIdentifier($clientUid)) {
                $rowErrors[] = 'Некорректный client_uid.';
            }

            if ($rowErrors !== []) {
                $errors[] = ['line' => $lineNumber, 'messages' => $rowErrors];
                continue;
            }

            $urlHash = hash('sha256', $url);
            $identityHash = hash('sha256', implode('|', [
                (string) $product->id,
                strtolower($provider),
                (string) $serverId,
                strtolower($clientUid),
            ]));

            if (isset($seen[$urlHash]) || isset($seen[$identityHash])) {
                $duplicatesInBatch++;
                continue;
            }
            $seen[$urlHash] = true;
            $seen[$identityHash] = true;

            $parsed[] = [
                'line' => $lineNumber,
                'url' => $url,
                'url_host' => parse_url($url, PHP_URL_HOST),
                'client_uid' => $clientUid,
                'subscription_url_hash' => $urlHash,
                'identity_hash' => $identityHash,
                'provider' => strtolower($provider),
                'server_id' => $serverId,
                'panel_id' => $panelId,
            ];
        }

        $urlHashes = array_column($parsed, 'subscription_url_hash');
        $identityHashes = array_column($parsed, 'identity_hash');
        $existing = collect();
        if ($urlHashes !== [] || $identityHashes !== []) {
            $existing = ProductKey::query()
                ->where(function ($query) use ($urlHashes, $identityHashes) {
                    if ($urlHashes !== []) {
                        $query->whereIn('subscription_url_hash', $urlHashes);
                    }
                    if ($identityHashes !== []) {
                        $query->orWhereIn('identity_hash', $identityHashes);
                    }
                })
                ->get(['subscription_url_hash', 'identity_hash']);
        }

        $existingUrls = $existing->pluck('subscription_url_hash')->filter()->flip();
        $existingIdentities = $existing->pluck('identity_hash')->filter()->flip();
        $duplicatesInDatabase = 0;

        $parsed = array_values(array_filter($parsed, function (array $row) use ($existingUrls, $existingIdentities, &$duplicatesInDatabase) {
            if ($existingUrls->has($row['subscription_url_hash']) || $existingIdentities->has($row['identity_hash'])) {
                $duplicatesInDatabase++;
                return false;
            }
            return true;
        }));

        return [
            'rows' => $parsed,
            'errors' => $errors,
            'duplicates_in_batch' => $duplicatesInBatch,
            'duplicates_in_database' => $duplicatesInDatabase,
        ];
    }

    public function import(Product $product, string $raw, string $provider, ?string $serverId, ?string $panelId = null): array
    {
        $preview = $this->preview($product, $raw, $provider, $serverId, $panelId);
        if ($preview['errors'] !== []) {
            return array_merge($preview, ['imported' => 0, 'committed' => false]);
        }

        $imported = DB::transaction(function () use ($product, $preview) {
            $count = 0;
            foreach ($preview['rows'] as $row) {
                ProductKey::create([
                    'product_id' => $product->id,
                    'sku_snapshot' => $product->sku,
                    'key' => 'subscription:' . Str::uuid(),
                    'provider' => $row['provider'],
                    'panel_id' => $row['panel_id'],
                    'server_id' => $row['server_id'],
                    'client_uid' => $row['client_uid'],
                    'identity_hash' => $row['identity_hash'],
                    'subscription_url' => $row['url'],
                    'subscription_url_hash' => $row['subscription_url_hash'],
                    'status' => ProductKey::STATUS_AVAILABLE,
                    'sync_status' => 'manual',
                ]);
                $count++;
            }
            return $count;
        });

        app(DigitalInventoryService::class)->checkLowStock((int) $product->id);

        return array_merge($preview, ['imported' => $imported, 'committed' => true]);
    }

    private function looksLikeHeader(array $columns): bool
    {
        $first = strtolower((string) ($columns[0] ?? ''));
        $second = strtolower((string) ($columns[1] ?? ''));
        return in_array($first, ['subscription_url', 'url', 'link'], true)
            && in_array($second, ['client_uid', 'uid', 'client_id'], true);
    }

    private function isHttpsUrl(?string $url): bool
    {
        if (!$url || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
    }

    private function isValidClientIdentifier(?string $clientUid): bool
    {
        if (!$clientUid) {
            return false;
        }
        return Str::isUuid($clientUid)
            || preg_match('/^[A-Za-z0-9._:@-]{3,128}$/', $clientUid) === 1;
    }
}
