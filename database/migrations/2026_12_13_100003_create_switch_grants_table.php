<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Every `POST /api/switch-grant` attempt, with the decision the server reached.
 *
 * The endpoint exists in RustDesk 1.5.0+ and is fire-and-forget: the client logs a failure and
 * carries on, so the reply is not what protects anything. What matters is that the server never
 * reports "accepted" for a grant it could not verify, and that the attempts are visible: the
 * verifier is stored as a digest (it is derived from the switch code), never as its raw value.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('switch_grants')) {
            return;
        }

        Schema::create('switch_grants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('device_id')->nullable()->index();
            $table->string('rustdesk_id')->nullable()->index();
            // accepted | unverified | signature_invalid | timestamp_out_of_window | unknown_device
            $table->string('result', 32);
            // SHA-256 of the verifier the client sent; the raw value is derived from the switch code.
            $table->string('verifier_hash', 64)->nullable();
            $table->bigInteger('request_timestamp')->nullable();
            $table->boolean('signature_valid')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('switch_grants');
    }
};
