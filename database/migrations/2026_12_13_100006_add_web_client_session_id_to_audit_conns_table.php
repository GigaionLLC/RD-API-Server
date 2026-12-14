<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Which browser-viewer session started a connection, when the controlled device reported it.
 *
 * Nullable because the overwhelming majority of connections come from installed clients, and
 * because rows written before this column existed have no attribution. `nullOnDelete` keeps audit
 * history when a session row is pruned.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('audit_conns', 'web_client_session_id')) {
            return;
        }

        Schema::table('audit_conns', function (Blueprint $table) {
            $table->unsignedBigInteger('web_client_session_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('audit_conns', 'web_client_session_id')) {
            return;
        }

        Schema::table('audit_conns', function (Blueprint $table) {
            $table->dropIndex(['web_client_session_id']);
            $table->dropColumn('web_client_session_id');
        });
    }
};
