<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Encrypt OAuth/OIDC provider client secrets and webhook signing secrets with the application
 * key (the models use Laravel's `encrypted` cast, so every reader still sees the plaintext).
 *
 * The columns widen to TEXT first because ciphertext is longer than the 255-character input
 * limit. The rewrite is idempotent (values that already decrypt are skipped), and it can be
 * rolled back while the same APP_KEY is available. APP_KEY and the database are one backup unit.
 */
return new class extends Migration
{
    /** @var array<string, string> table => column */
    private const TARGETS = [
        'oauth_providers' => 'client_secret',
        'webhooks' => 'secret',
    ];

    public function up(): void
    {
        Schema::table('oauth_providers', function (Blueprint $table): void {
            $table->text('client_secret')->change();
        });
        Schema::table('webhooks', function (Blueprint $table): void {
            $table->text('secret')->nullable()->change();
        });

        foreach (self::TARGETS as $table => $column) {
            $this->rewrite($table, $column, fn (string $value): ?string => $this->isCiphertext($value)
                ? null
                : Crypt::encryptString($value));
        }
    }

    public function down(): void
    {
        foreach (self::TARGETS as $table => $column) {
            $this->rewrite($table, $column, fn (string $value): ?string => $this->isCiphertext($value)
                ? Crypt::decryptString($value)
                : null);
        }

        Schema::table('oauth_providers', function (Blueprint $table): void {
            $table->string('client_secret')->change();
        });
        Schema::table('webhooks', function (Blueprint $table): void {
            $table->string('secret')->nullable()->change();
        });
    }

    /**
     * @param  callable(string): ?string  $transform  returns the new value, or null to leave the row
     */
    private function rewrite(string $table, string $column, callable $transform): void
    {
        DB::table($table)
            ->select(['id', $column])
            ->whereNotNull($column)
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($table, $column, $transform): void {
                foreach ($rows as $row) {
                    $value = $row->{$column};
                    if (! is_string($value)) {
                        continue;
                    }
                    $new = $transform($value);
                    if ($new !== null) {
                        DB::table($table)->where('id', $row->id)->update([$column => $new]);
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
