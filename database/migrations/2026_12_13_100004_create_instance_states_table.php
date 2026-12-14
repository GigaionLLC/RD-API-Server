<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * One row per installation: the nonce that `/api/sysinfo_ver` hands to clients.
 *
 * The client stores the string it was given and skips re-uploading sysinfo while the server
 * answers the same value, so the value has to change whenever the server's idea of the fleet may
 * be stale — a container restart or a restored database. `boot_marker` is the last boot marker the
 * application saw; when it no longer matches the marker on disk, the nonce is rotated
 * (App\Services\InstanceIdentity).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('instance_states')) {
            return;
        }

        Schema::create('instance_states', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('nonce', 64);
            $table->string('boot_marker', 64);
            $table->timestamp('rotated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instance_states');
    }
};
