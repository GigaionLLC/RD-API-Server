<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Turn `login_logs` into a sign-in attempt log: every console and client login attempt now
 * writes a row, failures included. Existing rows were successful sign-ins, so they keep the
 * `success` default. The password is never stored; the attempted name and user agent are
 * truncated before they are written.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('login_logs', function (Blueprint $table): void {
            $table->string('status', 16)->default('success')->after('type');
            $table->string('method', 32)->nullable()->after('status');
            $table->string('username', 100)->nullable()->after('method');
            $table->string('failure_reason', 64)->nullable()->after('username');
            $table->string('user_agent', 255)->nullable()->after('ip');
            $table->index(['status', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('login_logs', function (Blueprint $table): void {
            $table->dropIndex(['status', 'created_at']);
            $table->dropIndex(['created_at']);
            $table->dropColumn(['status', 'method', 'username', 'failure_reason', 'user_agent']);
        });
    }
};
