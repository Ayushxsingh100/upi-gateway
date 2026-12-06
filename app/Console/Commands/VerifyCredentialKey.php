<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;

class VerifyCredentialKey extends Command
{
    protected $signature = 'credentials:verify-active-key';

    protected $description = 'Verify stored credentials decrypt using only the active application key';

    public function handle(): int
    {
        $active = new Encrypter(app('encrypter')->getKey(), config('app.cipher'));
        $checked = 0;
        $unreadable = 0;

        foreach ([
            'users' => ['api_secret', 'sandbox_api_secret', 'webhook_secret', 'sandbox_webhook_secret'],
            'payment_accounts' => ['credentials'],
        ] as $table => $columns) {
            DB::table($table)->select(['id', ...$columns])->chunkById(250, function ($rows) use (
                $columns, $active, &$checked, &$unreadable
            ): void {
                foreach ($rows as $row) {
                    foreach ($columns as $column) {
                        if ($row->{$column} === null) {
                            continue;
                        }

                        $checked++;
                        try {
                            $active->decryptString($row->{$column});
                        } catch (DecryptException) {
                            $unreadable++;
                        }
                    }
                }
            });
        }

        $this->line("Encrypted values checked: {$checked}. Unreadable with the active key: {$unreadable}.");

        return $unreadable === 0 ? self::SUCCESS : self::FAILURE;
    }
}
