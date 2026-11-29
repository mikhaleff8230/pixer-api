<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->timestamp('expiry_warning_sent_at')->nullable()->after('expires_at');
            $table->index(['status', 'expires_at'], 'subscriptions_status_expiry_index');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropIndex('subscriptions_status_expiry_index');
            $table->dropColumn('expiry_warning_sent_at');
        });
    }
};
