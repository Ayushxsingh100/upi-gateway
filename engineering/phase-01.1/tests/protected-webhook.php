<?php

declare(strict_types=1);

use App\Jobs\SendWebhook;
use App\Services\OrderService;
use App\Services\WebhookOutboxDispatcher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

return [
    'PUBLICATION-01' => inTransaction(function (OrderService $orders): void {
        [$order, $event] = sandboxEvent($orders, merchant('protected-publication'));
        $dispatch = app(WebhookOutboxDispatcher::class);
        $identity = $event->event_id;
        $snapshot = $event->payload;
        same(true, $dispatch->dispatchOne($event->id));
        $queued = json_decode(DB::table('jobs')->first()->payload, true, flags: JSON_THROW_ON_ERROR);
        $old = unserialize($queued['data']['command'], ['allowed_classes' => true]);
        same(SendWebhook::OUTBOX_JOB_VERSION, $old->outboxJobVersion);
        same(1, $old->publicationGeneration);
        same(1, (int) $event->fresh()->dispatch_attempts);
        same(0, Artisan::call('webhooks:retry', ['eventId' => $identity]));
        same(0, (int) $event->fresh()->dispatch_attempts);
        same(1, (int) $event->fresh()->publication_generation);
        $old->handle();
        $old->failed(null);
        same(0, (int) $event->fresh()->delivery_attempts);
        same(true, $dispatch->dispatchOne($event->id));
        $old->handle();
        $old->failed(null);
        $current = $event->fresh();
        same('queued', $current->status);
        same(2, (int) $current->publication_generation);
        same(1, (int) $current->dispatch_attempts);
        same($identity, $current->event_id);
        same($snapshot, $current->payload);

        $job = new SendWebhook($order, $event->event, $identity, 2, SendWebhook::OUTBOX_JOB_VERSION);
        $job->failed(null);
        same('failed', $event->fresh()->status);
        same('delivery_exhausted', $event->fresh()->last_error);
        Http::assertNothingSent();
    }),
    'PUBLICATION-02' => inTransaction(function (OrderService $orders): void {
        [$order, $event] = sandboxEvent($orders, merchant('protected-publication-migration'));
        $legacy = new SendWebhook($order, $event->event, $event->event_id, 1);
        app('queue')->connection('database')->push($legacy);
        $migration = require base_path('database/migrations/2026_12_06_000002_add_webhook_publication_generation.php');
        raises(RuntimeException::class, fn () => $migration->up());
        $job = app('queue')->connection('database')->pop();
        $job->fire();
        same(true, $job->hasFailed());
        same(0, (int) $event->fresh()->delivery_attempts);
        same(0, (int) $event->fresh()->publication_generation);
        Http::assertNothingSent();
    }),
];
