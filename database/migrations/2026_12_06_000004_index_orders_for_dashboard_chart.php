<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $columns = ['user_id', 'environment', 'status', 'paid_at', 'amount'];
        $name = 'orders_user_env_status_paid_amount';
        $existing = collect(Schema::getIndexes('orders'))->firstWhere('name', $name);
        if ($existing === null) {
            Schema::table('orders', fn (Blueprint $table) => $table->index($columns, $name));
        } elseif ($existing['columns'] !== $columns || $existing['unique']) {
            throw new RuntimeException('The existing dashboard index does not match the approved schema.');
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('orders', 'orders_user_env_status_paid_amount')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropIndex('orders_user_env_status_paid_amount'));
        }
    }
};
