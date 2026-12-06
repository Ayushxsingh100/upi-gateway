<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credential_rotation_checkpoint', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->char('key_state', 64);
            $table->unsignedTinyInteger('table_offset');
            $table->unsignedBigInteger('last_id');
        });
    }

    public function down(): void
    {
        if (DB::table('credential_rotation_checkpoint')->exists()) {
            throw new RuntimeException('Rollback would discard credential rotation recovery metadata. Retain the checkpoint table.');
        }

        Schema::dropIfExists('credential_rotation_checkpoint');
    }
};
