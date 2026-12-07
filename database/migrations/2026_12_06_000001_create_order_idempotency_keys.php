<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = 'order_idempotency_keys';
        if (! Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->string('environment', 16);
                $table->binary('request_key', 128);
                $table->char('request_digest', 64);
                $table->foreignId('order_id')->constrained()->restrictOnDelete();
                $table->unique(['user_id', 'environment', 'request_key'], 'order_idempotency_scope_unique');
            });
        }

        if (! Schema::hasColumns($table, ['id', 'user_id', 'environment', 'request_key', 'request_digest', 'order_id'])
            || ! Schema::hasIndex($table, ['id'], 'primary')
            || (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
                && Schema::getColumnType($table, 'request_key', true) !== 'varbinary(128)')) {
            throw new RuntimeException('The existing idempotency table does not match the approved schema.');
        }

        foreach (['user_id' => 'users', 'order_id' => 'orders'] as $column => $parent) {
            $name = $table.'_'.$column.'_foreign';
            $foreign = collect(Schema::getForeignKeys($table))
                ->first(fn ($key) => $key['name'] === $name || $key['columns'] === [$column]);
            if ($foreign === null) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->foreign($column, $name)
                    ->references('id')->on($parent)->restrictOnDelete());
            } elseif ($foreign['columns'] !== [$column] || $foreign['foreign_table'] !== $parent
                || $foreign['foreign_columns'] !== ['id'] || $foreign['on_delete'] !== 'restrict') {
                throw new RuntimeException('The existing idempotency foreign key does not match the approved schema.');
            }
        }

        $scope = ['user_id', 'environment', 'request_key'];
        $name = 'order_idempotency_scope_unique';
        $index = collect(Schema::getIndexes($table))->firstWhere('name', $name);
        if ($index === null) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique($scope, $name));
        } elseif ($index['columns'] !== $scope || ! $index['unique']) {
            throw new RuntimeException('The existing idempotency scope index does not match the approved schema.');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('order_idempotency_keys') && DB::table('order_idempotency_keys')->exists()) {
            throw new RuntimeException('Rollback would discard order idempotency reservations. Retain the table and roll back the route code only.');
        }

        Schema::dropIfExists('order_idempotency_keys');
    }
};
