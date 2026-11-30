<?php

namespace Tests\Feature;

use App\Services\DigitalProducts\DigitalKeyImportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\ProductKey;
use Tests\TestCase;

class DigitalKeyImportServiceTest extends TestCase
{
    use DatabaseTransactions;

    public function test_imports_fifty_encrypted_urls_and_skips_same_batch_on_retry(): void
    {
        $product = $this->seedDigitalProduct();
        $lines = [];
        for ($i = 1; $i <= 50; $i++) {
            $lines[] = "https://gateway.example.test/sub/secret-{$i}|" . Str::uuid();
        }
        $payload = implode("\n", $lines);
        $service = app(DigitalKeyImportService::class);

        $preview = $service->preview($product, $payload, '3x-ui', 'server-1', 'panel-1');
        $first = $service->import($product, $payload, '3x-ui', 'server-1', 'panel-1');
        $second = $service->import($product, $payload, '3x-ui', 'server-1', 'panel-1');

        $this->assertCount(50, $preview['rows']);
        $this->assertSame([], $preview['errors']);
        $this->assertSame(50, $first['imported']);
        $this->assertTrue($first['committed']);
        $this->assertSame(0, $second['imported']);
        $this->assertSame(50, $second['duplicates_in_database']);
        $this->assertSame(50, ProductKey::where('product_id', $product->id)->where('status', ProductKey::STATUS_AVAILABLE)->count());

        $stored = DB::table('product_keys')->where('product_id', $product->id)->value('subscription_url');
        $this->assertNotSame('https://gateway.example.test/sub/secret-1', $stored);
        $this->assertStringNotContainsString('gateway.example.test', (string) $stored);
        $this->assertSame('https://gateway.example.test/sub/secret-1', ProductKey::where('product_id', $product->id)->orderBy('id')->firstOrFail()->subscription_url);
    }

    public function test_preview_reports_invalid_rows_and_batch_duplicates(): void
    {
        $product = $this->seedDigitalProduct();
        $uid = (string) Str::uuid();
        $payload = implode("\n", [
            'subscription_url|client_uid',
            "https://gateway.example.test/sub/one|{$uid}",
            "https://gateway.example.test/sub/one|{$uid}",
            'http://gateway.example.test/sub/insecure|bad uid',
        ]);

        $preview = app(DigitalKeyImportService::class)
            ->preview($product, $payload, 'xray', 'server-1', null);

        $this->assertCount(1, $preview['rows']);
        $this->assertSame(1, $preview['duplicates_in_batch']);
        $this->assertSame([['line' => 3, 'reason' => 'batch']], $preview['duplicate_rows']);
        $this->assertCount(1, $preview['errors']);
        $this->assertSame(4, $preview['errors'][0]['line']);
    }

    public function test_imports_only_fifty_enabled_clients_in_selected_group(): void
    {
        $product = $this->seedDigitalProduct();
        $service = app(DigitalKeyImportService::class);
        $records = [];
        for ($i = 1; $i <= 54; $i++) {
            $records[] = ['client' => [
                'id' => (string) Str::uuid(),
                'subId' => "qa-{$i}",
                'group' => $i <= 3 ? 'old' : 'sancan_30',
                'enable' => $i !== 54,
                'email' => 'internal-label',
                'totalGB' => 1073741824,
                'limitHwid' => 1,
                'expiryTime' => -2592000000,
            ], 'inboundIds' => [7]];
        }
        $options = ['mode' => 'json', 'group' => 'sancan_30', 'url_template' => 'https://gateway.example.test:8443/custom-path/{subId}'];
        $payload = json_encode(['obj' => $records], JSON_THROW_ON_ERROR);
        $result = $service->import($product, $payload, '3x-ui', 'qa', null, $options);
        $this->assertSame(50, $result['imported']);
        $this->assertSame(50, $result['found']);
        $this->assertSame(50, (int) $product->fresh()->quantity);
        $this->assertSame(['old', 'sancan_30'], $result['groups']);
        $this->assertTrue($result['rows'][0]['metadata']['has_service_label']);
        $key = $product->productKeys()->oldest('id')->firstOrFail();
        $this->assertSame('https://gateway.example.test:8443/custom-path/qa-4', $key->subscription_url);
        $this->assertSame(1073741824, (int) $key->traffic_limit_bytes);
        $this->assertNull($key->server_limits_verified_at);
        $options['url_template'] = 'https://another.example.test:8443/different/{subId}';
        $retry = $service->import($this->seedDigitalProduct(), $payload, '3x-ui', 'other', null, $options);
        $this->assertSame(50, $retry['duplicates_in_database']);
        $this->assertSame(['line' => 4, 'reason' => 'database'], $retry['duplicate_rows'][0]);
        $this->assertSame(0, $retry['imported']);
    }

    public function test_accepts_url_only_and_csv_and_rejects_malformed_input(): void
    {
        $product = $this->seedDigitalProduct();
        $service = app(DigitalKeyImportService::class);
        $options = ['mode' => 'links'];
        $result = $service->import($product, 'https://gateway.example.test:8443/custom/sample', '3x-ui', null, null, $options);
        $this->assertSame(1, $result['imported']);
        $key = $product->productKeys()->firstOrFail();
        $this->assertNull($key->client_uid);
        $this->assertSame('url_only', $key->sync_status);
        $result = $service->preview($product, "subscription_url;client_uid\nhttps://gateway.example.test/custom/second;legacy-id", '3x-ui', null);
        $this->assertCount(1, $result['rows']);
        foreach (['', '{', '[]'] as $invalid) {
            $result = $service->preview($product, $invalid, '3x-ui', null, null, ['mode' => 'json']);
            $this->assertNotEmpty($result['errors']);
        }
        $result = $service->preview($product, 'https://127.0.0.1/private', '3x-ui', null, null, $options);
        $this->assertNotEmpty($result['errors']);
        $record = [['client' => ['id' => 'bad-uuid', 'subId' => 'sample', 'group' => 'qa', 'enable' => true]]];
        $result = $service->preview($product, json_encode($record), '3x-ui', null, null, [
            'mode' => 'json', 'group' => 'qa', 'url_template' => 'https://gateway.example.test/custom/{subId}',
        ]);
        $this->assertSame(['Некорректный client_uid.'], $result['errors'][0]['messages']);
    }

    public function test_unauthenticated_endpoints_return_json_without_accept_header(): void
    {
        $this->get('/my-subscriptions')->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);
        $this->post('/digital-product-keys/preview')->assertUnauthorized();
    }

    private function seedDigitalProduct(): Product
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => 'Import Test Seller',
            'email' => 'import-seller-' . uniqid() . '@example.test',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $typeId = DB::table('types')->insertGetId([
            'name' => 'Import Test Type',
            'slug' => 'import-test-' . uniqid(),
            'language' => 'ru',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $shopId = DB::table('shops')->insertGetId([
            'owner_id' => $userId,
            'name' => 'Import Test Shop',
            'slug' => 'import-test-shop-' . uniqid(),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $productId = DB::table('products')->insertGetId([
            'name' => 'Import Test Subscription',
            'slug' => 'import-test-subscription-' . uniqid(),
            'type_id' => $typeId,
            'shop_id' => $shopId,
            'price' => 100,
            'sku' => 'IMPORT-TEST-30',
            'quantity' => 50,
            'unit' => '1',
            'is_digital' => true,
            'digital_product_type' => 'subscription',
            'duration_days' => 30,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return Product::query()->findOrFail($productId);
    }
}
