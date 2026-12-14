<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The audit trail for public install links: one row per create, revoke and view.
 *
 * `user_id` is null for a view, because the visitor is anonymous by definition — the point of a
 * share link is that they have no account here. The IP address is kept (45 characters, so IPv6
 * fits) because "who opened this link, and from where" is the only question an operator can ask
 * about an anonymous reader.
 *
 * Rows are pruned by `php artisan audit:prune` on the same retention window the other audit feeds
 * use (RUSTDESK_AUDIT_RETENTION_DAYS; disabled by default, which keeps them forever).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('install_share_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('install_share_link_id')->nullable()->constrained('install_share_links')->cascadeOnDelete();
            $table->string('event', 16);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->timestamps();

            $table->index(['install_share_link_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('install_share_events');
    }
};
