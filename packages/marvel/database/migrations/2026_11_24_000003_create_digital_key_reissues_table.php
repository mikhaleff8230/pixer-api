<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digital_key_reissues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->foreignId('old_product_key_id')->constrained('product_keys')->restrictOnDelete();
            $table->foreignId('new_product_key_id')->constrained('product_keys')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revocation_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 32)->default('pending_revocation')->index();
            $table->string('reason', 191);
            $table->text('notes')->nullable();
            $table->timestamp('revocation_confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['subscription_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_key_reissues');
    }
};
