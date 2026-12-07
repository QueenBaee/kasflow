<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('radius_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('outbox_id')->nullable()->constrained('radius_sync_outbox')->nullOnDelete();
            $table->string('username', 64)->nullable();
            $table->string('operation', 64);
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->string('status', 32);
            $table->text('error_message')->nullable();
            $table->timestamp('executed_at');
            $table->timestamps();

            $table->index(['store_id', 'status']);
            $table->index(['customer_id', 'executed_at']);
            $table->index('username');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('radius_sync_logs');
    }
};
