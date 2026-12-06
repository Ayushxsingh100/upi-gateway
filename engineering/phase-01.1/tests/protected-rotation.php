<?php

declare(strict_types=1);

use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

return [
    'ROTATION-01' => inTransaction(function (): void {
        same(1, Artisan::call('credentials:reencrypt', ['--confirm-quiesced' => true]));
        same(0, DB::table('credential_rotation_checkpoint')->count());

        $original = app('encrypter');
        $cipher = config('app.cipher');
        $old = new Encrypter(random_bytes(32), $cipher);
        $active = new Encrypter(random_bytes(32), $cipher);
        $active->previousKeys([$old->getKey()]);
        $first = merchant('protected-rotation-first');
        $second = merchant('protected-rotation-second');
        $payment = account($second);
        $dbFirst = DB::table('users')->where('id', $first->id);
        $dbSecond = DB::table('users')->where('id', $second->id);
        $dbPayment = DB::table('payment_accounts')->where('id', $payment->id);
        $oldText = $old->encryptString('synthetic-old-credential');
        $currentText = $active->encryptString('synthetic-active-credential');
        $json = '{"fixture":"synthetic-array","preserve":[1,2]}';
        $dbFirst->update(['api_secret' => $oldText, 'sandbox_webhook_secret' => $currentText]);
        $dbSecond->update(['webhook_secret' => 'malformed-fixture']);
        $dbPayment->update(['credentials' => $old->encryptString($json)]);
        app()->maintenanceMode()->activate([]);
        app()->instance('encrypter', $active);
        try {
            same(1, Artisan::call('credentials:reencrypt'));
            same(0, DB::table('credential_rotation_checkpoint')->count());
            $confirm = ['--confirm-quiesced' => true];
            same(1, Artisan::call('credentials:reencrypt', $confirm));
            same(false, str_contains(Artisan::output(), 'malformed-fixture'));
            same($oldText, $dbFirst->value('api_secret'));
            same(0, (int) DB::table('credential_rotation_checkpoint')->value('last_id'));

            $dbSecond->update(['webhook_secret' => $oldText]);
            same(0, Artisan::call('credentials:reencrypt', $confirm + ['--batch-size' => 1, '--max-batches' => 1]));
            $last = (int) DB::table('credential_rotation_checkpoint')->value('last_id');
            same($first->id, $last);
            same($oldText, $dbSecond->value('webhook_secret'));
            same($currentText, $dbFirst->value('sandbox_webhook_secret'));
            $migrated = $dbFirst->value('api_secret');
            same('synthetic-old-credential', (new Encrypter($active->getKey(), $cipher))->decryptString($migrated));

            app()->instance('encrypter', $old);
            same(1, Artisan::call('credentials:reencrypt', $confirm));
            same($last, (int) DB::table('credential_rotation_checkpoint')->value('last_id'));
            app()->instance('encrypter', $active);
            same(0, Artisan::call('credentials:reencrypt', $confirm));
            same(0, Artisan::call('credentials:verify-active-key'));
            same($migrated, $dbFirst->value('api_secret'));
            same($json, (new Encrypter($active->getKey(), $cipher))->decryptString($dbPayment->value('credentials')));
            $migration = require base_path('database/migrations/2026_12_06_000003_create_credential_rotation_checkpoint.php');
            raises(RuntimeException::class, fn () => $migration->down());
            same(0, Artisan::call('credentials:reencrypt', $confirm + ['--restart' => true]));
            same($migrated, $dbFirst->value('api_secret'));
        } finally {
            app()->instance('encrypter', $original);
            app()->maintenanceMode()->deactivate();
        }
    }),
];
