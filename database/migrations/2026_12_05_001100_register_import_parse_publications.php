<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            LOCK TABLE import_batches, import_rows, import_validations IN SHARE ROW EXCLUSIVE MODE;

            CREATE TABLE import_parse_publications (
                organization_id bigint NOT NULL,
                data_source_id bigint NOT NULL,
                import_batch_id bigint NOT NULL,
                parsing_revision bigint NOT NULL CHECK (parsing_revision > 0),
                parser_version smallint NOT NULL CHECK (parser_version > 0),
                parser_config jsonb NOT NULL CHECK (jsonb_typeof(parser_config) = 'object'),
                parser_metadata jsonb NOT NULL CHECK (jsonb_typeof(parser_metadata) = 'object'
                    AND NOT (parser_metadata ?| ARRAY['header', 'record_count'])),
                header_evidence jsonb NOT NULL CHECK (jsonb_typeof(header_evidence) = 'object'),
                record_count integer NOT NULL CHECK (record_count >= 0),
                file_sha256 varchar(64) NOT NULL,
                file_size bigint NOT NULL,
                evidence_verified_at timestamptz,
                published_at timestamptz,
                actor_user_id bigint REFERENCES users(id) ON DELETE RESTRICT,
                actor_label varchar(100),
                CHECK (actor_user_id IS NULL OR actor_label IS NULL),
                CONSTRAINT import_parse_publications_scope PRIMARY KEY (organization_id, data_source_id, import_batch_id, parsing_revision),
                CONSTRAINT import_parse_publications_batch_fk FOREIGN KEY (organization_id, data_source_id, import_batch_id)
                    REFERENCES import_batches(organization_id, data_source_id, id) ON DELETE RESTRICT
            );

            CREATE TEMP TABLE import_parse_backfill_audit ON COMMIT DROP AS
                SELECT organization_id, target_id, min(id) AS audit_id
                FROM audit_events
                WHERE action = 'import_batch.parsed' AND target_type = 'App\Modules\Ingestion\Models\ImportBatch'
                    AND organization_id IS NOT NULL
                GROUP BY organization_id, target_id HAVING count(*) = 1;
            CREATE UNIQUE INDEX ON import_parse_backfill_audit (organization_id, target_id);
            SQL);

        DB::table('import_batches')->whereNotNull('published_revision')->select('id')->chunkById(250, function (Collection $batches): void {
            $inserted = DB::affectingStatement(<<<'SQL'
                INSERT INTO import_parse_publications (
                    organization_id, data_source_id, import_batch_id, parsing_revision,
                    parser_version, parser_config, parser_metadata, header_evidence, record_count,
                    file_sha256, file_size, evidence_verified_at, published_at, actor_user_id, actor_label
                )
                SELECT b.organization_id, b.data_source_id, b.id, b.published_revision,
                    b.parser_version, b.parser_config, b.parser_metadata - 'header' - 'record_count', b.parser_metadata->'header', rows.total,
                    b.file_sha256, b.file_size, b.evidence_verified_at, a.created_at, a.actor_user_id, a.actor_label
                FROM import_batches b
                CROSS JOIN LATERAL (
                    SELECT count(*) AS total FROM import_rows r
                    WHERE r.organization_id = b.organization_id AND r.import_batch_id = b.id AND r.processing_revision = b.published_revision
                ) rows
                LEFT JOIN LATERAL (
                    SELECT event.created_at, event.actor_user_id, event.actor_label
                    FROM import_parse_backfill_audit candidate JOIN audit_events event ON event.id = candidate.audit_id
                    WHERE candidate.organization_id = b.organization_id AND candidate.target_id = b.id::text
                        AND event.metadata->'parser_version' = to_jsonb(b.parser_version)
                        AND event.metadata->'record_count' = to_jsonb(rows.total)
                    LIMIT 1
                ) a ON TRUE
                WHERE b.id BETWEEN ? AND ? AND b.published_revision IS NOT NULL
                    AND b.parser_metadata->'record_count' = to_jsonb(rows.total)
                SQL, [$batches->first()->id, $batches->last()->id]);

            if ($inserted !== $batches->count()) {
                throw new RuntimeException('Published source row cardinality does not match the recorded parser metadata.');
            }
        });

        $this->protectPublishedRows();
        $this->protectPublications();

        DB::unprepared(<<<'SQL'
            ALTER TABLE import_batches ADD CONSTRAINT import_batches_current_publication_fk
                FOREIGN KEY (organization_id, data_source_id, id, published_revision)
                REFERENCES import_parse_publications(organization_id, data_source_id, import_batch_id, parsing_revision) ON DELETE RESTRICT;

            ALTER TABLE import_validations DROP CONSTRAINT import_validations_evidence_fk,
                ADD CONSTRAINT import_validations_evidence_fk FOREIGN KEY (organization_id, data_source_id, import_batch_id, parsing_revision)
                REFERENCES import_parse_publications(organization_id, data_source_id, import_batch_id, parsing_revision) ON DELETE RESTRICT;

            ALTER TABLE import_batches DROP CONSTRAINT import_batches_current_validation_fk,
                ADD CONSTRAINT import_batches_current_validation_fk FOREIGN KEY (organization_id, id, current_validation_id, published_revision)
                REFERENCES import_validations(organization_id, import_batch_id, id, parsing_revision) ON DELETE RESTRICT;
            SQL);
    }

    private function protectPublishedRows(): void
    {
        DB::unprepared(<<<'SQL'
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
            CREATE TRIGGER import_rows_retain_publications BEFORE TRUNCATE ON import_rows
                FOR EACH STATEMENT EXECUTE FUNCTION protect_import_rows();
            SQL);
    }

    private function protectPublications(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION deny_import_parse_publication_mutation() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Parsing publications are immutable' USING ERRCODE = '23514';
            END;
            $$;
            CREATE TRIGGER import_parse_publications_immutable BEFORE UPDATE OR DELETE ON import_parse_publications
                FOR EACH ROW EXECUTE FUNCTION deny_import_parse_publication_mutation();
            CREATE TRIGGER import_parse_publications_retain BEFORE TRUNCATE ON import_parse_publications
                FOR EACH STATEMENT EXECUTE FUNCTION deny_import_parse_publication_mutation();

            CREATE FUNCTION guard_first_import_parse_publication() RETURNS trigger LANGUAGE plpgsql AS $$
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
            CREATE TRIGGER import_parse_publications_first_parse BEFORE INSERT ON import_parse_publications
                FOR EACH ROW EXECUTE FUNCTION guard_first_import_parse_publication();

            CREATE FUNCTION require_current_first_parse_publication() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM import_batches WHERE organization_id = NEW.organization_id
                    AND data_source_id = NEW.data_source_id AND id = NEW.import_batch_id AND published_revision = NEW.parsing_revision)
                THEN
                    RAISE EXCEPTION 'First publication requires an atomic current pointer' USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER import_parse_publications_attached AFTER INSERT ON import_parse_publications
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION require_current_first_parse_publication();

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
            DROP TRIGGER import_batches_immutable_structure ON import_batches;
            CREATE TRIGGER import_batches_immutable_structure BEFORE INSERT OR UPDATE ON import_batches
                FOR EACH ROW EXECUTE FUNCTION protect_published_import_structure();
            SQL);
    }

    public function down(): void
    {
        if ((! app()->environment('testing') || DB::connection()->getDatabaseName() !== 'reconciliation_test')
            && DB::table('import_parse_publications')->exists()) {
            throw new RuntimeException('Parsing publications exist. Deploy a compatible build and preserve the publication history.');
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE import_batches DROP CONSTRAINT import_batches_current_publication_fk,
                DROP CONSTRAINT import_batches_current_validation_fk,
                ADD CONSTRAINT import_batches_current_validation_fk FOREIGN KEY (organization_id, id, current_validation_id)
                REFERENCES import_validations(organization_id, import_batch_id, id) ON DELETE RESTRICT;
            ALTER TABLE import_validations DROP CONSTRAINT import_validations_evidence_fk,
                ADD CONSTRAINT import_validations_evidence_fk FOREIGN KEY (organization_id, data_source_id, import_batch_id, parsing_revision)
                REFERENCES import_batches(organization_id, data_source_id, id, published_revision) ON DELETE RESTRICT;
            DROP TRIGGER import_batches_immutable_structure ON import_batches;
            CREATE TRIGGER import_batches_immutable_structure BEFORE UPDATE ON import_batches
                FOR EACH ROW EXECUTE FUNCTION protect_published_import_structure();
            DROP TRIGGER import_rows_retain_publications ON import_rows;
            DROP TABLE import_parse_publications;
            DROP FUNCTION guard_first_import_parse_publication();
            DROP FUNCTION require_current_first_parse_publication();
            DROP FUNCTION deny_import_parse_publication_mutation();

            CREATE OR REPLACE FUNCTION protect_import_rows() RETURNS trigger LANGUAGE plpgsql AS $$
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
            CREATE OR REPLACE FUNCTION protect_published_import_structure() RETURNS trigger LANGUAGE plpgsql AS $$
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
            SQL);
    }
};
