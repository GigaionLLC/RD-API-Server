<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A log of every change to a device's identity (its uuid), which is what decides whether a
 * heartbeat or sysinfo upload is allowed to write anything.
 *
 * A reinstall keeps the RustDesk id (it lives in the client's config) but produces a new uuid, so
 * the device would otherwise be refused forever. Re-binding is allowed when the device has no owner
 * or the request carries the owner's token, when an administrator reset the identity, and never
 * silently: every change is a row here, and every refusal is an alarm
 * (App\Services\DeviceIdentity).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('device_identity_changes')) {
            return;
        }

        Schema::create('device_identity_changes', function (Blueprint $table) {
            $table->id();
            // The device may have been deleted since; the log outlives it.
            $table->unsignedBigInteger('device_id')->nullable()->index();
            $table->string('rustdesk_id')->index();
            $table->string('old_uuid')->nullable();
            $table->string('new_uuid')->nullable();
            // rebind | admin_reset | refused
            $table->string('reason', 32);
            // heartbeat | sysinfo | console
            $table->string('source', 16);
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_identity_changes');
    }
};
