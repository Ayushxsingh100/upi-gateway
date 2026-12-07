<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ReencryptCredentials extends Command
{
    private const COLUMNS = [
        'users' => ['api_secret', 'sandbox_api_secret', 'webhook_secret', 'sandbox_webhook_secret'],
        'payment_accounts' => ['credentials'],
    ];

    protected $signature = 'credentials:reencrypt
        {--confirm-quiesced : Confirm the primary database is backed up and all application writers are stopped}
        {--batch-size=100 : Maximum number of records per atomic batch (1-1000)}
        {--max-batches=0 : Pause after this many committed batches; zero runs to completion}
        {--restart : Begin a new scan after a completed checkpoint}';

    protected $description = 'Resume maintenance-only re-encryption of stored credentials with the active application key';

    public function handle(): int
    {
        if (! app()->isDownForMaintenance() || ! $this->option('confirm-quiesced')) {
            $this->error('Enable maintenance mode, stop all writers, and confirm quiescence before re-encryption.');

            return self::FAILURE;
        }

        $batchSize = filter_var($this->option('batch-size'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        $maxBatches = filter_var($this->option('max-batches'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($batchSize === false || $maxBatches === false) {
            $this->error('Invalid batch options.');

            return self::INVALID;
        }

        try {
            $fallback = app('encrypter');
            $cipher = config('app.cipher');
            $active = new Encrypter($fallback->getKey(), $cipher);
            $keyState = hash_hmac('sha256', "upi-credential-rotation-v1\0".$cipher."\0".implode('', $fallback->getAllKeys()), $active->getKey());

            $this->prepareCheckpoint($keyState, (bool) $this->option('restart'));
            $committed = 0;
            while ($maxBatches === 0 || $committed < $maxBatches) {
                if (! app()->isDownForMaintenance()) {
                    throw new RuntimeException('Maintenance mode ended.');
                }

                $complete = DB::transaction(fn () => $this->processBatch($fallback, $active, $keyState, $batchSize));
                if ($complete) {
                    $this->info('Re-encryption scan complete. Run credentials:verify-active-key while writes remain stopped.');

                    return self::SUCCESS;
                }
                $committed++;
            }

            $this->info('Paused at a committed checkpoint. Resume with the same active and fallback key configuration.');

            return self::SUCCESS;
        } catch (Throwable) {
            // The underlying exception may contain database bindings. Never echo or report it.
            $this->error('Re-encryption stopped. The last committed checkpoint was retained. Check maintenance, key configuration and stored credential integrity.');

            return self::FAILURE;
        }
    }

    private function prepareCheckpoint(string $keyState, bool $restart): void
    {
        $initial = ['key_state' => $keyState, 'table_offset' => 0, 'last_id' => 0];
        DB::transaction(function () use ($initial, $restart) {
            DB::table('credential_rotation_checkpoint')->insertOrIgnore(['id' => 1] + $initial);
            $checkpoint = $this->checkpoint()->lockForUpdate()->first();
            if ($restart && (int) $checkpoint->table_offset === count(self::COLUMNS)) {
                $this->checkpoint()->update($initial);
            }
        });
    }

    private function processBatch(Encrypter $fallback, Encrypter $active, string $keyState, int $limit): bool
    {
        $checkpoint = $this->checkpoint()->lockForUpdate()->first();
        if (! $checkpoint || ! hash_equals($checkpoint->key_state, $keyState)) {
            throw new RuntimeException('Checkpoint configuration differs.');
        }

        $offset = (int) $checkpoint->table_offset;
        $table = array_keys(self::COLUMNS)[$offset] ?? null;
        if ($table === null) {
            return true;
        }

        $columns = self::COLUMNS[$table];
        $records = DB::table($table)->where('id', '>', $checkpoint->last_id)->orderBy('id')
            ->limit($limit)->lockForUpdate()->get(['id', ...$columns]);
        if ($records->isEmpty()) {
            $this->checkpoint()->update(['table_offset' => $offset + 1, 'last_id' => 0]);

            return $offset + 1 === count(self::COLUMNS);
        }

        foreach ($records as $record) {
            $this->reencryptRecord($table, $columns, $record, $fallback, $active);
        }

        $this->checkpoint()->update(['last_id' => $records->last()->id]);

        return false;
    }

    private function reencryptRecord(string $table, array $columns, object $record, Encrypter $fallback, Encrypter $active): void
    {
        $replacements = [];
        $unchanged = DB::table($table)->where('id', $record->id);
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        foreach ($columns as $column) {
            $original = $record->{$column};
            if ($original === null) {
                $unchanged->whereNull($column);
                continue;
            }

            // Ciphertext comparisons must be byte exact even on a case-insensitive SQL column.
            if ($mysql) {
                $unchanged->whereRaw('BINARY '.$column.' = ?', [$original]);
            } else {
                $unchanged->where($column, $original);
            }

            try {
                $active->decryptString($original);
                continue;
            } catch (DecryptException) {
                $plain = $fallback->decryptString($original);
            }

            $replacement = $active->encryptString($plain);
            if (! hash_equals($plain, $active->decryptString($replacement))) {
                throw new RuntimeException('Credential round-trip failed.');
            }
            $replacements[$column] = $replacement;
        }

        if ($replacements !== [] && $unchanged->update($replacements) !== 1) {
            throw new RuntimeException('Credential changed concurrently.');
        }
    }

    private function checkpoint(): \Illuminate\Database\Query\Builder
    {
        return DB::table('credential_rotation_checkpoint')->where('id', 1);
    }
}
