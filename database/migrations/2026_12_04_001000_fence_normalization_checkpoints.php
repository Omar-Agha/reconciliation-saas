<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE normalization_executions ADD COLUMN claim_start_position integer,
                ADD CONSTRAINT normalization_claim_position CHECK (
                    claim_start_position IS NULL OR (status = 'processing'
                        AND claim_start_position BETWEEN 0 AND last_source_position)
                );

            CREATE FUNCTION normalization_check_commit_lease() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.lease_until <= clock_timestamp() THEN
                    RAISE EXCEPTION 'Normalization lease expired before commit' USING ERRCODE = 'P3401';
                END IF;
                RETURN NULL;
            END;
            $$;

            CREATE CONSTRAINT TRIGGER normalization_commit_lease
                AFTER UPDATE ON normalization_executions DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW WHEN (OLD.claim_start_position IS NOT NULL AND (
                    NEW.last_source_position <> OLD.last_source_position
                    OR NEW.input_exhausted <> OLD.input_exhausted
                    OR NEW.published_at IS NOT NULL
                ))
                EXECUTE FUNCTION normalization_check_commit_lease();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER normalization_commit_lease ON normalization_executions;
            DROP FUNCTION normalization_check_commit_lease();
            ALTER TABLE normalization_executions DROP COLUMN claim_start_position;
            SQL);
    }
};
