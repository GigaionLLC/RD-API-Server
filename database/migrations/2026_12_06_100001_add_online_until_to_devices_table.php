<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Devices never went offline: /api/heartbeat set `is_online` to true and nothing ever cleared it
 * (the "device-check job" that `rustdesk.heartbeat.offline_after` describes was never built), so
 * every device that checked in once stayed "online" in the dashboard, the device filter,
 * /api/peers and the metrics.
 *
 * Each heartbeat now records `online_until`: the moment the device counts as offline if no
 * further heartbeat arrives. It is per device because RustDesk 1.5.4 lets a strategy stretch the
 * idle heartbeat interval up to 300 s (`api-idle-heartbeat-interval-seconds`), and a fixed window
 * would flap those devices offline between heartbeats. App\Services\DeviceOnlineStatus sweeps
 * expired rows to `is_online = false`.
 *
 * Existing online rows get the window from their last heartbeat, so the first sweep after the
 * upgrade corrects every device that has been stuck "online".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->timestamp('online_until')->nullable()->after('last_online_at');
            $table->index(['is_online', 'online_until'], 'devices_online_until_index');
        });

        $window = max(1, (int) config('rustdesk.heartbeat.offline_after', 120));
        DB::table('devices')
            ->where('is_online', true)
            ->whereNotNull('last_online_at')
            ->update(['online_until' => DB::raw('DATE_ADD(last_online_at, INTERVAL '.$window.' SECOND)')]);
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->dropIndex('devices_online_until_index');
            $table->dropColumn('online_until');
        });
    }
};
