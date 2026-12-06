<?php

namespace App\Console\Commands;

use App\Services\WebhookOutboxDispatcher;
use App\Support\InstallationManager;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class GatewayStatus extends Command
{
    protected $signature = 'gateway:status';

    protected $description = 'Show private, read-only installation, database and webhook readiness as JSON';

    public function handle(InstallationManager $installer, Migrator $migrator, WebhookOutboxDispatcher $dispatcher): int
    {
        $now = now();
        $database = $this->probe(function (): array {
            DB::selectOne('SELECT 1');

            return [];
        });
        $key = $this->probe(function (): array {
            app('encrypter');

            return [];
        });
        $storage = is_writable(storage_path('logs')) && is_writable(storage_path('framework'))
            && is_writable(base_path('bootstrap/cache'));
        $notChecked = ['state' => 'not_checked'];
        $installation = $notChecked;
        $migrations = $notChecked;
        $outbox = $notChecked;
        $queue = $notChecked;

        if ($database['state'] === 'available') {
            $installation = $this->probe(fn () => ['state' => $installer->isInstalled() ? 'complete' : 'pending']);
            $migrations = $this->probe(function () use ($migrator): array {
                $paths = [...$migrator->paths(), database_path('migrations')];
                $files = array_keys($migrator->getMigrationFiles($paths));
                $ran = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];
                $pending = count(array_diff($files, $ran));

                return ['state' => $pending === 0 ? 'current' : 'pending', 'pending' => $pending];
            });
            $outbox = $this->probe(fn () => $this->outbox($dispatcher, $now));
            $queue = $this->probe(fn () => $this->queue($now->timestamp));
        }

        $checks = [
            'database' => $database,
            'application_key' => $key,
            'runtime_storage' => ['state' => $storage ? 'writable' : 'unavailable'],
            'installation' => $installation,
            'migrations' => $migrations,
            'outbox' => $outbox,
            'queue' => $queue,
        ];
        $ready = $database['state'] === 'available' && $key['state'] === 'available' && $storage
            && $installation['state'] === 'complete' && $migrations['state'] === 'current'
            && $outbox['state'] === 'available' && in_array($queue['state'], ['available', 'not_checked'], true);

        $this->line(json_encode(['local_checks_passed' => $ready, 'checks' => $checks], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return $ready ? self::SUCCESS : self::FAILURE;
    }

    private function probe(callable $read): array
    {
        try {
            return $read() + ['state' => 'available'];
        } catch (Throwable) {
            return ['state' => 'unavailable'];
        }
    }

    private function outbox(WebhookOutboxDispatcher $dispatcher, Carbon $now): array
    {
        $counts = DB::table('webhook_outbox')->whereNull('delivered_at')
            ->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $due = $dispatcher->due()->selectRaw('COUNT(*) AS total, MIN(available_at) AS oldest')->first();

        return [
            'pending' => (int) $counts->get('pending', 0),
            'queued' => (int) $counts->get('queued', 0),
            'failed' => (int) $counts->get('failed', 0),
            'blocked' => (int) $counts->get('blocked', 0),
            'due' => (int) $due->total,
            'oldest_due_seconds' => $due->oldest === null ? null : max(0, $now->timestamp - Carbon::parse($due->oldest)->timestamp),
        ];
    }

    private function queue(int $now): array
    {
        $settings = config('queue.connections.'.config('queue.default'), []);
        $driver = $settings['driver'] ?? null;
        if ($driver === null || $driver === 'null') {
            return ['state' => 'unavailable'];
        }
        if ($driver !== 'database') {
            return ['state' => 'not_checked'];
        }

        $jobs = DB::connection($settings['connection'] ?? null)->table($settings['table'])
            ->where('queue', $settings['queue'])
            ->selectRaw(
                'COUNT(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN 1 END) AS ready_count,
                 COUNT(CASE WHEN reserved_at IS NULL AND available_at > ? THEN 1 END) AS delayed_count,
                 COUNT(reserved_at) AS reserved_count,
                 COUNT(CASE WHEN reserved_at <= ? THEN 1 END) AS expired_reservations_count,
                 MIN(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN available_at END) AS oldest',
                [$now, $now, $now - (int) $settings['retry_after'], $now]
            )
            ->first();

        return [
            'ready' => (int) $jobs->ready_count,
            'delayed' => (int) $jobs->delayed_count,
            'reserved' => (int) $jobs->reserved_count,
            'expired_reservations' => (int) $jobs->expired_reservations_count,
            'oldest_ready_seconds' => $jobs->oldest === null ? null : max(0, $now - (int) $jobs->oldest),
        ];
    }
}
