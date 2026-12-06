<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('environment', 16);
            $table->binary('request_key', 128);
            $table->char('request_digest', 64);
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->unique(['user_id', 'environment', 'request_key'], 'order_idempotency_scope_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('order_idempotency_keys')->exists()) {
            throw new RuntimeException('Rollback would discard order idempotency reservations. Retain the table and roll back the route code only.');
        }

        Schema::dropIfExists('order_idempotency_keys');
    }
};
