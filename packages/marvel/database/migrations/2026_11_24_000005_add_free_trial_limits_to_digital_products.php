<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_keys', function (Blueprint $table) {
            $table->unsignedBigInteger('traffic_limit_bytes')->nullable()->after('server_id');
            $table->unsignedSmallInteger('device_limit')->nullable()->after('traffic_limit_bytes');
            $table->timestamp('server_limits_verified_at')->nullable()->after('device_limit');
            $table->unsignedBigInteger('server_limits_verified_by')->nullable()->after('server_limits_verified_at');
            $table->foreign('server_limits_verified_by')->references('id')->on('users')->nullOnDelete();
            $table->index(
                ['product_id', 'status', 'traffic_limit_bytes', 'device_limit'],
                'product_keys_verified_limits_index'
            );
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->string('claim_type', 32)->nullable()->after('activation_source');
            $table->unique(['user_id', 'product_id', 'claim_type'], 'subscriptions_user_product_claim_unique');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropUnique('subscriptions_user_product_claim_unique');
            $table->dropColumn('claim_type');
        });

        Schema::table('product_keys', function (Blueprint $table) {
            $table->dropForeign(['server_limits_verified_by']);
            $table->dropIndex('product_keys_verified_limits_index');
            $table->dropColumn([
                'traffic_limit_bytes',
                'device_limit',
                'server_limits_verified_at',
                'server_limits_verified_by',
            ]);
        });
    }
};
