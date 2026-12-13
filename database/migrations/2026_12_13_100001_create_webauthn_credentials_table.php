<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WebAuthn credentials ("passkeys") an account registered for passwordless sign-in and as a
 * second factor. The public key is stored as the raw COSE key (base64), never anything the
 * server could sign with; the sign counter is advanced on every accepted assertion.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webauthn_credentials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Base64url credential id and raw COSE public key, both opaque to the server.
            $table->string('credential_id', 512)->unique();
            $table->text('public_key');
            // Base64url of the WebAuthn user handle the authenticator stored with the credential.
            $table->string('user_handle', 255);
            $table->string('name');
            $table->string('attestation_type', 32);
            $table->string('aaguid', 36);
            $table->string('transports', 255)->default('');
            $table->unsignedBigInteger('sign_count')->default(0);
            $table->boolean('backup_eligible')->nullable();
            $table->boolean('backup_status')->nullable();
            $table->boolean('uv_initialized')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webauthn_credentials');
    }
};
