<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public install links: the `/s/<token>` addresses an administrator hands to people who have no
 * account on this server.
 *
 * Only the SHA-256 digest of a token is stored (`token_hash`), exactly like the client and deploy
 * bearer tokens: a database dump cannot be replayed against the public page, and a token is
 * displayed once, at creation.
 *
 * `expires_at` is not nullable. A voucher page that exposes this server's connection details to
 * an unauthenticated visitor should stop working without anyone remembering to revoke it, so every
 * link is created with a deadline (the admin form offers 1 hour to 30 days, or an exact date).
 *
 * `views` is incremented in one conditional UPDATE by InstallShareService, so a burst of requests
 * cannot exceed `max_views` (null = unlimited) and two readers cannot both claim the last slot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('install_share_links', function (Blueprint $table): void {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->string('label', 120)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->unsignedInteger('max_views')->nullable();
            $table->unsignedInteger('views')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_viewed_at')->nullable();
            $table->timestamps();

            $table->index(['revoked_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('install_share_links');
    }
};
