<?php

declare(strict_types=1);

use App\Jobs\SendWebhook;
use App\Models\Order;
use App\Models\WebhookOutbox;
use App\Services\OrderService;
use App\Services\WebhookOutboxDispatcher;
use App\Support\SafeUrl;
use App\Support\WebhookSignature;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/workers.php';

bootWorkers($argv);
$receiver = 'https://receiver.invalid/phase3';
$secret = 'synthetic-receipt-test-key';

if (($argv[2] ?? '') === 'worker') {
    [$directory, $slot, $id] = workerArguments($argv);
    $event = WebhookOutbox::findOrFail((int) $id);
    if ($slot === 'old-delivery') {
        app()->instance(SafeUrl::class, new SafeUrl(static fn () => ['93.184.216.34']));
        Http::swap(new class extends Factory {
            protected function newPendingRequest()
            {
                return parent::newPendingRequest()->setHandler(static function (): never {
                    throw new LogicException('Unexpected fixture transport.');
                });
            }
        });
        Http::preventStrayRequests();
        Http::fake([$receiver => static function ($request) use ($directory, $event, $secret) {
            $signature = $request->header('X-Signature')[0] ?? null;
            checkFixture(($request->header('X-Event-Id')[0] ?? null) === $event->event_id
                && $request->body() === json_encode($event->payload, JSON_UNESCAPED_SLASHES)
                && WebhookSignature::verify($request->body(), $signature, $secret), 'Synthetic receipt identity or signature changed.');
            touch("$directory/http-entered");
            waitForFixture("$directory/http-release");

            return Http::response('', 204);
        }]);
        $queueJob = app('queue')->connection('database')->pop();
        checkFixture($queueJob !== null, 'Missing first published job.');
        $queueJob->fire();
        $job = new SendWebhook($event->order, $event->event, $event->event_id, 1, SendWebhook::OUTBOX_JOB_VERSION);
        $job->failed(null);
        marker("$directory/result-$slot", Http::recorded()->count());
        exit;
    }

    waitForFixture("$directory/start-$slot");
    touch("$directory/attempt-$slot");
    if ($slot === 'retry') {
        marker("$directory/result-$slot", Artisan::call('webhooks:retry', ['eventId' => $event->event_id]));
        exit;
    }

    if (in_array($slot, ['before-queue', 'after-queue'], true)) {
        $queue = app('queue')->connection('database');
        Queue::swap(new class($queue, $directory, $slot) {
            public function __construct(private object $queue, private string $directory, private string $slot) {}

            public function push(object $job): never
            {
                if ($this->slot === 'after-queue') {
                    $this->queue->push($job);
                }
                marker($this->directory.'/result-'.$this->slot, 'interrupted');
                exit;
            }
        });
    } else {
        checkFixture($slot === 'dispatch', 'Unknown webhook worker.');
    }

    $published = app(WebhookOutboxDispatcher::class)->dispatchOne($event->id);
    marker("$directory/result-$slot", $published);
    exit;
}

$owner = merchantFixture('protected-webhook-workers');
$owner->forceFill(['sandbox_webhook_url' => $receiver, 'sandbox_webhook_secret' => $secret])->save();
$orders = app(OrderService::class);
$dispatcher = app(WebhookOutboxDispatcher::class);

function createOutbox(OrderService $orders, $owner): WebhookOutbox
{
    $order = $orders->create($owner, ['amount' => '12.00'], Order::SANDBOX);
    $orders->simulateSandbox($order, 'success');

    return WebhookOutbox::where('order_id', $order->id)->sole();
}

