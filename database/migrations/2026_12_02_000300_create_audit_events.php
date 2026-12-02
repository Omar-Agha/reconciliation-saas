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
        Schema::create('audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('actor_label', 100)->nullable();
            $table->foreignId('organization_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('action', 100);
            $table->string('target_type');
            $table->string('target_id', 64);
            $table->jsonb('metadata');
            $table->timestampTz('created_at');
            $table->index(['organization_id', 'created_at']);
            $table->index(['actor_user_id', 'created_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE audit_events ADD CONSTRAINT audit_events_identified_actor
                CHECK ((actor_user_id IS NOT NULL) <> (actor_label IS NOT NULL))
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
    }
};
