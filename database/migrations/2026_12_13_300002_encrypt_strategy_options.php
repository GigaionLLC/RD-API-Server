<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Encrypt `strategies.options` at rest with the application key (`encrypted:array` cast).
 *
 * A strategy can carry credentials: `proxy-password`, `default-connect-password`, TURN
 * credentials inside `ice-servers`, and any secret an administrator pasted as a custom option.
 * The whole map is encrypted rather than a list of "sensitive" keys, because custom keys are
 * free-form and a key list would always lag behind. Nothing queries inside the column, so the
 * JSON type is not needed; the client push and every page keep reading the same plaintext map.
 *
 * The column becomes LONGTEXT (the MariaDB JSON type is LONGTEXT with a json_valid CHECK, which
 * ciphertext would fail). The rewrite is idempotent (rows that already decrypt are skipped), and
 * down() restores the plaintext JSON while the same APP_KEY is still available.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE strategies MODIFY options LONGTEXT NOT NULL');

        $this->eachRow(fn (string $value): ?string => $this->isCiphertext($value) ? null : Crypt::encryptString($value));
    }

    public function down(): void
    {
        $this->eachRow(fn (string $value): ?string => $this->isCiphertext($value) ? Crypt::decryptString($value) : null);

        DB::statement('ALTER TABLE strategies MODIFY options LONGTEXT NOT NULL CHECK (json_valid(`options`))');
    }

    /**
     * @param  callable(string): ?string  $transform  the new value, or null to leave the row alone
     */
    private function eachRow(callable $transform): void
    {
        DB::table('strategies')
            ->select(['id', 'options'])
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($transform): void {
                foreach ($rows as $row) {
                    $new = is_string($row->options) ? $transform($row->options) : null;
                    if ($new !== null) {
                        DB::table('strategies')->where('id', $row->id)->update(['options' => $new]);
                    }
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
