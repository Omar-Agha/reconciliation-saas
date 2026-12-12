<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            LOCK TABLE reconciliation_runs IN SHARE ROW EXCLUSIVE MODE;

            CREATE TABLE reconciliation_run_executions (
                organization_id bigint NOT NULL,
                run_id bigint NOT NULL,
                actor_user_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
                membership_id bigint NOT NULL CHECK (membership_id > 0),
                revision bigint NOT NULL DEFAULT 1 CHECK (revision > 0),
                state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending','processing','failed','blocked','cancelled','completed')),
                progress integer NOT NULL DEFAULT 0 CHECK (progress >= 0),
                deliveries integer NOT NULL DEFAULT 0 CHECK (deliveries >= 0),
                claims integer NOT NULL DEFAULT 0 CHECK (claims BETWEEN 0 AND deliveries),
                no_progress_failures smallint NOT NULL DEFAULT 0 CHECK (no_progress_failures BETWEEN 0 AND 3),
                failure text CHECK (failure IN ('lock_contention','infrastructure','worker_interrupted','authority_lost',
                    'unsupported_version','invalid_contract','financial_invariant','retry_exhausted','input_contract')),
                available_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                due_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                delivery_id uuid,
                claim_token uuid,
                claimed_at timestamptz,
                lease_until timestamptz,
                claim_progress integer CHECK (claim_progress BETWEEN 0 AND progress),
                PRIMARY KEY (organization_id,run_id),
                UNIQUE (run_id),
                FOREIGN KEY (organization_id,run_id) REFERENCES reconciliation_runs(organization_id,id) ON DELETE RESTRICT,
                CHECK ((state = 'processing') = (claim_token IS NOT NULL AND claim_progress IS NOT NULL
                        AND claimed_at IS NOT NULL AND lease_until IS NOT NULL)),
                CHECK (state = 'processing' OR (claim_token,claim_progress,claimed_at,lease_until) IS NULL),
                CHECK (state <> 'processing' OR lease_until > claimed_at AND due_at = lease_until AND delivery_id IS NULL),
                CHECK (delivery_id IS NULL OR state = 'pending'),
                CHECK (state <> 'blocked' OR failure IS NOT DISTINCT FROM 'authority_lost'),
                CHECK (state <> 'failed' OR failure IS NOT NULL),
                CHECK (state NOT IN ('completed','cancelled') OR failure IS NULL),
                CHECK (no_progress_failures < 3 OR state = 'failed')
            );
            CREATE INDEX reconciliation_execution_due ON reconciliation_run_executions (due_at,run_id)
                WHERE state IN ('pending','processing');

            INSERT INTO reconciliation_run_executions (organization_id,run_id,actor_user_id,membership_id,state,failure)
                SELECT organization_id,id,initiated_by_user_id,initiated_membership_id,
                    CASE WHEN financial_stage IN ('cancelled','completed') THEN financial_stage
                         WHEN stage = 'failed' THEN 'failed' ELSE 'pending' END,
                    CASE WHEN stage = 'failed' AND financial_stage <> 'cancelled' THEN 'input_contract' END
                FROM reconciliation_runs;

            CREATE FUNCTION seed_reconciliation_execution() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO reconciliation_run_executions (organization_id,run_id,actor_user_id,membership_id)
                    VALUES (NEW.organization_id,NEW.id,NEW.initiated_by_user_id,NEW.initiated_membership_id);
                RETURN NULL;
            END;
            $$;
            CREATE TRIGGER reconciliation_execution_seed AFTER INSERT ON reconciliation_runs
                FOR EACH ROW EXECUTE FUNCTION seed_reconciliation_execution();

            CREATE FUNCTION guard_reconciliation_execution() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' OR OLD.state IN ('completed','cancelled')
                  OR (NEW.organization_id,NEW.run_id) IS DISTINCT FROM (OLD.organization_id,OLD.run_id)
                  OR NEW.revision < OLD.revision
                  OR NEW.progress < OLD.progress OR NEW.progress - OLD.progress > 1
                  OR NEW.deliveries < OLD.deliveries OR NEW.deliveries - OLD.deliveries > 1
                  OR NEW.claims < OLD.claims OR NEW.claims - OLD.claims > 1 THEN
                    RAISE EXCEPTION 'Invalid reconciliation execution transition' USING ERRCODE = '23514';
                END IF;
                IF NEW.progress <> OLD.progress AND pg_trigger_depth() < 2 THEN
                    RAISE EXCEPTION 'Execution progress requires a run checkpoint' USING ERRCODE = '23514';
                END IF;
                IF NEW.revision <> OLD.revision THEN
                    IF NEW.revision - OLD.revision <> 1 OR NOT (
                        NEW.state = 'cancelled' AND pg_trigger_depth() > 1
                        OR OLD.state IN ('failed','blocked') AND NEW.state = 'pending'
                           AND NEW.failure IS NULL AND NEW.delivery_id IS NULL AND NEW.no_progress_failures = 0
                    ) THEN
                        RAISE EXCEPTION 'Invalid reconciliation execution revision' USING ERRCODE = '23514';
                    END IF;
                ELSIF (NEW.actor_user_id,NEW.membership_id) IS DISTINCT FROM (OLD.actor_user_id,OLD.membership_id)
                    OR NEW.state = 'cancelled' OR (
                        OLD.state IN ('failed','blocked') AND NEW.state IN ('pending','processing')
                    ) THEN
                    RAISE EXCEPTION 'Execution authority changes require a new revision' USING ERRCODE = '23514';
                END IF;

                IF NEW.state = 'processing' AND OLD.state <> 'processing' THEN
                    IF OLD.state <> 'pending' OR OLD.delivery_id IS NULL OR OLD.due_at <= clock_timestamp()
                        OR OLD.available_at > clock_timestamp() OR NEW.claims <> OLD.claims + 1
                        OR NEW.claim_progress <> OLD.progress THEN
                        RAISE EXCEPTION 'Execution claim requires a live delivery reservation' USING ERRCODE = '23514';
                    END IF;
                ELSIF NEW.claims <> OLD.claims OR (OLD.state = 'processing' AND NEW.state = 'processing'
                    AND (NEW.claim_token,NEW.claimed_at,NEW.lease_until,NEW.claim_progress) IS DISTINCT FROM
                        (OLD.claim_token,OLD.claimed_at,OLD.lease_until,OLD.claim_progress)) THEN
                    RAISE EXCEPTION 'Execution claim cannot be renewed in place' USING ERRCODE = '23514';
                END IF;
                IF NEW.delivery_id IS DISTINCT FROM OLD.delivery_id AND NEW.delivery_id IS NOT NULL THEN
                    IF OLD.state <> 'pending' OR OLD.due_at > clock_timestamp() OR OLD.available_at > clock_timestamp()
                        OR NEW.deliveries <> OLD.deliveries + 1 OR NEW.due_at <= clock_timestamp() THEN
                        RAISE EXCEPTION 'Execution delivery requires due pending work' USING ERRCODE = '23514';
                    END IF;
                ELSIF NEW.deliveries <> OLD.deliveries THEN
                    RAISE EXCEPTION 'Execution delivery count requires a reservation' USING ERRCODE = '23514';
                END IF;
                IF NEW.state = 'completed' AND pg_trigger_depth() < 2 THEN
                    RAISE EXCEPTION 'Completion requires a sealed run report' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER reconciliation_execution_lifecycle BEFORE UPDATE OR DELETE ON reconciliation_run_executions
                FOR EACH ROW EXECUTE FUNCTION guard_reconciliation_execution();

            CREATE UNIQUE INDEX reconciliation_execution_authority_audit ON audit_events
                (organization_id,target_id,(metadata->>'revision'))
                WHERE action IN ('reconciliation.run.retried','reconciliation.run.adopted');

            CREATE FUNCTION require_reconciliation_execution_audit() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                adopted boolean := (OLD.actor_user_id,OLD.membership_id) IS DISTINCT FROM (NEW.actor_user_id,NEW.membership_id);
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM organization_memberships m JOIN users u ON u.id = m.user_id
                    WHERE (m.organization_id,m.user_id,m.id) = (NEW.organization_id,NEW.actor_user_id,NEW.membership_id)
                      AND u.email_verified_at IS NOT NULL AND m.role IN ('owner','admin','analyst')
                      AND (NOT adopted OR m.role IN ('owner','admin'))
                ) OR NOT EXISTS (
                    SELECT 1 FROM audit_events a
                    WHERE a.organization_id = NEW.organization_id AND a.target_id = NEW.run_id::text
                      AND a.action IN ('reconciliation.run.retried','reconciliation.run.adopted')
                      AND a.action = CASE WHEN adopted THEN 'reconciliation.run.adopted' ELSE 'reconciliation.run.retried' END
                      AND a.actor_user_id = NEW.actor_user_id AND a.metadata->>'revision' = NEW.revision::text
                      AND a.metadata @> jsonb_build_object('previous_actor_id',OLD.actor_user_id,
                          'previous_membership_id',OLD.membership_id,'actor_id',NEW.actor_user_id,'membership_id',NEW.membership_id)
                ) THEN
                    RAISE EXCEPTION 'Reconciliation execution authority requires an authorized retry audit' USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER reconciliation_execution_authority_commit AFTER UPDATE ON reconciliation_run_executions
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (OLD.revision <> NEW.revision AND NEW.state = 'pending')
                EXECUTE FUNCTION require_reconciliation_execution_audit();

            CREATE FUNCTION reconciliation_has_page_authority(e reconciliation_run_executions) RETURNS boolean
                LANGUAGE sql VOLATILE AS $$
                SELECT coalesce(
                    e.state = 'processing' AND e.lease_until > clock_timestamp()
                      AND e.claim_token::text = current_setting('reconciliation.claim_token', true)
                      AND e.revision::text = current_setting('reconciliation.revision', true)
                    OR e.state = 'pending' AND e.revision = 1 AND e.deliveries = 0, false)
            $$;

            CREATE FUNCTION guard_reconciliation_execution_page() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                e reconciliation_run_executions%ROWTYPE;
            BEGIN
                SELECT * INTO STRICT e FROM reconciliation_run_executions WHERE (organization_id,run_id) = (OLD.organization_id,OLD.id)
                    FOR NO KEY UPDATE;
                IF NEW.financial_stage <> 'cancelled' AND NOT reconciliation_has_page_authority(e) THEN
                    RAISE EXCEPTION 'Reconciliation execution authority is absent or expired' USING ERRCODE = 'P4501';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER reconciliation_execution_page BEFORE UPDATE ON reconciliation_runs
                FOR EACH ROW WHEN (OLD IS DISTINCT FROM NEW) EXECUTE FUNCTION guard_reconciliation_execution_page();

            CREATE FUNCTION check_reconciliation_execution_commit() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                e reconciliation_run_executions%ROWTYPE;
                terminal_state text;
            BEGIN
                SELECT * INTO STRICT e FROM reconciliation_run_executions WHERE (organization_id,run_id) = (NEW.organization_id,NEW.id);
                IF NEW.financial_stage <> 'cancelled' AND NOT reconciliation_has_page_authority(e) THEN
                    RAISE EXCEPTION 'Reconciliation lease expired before commit' USING ERRCODE = 'P4501';
                END IF;
                terminal_state := CASE
                    WHEN NEW.financial_stage IN ('cancelled','completed') THEN NEW.financial_stage
                    WHEN NEW.stage = 'failed' THEN 'failed'
                END;
                IF terminal_state IS NULL THEN
                    UPDATE reconciliation_run_executions SET progress = progress + 1
                        WHERE (organization_id,run_id) = (NEW.organization_id,NEW.id);
                ELSE
                    UPDATE reconciliation_run_executions SET progress = progress + 1, state = terminal_state,
                        revision = revision + (terminal_state = 'cancelled')::integer,
                        failure = CASE WHEN terminal_state = 'failed' THEN 'input_contract' END,
                        no_progress_failures = 0, delivery_id = NULL, claim_token = NULL, claimed_at = NULL,
                        lease_until = NULL, claim_progress = NULL
                        WHERE (organization_id,run_id) = (NEW.organization_id,NEW.id);
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER reconciliation_execution_commit AFTER UPDATE ON reconciliation_runs
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (OLD IS DISTINCT FROM NEW)
                EXECUTE FUNCTION check_reconciliation_execution_commit();

            CREATE FUNCTION reconciliation_execution_actor(org bigint, run_key bigint) RETURNS bigint LANGUAGE sql STABLE AS $$
                SELECT actor_user_id FROM reconciliation_run_executions WHERE (organization_id,run_id) = (org,run_key)
            $$;
            CREATE FUNCTION reconciliation_execution_member(org bigint, run_key bigint) RETURNS bigint LANGUAGE sql STABLE AS $$
                SELECT membership_id FROM reconciliation_run_executions WHERE (organization_id,run_id) = (org,run_key)
            $$;
            SQL);

        $this->updateFinancialAuthority(true);
    }

    private function updateFinancialAuthority(bool $upgrade): void
    {
        $references = [
            'guard_authoritative_reconciliation_match' => [
                'r.initiated_by_user_id,r.initiated_membership_id' => 'reconciliation_execution_actor(r.organization_id,r.id),reconciliation_execution_member(r.organization_id,r.id)',
            ],
            'require_reconciliation_audit_target' => [
                'r.initiated_by_user_id = NEW.actor_user_id' => 'reconciliation_execution_actor(r.organization_id,r.id) = NEW.actor_user_id',
            ],
            'guard_reconciliation_financial_progress' => [
                'a.actor_user_id = OLD.initiated_by_user_id' => 'a.actor_user_id = reconciliation_execution_actor(OLD.organization_id,OLD.id)',
            ],
        ];

        // Keep the installed financial guards and replace only their executor provenance expressions.
        foreach ($references as $function => $expressions) {
            $definition = DB::scalar('SELECT pg_get_functiondef(?::regprocedure)', [$function.'()']);
            foreach ($upgrade ? $expressions : array_flip($expressions) as $before => $after) {
                if (substr_count($definition, $before) !== 1) {
                    throw new LogicException('Unexpected installed reconciliation financial guard.');
                }
                $definition = str_replace($before, $after, $definition);
            }
            DB::unprepared($definition);
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            LOCK TABLE reconciliation_runs, reconciliation_run_executions IN ACCESS EXCLUSIVE MODE;
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM reconciliation_run_executions e JOIN reconciliation_runs r
                    ON (r.organization_id,r.id) = (e.organization_id,e.run_id)
                    WHERE e.deliveries > 0 OR e.claims > 0 OR e.actor_user_id <> r.initiated_by_user_id
                        OR e.membership_id <> r.initiated_membership_id OR e.state = 'blocked') THEN
                    RAISE EXCEPTION 'Reconciliation rollback requires retaining leased execution history' USING ERRCODE = '23514';
                END IF;
            END;
            $$;
            SQL);
        $this->updateFinancialAuthority(false);
        DB::unprepared(<<<'SQL'
            DROP TRIGGER reconciliation_execution_commit ON reconciliation_runs;
            DROP TRIGGER reconciliation_execution_page ON reconciliation_runs;
            DROP TRIGGER reconciliation_execution_seed ON reconciliation_runs;
            DROP TRIGGER reconciliation_execution_lifecycle ON reconciliation_run_executions;
            DROP TRIGGER reconciliation_execution_authority_commit ON reconciliation_run_executions;
            DROP FUNCTION require_reconciliation_execution_audit();
            DROP INDEX reconciliation_execution_authority_audit;
            DROP FUNCTION reconciliation_execution_actor(bigint,bigint);
            DROP FUNCTION reconciliation_execution_member(bigint,bigint);
            DROP FUNCTION check_reconciliation_execution_commit();
            DROP FUNCTION guard_reconciliation_execution_page();
            DROP FUNCTION reconciliation_has_page_authority(reconciliation_run_executions);
            DROP FUNCTION seed_reconciliation_execution();
            DROP FUNCTION guard_reconciliation_execution();
            DROP TABLE reconciliation_run_executions;
            SQL);
    }
};
