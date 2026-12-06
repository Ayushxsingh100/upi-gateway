<?php

use App\Jobs\SendWebhook;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->requireDrainedDatabaseQueues();

        if (! Schema::hasColumn('webhook_outbox', 'publication_generation')) {
            Schema::table('webhook_outbox', function (Blueprint $table) {
                $table->unsignedBigInteger('publication_generation')->default(0);
            });
        }

        // Retry the backfill safely after interrupted DDL without lowering existing generations.
        DB::table('webhook_outbox')->whereColumn('publication_generation', '<', 'dispatch_attempts')
            ->update(['publication_generation' => DB::raw('dispatch_attempts')]);
    }

    public function down(): void
    {
        $this->requireDrainedDatabaseQueues();

        if (DB::table('webhook_outbox')->where('publication_generation', '>', 0)->exists()) {
            throw new RuntimeException('Rollback would discard webhook publication fences. Retain the schema and recover forward.');
        }

        Schema::table('webhook_outbox', function (Blueprint $table) {
            $table->dropColumn('publication_generation');
        });
    }

    private function requireDrainedDatabaseQueues(): void
    {
        $queueConnection = config('queue.connections.database.connection');
        $jobTable = config('queue.connections.database.table', 'jobs');
        $failedConnection = config('queue.failed.database');
        $failedTable = config('queue.failed.table', 'failed_jobs');

        foreach ([[$queueConnection, $jobTable], [$failedConnection, $failedTable]] as [$connection, $table]) {
            if (! Schema::connection($connection)->hasTable($table)) {
                continue;
            }

            foreach (DB::connection($connection)->table($table)->select(['id', 'payload'])->lazyById() as $row) {
                $payload = json_decode($row->payload, true);
                if (($payload['data']['commandName'] ?? $payload['displayName'] ?? null) === SendWebhook::class) {
                    throw new RuntimeException('Drain or securely quarantine serialized webhook jobs before transitioning the publication fence.');
                }
            }
        }
    }
};
