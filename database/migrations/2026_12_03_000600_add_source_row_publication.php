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
        Schema::table('import_batches', function (Blueprint $table): void {
            $table->unsignedSmallInteger('parser_version')->nullable();
            $table->jsonb('parser_config')->nullable();
            $table->jsonb('parser_metadata')->nullable();
            $table->bigInteger('published_revision')->nullable();
            $table->timestampTz('parse_due_at')->nullable();
            $table->timestampTz('parse_lease_until')->nullable();
            $table->uuid('parse_attempt_token')->nullable();
            $table->smallInteger('parse_attempts')->default(0);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE import_batches DROP CONSTRAINT import_batches_workflow;
            ALTER TABLE import_batches ADD CONSTRAINT import_batches_workflow CHECK (
                status IN ('uploaded', 'parsing', 'awaiting_mapping', 'validating', 'ready', 'prepared', 'failed', 'cancelled')
                AND processing_revision > 0 AND parse_attempts >= 0
                AND (evidence_check_due_at IS NULL OR status = 'uploaded')
                AND ((status = 'failed') = (failure_code IS NOT NULL))
                AND (failure_code IS NULL OR failure_code IN (
                    'evidence_missing', 'evidence_unreadable', 'evidence_mismatch', 'parse_invalid_encoding',
                    'parse_malformed', 'parse_unsupported', 'parse_worksheet_required', 'parse_formula_header',
                    'parse_limit', 'parse_infrastructure'
                ))
                AND ((parser_version IS NULL) = (parser_config IS NULL))
                AND ((parse_attempt_token IS NULL) = (parse_lease_until IS NULL))
                AND ((status = 'parsing') = (parse_due_at IS NOT NULL))
                AND (status = 'parsing' OR parse_attempt_token IS NULL)
                AND (status <> 'parsing' OR (parser_version IS NOT NULL AND published_revision IS NULL))
                AND ((published_revision IS NULL) = (parser_metadata IS NULL))
                AND (status <> 'awaiting_mapping' OR published_revision IS NOT NULL)
                AND (published_revision IS NULL OR (
                    published_revision > 0 AND parser_version IS NOT NULL
                    AND status NOT IN ('uploaded', 'parsing', 'cancelled')
                ))
            );
            CREATE INDEX import_batches_parse_due ON import_batches (parse_due_at, id) WHERE status = 'parsing';
            SQL);

        Schema::create('import_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id');
            $table->foreignId('import_batch_id');
            $table->bigInteger('processing_revision');
            $table->integer('source_position');
            $table->integer('first_line')->nullable();
            $table->integer('last_line')->nullable();
            $table->jsonb('cells');
            $table->foreign(['organization_id', 'import_batch_id'])->references(['organization_id', 'id'])
                ->on('import_batches')->restrictOnDelete();
            $table->unique(['organization_id', 'import_batch_id', 'processing_revision', 'source_position'], 'import_rows_position_unique');
            $table->unique(['organization_id', 'import_batch_id', 'id'], 'import_rows_tenant_identity');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE import_rows ADD CONSTRAINT import_rows_valid_position CHECK (
                source_position > 0 AND processing_revision > 0 AND jsonb_typeof(cells) = 'array'
                AND ((first_line IS NULL AND last_line IS NULL)
                    OR (first_line IS NOT NULL AND last_line IS NOT NULL AND first_line > 0 AND last_line >= first_line))
            );

            CREATE FUNCTION protect_import_rows() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                batch import_batches%ROWTYPE;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'Source row values are immutable' USING ERRCODE = '23514';
                ELSIF TG_OP = 'INSERT' THEN
                    SELECT * INTO batch FROM import_batches
                        WHERE id = NEW.import_batch_id AND organization_id = NEW.organization_id FOR SHARE;
                    IF FOUND AND (batch.status <> 'parsing' OR batch.processing_revision <> NEW.processing_revision) THEN
                        RAISE EXCEPTION 'Source rows require an active parsing revision' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END IF;

                SELECT * INTO batch FROM import_batches
                    WHERE id = OLD.import_batch_id AND organization_id = OLD.organization_id FOR SHARE;
                IF batch.published_revision = OLD.processing_revision THEN
                    RAISE EXCEPTION 'Published source rows are immutable' USING ERRCODE = '23514';
                END IF;
                RETURN OLD;
            END;
            $$;
            CREATE TRIGGER import_rows_protect BEFORE INSERT OR UPDATE OR DELETE ON import_rows
                FOR EACH ROW EXECUTE FUNCTION protect_import_rows();

            CREATE FUNCTION protect_published_import_structure() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.published_revision IS NOT NULL AND
                    ROW(NEW.published_revision, NEW.parser_version, NEW.parser_config, NEW.parser_metadata)
                    IS DISTINCT FROM
                    ROW(OLD.published_revision, OLD.parser_version, OLD.parser_config, OLD.parser_metadata)
                THEN
                    RAISE EXCEPTION 'Published import structure is immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER import_batches_immutable_structure BEFORE UPDATE ON import_batches
                FOR EACH ROW EXECUTE FUNCTION protect_published_import_structure();
            SQL);
    }

    public function down(): void
    {
        if (DB::table('import_batches')->whereNotNull('parser_version')->exists()
            && (! app()->environment('testing') || DB::connection()->getDatabaseName() !== 'reconciliation_test')) {
            throw new RuntimeException('Parser evidence exists. Use a forward migration to preserve it.');
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER import_batches_immutable_structure ON import_batches;
            DROP FUNCTION protect_published_import_structure();
            DROP INDEX import_batches_parse_due;
            ALTER TABLE import_batches DROP CONSTRAINT import_batches_workflow;
            SQL);
        Schema::dropIfExists('import_rows');
        DB::statement('DROP FUNCTION protect_import_rows()');

        DB::table('import_batches')->whereNotNull('parser_version')->update(['status' => 'uploaded', 'failure_code' => null]);
        Schema::table('import_batches', function (Blueprint $table): void {
            $table->dropColumn(['parser_version', 'parser_config', 'parser_metadata', 'published_revision',
                'parse_due_at', 'parse_lease_until', 'parse_attempt_token', 'parse_attempts']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE import_batches ADD CONSTRAINT import_batches_workflow CHECK (
                status IN ('uploaded', 'parsing', 'awaiting_mapping', 'validating', 'ready', 'prepared', 'failed', 'cancelled')
                AND processing_revision > 0
                AND (evidence_check_due_at IS NULL OR status = 'uploaded')
                AND ((status = 'failed') = (failure_code IS NOT NULL))
                AND (failure_code IS NULL OR failure_code IN ('evidence_missing', 'evidence_unreadable', 'evidence_mismatch'))
            )
            SQL);
    }
};
