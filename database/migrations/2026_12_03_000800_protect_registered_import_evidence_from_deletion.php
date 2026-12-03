<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION deny_registered_import_deletion() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Registered import evidence cannot be deleted' USING ERRCODE = '23514';
            END;
            $$;
            CREATE TRIGGER import_batches_retain_registered_evidence BEFORE DELETE ON import_batches
                FOR EACH ROW EXECUTE FUNCTION deny_registered_import_deletion();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER import_batches_retain_registered_evidence ON import_batches;
            DROP FUNCTION deny_registered_import_deletion();
            SQL);
    }
};
