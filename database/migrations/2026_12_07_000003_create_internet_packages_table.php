<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('internet_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug', 100);
            $table->string('radius_group_name', 64)->unique();
            $table->string('rate_limit', 64);
            $table->decimal('price', 12, 2);
            $table->string('billing_cycle', 32)->default('monthly');
            $table->unsignedInteger('billing_period_days')->default(30);
            $table->unsignedInteger('session_timeout')->nullable();
            $table->unsignedInteger('acct_interim_interval')->nullable();
            $table->string('framed_pool', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_example')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['store_id', 'slug']);
            $table->index(['store_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('internet_packages');
    }
};
