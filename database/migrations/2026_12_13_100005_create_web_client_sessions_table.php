<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * One row per browser-viewer session.
 *
 * The viewer speaks the RustDesk protocol itself, so the controlled device sees it as an ordinary
 * peer: it reports the controller's `my_id` / `my_name` in its connection audit. Handing every
 * browser session the same hard-coded id ("web-client") made those rows indistinguishable, so each
 * session now mints its own viewer id, recorded here with the panel user who started it. An audit
 * row whose `from_peer` is one of these ids can then say who it was
 * (App\Services\WebClientSessions, App\Http\Controllers\Api\AuditController).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('web_client_sessions')) {
            return;
        }

        Schema::create('web_client_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            // The id the browser presents as its own peer id; unique so attribution is exact.
            $table->string('viewer_id', 64)->unique();
            $table->string('target_peer_id', 64)->nullable()->index();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_client_sessions');
    }
};
