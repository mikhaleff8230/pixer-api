<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('digital_fulfillment_status', 32)
                ->default('not_required')
                ->after('payment_status')
                ->index();
            $table->string('digital_fulfillment_error_code', 64)->nullable();
            $table->text('digital_fulfillment_error_message')->nullable();
            $table->timestamp('digital_fulfilled_at')->nullable();
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->text('public_token')->nullable()->after('public_token_hash');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE subscriptions MODIFY expires_at TIMESTAMP NULL DEFAULT NULL');
        } else {
            Schema::table('subscriptions', function (Blueprint $table) {
                $table->timestamp('expires_at')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE subscriptions MODIFY expires_at TIMESTAMP NOT NULL');
        } else {
            Schema::table('subscriptions', function (Blueprint $table) {
                $table->timestamp('expires_at')->nullable(false)->change();
            });
        }

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('public_token');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['digital_fulfillment_status']);
            $table->dropColumn([
                'digital_fulfillment_status',
                'digital_fulfillment_error_code',
                'digital_fulfillment_error_message',
                'digital_fulfilled_at',
            ]);
        });
    }
};
