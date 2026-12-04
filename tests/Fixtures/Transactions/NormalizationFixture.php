<?php

declare(strict_types=1);

namespace Tests\Fixtures\Transactions;

use App\Modules\Ingestion\Actions\StartImportValidation;
use App\Modules\Ingestion\Jobs\ValidateImportBatch;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Queries\PreparedImportQuery;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Normalization\NormalizationClaim;
use App\Modules\Transactions\Normalization\PersistedOutcome;
use App\Modules\Transactions\Normalization\PreparedPin;
use App\Modules\Transactions\Normalization\PreparedRow;
use App\Modules\Transactions\Normalization\WriteNormalizationOutcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Ingestion\PublishedImport;

final readonly class NormalizationFixture
{
    public function __construct(public PersistenceFixture $fixture) {}

    public static function create(bool $stable = true, ?self $sameTenant = null): self
    {
        return new self(PersistenceFixture::create($stable, $sameTenant?->fixture));
    }

    public function prepare(
        string $rows, bool $stable = true, string $dateFormat = 'Y-m-d', ?array $bindings = null,
    ): ImportBatch {
        $actor = $this->fixture->actor;
        $batch = PublishedImport::create($actor, $this->fixture->source, "date,amount,currency,external,reference,settlement,description,gross,fee,net,direction\n".$rows);
        $validation = app(TenantContext::class)->runForMember($actor, $batch->organization_id,
            function () use ($actor, $batch, $stable, $dateFormat, $bindings) {
                $validation = app(StartImportValidation::class)->execute($actor, $batch->id, (string) Str::uuid(), null, [
                    'bindings' => $bindings ?? [
                        'transaction_date' => 1, 'amount' => 2, 'currency' => 3, 'external_id' => 4,
                        'reference' => 5, 'settlement_reference' => 6, 'description' => 7,
                        'gross' => 8, 'fee' => 9, 'net' => 10, 'direction' => 11,
                    ],
                    'settings' => [
                        'date_format' => $dateFormat, 'amount_mode' => 'signed', 'positive_direction' => 'credit', 'stable_external_id' => $stable,
                    ] + (($bindings === null || isset($bindings['direction'])) ? ['credit_code' => 'C', 'debit_code' => 'D'] : []),
                ]);
                dispatch_sync(new ValidateImportBatch($batch->organization_id, $batch->id, $validation->revision));

                return $validation->refresh();
            });

        return $this->fixture->confirm($batch, $validation);
    }

    /** @return list<PreparedRow> */
    public function rows(ImportBatch $batch): array
    {
        $actor = $this->fixture->actor;
        $page = app(TenantContext::class)->runForMember($actor, $batch->organization_id,
            fn () => app(PreparedImportQuery::class)->page($actor, $batch->id));
        $evidence = $page['evidence'];
        $pin = new PreparedPin(
            $evidence['organization_id'], $evidence['data_source_id'], $evidence['import_batch_id'],
            $evidence['validation_id'], $evidence['parsing_revision'], $evidence['validator_version'],
        );

        return array_map(static fn (array $row): PreparedRow => new PreparedRow(
            $pin, $row['id'], $row['source_position'], $row['values'], $row['issues'],
        ), $page['rows']);
    }

    public function claim(ImportBatch $batch, int $sequence, array $versions = []): NormalizationClaim
    {
        $id = DB::table('normalization_executions')->insertGetId([...$this->fixture->executionData($batch, $sequence), ...$versions]);
        $token = (string) Str::uuid();
        DB::table('normalization_executions')->where('organization_id', $batch->organization_id)->where('id', $id)->update([
            'status' => 'processing', 'lease_token' => $token, 'lease_until' => DB::raw("clock_timestamp() + interval '15 minutes'"),
        ]);

        return new NormalizationClaim($this->rows($batch)[0]->pin, $id, 1, $token);
    }

    public function write(NormalizationClaim $claim, PreparedRow $row): PersistedOutcome
    {
        return app(TenantContext::class)->runForOrganization($claim->pin->organizationId,
            fn () => app(WriteNormalizationOutcome::class)->write($claim, $row));
    }

    /** @param list<PreparedRow> $rows
     * @return list<PersistedOutcome>
     */
    public function writeAll(NormalizationClaim $claim, array $rows): array
    {
        return DB::transaction(fn () => array_map(fn (PreparedRow $row) => $this->write($claim, $row), $rows));
    }
}
