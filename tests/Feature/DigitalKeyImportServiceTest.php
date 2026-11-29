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
        $this->assertCount(1, $preview['errors']);
        $this->assertSame(4, $preview['errors'][0]['line']);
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
