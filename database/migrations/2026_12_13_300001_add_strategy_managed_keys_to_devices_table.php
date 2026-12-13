<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The RustDesk client merges a strategy push into its settings: a key the push leaves out keeps
 * its old value, and only an empty-string value clears it (`handle_config_options`,
 * src/hbbs_http/sync.rs). A device moved off a strategy therefore kept every value that strategy
 * had set. Each device now remembers which option keys earlier pushes set on it, so the server can
 * send `""` for the ones the effective strategy no longer sets (App\Services\StrategyService).
 *
 * Existing rows stay null ("not tracked yet"); the first heartbeat after the upgrade seeds the list
 * from the strategy whose old save-time version the client still reports. Adding a nullable column
 * touches no existing data, and dropping it loses only that bookkeeping.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->json('strategy_managed_keys')->nullable()->after('strategy_id');
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->dropColumn('strategy_managed_keys');
        });
    }
};
