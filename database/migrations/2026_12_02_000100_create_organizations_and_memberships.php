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
        Schema::create('organizations', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->timestampsTz();
        });

        Schema::create('organization_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('role', 16);
            $table->timestampsTz();
            $table->unique(['organization_id', 'user_id']);
            $table->index(['user_id', 'organization_id']);
        });

        // The unique generated key allows one owner row per organization.
        // The deferred reverse FK requires that row at transaction commit.
        DB::statement(<<<'SQL'
            ALTER TABLE organization_memberships
                ADD CONSTRAINT organization_memberships_valid_role CHECK (role IN ('owner', 'admin', 'analyst', 'viewer')),
                ADD COLUMN owner_organization_id bigint GENERATED ALWAYS AS (
                    CASE WHEN role = 'owner' THEN organization_id END
                ) STORED UNIQUE
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE organizations
                ADD CONSTRAINT organizations_requires_owner
                FOREIGN KEY (id) REFERENCES organization_memberships (owner_organization_id)
                DEFERRABLE INITIALLY DEFERRED
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE organizations DROP CONSTRAINT organizations_requires_owner');

        Schema::dropIfExists('organization_memberships');
        Schema::dropIfExists('organizations');
    }
};
