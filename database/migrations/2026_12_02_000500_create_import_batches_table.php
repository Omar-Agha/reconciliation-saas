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
        Schema::create('import_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('data_source_id');
            $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('original_filename');
            $table->string('file_format', 4);
            $table->bigInteger('file_size');
            $table->string('file_sha256', 64);
            $table->string('storage_disk', 64);
            $table->string('object_key');
            $table->timestampTz('uploaded_at');
            $table->string('status', 20)->default('uploaded');
            $table->bigInteger('processing_revision')->default(1);
            $table->timestampTz('evidence_check_due_at')->nullable();
            $table->timestampTz('evidence_verified_at')->nullable();
            $table->string('failure_code', 32)->nullable();
            $table->timestampsTz();

            $table->foreign(['organization_id', 'data_source_id'])
                ->references(['organization_id', 'id'])->on('data_sources')->restrictOnDelete();
            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'data_source_id', 'id']);
            $table->unique(['organization_id', 'data_source_id', 'file_sha256'], 'import_batches_canonical_file');
            $table->unique(['storage_disk', 'object_key']);
            $table->index(['organization_id', 'uploaded_at', 'id']);
            $table->index(['organization_id', 'data_source_id', 'uploaded_at', 'id'], 'import_batches_source_history');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE import_batches
                ADD CONSTRAINT import_batches_file_metadata CHECK (
                    btrim(original_filename) <> '' AND file_format IN ('csv', 'xlsx') AND file_size > 0
                    AND file_sha256 ~ '^[0-9a-f]{64}$' AND storage_disk ~ '^[a-zA-Z0-9_-]+$'
                    AND object_key ~ ('^originals/' || organization_id || '/[0-9a-f]{8}-([0-9a-f]{4}-){3}[0-9a-f]{12}$')
                ),
                ADD CONSTRAINT import_batches_workflow CHECK (
                    status IN ('uploaded', 'parsing', 'awaiting_mapping', 'validating', 'ready', 'prepared', 'failed', 'cancelled')
                    AND processing_revision > 0
                    AND (evidence_check_due_at IS NULL OR status = 'uploaded')
                    AND ((status = 'failed') = (failure_code IS NOT NULL))
                    AND (failure_code IS NULL OR failure_code IN ('evidence_missing', 'evidence_unreadable', 'evidence_mismatch'))
                )
            SQL);
        DB::statement(<<<'SQL'
            CREATE INDEX import_batches_evidence_due ON import_batches (evidence_check_due_at, id)
            WHERE status = 'uploaded' AND evidence_check_due_at IS NOT NULL
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION protect_import_batch_evidence() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF ROW(NEW.id, NEW.organization_id, NEW.data_source_id, NEW.uploaded_by_user_id, NEW.original_filename,
                       NEW.file_format, NEW.file_size, NEW.file_sha256, NEW.storage_disk, NEW.object_key, NEW.uploaded_at)
                    IS DISTINCT FROM
                   ROW(OLD.id, OLD.organization_id, OLD.data_source_id, OLD.uploaded_by_user_id, OLD.original_filename,
                       OLD.file_format, OLD.file_size, OLD.file_sha256, OLD.storage_disk, OLD.object_key, OLD.uploaded_at)
                THEN
                    RAISE EXCEPTION 'Import batch evidence is immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER import_batches_immutable_evidence BEFORE UPDATE ON import_batches
            FOR EACH ROW EXECUTE FUNCTION protect_import_batch_evidence();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('import_batches');
        DB::statement('DROP FUNCTION protect_import_batch_evidence()');
    }
};
