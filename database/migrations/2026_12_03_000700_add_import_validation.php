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
        Schema::create('mapping_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id');
            $table->foreignId('data_source_id');
            $table->string('name', 120);
            $table->string('name_key', 120)->storedAs('lower(name)');
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->timestampTz('archived_at')->nullable();
            $table->foreignId('archived_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreign(['organization_id', 'data_source_id'], 'mapping_templates_source_fk')
                ->references(['organization_id', 'id'])->on('data_sources')->restrictOnDelete();
            $table->unique(['organization_id', 'data_source_id', 'id'], 'mapping_templates_scope');
            $table->unique(['organization_id', 'data_source_id', 'name_key'], 'mapping_templates_name');
        });

        Schema::create('mapping_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id');
            $table->foreignId('data_source_id');
            $table->foreignId('mapping_template_id');
            $table->integer('version_number');
            $table->smallInteger('mapping_contract_version');
            $table->string('structure_signature', 64);
            $table->jsonb('configuration');
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->foreign(['organization_id', 'data_source_id', 'mapping_template_id'], 'mapping_versions_template_fk')
                ->references(['organization_id', 'data_source_id', 'id'])->on('mapping_templates')->restrictOnDelete();
            $table->unique(['organization_id', 'data_source_id', 'id'], 'mapping_versions_scope');
            $table->unique(['organization_id', 'data_source_id', 'mapping_template_id', 'version_number'], 'mapping_versions_sequence');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE import_batches ADD CONSTRAINT import_batches_validation_source_rows
                UNIQUE (organization_id, data_source_id, id, published_revision);
            ALTER TABLE import_rows ADD CONSTRAINT import_rows_validation_revision
                UNIQUE (organization_id, import_batch_id, id, processing_revision);
            SQL);

        Schema::create('import_validations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id');
            $table->foreignId('data_source_id');
            $table->foreignId('import_batch_id');
            $table->bigInteger('revision');
            $table->bigInteger('parsing_revision');
            $table->foreignId('mapping_version_id')->nullable();
            $table->jsonb('inline_mapping')->nullable();
            $table->jsonb('effective_settings');
            $table->smallInteger('validator_version');
            $table->uuid('request_key');
            $table->string('request_hash', 64);
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->string('status', 12)->default('pending');
            $table->jsonb('summary')->nullable();
            $table->foreign(['organization_id', 'data_source_id', 'import_batch_id', 'parsing_revision'], 'import_validations_evidence_fk')
                ->references(['organization_id', 'data_source_id', 'id', 'published_revision'])->on('import_batches')->restrictOnDelete();
            $table->foreign(['organization_id', 'data_source_id', 'mapping_version_id'], 'import_validations_mapping_fk')
                ->references(['organization_id', 'data_source_id', 'id'])->on('mapping_versions')->restrictOnDelete();
            $table->unique(['organization_id', 'import_batch_id', 'revision'], 'import_validations_sequence');
            $table->unique(['organization_id', 'import_batch_id', 'request_key'], 'import_validations_request');
            $table->unique(['organization_id', 'import_batch_id', 'id'], 'import_validations_scope');
            $table->unique(['organization_id', 'import_batch_id', 'id', 'parsing_revision'], 'import_validations_parse_scope');
        });

        Schema::create('import_validation_errors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id');
            $table->foreignId('import_batch_id');
            $table->foreignId('import_validation_id');
            $table->foreignId('import_row_id');
            $table->bigInteger('parsing_revision');
            $table->jsonb('issues');
            $table->foreign(['organization_id', 'import_batch_id', 'import_validation_id', 'parsing_revision'], 'validation_errors_validation_fk')
                ->references(['organization_id', 'import_batch_id', 'id', 'parsing_revision'])->on('import_validations')->restrictOnDelete();
            $table->foreign(['organization_id', 'import_batch_id', 'import_row_id', 'parsing_revision'], 'validation_errors_row_fk')
                ->references(['organization_id', 'import_batch_id', 'id', 'processing_revision'])->on('import_rows')->restrictOnDelete();
            $table->unique(['organization_id', 'import_batch_id', 'import_validation_id', 'import_row_id'], 'validation_errors_position');
        });

        Schema::table('import_batches', function (Blueprint $table): void {
            $table->foreignId('current_validation_id')->nullable();
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('confirmed_at')->nullable();
            $table->foreign(['organization_id', 'id', 'current_validation_id'], 'import_batches_current_validation_fk')
                ->references(['organization_id', 'import_batch_id', 'id'])->on('import_validations')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE mapping_templates ADD CHECK (name <> '' AND name = btrim(name) AND
                ((archived_at IS NULL) = (archived_by_user_id IS NULL)));
            ALTER TABLE mapping_versions ADD CHECK (version_number > 0 AND mapping_contract_version > 0
                AND structure_signature ~ '^[0-9a-f]{64}$' AND jsonb_typeof(configuration) = 'object'
                AND octet_length(configuration::text) <= 8192);
            ALTER TABLE import_validations ADD CHECK (
                status IN ('pending', 'passed', 'invalid', 'failed', 'cancelled')
                AND revision > parsing_revision AND validator_version > 0 AND request_hash ~ '^[0-9a-f]{64}$'
                AND ((mapping_version_id IS NULL) <> (inline_mapping IS NULL))
                AND (inline_mapping IS NULL OR (jsonb_typeof(inline_mapping) = 'object' AND octet_length(inline_mapping::text) <= 8192))
                AND jsonb_typeof(effective_settings) = 'object' AND octet_length(effective_settings::text) <= 131072
                AND ((completed_at IS NULL) = (status = 'pending'))
                AND ((summary IS NOT NULL) = (status IN ('passed', 'invalid')))
                AND (summary IS NULL OR COALESCE(
                    jsonb_typeof(summary) = 'object'
                    AND jsonb_typeof(summary->'inspected') = 'number' AND jsonb_typeof(summary->'valid') = 'number'
                    AND jsonb_typeof(summary->'invalid') = 'number' AND jsonb_typeof(summary->'blocking_errors') = 'number'
                    AND jsonb_typeof(summary->'warnings') = 'number' AND jsonb_typeof(summary->'retained_rows') = 'number'
                    AND jsonb_typeof(summary->'details_truncated') = 'boolean'
                    AND (summary->>'valid')::int >= 0 AND (summary->>'invalid')::int >= 0
                    AND (summary->>'inspected')::int = (summary->>'valid')::int + (summary->>'invalid')::int
                    AND (summary->>'blocking_errors')::int >= (summary->>'invalid')::int
                    AND (summary->>'warnings')::int >= 0
                    AND (summary->>'retained_rows')::int BETWEEN 0 AND (summary->>'inspected')::int
                    AND ((status = 'passed') = ((summary->>'inspected')::int > 0 AND (summary->>'blocking_errors')::int = 0)),
                    FALSE
                ))
            );
            ALTER TABLE import_validation_errors ADD CHECK (jsonb_typeof(issues) = 'array'
                AND jsonb_array_length(issues) BETWEEN 1 AND 20 AND octet_length(issues::text) <= 8192);

            -- The original parsing check remains in place. Allow this stage to use the same fenced lease.
            ALTER TABLE import_batches DROP CONSTRAINT import_batches_workflow;
            SQL);

        $this->workflowConstraint(true);

        DB::unprepared(<<<'SQL'
            CREATE INDEX import_batches_validation_due ON import_batches (parse_due_at, id) WHERE status = 'validating';

            CREATE FUNCTION deny_mapping_version_mutation() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Published mapping versions are immutable' USING ERRCODE = '23514';
            END;
            $$;
            CREATE TRIGGER mapping_versions_immutable BEFORE UPDATE OR DELETE ON mapping_versions
                FOR EACH ROW EXECUTE FUNCTION deny_mapping_version_mutation();

            CREATE FUNCTION protect_import_validation() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' OR OLD.status <> 'pending'
                    OR (to_jsonb(NEW) - ARRAY['status','started_at','completed_at','summary'])
                        IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','started_at','completed_at','summary'])
                    OR (OLD.started_at IS NOT NULL AND NEW.started_at IS DISTINCT FROM OLD.started_at)
                THEN
                    RAISE EXCEPTION 'Validation inputs and completed validations are immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER import_validations_immutable BEFORE UPDATE OR DELETE ON import_validations
                FOR EACH ROW EXECUTE FUNCTION protect_import_validation();

            CREATE FUNCTION protect_validation_diagnostics() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                validation_status text;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'Validation diagnostics cannot be modified' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'INSERT' THEN
                    SELECT status INTO validation_status FROM import_validations WHERE id = NEW.import_validation_id FOR SHARE;
                    IF FOUND AND validation_status <> 'pending' THEN
                        RAISE EXCEPTION 'Diagnostics require a pending validation' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END IF;
                SELECT status INTO validation_status FROM import_validations WHERE id = OLD.import_validation_id FOR SHARE;
                IF FOUND AND validation_status <> 'pending' THEN
                    RAISE EXCEPTION 'Completed validation diagnostics are immutable' USING ERRCODE = '23514';
                END IF;
                RETURN OLD;
            END;
            $$;
            CREATE TRIGGER validation_diagnostics_immutable BEFORE INSERT OR UPDATE OR DELETE ON import_validation_errors
                FOR EACH ROW EXECUTE FUNCTION protect_validation_diagnostics();

            CREATE FUNCTION protect_prepared_import() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                validation import_validations%ROWTYPE;
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.status = 'prepared' AND NEW IS DISTINCT FROM OLD THEN
                    RAISE EXCEPTION 'Prepared imports are immutable' USING ERRCODE = '23514';
                END IF;
                IF NEW.status IN ('validating', 'ready', 'prepared') THEN
                    SELECT * INTO validation FROM import_validations
                        WHERE id = NEW.current_validation_id AND organization_id = NEW.organization_id
                        AND import_batch_id = NEW.id AND parsing_revision = NEW.published_revision FOR SHARE;
                    IF NOT FOUND OR validation.revision <> NEW.processing_revision
                        OR (NEW.status = 'validating' AND validation.status <> 'pending')
                        OR (NEW.status IN ('ready', 'prepared') AND validation.status <> 'passed')
                    THEN
                        RAISE EXCEPTION 'Batch state requires a matching validation revision' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER import_batches_confirmed_evidence BEFORE INSERT OR UPDATE ON import_batches
                FOR EACH ROW EXECUTE FUNCTION protect_prepared_import();
            SQL);
    }

    private function workflowConstraint(bool $validation): void
    {
        $active = $validation ? "status IN ('parsing', 'validating')" : "status = 'parsing'";
        $failure = $validation ? ", 'validation_infrastructure', 'validation_limit', 'validation_contract'" : '';
        $excluded = $validation ? "'uploaded', 'parsing'" : "'uploaded', 'parsing', 'cancelled'";
        $confirmation = $validation ? <<<'SQL'
                AND (status NOT IN ('validating', 'ready', 'prepared') OR current_validation_id IS NOT NULL)
                AND (current_validation_id IS NULL OR published_revision IS NOT NULL)
                AND ((status = 'prepared') = (confirmed_at IS NOT NULL))
                AND ((confirmed_at IS NULL) = (confirmed_by_user_id IS NULL))
            SQL : '';

        DB::unprepared(<<<SQL
            ALTER TABLE import_batches ADD CONSTRAINT import_batches_workflow CHECK (
                status IN ('uploaded', 'parsing', 'awaiting_mapping', 'validating', 'ready', 'prepared', 'failed', 'cancelled')
                AND processing_revision > 0 AND parse_attempts >= 0
                AND (evidence_check_due_at IS NULL OR status = 'uploaded')
                AND ((status = 'failed') = (failure_code IS NOT NULL))
                AND (failure_code IS NULL OR failure_code IN (
                    'evidence_missing', 'evidence_unreadable', 'evidence_mismatch', 'parse_invalid_encoding',
                    'parse_malformed', 'parse_unsupported', 'parse_worksheet_required', 'parse_formula_header',
                    'parse_limit', 'parse_infrastructure'{$failure}
                ))
                AND ((parser_version IS NULL) = (parser_config IS NULL))
                AND ((parse_attempt_token IS NULL) = (parse_lease_until IS NULL))
                AND (({$active}) = (parse_due_at IS NOT NULL))
                AND (({$active}) OR parse_attempt_token IS NULL)
                AND (status <> 'parsing' OR (parser_version IS NOT NULL AND published_revision IS NULL))
                AND ((published_revision IS NULL) = (parser_metadata IS NULL))
                AND (status <> 'awaiting_mapping' OR published_revision IS NOT NULL)
                AND (published_revision IS NULL OR (
                    published_revision > 0 AND parser_version IS NOT NULL AND status NOT IN ({$excluded})
                ))
                {$confirmation}
            );
            SQL);
    }

    public function down(): void
    {
        if ((DB::table('import_validations')->exists() || DB::table('mapping_templates')->exists())
            && (! app()->environment('testing') || DB::connection()->getDatabaseName() !== 'reconciliation_test')) {
            throw new RuntimeException('Validation evidence exists. Use a forward migration to preserve it.');
        }
        DB::unprepared(<<<'SQL'
            DROP TRIGGER import_batches_confirmed_evidence ON import_batches;
            DROP FUNCTION protect_prepared_import();
            DROP INDEX import_batches_validation_due;
            ALTER TABLE import_batches DROP CONSTRAINT import_batches_workflow;
            ALTER TABLE import_batches DROP CONSTRAINT import_batches_current_validation_fk;
            DROP TRIGGER validation_diagnostics_immutable ON import_validation_errors;
            DROP FUNCTION protect_validation_diagnostics();
            DROP TRIGGER import_validations_immutable ON import_validations;
            DROP FUNCTION protect_import_validation();
            DROP TRIGGER mapping_versions_immutable ON mapping_versions;
            DROP FUNCTION deny_mapping_version_mutation();
            SQL);
        DB::table('import_batches')->whereNotNull('published_revision')
            ->whereIn('status', ['validating', 'ready', 'prepared', 'failed', 'cancelled'])->update([
                'status' => 'awaiting_mapping', 'failure_code' => null, 'parse_due_at' => null,
                'parse_attempt_token' => null, 'parse_lease_until' => null,
            ]);
        Schema::drop('import_validation_errors');
        Schema::drop('import_validations');
        Schema::drop('mapping_versions');
        Schema::drop('mapping_templates');
        Schema::table('import_batches', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('confirmed_by_user_id');
            $table->dropColumn(['current_validation_id', 'confirmed_at']);
            $table->dropUnique('import_batches_validation_source_rows');
        });
        Schema::table('import_rows', fn (Blueprint $table) => $table->dropUnique('import_rows_validation_revision'));
        $this->workflowConstraint(false);
    }
};
