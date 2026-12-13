<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Enforced connection rules (Access Control "rules" layer): an ordered allow/deny list whose
 * subject is a user or a user group and whose target is a device, a device group, or every
 * device. The first enabled rule that matches both sides wins; when nothing matches the
 * configurable default action applies (allow by default, so existing deployments are unchanged).
 *
 * Exactly one subject column is set per row and at most one target column (none = all devices).
 * The subject/target columns cascade on delete: a rule whose subject or target no longer exists
 * can never match, and turning a device target into "every device" by nulling it would silently
 * widen access. `priority` is ordered ascending — 1 is evaluated before 100.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            // allow | deny
            $table->string('action', 8)->default('deny');
            // Lower numbers are evaluated first; ties fall back to the oldest rule (id).
            $table->integer('priority')->default(100);
            $table->boolean('enabled')->default(true);

            // Subject: exactly one of these is set.
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('subject_group_id')->nullable()->constrained('groups')->cascadeOnDelete();

            // Target: none = every device, otherwise one of these.
            $table->foreignId('target_device_id')->nullable()->constrained('devices')->cascadeOnDelete();
            $table->foreignId('target_device_group_id')->nullable()->constrained('device_groups')->cascadeOnDelete();

            // Only meaningful on an allow rule; recorded, not yet enforced per session.
            $table->foreignId('control_role_id')->nullable()->constrained('control_roles')->nullOnDelete();

            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(['priority', 'id']);
            $table->index('subject_user_id');
            $table->index('subject_group_id');
            $table->index('target_device_id');
            $table->index('target_device_group_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_rules');
    }
};
