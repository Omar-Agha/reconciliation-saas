<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE import_batches
                ADD COLUMN reprocess_request_id uuid,
                ADD COLUMN reprocess_base_revision bigint,
                ADD COLUMN reprocess_requested_revision bigint,
                ADD COLUMN reprocess_revision bigint,
                ADD COLUMN reprocess_parser_version smallint,
                ADD COLUMN reprocess_parser_config jsonb,
                ADD COLUMN reprocess_requested_by_user_id bigint REFERENCES users(id) ON DELETE RESTRICT,
                ADD COLUMN reprocess_requested_at timestamptz,
                ADD COLUMN reprocess_reason varchar(40),
                ADD CONSTRAINT import_batches_reprocess_base_fk
                    FOREIGN KEY (organization_id, data_source_id, id, reprocess_base_revision)
                    REFERENCES import_parse_publications(organization_id, data_source_id, import_batch_id, parsing_revision) ON DELETE RESTRICT,
                ADD CONSTRAINT import_batches_reprocess_shape CHECK (
                    num_nonnulls(reprocess_request_id, reprocess_base_revision, reprocess_requested_revision, reprocess_revision,
                        reprocess_parser_version, reprocess_parser_config, reprocess_requested_by_user_id, reprocess_requested_at, reprocess_reason) = 0
                    OR coalesce(
                        reprocess_request_id IS NOT NULL AND reprocess_requested_by_user_id IS NOT NULL
                        AND isfinite(reprocess_requested_at) AND reprocess_reason = 'empty_row_policy'
                        AND reprocess_base_revision = published_revision AND parser_version = 1
                        AND reprocess_parser_version = 2 AND reprocess_parser_config = parser_config
                        AND reprocess_requested_revision >= reprocess_base_revision AND reprocess_revision > reprocess_requested_revision
                        AND current_validation_id IS NULL AND confirmed_at IS NULL
                        AND ((status = 'parsing' AND processing_revision = reprocess_revision)
                            OR (status IN ('failed', 'cancelled') AND processing_revision = reprocess_revision + 1)), false)
                );

            CREATE UNIQUE INDEX audit_import_reprocessing_request ON audit_events
                (organization_id, target_type, target_id, action, (metadata->>'request_id'))
                WHERE action IN ('import_batch.reprocessing_started', 'import_batch.reprocessing_completed');

            CREATE FUNCTION protect_import_reprocess_request() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.reprocess_request_id IS NOT NULL THEN
                        RAISE EXCEPTION 'New imports cannot carry a reprocessing request' USING ERRCODE = '23514';
                    END IF;
                ELSIF OLD.reprocess_request_id IS NULL AND NEW.reprocess_request_id IS NOT NULL THEN
                    IF NOT (OLD.status = 'awaiting_mapping' OR (OLD.status = 'failed'
                        AND OLD.failure_code IN ('validation_limit', 'validation_infrastructure')
                        AND EXISTS (SELECT 1 FROM import_validations v WHERE v.organization_id = OLD.organization_id
                            AND v.data_source_id = OLD.data_source_id AND v.import_batch_id = OLD.id
                            AND v.id = OLD.current_validation_id AND v.parsing_revision = OLD.published_revision
                            AND v.status = 'failed' AND v.revision + 1 = OLD.processing_revision)))
                        OR NEW.status <> 'parsing' OR OLD.published_revision IS NULL
                        OR NEW.reprocess_base_revision IS DISTINCT FROM OLD.published_revision
                        OR NEW.reprocess_requested_revision <> OLD.processing_revision
                        OR NEW.processing_revision <> OLD.processing_revision + 1
                        OR NEW.parse_attempt_token IS NOT NULL OR NEW.parse_attempts <> 0
                    THEN
                        RAISE EXCEPTION 'Reprocessing requires an eligible current publication' USING ERRCODE = '23514';
                    END IF;
                ELSIF OLD.reprocess_request_id IS NOT NULL AND NEW.reprocess_request_id IS NULL THEN
                    IF NOT (NEW.status = 'awaiting_mapping' AND NEW.current_validation_id IS NULL
                        AND ((OLD.status = 'parsing' AND NEW.published_revision = OLD.reprocess_revision)
                            OR (OLD.status IN ('failed', 'cancelled') AND NEW.published_revision = OLD.published_revision
                                AND NEW.processing_revision = OLD.processing_revision + 1)))
                    THEN
                        RAISE EXCEPTION 'Reprocessing must publish or explicitly return to mapping' USING ERRCODE = '23514';
                    END IF;
                ELSIF OLD.reprocess_request_id IS NOT NULL THEN
                    IF ROW(NEW.reprocess_request_id, NEW.reprocess_base_revision, NEW.reprocess_requested_revision,
                           NEW.reprocess_parser_version, NEW.reprocess_parser_config, NEW.reprocess_requested_by_user_id,
                           NEW.reprocess_requested_at, NEW.reprocess_reason)
                        IS DISTINCT FROM ROW(OLD.reprocess_request_id, OLD.reprocess_base_revision, OLD.reprocess_requested_revision,
                           OLD.reprocess_parser_version, OLD.reprocess_parser_config, OLD.reprocess_requested_by_user_id,
                           OLD.reprocess_requested_at, OLD.reprocess_reason)
                        OR (NEW.reprocess_revision <> OLD.reprocess_revision AND NOT (
                            OLD.status IN ('failed', 'cancelled') AND NEW.status = 'parsing'
                            AND NEW.reprocess_revision = OLD.processing_revision + 1
                            AND NEW.parse_attempt_token IS NULL AND NEW.parse_attempts = 0))
                        OR (NEW.reprocess_revision = OLD.reprocess_revision
                            AND OLD.status <> 'parsing' AND NEW.status IS DISTINCT FROM OLD.status)
                    THEN
                        RAISE EXCEPTION 'Reprocessing intent is immutable and retry requires a fresh revision' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER import_batches_reprocess_request BEFORE INSERT OR UPDATE ON import_batches
                FOR EACH ROW EXECUTE FUNCTION protect_import_reprocess_request();

            CREATE FUNCTION check_import_reprocessing_commit() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.parse_lease_until <= clock_timestamp() THEN
                    RAISE EXCEPTION 'Reprocessing lease expired at commit' USING ERRCODE = '23514';
                END IF;
                IF NEW.published_revision IS DISTINCT FROM OLD.published_revision AND NOT EXISTS (
                    SELECT 1 FROM audit_events
                    WHERE organization_id = OLD.organization_id AND target_type = 'App\Modules\Ingestion\Models\ImportBatch'
                        AND target_id = OLD.id::text AND action = 'import_batch.reprocessing_completed'
                        AND metadata->>'request_id' = OLD.reprocess_request_id::text
                        AND metadata->'work_revision' = to_jsonb(OLD.reprocess_revision)
                        AND metadata->'base_revision' = to_jsonb(OLD.reprocess_base_revision)
                ) THEN
                    RAISE EXCEPTION 'Reprocessing promotion requires its completion audit' USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER import_batches_reprocess_commit AFTER UPDATE OF parse_attempt_token, published_revision ON import_batches
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
                WHEN (OLD.reprocess_request_id IS NOT NULL AND OLD.status = 'parsing' AND OLD.parse_attempt_token IS NOT NULL
                    AND (NEW.published_revision IS DISTINCT FROM OLD.published_revision
                        OR (NEW.status = 'parsing' AND NEW.parse_attempt_token = OLD.parse_attempt_token)))
                EXECUTE FUNCTION check_import_reprocessing_commit();

            CREATE OR REPLACE FUNCTION protect_import_rows() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                evidence import_rows%ROWTYPE;
                batch import_batches%ROWTYPE;
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    IF EXISTS (SELECT 1 FROM import_parse_publications) THEN
                        RAISE EXCEPTION 'Published source rows are immutable' USING ERRCODE = '23514';
                    END IF;
                    RETURN NULL;
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'Source row values are immutable' USING ERRCODE = '23514';
                END IF;

                evidence := CASE WHEN TG_OP = 'INSERT' THEN NEW ELSE OLD END;
                SELECT * INTO batch FROM import_batches
                    WHERE id = evidence.import_batch_id AND organization_id = evidence.organization_id FOR SHARE;
                IF EXISTS (SELECT 1 FROM import_parse_publications
                    WHERE organization_id = evidence.organization_id AND data_source_id = batch.data_source_id
                        AND import_batch_id = evidence.import_batch_id AND parsing_revision = evidence.processing_revision)
                THEN
                    RAISE EXCEPTION 'Published source rows are immutable' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'INSERT' AND (batch.status <> 'parsing' OR batch.processing_revision <> evidence.processing_revision
                    OR (batch.reprocess_request_id IS NOT NULL AND (batch.parse_attempt_token IS NULL
                        OR batch.parse_lease_until <= clock_timestamp()))) THEN
                    RAISE EXCEPTION 'Source rows require an active parsing revision' USING ERRCODE = '23514';
                END IF;
                RETURN evidence;
            END;
            $$;
            CREATE OR REPLACE FUNCTION guard_first_import_parse_publication() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                batch import_batches%ROWTYPE;
            BEGIN
                SELECT * INTO batch FROM import_batches WHERE organization_id = NEW.organization_id
                    AND data_source_id = NEW.data_source_id AND id = NEW.import_batch_id FOR UPDATE;
                IF NOT FOUND OR batch.status <> 'parsing'
                    OR (batch.published_revision IS NOT NULL AND (batch.reprocess_request_id IS NULL
                        OR batch.reprocess_base_revision <> batch.published_revision
                        OR batch.reprocess_revision <> NEW.parsing_revision))
                    OR batch.processing_revision <> NEW.parsing_revision OR batch.parse_attempt_token IS NULL
                    OR batch.parse_lease_until <= clock_timestamp()
                    OR ROW(coalesce(batch.reprocess_parser_version, batch.parser_version),
                        coalesce(batch.reprocess_parser_config, batch.parser_config), batch.file_sha256, batch.file_size)
                        IS DISTINCT FROM ROW(NEW.parser_version, NEW.parser_config, NEW.file_sha256, NEW.file_size)
                    OR NEW.evidence_verified_at IS NULL OR NEW.published_at IS NULL OR (NEW.actor_user_id IS NULL AND NEW.actor_label IS NULL)
                THEN
                    RAISE EXCEPTION 'Publication requires a live first parse of the canonical original or the exact admitted reprocessing revision' USING ERRCODE = '23514';
                END IF;
                IF NEW.record_count <> (SELECT count(*) FROM import_rows WHERE organization_id = NEW.organization_id
                    AND import_batch_id = NEW.import_batch_id AND processing_revision = NEW.parsing_revision)
                THEN
                    RAISE EXCEPTION 'Publication row count does not match its source evidence' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE OR REPLACE FUNCTION protect_published_import_structure() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.published_revision IS NOT NULL THEN
                        RAISE EXCEPTION 'A new import cannot start published' USING ERRCODE = '23514';
                    END IF;
                ELSIF OLD.published_revision IS NOT NULL
                    AND NEW.published_revision IS NOT DISTINCT FROM OLD.published_revision THEN
                    IF ROW(NEW.parser_version, NEW.parser_config, NEW.parser_metadata, NEW.evidence_verified_at)
                        IS DISTINCT FROM ROW(OLD.parser_version, OLD.parser_config, OLD.parser_metadata, OLD.evidence_verified_at)
                    THEN
                        RAISE EXCEPTION 'Published import structure is immutable' USING ERRCODE = '23514';
                    END IF;
                ELSIF OLD.published_revision IS NOT NULL OR NEW.published_revision IS NOT NULL THEN
                    IF OLD.published_revision IS NOT NULL AND (
                        OLD.reprocess_request_id IS NULL OR NEW.reprocess_request_id IS NOT NULL
                        OR NEW.published_revision IS NULL OR NEW.published_revision <= OLD.published_revision
                        OR NEW.published_revision <> OLD.reprocess_revision OR NEW.current_validation_id IS NOT NULL
                    ) THEN
                        RAISE EXCEPTION 'Published import structure is immutable' USING ERRCODE = '23514';
                    END IF;
                    IF OLD.status <> 'parsing' OR NEW.status <> 'awaiting_mapping'
                        OR OLD.parse_attempt_token IS NULL OR OLD.parse_lease_until <= clock_timestamp()
                        OR NEW.published_revision <> OLD.processing_revision OR NEW.processing_revision <> OLD.processing_revision
                        OR NOT EXISTS (SELECT 1 FROM import_parse_publications p WHERE p.organization_id = NEW.organization_id
                            AND p.data_source_id = NEW.data_source_id AND p.import_batch_id = NEW.id AND p.parsing_revision = NEW.published_revision
                            AND p.parser_version = NEW.parser_version AND p.parser_config = NEW.parser_config
                            AND p.parser_metadata || jsonb_build_object('header', p.header_evidence, 'record_count', p.record_count) = NEW.parser_metadata
                            AND p.evidence_verified_at IS NOT DISTINCT FROM NEW.evidence_verified_at)
                    THEN
                        RAISE EXCEPTION 'Current parsing metadata must match its publication' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL);

        $this->workflowConstraint(true);
    }

    private function workflowConstraint(bool $reprocessing): void
    {
        $parsing = $reprocessing ? '(published_revision IS NULL OR reprocess_request_id IS NOT NULL)' : 'published_revision IS NULL';
        $excluded = $reprocessing ? "'uploaded'" : "'uploaded', 'parsing'";
        $failure = $reprocessing ? ", 'parse_version_unavailable'" : '';

        DB::unprepared(<<<SQL
            ALTER TABLE import_batches DROP CONSTRAINT import_batches_workflow;
            ALTER TABLE import_batches ADD CONSTRAINT import_batches_workflow CHECK (
                status IN ('uploaded', 'parsing', 'awaiting_mapping', 'validating', 'ready', 'prepared', 'failed', 'cancelled')
                AND processing_revision > 0 AND parse_attempts >= 0
                AND (evidence_check_due_at IS NULL OR status = 'uploaded')
                AND ((status = 'failed') = (failure_code IS NOT NULL))
                AND (failure_code IS NULL OR failure_code IN (
                    'evidence_missing', 'evidence_unreadable', 'evidence_mismatch', 'parse_invalid_encoding',
                    'parse_malformed', 'parse_unsupported', 'parse_worksheet_required', 'parse_formula_header',
                    'parse_limit', 'parse_infrastructure', 'validation_infrastructure', 'validation_limit', 'validation_contract'{$failure}
                ))
                AND ((parser_version IS NULL) = (parser_config IS NULL))
                AND ((parse_attempt_token IS NULL) = (parse_lease_until IS NULL))
                AND ((status IN ('parsing', 'validating')) = (parse_due_at IS NOT NULL))
                AND (status IN ('parsing', 'validating') OR parse_attempt_token IS NULL)
                AND (status <> 'parsing' OR (parser_version IS NOT NULL AND {$parsing}))
                AND ((published_revision IS NULL) = (parser_metadata IS NULL))
                AND (status <> 'awaiting_mapping' OR published_revision IS NOT NULL)
                AND (published_revision IS NULL OR (
                    published_revision > 0 AND parser_version IS NOT NULL AND status NOT IN ({$excluded})
                ))
                AND (status NOT IN ('validating', 'ready', 'prepared') OR current_validation_id IS NOT NULL)
                AND (current_validation_id IS NULL OR published_revision IS NOT NULL)
                AND ((status = 'prepared') = (confirmed_at IS NOT NULL))
                AND ((confirmed_at IS NULL) = (confirmed_by_user_id IS NULL))
            );
            SQL);
    }

    public function down(): void
    {
        $testing = app()->environment('testing') && DB::connection()->getDatabaseName() === 'reconciliation_test';
        if (! $testing && (DB::table('import_batches')->whereNotNull('reprocess_request_id')->orWhere('failure_code', 'parse_version_unavailable')->exists()
            || DB::table('import_parse_publications')->selectRaw('1')
                ->groupBy('organization_id', 'data_source_id', 'import_batch_id')->havingRaw('count(*) > 1')->exists()
            || DB::table('audit_events')->whereIn('action', ['import_batch.reprocessing_started', 'import_batch.reprocessing_completed'])->exists())) {
            throw new RuntimeException('Reprocessing evidence exists. Keep the schema and deploy a compatible build.');
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER import_batches_reprocess_commit ON import_batches;
            DROP FUNCTION check_import_reprocessing_commit();
            DROP TRIGGER import_batches_reprocess_request ON import_batches;
            DROP FUNCTION protect_import_reprocess_request();
            DROP INDEX audit_import_reprocessing_request;
            ALTER TABLE import_batches DROP CONSTRAINT import_batches_reprocess_shape;

            CREATE OR REPLACE FUNCTION protect_import_rows() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                evidence import_rows%ROWTYPE;
                batch import_batches%ROWTYPE;
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    IF EXISTS (SELECT 1 FROM import_parse_publications) THEN
                        RAISE EXCEPTION 'Published source rows are immutable' USING ERRCODE = '23514';
                    END IF;
                    RETURN NULL;
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'Source row values are immutable' USING ERRCODE = '23514';
                END IF;

                evidence := CASE WHEN TG_OP = 'INSERT' THEN NEW ELSE OLD END;
                SELECT * INTO batch FROM import_batches
                    WHERE id = evidence.import_batch_id AND organization_id = evidence.organization_id FOR SHARE;
                IF EXISTS (SELECT 1 FROM import_parse_publications
                    WHERE organization_id = evidence.organization_id AND data_source_id = batch.data_source_id
                        AND import_batch_id = evidence.import_batch_id AND parsing_revision = evidence.processing_revision)
                THEN
                    RAISE EXCEPTION 'Published source rows are immutable' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'INSERT' AND (batch.status <> 'parsing' OR batch.processing_revision <> evidence.processing_revision) THEN
                    RAISE EXCEPTION 'Source rows require an active parsing revision' USING ERRCODE = '23514';
                END IF;
                RETURN evidence;
            END;
            $$;
            CREATE OR REPLACE FUNCTION guard_first_import_parse_publication() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                batch import_batches%ROWTYPE;
            BEGIN
                SELECT * INTO batch FROM import_batches WHERE organization_id = NEW.organization_id
                    AND data_source_id = NEW.data_source_id AND id = NEW.import_batch_id FOR UPDATE;
                IF NOT FOUND OR batch.status <> 'parsing' OR batch.published_revision IS NOT NULL
                    OR batch.processing_revision <> NEW.parsing_revision OR batch.parse_attempt_token IS NULL
                    OR batch.parse_lease_until <= clock_timestamp()
                    OR ROW(batch.parser_version, batch.parser_config, batch.file_sha256, batch.file_size)
                        IS DISTINCT FROM ROW(NEW.parser_version, NEW.parser_config, NEW.file_sha256, NEW.file_size)
                    OR NEW.evidence_verified_at IS NULL OR NEW.published_at IS NULL OR (NEW.actor_user_id IS NULL AND NEW.actor_label IS NULL)
                THEN
                    RAISE EXCEPTION 'Publication requires a live first parse of the canonical original' USING ERRCODE = '23514';
                END IF;
                IF NEW.record_count <> (SELECT count(*) FROM import_rows WHERE organization_id = NEW.organization_id
                    AND import_batch_id = NEW.import_batch_id AND processing_revision = NEW.parsing_revision)
                THEN
                    RAISE EXCEPTION 'Publication row count does not match its source evidence' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE OR REPLACE FUNCTION protect_published_import_structure() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.published_revision IS NOT NULL THEN
                        RAISE EXCEPTION 'A new import cannot start published' USING ERRCODE = '23514';
                    END IF;
                ELSIF OLD.published_revision IS NOT NULL THEN
                    IF ROW(NEW.published_revision, NEW.parser_version, NEW.parser_config, NEW.parser_metadata, NEW.evidence_verified_at)
                        IS DISTINCT FROM ROW(OLD.published_revision, OLD.parser_version, OLD.parser_config, OLD.parser_metadata, OLD.evidence_verified_at)
                    THEN
                        RAISE EXCEPTION 'Published import structure is immutable' USING ERRCODE = '23514';
                    END IF;
                ELSIF NEW.published_revision IS NOT NULL THEN
                    IF OLD.status <> 'parsing' OR NEW.status <> 'awaiting_mapping'
                        OR OLD.parse_attempt_token IS NULL OR OLD.parse_lease_until <= clock_timestamp()
                        OR NEW.published_revision <> OLD.processing_revision OR NEW.processing_revision <> OLD.processing_revision
                        OR NOT EXISTS (SELECT 1 FROM import_parse_publications p WHERE p.organization_id = NEW.organization_id
                            AND p.data_source_id = NEW.data_source_id AND p.import_batch_id = NEW.id AND p.parsing_revision = NEW.published_revision
                            AND p.parser_version = NEW.parser_version AND p.parser_config = NEW.parser_config
                            AND p.parser_metadata || jsonb_build_object('header', p.header_evidence, 'record_count', p.record_count) = NEW.parser_metadata
                            AND p.evidence_verified_at IS NOT DISTINCT FROM NEW.evidence_verified_at)
                    THEN
                        RAISE EXCEPTION 'Current parsing metadata must match its publication' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL);

        if ($testing) {
            DB::unprepared(<<<'SQL'
                UPDATE import_batches SET status = 'failed', parse_due_at = NULL, parse_attempt_token = NULL, parse_lease_until = NULL,
                    failure_code = 'parse_infrastructure'
                WHERE (status = 'parsing' AND reprocess_request_id IS NOT NULL) OR failure_code = 'parse_version_unavailable';
                SQL);
        }

        $this->workflowConstraint(false);
        DB::unprepared(<<<'SQL'
            ALTER TABLE import_batches DROP CONSTRAINT import_batches_reprocess_base_fk,
                DROP COLUMN reprocess_request_id, DROP COLUMN reprocess_base_revision, DROP COLUMN reprocess_requested_revision,
                DROP COLUMN reprocess_revision, DROP COLUMN reprocess_parser_version, DROP COLUMN reprocess_parser_config,
                DROP COLUMN reprocess_requested_by_user_id, DROP COLUMN reprocess_requested_at, DROP COLUMN reprocess_reason;
            SQL);
    }
};
