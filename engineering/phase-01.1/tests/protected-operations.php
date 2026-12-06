<?php

declare(strict_types=1);

use App\Services\OrderService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

return [
    'HEALTH-01' => inTransaction(function (OrderService $service): void {
        $owner = merchant('runtime-health');
        $owner->forceFill(['role' => 'admin'])->save();
        $now = now();
        $cases = [
            'pending' => ['available_at' => $now->copy()->subSeconds(75)],
            'queued' => ['available_at' => $now->copy()->subSeconds(50), 'claimed_at' => $now],
            'failed' => ['available_at' => $now->copy()->addMinute()],
            'blocked' => ['available_at' => $now->copy()->subMinutes(5)],
            'delivered' => ['delivered_at' => $now],
        ];
        foreach ($cases as $state => $fields) {
            [, $event] = sandboxEvent($service, $owner);
            $event->forceFill(['status' => $state] + $fields)->save();
        }

        $queue = config('queue.connections.database.queue');
        $fixture = ['queue' => $queue, 'payload' => 'synthetic-queue-payload-must-not-appear', 'attempts' => 0, 'created_at' => $now->timestamp];
        DB::table('jobs')->insert([
            $fixture + ['reserved_at' => null, 'available_at' => $now->timestamp - 40],
            $fixture + ['reserved_at' => null, 'available_at' => $now->timestamp + 30],
            $fixture + ['reserved_at' => $now->timestamp - 500, 'available_at' => $now->timestamp - 500],
            ['queue' => 'other'] + $fixture + ['reserved_at' => null, 'available_at' => $now->timestamp - 200],
        ]);
        $originalJobs = DB::table('jobs')->orderBy('id')->get()->toJson();
        $originalOutbox = DB::table('webhook_outbox')->orderBy('id')->get()->toJson();
        $exit = Artisan::call('gateway:status');
        $output = Artisan::output();
        same(0, $exit, $output);
        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        same(true, $report['local_checks_passed']);
        same(['state' => 'current', 'pending' => 0], $report['checks']['migrations']);
        same([
            'pending' => 1, 'queued' => 1, 'failed' => 1, 'blocked' => 1,
            'due' => 1, 'oldest_due_seconds' => 75, 'state' => 'available',
        ], $report['checks']['outbox'], 'Unexpected outbox counters. '.json_encode($report['checks']['outbox']));
        same([
            'ready' => 1, 'delayed' => 1, 'reserved' => 1, 'expired_reservations' => 1,
            'oldest_ready_seconds' => 40, 'state' => 'available',
        ], $report['checks']['queue'], 'Unexpected queue counters. '.json_encode($report['checks']['queue']));
        same(false, str_contains($output, $fixture['payload']));
        same($originalJobs, DB::table('jobs')->orderBy('id')->get()->toJson());
        same($originalOutbox, DB::table('webhook_outbox')->orderBy('id')->get()->toJson());
    }),
    'HEALTH-02' => inTransaction(function (): void {
        merchant('runtime-health-unavailable')->forceFill(['role' => 'admin'])->save();
        $original = app('config')->getMany(['queue.default', 'queue.connections.database.table', 'database.default']);
        try {
            config(['queue.default' => 'sync']);
            $exit = Artisan::call('gateway:status');
            $output = Artisan::output();
            same(0, $exit, $output);
            $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            same(['state' => 'not_checked'], $report['checks']['queue'], 'Unexpected queue counters. '.json_encode($report['checks']['queue']));

            config(['queue.default' => 'database', 'queue.connections.database.table' => 'synthetic_hidden_missing_queue']);
            same(1, Artisan::call('gateway:status'));
            $output = Artisan::output();
            $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            same(['state' => 'unavailable'], $report['checks']['queue'], 'Unexpected queue counters. '.json_encode($report['checks']['queue']));
            same(false, str_contains($output, 'synthetic_hidden_missing_queue'));

            config(['database.default' => 'synthetic_hidden_missing_connection']);
            same(1, Artisan::call('gateway:status'));
            $output = Artisan::output();
            $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            same(['state' => 'unavailable'], $report['checks']['database']);
            same(['state' => 'not_checked'], $report['checks']['outbox'], 'Unexpected outbox counters. '.json_encode($report['checks']['outbox']));
            same(false, str_contains($output, 'synthetic_hidden_missing_connection'));
        } finally {
            config($original);
        }
    }),
];
