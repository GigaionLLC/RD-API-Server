<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named in-session permission sets (Access Control Layer 2, docs/modernization/12-access-control-design.md).
 *
 * A control role is attached to an *allow* access rule and lists the controller capabilities a
 * session may use: keyboard/mouse, clipboard, file transfer, audio, terminal, TCP tunnel,
 * restart, and session recording.
 *
 * The RustDesk client exposes these as ordinary strategy options (`enable-keyboard`,
 * `enable-clipboard`, …), which the server pushes per *controlled device* on its heartbeat.
 * No client between 1.4.9 and 1.5.5 accepts a per-session permission set, so a rule's control
 * role is recorded and shown in the console but not yet enforced per session — see
 * ControlRole::$enforced and docs/access-rules.md. `perms` stores one boolean per capability
 * key; a missing key is treated as "not granted" so a partially written row can never widen
 * a session.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('control_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('note')->nullable();
            // { keyboard_mouse: bool, clipboard: bool, file_transfer: bool, audio: bool,
            //   terminal: bool, tunnel: bool, restart: bool, recording: bool }
            $table->json('perms');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('control_roles');
    }
};
