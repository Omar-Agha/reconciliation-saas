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
        Schema::create('data_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->text('name_key')->storedAs('lower(name)');
            $table->string('classification', 32);
            $table->string('account_label', 120)->nullable();
            $table->string('default_currency', 3)->nullable();
            $table->string('timezone', 64)->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->foreignId('archived_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('status', 8)->storedAs("CASE WHEN archived_at IS NULL THEN 'active' ELSE 'archived' END");
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'name_key']);
            $table->index(['organization_id', 'status', 'classification']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE data_sources
                ADD CONSTRAINT data_sources_valid_name CHECK (name <> '' AND name = btrim(name)),
                ADD CONSTRAINT data_sources_valid_classification CHECK (
                    classification IN ('orders', 'payment_provider', 'bank_account', 'accounting_ledger', 'logistics', 'financial_partner', 'other')
                ),
                ADD CONSTRAINT data_sources_valid_currency CHECK (default_currency ~ '^[A-Z]{3}$'),
                ADD CONSTRAINT data_sources_archive_attribution CHECK ((archived_at IS NULL) = (archived_by_user_id IS NULL))
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('data_sources');
    }
};
