<?php

use App\Support\ClientVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Three columns the client API needs to describe a device rather than just locate it:
 *
 *  - `version_sort` — the reported client version as a comparable integer, so the device list can
 *    filter "client too old" in SQL (App\Support\ClientVersion). Kept in step on every save.
 *  - `device_pk` — the device's ed25519 public key, sent once by `rustdesk --deploy`. It is what
 *    lets `/api/switch-grant` verify a signature instead of only acknowledging it.
 *  - `identity_reset_at` — when an administrator reset the device identity, so the next heartbeat
 *    or sysinfo with a new uuid may rebind it (and a later one may not).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            if (! Schema::hasColumn('devices', 'version_sort')) {
                $table->unsignedInteger('version_sort')->nullable()->index();
            }
            if (! Schema::hasColumn('devices', 'device_pk')) {
                $table->string('device_pk', 64)->nullable();
            }
            if (! Schema::hasColumn('devices', 'identity_reset_at')) {
                $table->timestamp('identity_reset_at')->nullable();
            }
        });

        // Backfill in PHP: the expression is the same one the model runs on every save, and a SQL
        // SUBSTRING_INDEX/CAST chain would be a second, subtly different implementation.
        DB::table('devices')
            ->select(['id', 'version'])
            ->orderBy('id')
            ->chunk(500, function ($devices): void {
                foreach ($devices as $device) {
                    DB::table('devices')->where('id', $device->id)->update([
                        ClientVersion::SORT_COLUMN => ClientVersion::sortKey((string) $device->version),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            if (Schema::hasColumn('devices', 'version_sort')) {
                $table->dropIndex(['version_sort']);
                $table->dropColumn('version_sort');
            }
            if (Schema::hasColumn('devices', 'device_pk')) {
                $table->dropColumn('device_pk');
            }
            if (Schema::hasColumn('devices', 'identity_reset_at')) {
                $table->dropColumn('identity_reset_at');
            }
        });
    }
};