$event = createOutbox($orders, $owner);
checkFixture($dispatcher->dispatchOne($event->id), 'Initial publication failed.');
$event->forceFill(['available_at' => now()->subSecond()])->save();
$workers = new SqlWorkers(__FILE__);
try {
    $workers->start('old-delivery', (string) $event->id);
    waitForFixture($workers->path('http-entered'));
    DB::beginTransaction();
    WebhookOutbox::whereKey($event->id)->lockForUpdate()->firstOrFail();
    $workers->start('retry', (string) $event->id);
    $workers->start('dispatch', (string) $event->id);
    touch($workers->path('start-retry'));
    waitForFixture($workers->path('attempt-retry'));
    usleep(150000);
    touch($workers->path('start-dispatch'));
    $workers->assertWaiting('retry', 'dispatch');
    DB::commit();

    $retried = $workers->result('retry');
    $published = $workers->result('dispatch');
    $next = $event->fresh();
    // A retry can move available_at past the dispatcher's earlier snapshot of "now".
    if ($published) {
        checkFixture((int) $next->publication_generation === 2, 'A concurrent publication reused the old generation.');
    } else {
        checkFixture($retried === 0 && $next->status === 'pending' && (int) $next->dispatch_attempts === 0
            && (int) $next->publication_generation === 1, 'A deferred publication did not retain the pre-publication fence.');
    }
    if ($retried === 1) {
        checkFixture(Artisan::call('webhooks:retry', ['eventId' => $event->event_id]) === 0, 'Retry after the claim was acknowledged failed.');
        $next->refresh();
    }
    if ((int) $next->dispatch_attempts === 0) {
        checkFixture($dispatcher->dispatchOne($event->id), 'Unable to publish after budget reset.');
        $next->refresh();
    }
    checkFixture($next->status === 'queued' && (int) $next->dispatch_attempts === 1
        && (int) $next->publication_generation >= 2, 'Retry did not produce a fresh budget and a newer publication.');
    $generation = (int) $next->publication_generation;
    touch($workers->path('http-release'));
    checkFixture($workers->result('old-delivery') === 1, 'The old in-flight attempt did not finish.');
    $after = $event->fresh();
    checkFixture((int) $after->publication_generation === $generation && $after->status === 'queued'
        && $after->delivered_at === null && $after->last_error === null, 'Old completion or failure changed the newer publication.');
    checkFixture(DB::table('webhook_logs')->where('event_id', $event->event_id)->where('success', true)->count() === 1,
        'The confirmed HTTP receipt was not preserved.');

    $latest = new SendWebhook($event->order, $event->event, $event->event_id, $generation, SendWebhook::OUTBOX_JOB_VERSION);
    $latest->handle();
    $resolved = $event->fresh();
    Http::assertNothingSent();
    checkFixture($resolved->status === 'delivered' && $resolved->event_id === $event->event_id && $resolved->payload === $event->payload,
        'A current job did not reconcile the immutable event and preserved receipt.');
    $overlap = $published ? 'published' : 'deferred';
    $workers->evidence('P3-C12', "generations 1 to $generation; overlapping dispatcher $overlap; stale callbacks fenced; one signed receipt preserved");
} finally {
    $workers->close();
}

foreach (['before-queue', 'after-queue'] as $slot) {
    $event = createOutbox($orders, $owner);
    $jobs = DB::table('jobs')->count();
    $workers = new SqlWorkers(__FILE__);
    try {
        $workers->start($slot, (string) $event->id);
        touch($workers->path("start-$slot"));
        checkFixture($workers->result($slot) === 'interrupted', 'Publisher did not exit at its intended failure boundary.');
        $abandoned = $event->fresh();
        checkFixture((int) $abandoned->publication_generation === 1 && $abandoned->claim_token !== null
            && DB::table('jobs')->count() === $jobs + (int) ($slot === 'after-queue'),
            'Durable claim or enqueue state differs from the interrupted publication boundary.');
        $abandoned->forceFill(['claimed_at' => now()->subMinutes(3), 'available_at' => now()->subSecond()])->save();
        checkFixture($dispatcher->dispatchOne($event->id) && (int) $event->fresh()->publication_generation === 2
            && $event->fresh()->payload === $event->payload, 'Interrupted publication did not recover with a new generation and same payload.');
        $workers->evidence('PUBLICATION-CRASH-'.$slot, 'retained claim and republished at generation 2');
    } finally {
        $workers->close();
    }
}
