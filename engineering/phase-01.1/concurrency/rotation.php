<?php

declare(strict_types=1);

use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/workers.php';

bootWorkers($argv);
$active = app('encrypter');
$cipher = config('app.cipher');
// Constant fixture material is confined to the generated disposable schema.
$old = new Encrypter(hash('sha256', 'phase3 rotation fixture', true), $cipher);
$active->previousKeys([$old->getKey()]);
$options = ['--confirm-quiesced' => true];

if (($argv[2] ?? '') === 'worker') {
    [$directory, $slot] = workerArguments($argv);
    checkFixture($slot === 'rotation', 'Unknown credential worker.');
    touch("$directory/attempt-$slot");
    marker("$directory/result-$slot", Artisan::call('credentials:reencrypt', $options));
    exit;
}

$owner = merchantFixture('protected-rotation-race');
$row = DB::table('users')->where('id', $owner->id);
$row->update(['api_secret' => $old->encryptString('synthetic-prior-value')]);
$pendingWrite = $active->encryptString('synthetic-current-writer-value');
$workers = new SqlWorkers(__FILE__);
app()->maintenanceMode()->activate([]);
try {
    DB::beginTransaction();
    (clone $row)->lockForUpdate()->first();
    $workers->start('rotation');
    $workers->assertWaiting('rotation');
    (clone $row)->update(['api_secret' => $pendingWrite]);
    DB::commit();

    checkFixture($workers->result('rotation') === 0 && $row->value('api_secret') === $pendingWrite,
        'Rotation overwrote the writer or failed to complete against its committed value.');
    checkFixture(Artisan::call('credentials:verify-active-key') === 0, 'Active-only validation failed after writer overlap.');

    // A restored prior ciphertext remains readable with its matching key and can be scanned again.
    $backup = $old->encryptString('synthetic-restored-value');
    $row->update(['api_secret' => $backup]);
    checkFixture(Artisan::call('credentials:verify-active-key') === 1
        && $active->decryptString($row->value('api_secret')) === 'synthetic-restored-value',
        'Restored backup did not distinguish active-only and fallback readability.');
    checkFixture(Artisan::call('credentials:reencrypt', $options + ['--restart' => true]) === 0
        && Artisan::call('credentials:verify-active-key') === 0, 'A restored backup could not be safely rescanned.');
    $workers->evidence('ROTATION-WRITER', 'row-level writer exclusion, preserved committed value and synthetic restore verified');
} finally {
    $workers->close();
    app()->maintenanceMode()->deactivate();
}
