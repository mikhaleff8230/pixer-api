<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_keys', function (Blueprint $table) {
            $table->unsignedBigInteger('product_variant_id')->nullable()->after('product_id');
            $table->string('sku_snapshot')->nullable()->after('product_variant_id');
            $table->string('provider', 64)->default('manual')->after('sku_snapshot');
            $table->string('panel_id')->nullable()->after('provider');
            $table->string('server_id')->nullable()->after('panel_id');
            $table->string('client_uid')->nullable()->after('server_id');
            $table->char('identity_hash', 64)->nullable()->after('client_uid');
            $table->text('subscription_url')->nullable()->after('identity_hash');
            $table->char('subscription_url_hash', 64)->nullable()->after('subscription_url');
            $table->char('public_token_hash', 64)->nullable()->after('subscription_url_hash');
            $table->string('status', 32)->default('available')->after('public_token_hash');
            $table->unsignedBigInteger('order_id')->nullable()->after('status');
            $table->unsignedBigInteger('order_item_id')->nullable()->after('order_id');
            $table->unsignedInteger('unit_index')->nullable()->after('order_item_id');
            $table->unsignedBigInteger('buyer_user_id')->nullable()->after('unit_index');
            $table->string('buyer_email_snapshot')->nullable()->after('buyer_user_id');
            $table->timestamp('assigned_at')->nullable()->after('buyer_email_snapshot');
            $table->timestamp('activated_at')->nullable()->after('assigned_at');
            $table->timestamp('expires_at')->nullable()->after('activated_at');
            $table->timestamp('revoked_at')->nullable()->after('expires_at');
            $table->string('sync_status', 32)->default('manual')->after('revoked_at');

            $table->foreign('product_variant_id')->references('id')->on('variation_options')->nullOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
            $table->foreign('order_item_id')->references('id')->on('order_product')->nullOnDelete();
            $table->foreign('buyer_user_id')->references('id')->on('users')->nullOnDelete();
            $table->unique('identity_hash', 'product_keys_identity_hash_unique');
            $table->unique('subscription_url_hash', 'product_keys_url_hash_unique');
            $table->unique(['order_item_id', 'unit_index'], 'product_keys_order_item_unit_unique');
            $table->index(['product_id', 'status'], 'product_keys_product_status_index');
            $table->index(['provider', 'server_id'], 'product_keys_provider_server_index');
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->unsignedBigInteger('product_key_id')->nullable()->after('product_id');
            $table->unsignedBigInteger('order_id')->nullable()->after('product_key_id');
            $table->unsignedBigInteger('order_item_id')->nullable()->after('order_id');
            $table->string('buyer_email_snapshot')->nullable()->after('order_item_id');
            $table->char('public_token_hash', 64)->nullable()->after('buyer_email_snapshot');
            $table->timestamp('activated_at')->nullable()->after('starts_at');
            $table->string('activation_source', 64)->nullable()->after('activated_at');

            $table->foreign('product_key_id')->references('id')->on('product_keys')->nullOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
            $table->foreign('order_item_id')->references('id')->on('order_product')->nullOnDelete();
            $table->unique('product_key_id', 'subscriptions_product_key_unique');
            $table->unique('public_token_hash', 'subscriptions_public_token_unique');
            $table->index(['user_id', 'status'], 'subscriptions_user_status_index');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->timestamp('digital_low_stock_notified_at')->nullable()->after('key_data');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('digital_low_stock_notified_at');
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropForeign(['product_key_id']);
            $table->dropForeign(['order_id']);
            $table->dropForeign(['order_item_id']);
            $table->dropUnique('subscriptions_product_key_unique');
            $table->dropUnique('subscriptions_public_token_unique');
            $table->dropIndex('subscriptions_user_status_index');
            $table->dropColumn([
                'product_key_id', 'order_id', 'order_item_id', 'buyer_email_snapshot',
                'public_token_hash', 'activated_at', 'activation_source',
            ]);
        });

        Schema::table('product_keys', function (Blueprint $table) {
            $table->dropForeign(['product_variant_id']);
            $table->dropForeign(['order_id']);
            $table->dropForeign(['order_item_id']);
            $table->dropForeign(['buyer_user_id']);
            $table->dropUnique('product_keys_identity_hash_unique');
            $table->dropUnique('product_keys_url_hash_unique');
            $table->dropUnique('product_keys_order_item_unit_unique');
            $table->dropIndex('product_keys_product_status_index');
            $table->dropIndex('product_keys_provider_server_index');
            $table->dropColumn([
                'product_variant_id', 'sku_snapshot', 'provider', 'panel_id', 'server_id',
                'client_uid', 'identity_hash', 'subscription_url', 'subscription_url_hash',
                'public_token_hash', 'status', 'order_id', 'order_item_id', 'unit_index',
                'buyer_user_id', 'buyer_email_snapshot', 'assigned_at', 'activated_at',
                'expires_at', 'revoked_at', 'sync_status',
            ]);
        });
    }
};
