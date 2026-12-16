<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION require_reconciliation_financial_commit() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                has_exact_audit boolean;
            BEGIN
                IF (SELECT count(*) FROM reconciliation_match_participants
                    WHERE (organization_id,match_id) = (NEW.organization_id,NEW.id)) <> 2
                    OR NOT EXISTS (SELECT 1 FROM reconciliation_purposes
                        WHERE (organization_id,purpose_code) = (NEW.organization_id,NEW.purpose_code)
                          AND allocation_revision >= NEW.opened_revision)
                    OR NOT EXISTS (SELECT 1 FROM reconciliation_run_findings f JOIN reconciliation_runs r
                        ON (r.organization_id,r.id) = (f.organization_id,f.run_id)
                        WHERE (f.organization_id,f.run_id,f.transaction_id) = (NEW.organization_id,NEW.run_id,NEW.left_transaction_id)
                          AND f.applied_match_id = NEW.id AND f.position <= r.applied_left) THEN
                    RAISE EXCEPTION 'Authoritative reconciliation requires both claims, revision, audit and checkpoint' USING ERRCODE = '23514';
                END IF;

                -- Plan the audit read against the current relation size even when column statistics are stale.
                EXECUTE $witness$
                    /* deferred audit witness */
                    SELECT EXISTS (
                        SELECT 1 FROM audit_events a
                        WHERE a.organization_id = ($1).organization_id
                          AND a.action = 'reconciliation.match.accepted' AND a.target_id = ($1).id::text
                          AND a.actor_user_id = ($1).actor_user_id
                          AND a.target_type = concat_ws(chr(92),'App','Modules','Reconciliation','Models','ReconciliationMatch')
                          AND a.metadata @> jsonb_build_object('run_id',($1).run_id,'purpose_code',($1).purpose_code,
                              'left_transaction_id',($1).left_transaction_id,'right_transaction_id',($1).right_transaction_id,
                              'allocation_revision',($1).opened_revision,'configuration_version_id',($1).configuration_version_id,
                              'strategy_version',($1).strategy_version,'engine_version',($1).engine_version,'outcome','accepted')
                    )
                $witness$ INTO has_exact_audit USING NEW;
                IF NOT has_exact_audit THEN
                    RAISE EXCEPTION 'Authoritative reconciliation requires both claims, revision, audit and checkpoint' USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION require_reconciliation_financial_commit() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (SELECT count(*) FROM reconciliation_match_participants
                    WHERE (organization_id,match_id) = (NEW.organization_id,NEW.id)) <> 2
                    OR NOT EXISTS (SELECT 1 FROM reconciliation_purposes
                        WHERE (organization_id,purpose_code) = (NEW.organization_id,NEW.purpose_code)
                          AND allocation_revision >= NEW.opened_revision)
                    OR NOT EXISTS (SELECT 1 FROM reconciliation_run_findings f JOIN reconciliation_runs r
                        ON (r.organization_id,r.id) = (f.organization_id,f.run_id)
                        WHERE (f.organization_id,f.run_id,f.transaction_id) = (NEW.organization_id,NEW.run_id,NEW.left_transaction_id)
                          AND f.applied_match_id = NEW.id AND f.position <= r.applied_left)
                    OR NOT EXISTS (SELECT 1 FROM audit_events a WHERE a.organization_id = NEW.organization_id
                        AND a.action = 'reconciliation.match.accepted' AND a.target_id = NEW.id::text
                        AND a.actor_user_id = NEW.actor_user_id AND a.target_type = concat_ws(chr(92),'App','Modules','Reconciliation','Models','ReconciliationMatch')
                        AND a.metadata @> jsonb_build_object('run_id',NEW.run_id,'purpose_code',NEW.purpose_code,
                            'left_transaction_id',NEW.left_transaction_id,'right_transaction_id',NEW.right_transaction_id,
                            'allocation_revision',NEW.opened_revision,'configuration_version_id',NEW.configuration_version_id,
                            'strategy_version',NEW.strategy_version,'engine_version',NEW.engine_version,
                            'outcome','accepted')) THEN
                    RAISE EXCEPTION 'Authoritative reconciliation requires both claims, revision, audit and checkpoint' USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END;
            $$;
            SQL);
    }
};
