<?php

declare(strict_types=1);

use App\Modules\Transactions\Enums\NormalizationStatus;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Reconciliation\RunFixture;
use Tests\Fixtures\Transactions\ExecutionFixture;
use Tests\Fixtures\Transactions\PersistenceFixture;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/target.php';

$size = (int) ($argv[1] ?? 0);
if (! in_array($size, [1000, 10000, 100000], true)) {
    throw new InvalidArgumentException('Expected 1000, 10000 or 100000 records per source.');
}
$start = hrtime(true);
$fixture = RunFixture::create(stableRight: true);
// The fixture installs a test fake. Keep benchmark originals in the guarded private disk.
Storage::forgetDisk('ingestion');
foreach ([[$fixture->left, 'L'], [$fixture->right, 'R']] as [$source, $side]) {
    for ($offset = 0; $offset < $size; $offset += 10000) {
        $csv = '';
        $last = min($size, $offset + 10000);
        for ($i = $offset + 1; $i <= $last; $i++) {
            $day = 17 + $i % 4;
            $reference = $i % 10 === 0 ? "$side-unmatched-$i" : "key-$i";
            $amount = 100 + $i % 157 + (int) ($side === 'R' && $i % 19 === 0);
            $csv .= "2026-09-$day,$amount.11,USD,$side$i,$reference,,,,,,C\n";
        }
        $batch = $source->prepare($csv);
        if ($size === 100000) {
            // Reuse the Phase 4.4 maximum-volume method. All FK and deferred triggers stay enabled.
            $execution = $source->fixture->execution($batch, intdiv($offset, 10000) + 1);
            DB::transaction(function () use ($batch, $execution, $last, $offset): void {
                $count = DB::affectingStatement(<<<'SQL'
                    WITH input AS MATERIALIZED (
                        SELECT r.id row_id, r.organization_id, r.import_batch_id, r.processing_revision,
                               c.data_source_id, r.cells,
                               nextval(pg_get_serial_sequence('financial_transactions','id')) transaction_id,
                               nextval(pg_get_serial_sequence('transaction_observations','id')) observation_id
                        FROM import_rows r JOIN import_batches c
                            ON (c.organization_id,c.id)=(r.organization_id,r.import_batch_id)
                        WHERE r.organization_id=? AND r.import_batch_id=? AND r.processing_revision=?
                    ), inserted AS (
                        INSERT INTO financial_transactions
                            (id,organization_id,data_source_id,stable_external_id,currency_code,currency_scale,
                             amount_minor,direction,transaction_date,created_in_execution_id,created_from_observation_id,created_at)
                        SELECT transaction_id,organization_id,data_source_id,(cells->3->>'value'),'USD',2,
                               (((cells->1->>'value'))::numeric*100)::bigint,'credit',((cells->0->>'value'))::date,?,
                               observation_id,clock_timestamp() FROM input RETURNING id
                    )
                    INSERT INTO transaction_observations
                        (id,organization_id,data_source_id,normalization_execution_id,import_batch_id,parsing_revision,
                         import_row_id,financial_transaction_id,outcome,reference,recorded_at)
                    SELECT observation_id,organization_id,data_source_id,?,import_batch_id,processing_revision,
                           row_id,transaction_id,'materialized',(cells->4->>'value'),clock_timestamp()
                    FROM input JOIN inserted ON inserted.id=input.transaction_id
                    SQL, [$batch->organization_id, $batch->id, $batch->published_revision, $execution, $execution]);
                if ($count !== $last - $offset) {
                    throw new RuntimeException('Unexpected prepared origin count.');
                }
                PersistenceFixture::publish($execution, $count + 1, materialized: $count);
            });
        } else {
            $request = ExecutionFixture::start($batch, $fixture->actor, true);
            for ($attempt = 0; $attempt < 12; $attempt++) {
                ExecutionFixture::makeDue($request->id);
                ExecutionFixture::deliver($fixture->organizationId, $request->id);
                $status = ExecutionFixture::execution($request->id)->status->value;
                if (in_array($status, NormalizationStatus::PUBLISHED, true)) {
                    break;
                }
                if ($status !== 'pending' || $attempt === 11) {
                    throw new RuntimeException("Normalization fixture did not publish ($status).");
                }
            }
        }
        fprintf(STDERR, "Published %s rows %d–%d\n", $side, $offset + 1, $last);
    }
}
foreach (['financial_transactions', 'normalization_executions', 'transaction_observations', 'import_rows'] as $table) {
    DB::statement('ANALYZE '.$table);
}
$run = $fixture->admit();
echo json_encode([
    'run' => $run->id, 'organization' => $fixture->organizationId, 'size' => $size,
    'preparation_seconds' => (hrtime(true) - $start) / 1e9,
], JSON_THROW_ON_ERROR).PHP_EOL;
