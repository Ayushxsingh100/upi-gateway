<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = 'credential_rotation_checkpoint';
        if (! Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $table) {
                $table->unsignedTinyInteger('id')->primary();
                $table->char('key_state', 64);
                $table->unsignedTinyInteger('table_offset');
                $table->unsignedBigInteger('last_id');
            });
        }

        if (! Schema::hasColumns($table, ['id', 'key_state', 'table_offset', 'last_id'])
            || ! Schema::hasIndex($table, ['id'], 'primary')) {
            throw new RuntimeException('The existing credential checkpoint table does not match the approved schema.');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('credential_rotation_checkpoint') && DB::table('credential_rotation_checkpoint')->exists()) {
            throw new RuntimeException('Rollback would discard credential rotation recovery metadata. Retain the checkpoint table.');
        }

        Schema::dropIfExists('credential_rotation_checkpoint');
    }
};
