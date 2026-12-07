<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('radius_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('username', 64)->unique();
            $table->text('password_encrypted');
            $table->string('active_group', 64)->nullable();
            $table->string('auth_type', 32)->default('Cleartext-Password');
            $table->boolean('is_rejected')->default(true);
            $table->timestamp('expiration_at')->nullable();
            $table->json('reply_attributes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['store_id', 'active_group']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('radius_credentials');
    }
};
