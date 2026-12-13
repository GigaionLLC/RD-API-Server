<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Encrypt the SMTP password stored by the settings screen with the application key.
 *
 * The console never displays it again, and App\Services\SystemSettings decrypts it only when
 * the mailer is built. Idempotent: a value that already decrypts is left alone. Reversible
 * while the key is still available. The column is already `text`, so no schema change.
 */
return new class extends Migration
{
    private const KEY = 'smtp.password';

    public function up(): void
    {
        $this->rewrite(fn (string $value): ?string => $this->isCiphertext($value) ? null : Crypt::encryptString($value));
    }

    public function down(): void
    {
        $this->rewrite(fn (string $value): ?string => $this->isCiphertext($value) ? Crypt::decryptString($value) : null);
    }

    /**
     * @param  callable(string): ?string  $transform  New value, or null to leave the row alone.
     */
    private function rewrite(callable $transform): void
    {
        DB::table('system_settings')
            ->where('key', self::KEY)
            ->whereNotNull('value')
            ->where('value', '!=', '')
            ->orderBy('id')
            ->get(['id', 'value'])
            ->each(function (object $row) use ($transform): void {
                $updated = $transform((string) $row->value);
                if ($updated !== null) {
                    DB::table('system_settings')->where('id', $row->id)->update(['value' => $updated]);
                }
            });
    }

    private function isCiphertext(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
};
