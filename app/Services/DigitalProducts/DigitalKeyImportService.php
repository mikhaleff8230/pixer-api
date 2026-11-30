<?php

namespace App\Services\DigitalProducts;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\ProductKey;

class DigitalKeyImportService
{
    /**
     * @return array{rows: array<int, array<string, mixed>>, errors: array<int, array<string, mixed>>, duplicates_in_batch: int, duplicates_in_database: int}
     */
    public function preview(Product $product, string $raw, string $provider, ?string $serverId, ?string $panelId = null, array $options = []): array
    {
        $parsed = [];
        $errors = [];
        $seen = [];
        $duplicatesInBatch = 0;
        $duplicateRows = [];

        $mode = $options['mode'] ?? 'pairs';
        [$candidates, $errors, $groups] = $this->readRows($raw, $mode, $options);
        foreach ($candidates as $candidate) {
            [$lineNumber, $url, $clientUid, $metadata] = $candidate;
            $rowErrors = [];

            if (!$this->isHttpsUrl($url)) {
                $rowErrors[] = 'Требуется корректный HTTPS URL.';
            }
            if (($mode === 'json' && !Str::isUuid($clientUid ?? ''))
                || ($mode === 'pairs' && !$this->isValidClientIdentifier($clientUid))) {
                $rowErrors[] = 'Некорректный client_uid.';
            }

            if ($rowErrors !== []) {
                $errors[] = ['line' => $lineNumber, 'messages' => $rowErrors];
                continue;
            }

            $urlHash = hash('sha256', $url);
            $identityHash = $clientUid === null
                ? hash('sha256', 'url:' . $urlHash)
                : hash('sha256', 'client:' . strtolower($clientUid));

            if (isset($seen[$urlHash]) || isset($seen[$identityHash])) {
                $duplicatesInBatch++;
                $duplicateRows[] = ['line' => $lineNumber, 'reason' => 'batch'];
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
                'metadata' => $metadata,
            ];
        }

        $urlHashes = array_column($parsed, 'subscription_url_hash');
        $identityHashes = array_column($parsed, 'identity_hash');
        $uids = array_values(array_filter(array_column($parsed, 'client_uid')));
        $existing = collect();
        if ($urlHashes !== [] || $identityHashes !== []) {
            $existing = ProductKey::query()
                ->where(function ($query) use ($urlHashes, $identityHashes, $uids) {
                    if ($urlHashes !== []) {
                        $query->whereIn('subscription_url_hash', $urlHashes);
                    }
                    if ($identityHashes !== []) {
                        $query->orWhereIn('identity_hash', $identityHashes);
                    }
                    if ($uids !== []) {
                        $query->orWhereIn(DB::raw('LOWER(client_uid)'), array_map('strtolower', $uids));
                    }
                })
                ->get(['subscription_url_hash', 'identity_hash', 'client_uid']);
        }

        $existingUrls = $existing->pluck('subscription_url_hash')->filter()->flip();
        $existingIdentities = $existing->pluck('identity_hash')->filter()->flip();
        $existingUids = $existing->pluck('client_uid')->filter()->map('strtolower')->flip();
        $duplicatesInDatabase = 0;

        $parsed = array_values(array_filter($parsed, function (array $row) use ($existingUrls, $existingIdentities, $existingUids, &$duplicatesInDatabase, &$duplicateRows) {
            if ($existingUrls->has($row['subscription_url_hash']) || $existingIdentities->has($row['identity_hash'])
                || $existingUids->has(strtolower($row['client_uid'] ?? ''))) {
                $duplicatesInDatabase++;
                $duplicateRows[] = ['line' => $row['line'], 'reason' => 'database'];
                return false;
            }
            return true;
        }));

        return [
            'rows' => $parsed,
            'errors' => $errors,
            'duplicates_in_batch' => $duplicatesInBatch,
            'duplicates_in_database' => $duplicatesInDatabase,
            'duplicate_rows' => $duplicateRows,
            'found' => count($candidates),
            'groups' => $groups,
            'group' => $options['group'] ?? null,
        ];
    }

    public function import(Product $product, string $raw, string $provider, ?string $serverId, ?string $panelId = null, array $options = []): array
    {
        $db = (new ProductKey())->getConnection();
        $lockName = 'sancan:subscription-key-import';
        $mysql = $db->getDriverName() === 'mysql';
        if ($mysql && (int) $db->selectOne('SELECT GET_LOCK(?, 5) AS acquired', [$lockName])->acquired !== 1) {
            throw \Illuminate\Validation\ValidationException::withMessages(['payload' => 'Дождитесь завершения другого импорта.']);
        }
        try {
            $preview = $this->preview($product, $raw, $provider, $serverId, $panelId, $options);
            if ($preview['errors'] !== []) {
                return array_merge($preview, ['imported' => 0, 'committed' => false]);
            }
            $imported = $db->transaction(function () use ($product, $preview) {
                foreach ($preview['rows'] as $row) {
                    ProductKey::create([
                        'product_id' => $product->id,
                        'sku_snapshot' => $product->sku,
                        'key' => 'subscription:' . Str::random(32),
                        'provider' => $row['provider'],
                        'panel_id' => $row['panel_id'],
                        'server_id' => $row['server_id'],
                        'client_uid' => $row['client_uid'],
                        'identity_hash' => $row['identity_hash'],
                        'subscription_url' => $row['url'],
                        'subscription_url_hash' => $row['subscription_url_hash'],
                        'traffic_limit_bytes' => $row['metadata']['traffic_limit_bytes'] ?? null,
                        'device_limit' => $row['metadata']['device_limit'] ?? null,
                        'status' => ProductKey::STATUS_AVAILABLE,
                        'sync_status' => $row['client_uid'] === null ? 'url_only' : 'manual',
                    ]);
                }

                return count($preview['rows']);
            });
        } finally {
            if ($mysql) {
                $db->selectOne('SELECT RELEASE_LOCK(?)', [$lockName]);
            }
        }

        app(DigitalInventoryService::class)->checkLowStock((int) $product->id);

        return array_merge($preview, ['imported' => $imported, 'committed' => true]);
    }

