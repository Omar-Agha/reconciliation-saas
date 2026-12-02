<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('email');
            $table->string('role', 16);
            $table->uuid('token_nonce')->unique();
            $table->string('token_hash', 64)->unique();
            $table->foreignId('invited_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('accepted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'created_at']);
            $table->index('invited_by_user_id');
            $table->index('accepted_by_user_id');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE organization_invitations
                ADD CONSTRAINT organization_invitations_valid_role CHECK (role IN ('admin', 'analyst', 'viewer')),
                ADD CONSTRAINT organization_invitations_valid_acceptance CHECK (
                    (accepted_at IS NULL AND accepted_by_user_id IS NULL)
                    OR (accepted_at IS NOT NULL AND accepted_by_user_id IS NOT NULL AND revoked_at IS NULL)
                )
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX organization_invitations_open_email_unique
                ON organization_invitations (organization_id, email)
                WHERE accepted_at IS NULL AND revoked_at IS NULL
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_invitations');
    }
};
