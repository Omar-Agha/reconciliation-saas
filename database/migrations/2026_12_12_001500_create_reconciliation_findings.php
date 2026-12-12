<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE INDEX observation_accepted_reference_probe
                ON transaction_observations (organization_id, data_source_id, reference COLLATE "C", id)
                INCLUDE (financial_transaction_id, normalization_execution_id)
                WHERE reference IS NOT NULL AND outcome IN ('materialized', 'observed');

            ALTER TABLE reconciliation_runs
                ADD COLUMN matching_stage text NOT NULL DEFAULT 'awaiting_search',
                ADD COLUMN searched_left integer NOT NULL DEFAULT 0,
                ADD COLUMN searched_right integer NOT NULL DEFAULT 0,
                ADD COLUMN evaluated_left integer NOT NULL DEFAULT 0,
                ADD COLUMN evaluated_right integer NOT NULL DEFAULT 0,
                ADD CONSTRAINT reconciliation_matching_progress CHECK (
                    matching_stage IN ('awaiting_search', 'searching', 'evaluating', 'evaluated')
                    AND searched_left BETWEEN 0 AND left_count AND searched_right BETWEEN 0 AND right_count
                    AND evaluated_left BETWEEN 0 AND searched_left AND evaluated_right BETWEEN 0 AND searched_right
                    AND (matching_stage = 'awaiting_search' OR stage = 'inputs_loaded')
                    AND (matching_stage <> 'awaiting_search' OR searched_left = 0 AND searched_right = 0)
                    AND (matching_stage IN ('evaluating','evaluated') OR evaluated_left = 0 AND evaluated_right = 0)
                    AND (matching_stage NOT IN ('evaluating','evaluated') OR searched_left = left_count AND searched_right = right_count)
                    AND (matching_stage <> 'evaluated' OR evaluated_left = left_count AND evaluated_right = right_count)
                );

            CREATE TABLE reconciliation_run_findings (
                organization_id bigint NOT NULL,
                run_id bigint NOT NULL,
                transaction_id bigint NOT NULL,
                side text NOT NULL CHECK (side IN ('left','right')),
                position integer NOT NULL CHECK (position BETWEEN 1 AND 100000),
                opposite_source_id bigint NOT NULL,
                search_state text NOT NULL CHECK (search_state IN ('complete','overflow','evidence_limited','ambiguous_reference')),
                degree smallint CHECK (degree BETWEEN 0 AND 8),
                sample_ids bigint[] NOT NULL CHECK (cardinality(sample_ids) <= 3 AND array_position(sample_ids, NULL) IS NULL),
                sole_transaction_id bigint GENERATED ALWAYS AS (CASE WHEN degree = 1 THEN sample_ids[1] END) STORED,
                blockers smallint NOT NULL CHECK (blockers BETWEEN 0 AND 15),
                outcome text CHECK (outcome IN ('ineligible','already_reconciled','unmatched','ambiguous',
                    'search_incomplete','discrepancy','proposal')),
                reciprocal_incomplete boolean NOT NULL DEFAULT false,
                delta_minor bigint,
                PRIMARY KEY (organization_id, run_id, transaction_id),
                UNIQUE (organization_id, run_id, side, position),
                FOREIGN KEY (organization_id, run_id, transaction_id)
                    REFERENCES reconciliation_run_records (organization_id, run_id, transaction_id) ON DELETE RESTRICT,
                FOREIGN KEY (organization_id, opposite_source_id, sole_transaction_id)
                    REFERENCES financial_transactions (organization_id, data_source_id, id) ON DELETE RESTRICT,
                CHECK ((search_state = 'complete') = (degree IS NOT NULL)),
                CHECK (search_state <> 'complete' OR cardinality(sample_ids) = least(degree, 3)),
                CHECK (search_state <> 'overflow' OR cardinality(sample_ids) = 3),
                CHECK (search_state <> 'ambiguous_reference' OR cardinality(sample_ids) = 0 AND blockers = 0),
                CHECK (NOT reciprocal_incomplete OR outcome IS NOT DISTINCT FROM 'search_incomplete'),
                CHECK ((delta_minor IS NOT NULL) = (outcome IS NOT DISTINCT FROM 'discrepancy' AND side = 'left')),
                CHECK (delta_minor IS NULL OR delta_minor <> 0)
            );

            CREATE FUNCTION guard_reconciliation_finding() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                r reconciliation_runs%ROWTYPE;
                a reconciliation_run_records%ROWTYPE;
                b reconciliation_run_records%ROWTYPE;
                reciprocal reconciliation_run_findings%ROWTYPE;
                current_position integer;
                policy reconciliation_configuration_versions%ROWTYPE;
                day_delay integer;
                direction_bit integer;
                difference bigint;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Reconciliation findings cannot be deleted' USING ERRCODE = '23514';
                END IF;
                SELECT * INTO STRICT r FROM reconciliation_runs
                    WHERE organization_id = NEW.organization_id AND id = NEW.run_id FOR NO KEY UPDATE;
                SELECT * INTO STRICT a FROM reconciliation_run_records
                    WHERE organization_id = NEW.organization_id AND run_id = NEW.run_id AND transaction_id = NEW.transaction_id;
                IF a.side <> NEW.side OR NEW.opposite_source_id <>
                    (CASE WHEN a.side = 'left' THEN r.right_source_id ELSE r.left_source_id END) THEN
                    RAISE EXCEPTION 'Reconciliation finding does not match the captured side' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'INSERT' THEN
                    current_position := CASE WHEN a.side = 'left' THEN r.searched_left ELSE r.searched_right END;
                    IF r.matching_stage <> 'searching' OR NEW.outcome IS NOT NULL
                        OR NEW.position NOT BETWEEN current_position + 1 AND current_position + 64
                        OR EXISTS (
                            SELECT 1 FROM unnest(NEW.sample_ids) candidate(id)
                            LEFT JOIN financial_transactions f ON (f.organization_id, f.data_source_id, f.id) =
                                (a.organization_id, NEW.opposite_source_id, candidate.id)
                            LEFT JOIN normalization_executions e ON (e.organization_id,e.data_source_id,e.id) =
                                (f.organization_id,f.data_source_id,f.created_in_execution_id)
                            WHERE e.id IS NULL OR e.status NOT IN ('completed','completed_with_issues')
                                OR e.source_sequence > CASE WHEN a.side = 'left' THEN r.right_cutoff ELSE r.left_cutoff END
                        )
                        OR cardinality(NEW.sample_ids) <> (SELECT count(DISTINCT id) FROM unnest(NEW.sample_ids) candidate(id)) THEN
                        RAISE EXCEPTION 'Invalid structural finding' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END IF;

                current_position := CASE WHEN a.side = 'left' THEN r.evaluated_left ELSE r.evaluated_right END;
                IF r.matching_stage <> 'evaluating' OR OLD.outcome IS NOT NULL OR NEW.outcome IS NULL
                    OR NEW.position NOT BETWEEN current_position + 1 AND current_position + 64
                    OR (a.side = 'right' AND r.evaluated_left <> r.left_count)
                    OR (to_jsonb(OLD) - ARRAY['outcome','reciprocal_incomplete','delta_minor','sole_transaction_id'])
                       IS DISTINCT FROM
                       (to_jsonb(NEW) - ARRAY['outcome','reciprocal_incomplete','delta_minor','sole_transaction_id']) THEN
                    RAISE EXCEPTION 'Invalid reconciliation finding evaluation' USING ERRCODE = '23514';
                END IF;

                IF NEW.outcome IN ('proposal','discrepancy') OR (a.side = 'right' AND OLD.sole_transaction_id IS NOT NULL) THEN
                    SELECT * INTO reciprocal FROM reconciliation_run_findings
                        WHERE organization_id = a.organization_id AND run_id = a.run_id AND transaction_id = OLD.sole_transaction_id;
                END IF;
                -- A financial left finding already requires reciprocal sole pointers. The right page
                -- can therefore check both dispositions through one keyed read, before its checkpoint.
                IF a.side = 'right'
                    AND (NEW.outcome IN ('proposal','discrepancy')
                        OR (reciprocal.outcome IN ('proposal','discrepancy') AND reciprocal.sole_transaction_id = a.transaction_id))
                    AND NEW.outcome IS DISTINCT FROM reciprocal.outcome THEN
                    RAISE EXCEPTION 'Reconciliation financial findings require both evaluated sides' USING ERRCODE = '23514';
                END IF;

                IF NEW.outcome IN ('proposal','discrepancy') THEN
                    SELECT * INTO b FROM reconciliation_run_records
                        WHERE organization_id = a.organization_id AND run_id = a.run_id AND transaction_id = reciprocal.transaction_id;
                    IF OLD.degree IS DISTINCT FROM 1 OR reciprocal.degree IS DISTINCT FROM 1
                        OR reciprocal.sole_transaction_id IS DISTINCT FROM a.transaction_id
                        OR OLD.blockers <> 0 OR reciprocal.blockers <> 0 OR b.side = a.side
                        OR a.ineligibility_mask <> 0 OR b.ineligibility_mask <> 0
                        OR NOT a.allocation_available OR NOT b.allocation_available
                        OR a.reference_value IS NULL OR a.reference_value IS DISTINCT FROM b.reference_value
                        OR a.currency_code IS DISTINCT FROM b.currency_code OR a.currency_scale IS DISTINCT FROM b.currency_scale THEN
                        RAISE EXCEPTION 'A financial finding requires reciprocal eligible reference evidence' USING ERRCODE = '23514';
                    END IF;

                    SELECT * INTO STRICT policy FROM reconciliation_configuration_versions WHERE
                        (organization_id, configuration_id, id) = (r.organization_id, r.configuration_id, r.configuration_version_id);
                    IF a.side = 'left' THEN
                        day_delay := b.civil_date - a.civil_date;
                        direction_bit := 1 << ((CASE a.direction WHEN 'credit' THEN 2 ELSE 0 END) + (CASE b.direction WHEN 'credit' THEN 1 ELSE 0 END));
                        difference := b.amount_minor - a.amount_minor;
                    ELSE
                        day_delay := a.civil_date - b.civil_date;
                        direction_bit := 1 << ((CASE b.direction WHEN 'credit' THEN 2 ELSE 0 END) + (CASE a.direction WHEN 'credit' THEN 1 ELSE 0 END));
                        difference := a.amount_minor - b.amount_minor;
                    END IF;
                    IF day_delay NOT BETWEEN 0 AND policy.max_forward_days OR (policy.direction_mask & direction_bit) = 0
                        OR (NEW.outcome = 'proposal') <> (difference = 0)
                        OR (NEW.outcome = 'discrepancy' AND a.side = 'left' AND NEW.delta_minor IS DISTINCT FROM difference) THEN
                        RAISE EXCEPTION 'Reconciliation evaluation does not satisfy the pinned financial policy' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER reconciliation_finding_lifecycle BEFORE INSERT OR UPDATE OR DELETE
                ON reconciliation_run_findings FOR EACH ROW EXECUTE FUNCTION guard_reconciliation_finding();

            CREATE FUNCTION require_reconciliation_finding_checkpoint() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM reconciliation_runs r WHERE (r.organization_id,r.id) = (NEW.organization_id,NEW.run_id)
                        AND NEW.position <= CASE
                            WHEN TG_OP = 'INSERT' AND NEW.side = 'left' THEN r.searched_left
                            WHEN TG_OP = 'INSERT' THEN r.searched_right
                            WHEN NEW.side = 'left' THEN r.evaluated_left
                            ELSE r.evaluated_right END
                ) THEN
                    RAISE EXCEPTION 'Reconciliation finding requires a durable checkpoint' USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END;
            $$;

            CREATE CONSTRAINT TRIGGER reconciliation_finding_checkpoint AFTER INSERT OR UPDATE
                ON reconciliation_run_findings DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
                EXECUTE FUNCTION require_reconciliation_finding_checkpoint();

            CREATE FUNCTION guard_reconciliation_matching() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                operational constant text[] := ARRAY['matching_stage','searched_left','searched_right','evaluated_left','evaluated_right'];
                searching boolean;
                active_side text;
                previous integer;
                advanced integer;
                expected integer;
                cursor_date date;
                cursor_id bigint;
            BEGIN
                IF OLD.stage <> 'inputs_loaded'
                    OR (to_jsonb(OLD) - operational) IS DISTINCT FROM (to_jsonb(NEW) - operational)
                    OR OLD.matching_stage = 'evaluated' THEN
                    RAISE EXCEPTION 'Reconciliation admission or terminal state is immutable' USING ERRCODE = '23514';
                END IF;
                IF OLD.matching_stage = 'awaiting_search' THEN
                    IF NEW.matching_stage <> 'searching' OR NEW.searched_left <> 0 OR NEW.searched_right <> 0 THEN
                        RAISE EXCEPTION 'Reconciliation must begin with an empty search' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END IF;

                searching := OLD.matching_stage = 'searching';
                IF searching THEN
                    IF NEW.matching_stage NOT IN ('searching','evaluating') OR NEW.evaluated_left <> 0 OR NEW.evaluated_right <> 0 THEN
                        RAISE EXCEPTION 'Reconciliation has not completed structural search' USING ERRCODE = '23514';
                    END IF;
                    previous := OLD.searched_left;
                    advanced := NEW.searched_left;
                ELSE
                    IF NEW.matching_stage NOT IN ('evaluating','evaluated')
                        OR (NEW.searched_left,NEW.searched_right) <> (OLD.searched_left,OLD.searched_right) THEN
                        RAISE EXCEPTION 'Reconciliation structural search is frozen' USING ERRCODE = '23514';
                    END IF;
                    previous := OLD.evaluated_left;
                    advanced := NEW.evaluated_left;
                END IF;

                IF previous < OLD.left_count THEN
                    active_side := 'left';
                    expected := OLD.left_count;
                    IF (searching AND NEW.searched_right <> OLD.searched_right)
                        OR (NOT searching AND NEW.evaluated_right <> OLD.evaluated_right) THEN
                        RAISE EXCEPTION 'Both sides must advance in deterministic order' USING ERRCODE = '23514';
                    END IF;
                ELSE
                    active_side := 'right';
                    expected := OLD.right_count;
                    IF advanced <> previous THEN
                        RAISE EXCEPTION 'A completed side cannot advance again' USING ERRCODE = '23514';
                    END IF;
                    previous := CASE WHEN searching THEN OLD.searched_right ELSE OLD.evaluated_right END;
                    advanced := CASE WHEN searching THEN NEW.searched_right ELSE NEW.evaluated_right END;
                END IF;
                IF advanced - previous <> least(64, expected - previous) THEN
                    RAISE EXCEPTION 'Reconciliation matching requires the next complete bounded page' USING ERRCODE = '23514';
                END IF;

                IF searching AND advanced > previous THEN
                    IF previous > 0 THEN
                        SELECT i.civil_date, i.transaction_id INTO STRICT cursor_date,cursor_id
                        FROM reconciliation_run_findings f JOIN reconciliation_run_records i
                            USING (organization_id,run_id,transaction_id)
                        WHERE (f.organization_id,f.run_id,f.side,f.position) =
                            (OLD.organization_id,OLD.id,active_side,previous);
                    ELSE
                        cursor_date := DATE '0001-01-01';
                        cursor_id := 0;
                    END IF;
                    IF ARRAY(SELECT transaction_id FROM reconciliation_run_records
                        WHERE (organization_id,run_id,side) = (OLD.organization_id,OLD.id,active_side)
                            AND (civil_date,transaction_id) > (cursor_date,cursor_id)
                        ORDER BY civil_date,transaction_id LIMIT advanced - previous)
                        IS DISTINCT FROM ARRAY(SELECT transaction_id FROM reconciliation_run_findings
                            WHERE (organization_id,run_id,side) = (OLD.organization_id,OLD.id,active_side)
                                AND position > previous AND position <= advanced ORDER BY position) THEN
                        RAISE EXCEPTION 'Reconciliation search checkpoint is not the next exact input prefix' USING ERRCODE = '23514';
                    END IF;
                ELSIF NOT searching AND (SELECT count(*) FROM reconciliation_run_findings
                        WHERE (organization_id,run_id,side) = (OLD.organization_id,OLD.id,active_side)
                            AND position > previous AND position <= advanced AND outcome IS NOT NULL) <> advanced - previous THEN
                    RAISE EXCEPTION 'Reconciliation evaluation checkpoint requires durable findings' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;

            DROP TRIGGER reconciliation_run_lifecycle ON reconciliation_runs;
            CREATE TRIGGER reconciliation_run_identity BEFORE INSERT OR DELETE ON reconciliation_runs
                FOR EACH ROW EXECUTE FUNCTION guard_reconciliation_run();
            CREATE TRIGGER reconciliation_run_lifecycle BEFORE UPDATE ON reconciliation_runs
                FOR EACH ROW WHEN (OLD.stage = 'loading_inputs') EXECUTE FUNCTION guard_reconciliation_run();
            CREATE TRIGGER reconciliation_run_matching BEFORE UPDATE ON reconciliation_runs
                FOR EACH ROW WHEN (OLD.stage <> 'loading_inputs') EXECUTE FUNCTION guard_reconciliation_matching();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER reconciliation_run_matching ON reconciliation_runs;
            DROP TRIGGER reconciliation_run_identity ON reconciliation_runs;
            DROP TRIGGER reconciliation_run_lifecycle ON reconciliation_runs;
            DROP TABLE reconciliation_run_findings;
            DROP FUNCTION guard_reconciliation_matching();
            DROP FUNCTION require_reconciliation_finding_checkpoint();
            DROP FUNCTION guard_reconciliation_finding();
            ALTER TABLE reconciliation_runs DROP CONSTRAINT reconciliation_matching_progress,
                DROP COLUMN matching_stage, DROP COLUMN searched_left, DROP COLUMN searched_right,
                DROP COLUMN evaluated_left, DROP COLUMN evaluated_right;
            CREATE TRIGGER reconciliation_run_lifecycle BEFORE INSERT OR UPDATE OR DELETE ON reconciliation_runs
                FOR EACH ROW EXECUTE FUNCTION guard_reconciliation_run();
            DROP INDEX observation_accepted_reference_probe;
            SQL);
    }
};