    private function readRows(string $raw, string $mode, array $options): array
    {
        $raw = trim(str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw);
        $failure = static fn (string $message, array $groups = []) => [[], [['line' => 0, 'messages' => [$message]]], $groups];
        if ($raw === '' || strlen($raw) > 1048576) {
            return $failure('Файл пуст или превышает 1 МБ.');
        }
        if ($mode !== 'json') {
            $lines = preg_split('/\r\n|\n|\r/', $raw);
            if (count($lines) > 1001) {
                return $failure('В партии допускается не более 1000 записей.');
            }
            $rows = [];
            foreach ($lines as $index => $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $separator = str_contains($line, ';') && !str_contains($line, ',') ? ';' : ',';
                $columns = $mode === 'links' ? [$line]
                    : (str_contains($line, '|') ? explode('|', $line, 2) : str_getcsv($line, $separator));
                $columns = array_map(fn ($value) => trim((string) $value), $columns);
                if ($index === 0 && $this->looksLikeHeader($columns)) {
                    continue;
                }
                $rows[] = [$index + 1, $columns[0], $mode === 'links' ? null : ($columns[1] ?? null), []];
            }
            return [$rows, [], []];
        }

        try {
            $data = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $failure('Не удалось прочитать JSON-экспорт 3x-ui.');
        }
        if (is_array($data) && array_key_exists('obj', $data)) {
            $data = $data['obj'];
        }
        if (!is_array($data) || !array_is_list($data) || $data === [] || count($data) > 1000) {
            return $failure('Ожидается массив из 1–1000 клиентов 3x-ui.');
        }
        $groups = [];
        foreach ($data as $record) {
            if (is_string($record['client']['group'] ?? null)) {
                $groups[] = $record['client']['group'];
            }
        }
        $groups = array_values(array_unique($groups));
        sort($groups, SORT_STRING);
        $group = $options['group'] ?? '';
        if ($group === '' || !in_array($group, $groups, true)) {
            return $failure('Выберите группу из экспорта 3x-ui.', $groups);
        }
        $template = $options['url_template'] ?? '';
        $probe = str_replace('{subId}', 'sancan-placeholder', $template);
        if (substr_count($template, '{subId}') !== 1 || !$this->isHttpsUrl($probe)
            || !str_contains((string) parse_url($probe, PHP_URL_PATH), 'sancan-placeholder')) {
            return $failure('Укажите HTTPS-шаблон с одним {subId} в пути.', $groups);
        }
        $rows = [];
        $errors = [];
        foreach ($data as $index => $record) {
            $client = $record['client'] ?? null;
            if (!is_array($client)) {
                $errors[] = ['line' => $index + 1, 'messages' => ['Нет объекта client.']];
                continue;
            }
            if (($client['group'] ?? null) !== $group || ($client['enable'] ?? null) !== true) {
                continue;
            }
            $subId = $client['subId'] ?? null;
            if (!is_string($subId) || !preg_match('/^[A-Za-z0-9_-]{1,191}$/D', $subId)) {
                $errors[] = ['line' => $index + 1, 'messages' => ['Некорректный идентификатор подписки.']];
                continue;
            }
            $uid = is_string($client['id'] ?? null) ? strtolower($client['id']) : null;
            $rows[] = [$index + 1, str_replace('{subId}', rawurlencode($subId), $template), $uid, [
                'traffic_limit_bytes' => is_int($client['totalGB'] ?? null) && $client['totalGB'] >= 0 ? $client['totalGB'] : null,
                'device_limit' => is_int($client['limitHwid'] ?? null) && $client['limitHwid'] >= 0 && $client['limitHwid'] <= 65535 ? $client['limitHwid'] : null,
                'expiry_time' => is_int($client['expiryTime'] ?? null) ? $client['expiryTime'] : null,
                'inbound_ids' => array_values(array_filter((array) ($record['inboundIds'] ?? []), 'is_int')),
                'has_service_label' => is_string($client['email'] ?? null) && trim($client['email']) !== '',
                'enabled' => true,
            ]];
        }
        if ($rows === [] && $errors === []) {
            return $failure('В выбранной группе нет включённых клиентов.', $groups);
        }
        return [$rows, $errors, $groups];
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
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        return strtolower($parts['scheme'] ?? '') === 'https'
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment'])
            && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*$/D', $host) === 1
            && !preg_match('/\.(?:local|localhost|internal|home|lan)$/D', $host)
            && strlen($url) <= 2048
            && !str_contains($url, "\\");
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
