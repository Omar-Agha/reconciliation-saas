<?php

declare(strict_types=1);

namespace Tests\Fixtures\Transactions;

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Actions\ConfirmImport;
use App\Modules\Ingestion\Actions\StartImportValidation;
use App\Modules\Ingestion\Jobs\ValidateImportBatch;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Tenancy\Actions\CreateOrganization;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fixtures\Ingestion\PublishedImport;

final readonly class PersistenceFixture
{
    public const TIME = '2026-12-04T00:00:00+00:00';

    public function __construct(public User $actor, public DataSource $source) {}

    public static function create(bool $stable = false, ?self $sameTenantAs = null): self
    {
        Storage::fake('ingestion');
        $actor = $sameTenantAs?->actor ?? User::factory()->create();
        $organizationId = $sameTenantAs?->source->organization_id ?? app(CreateOrganization::class)->execute($actor, 'Financial tests')->id;
        $source = DataSource::factory()->create(['organization_id' => $organizationId, 'name' => (string) Str::uuid()]);
        DB::table('transaction_source_contracts')->insert([
            'organization_id' => $organizationId,
            'data_source_id' => $source->id,
            'identity_mode' => $stable ? 'stable_external' : 'row_only',
            'contract_version' => 1,
            'identity_basis' => $stable ? 'Provider account A, ID unique for account lifetime' : null,
            'approved_by_user_id' => $actor->id,
            'approved_at' => self::TIME,
        ]);

        return new self($actor, $source);
    }

    public function parsed(string $label, int $rows = 1): ImportBatch
    {
        $csv = "date,amount,currency,external\n";
        for ($row = 1; $row <= $rows; $row++) {
            $csv .= "2026-12-04,1.00,USD,$label-$row\n";
        }

        return PublishedImport::create($this->actor, $this->source, $csv);
    }

    public function validate(ImportBatch $batch, bool $stable = true): ImportValidation
    {
        return app(TenantContext::class)->runForMember($this->actor, $batch->organization_id, function () use ($batch, $stable): ImportValidation {
            $validation = app(StartImportValidation::class)->execute($this->actor, $batch->id, (string) Str::uuid(), null, [
                'bindings' => ['transaction_date' => 1, 'amount' => 2, 'currency' => 3, 'external_id' => 4],
                'settings' => ['date_format' => 'Y-m-d', 'amount_mode' => 'signed', 'positive_direction' => 'credit', 'stable_external_id' => $stable],
            ]);

            dispatch_sync(new ValidateImportBatch($batch->organization_id, $batch->id, $validation->revision));

            return $validation->refresh();
        });
    }

    public function confirm(ImportBatch $batch, ImportValidation $validation): ImportBatch
    {
        return app(TenantContext::class)->runForMember($this->actor, $batch->organization_id,
            fn () => app(ConfirmImport::class)->execute($this->actor, $batch->id, $validation->id));
    }

    public function prepare(string $label, int $rows = 1, bool $stable = true): ImportBatch
    {
        $batch = $this->parsed($label, $rows);

        return $this->confirm($batch, $this->validate($batch, $stable));
    }

    public function executionData(ImportBatch $batch, int $sequence = 1): array
    {
        $mode = DB::table('transaction_source_contracts')
            ->where('organization_id', $batch->organization_id)->where('data_source_id', $batch->data_source_id)->value('identity_mode');

        return [
            'organization_id' => $batch->organization_id,
            'data_source_id' => $batch->data_source_id,
            'import_batch_id' => $batch->id,
            'parsing_revision' => $batch->published_revision,
            'import_validation_id' => $batch->current_validation_id,
            'source_sequence' => $sequence,
            'normalizer_version' => 1,
            'catalog_version' => 1,
            'requested_by_user_id' => $this->actor->id,
            'requested_at' => self::TIME,
            'mapping_attested_by_user_id' => $mode === 'stable_external' ? $this->actor->id : null,
            'mapping_attested_at' => $mode === 'stable_external' ? self::TIME : null,
            'expected_row_count' => $batch->parser_metadata['record_count'],
            'available_at' => self::TIME,
            'next_dispatch_at' => self::TIME,
        ];
    }

    public function execution(ImportBatch $batch, int $sequence = 1, bool $processing = true): int
    {
        $id = DB::table('normalization_executions')->insertGetId($this->executionData($batch, $sequence));
        if ($processing) {
            self::claim($id);
        }

        return $id;
    }

    public static function claim(int $id): void
    {
        DB::table('normalization_executions')->where('id', $id)->update([
            'status' => 'processing', 'lease_token' => (string) Str::uuid(), 'lease_until' => '2026-12-04T00:02:00+00:00',
        ]);
    }

    public static function fail(int $id): void
    {
        DB::table('normalization_executions')->where('id', $id)->update([
            'status' => 'failed', 'lease_token' => null, 'lease_until' => null, 'available_at' => null,
            'next_dispatch_at' => null, 'failed_at' => self::TIME, 'failure_code' => 'retry_exhausted',
        ]);
    }

    public static function publish(int $id, int $position, int $materialized = 0, int $observed = 0, int $conflict = 0, int $rejected = 0): void
    {
        DB::table('normalization_executions')->where('id', $id)->update([
            'status' => $conflict > 0 || $rejected > 0 ? 'completed_with_issues' : 'completed',
            'last_source_position' => $position, 'input_exhausted' => true, 'materialized_count' => $materialized,
            'observed_count' => $observed, 'conflict_count' => $conflict, 'rejected_count' => $rejected,
            'published_at' => self::TIME, 'lease_token' => null, 'lease_until' => null, 'available_at' => null, 'next_dispatch_at' => null,
        ]);
    }

    public static function row(ImportBatch $batch, int $ordinal = 0): int
    {
        return DB::table('import_rows')->where('organization_id', $batch->organization_id)
            ->where('import_batch_id', $batch->id)->where('processing_revision', $batch->published_revision)
            ->orderBy('source_position')->offset($ordinal)->value('id');
    }

    public static function reserveObservation(): int
    {
        return DB::scalar("SELECT nextval(pg_get_serial_sequence('transaction_observations', 'id'))");
    }

    public static function transactionData(ImportBatch $batch, int $execution, int $origin): array
    {
        return [
            'organization_id' => $batch->organization_id,
            'data_source_id' => $batch->data_source_id,
            'currency_code' => 'USD',
            'currency_scale' => 2,
            'amount_minor' => '100',
            'direction' => 'credit',
            'transaction_date' => '2026-12-04',
            'created_in_execution_id' => $execution,
            'created_from_observation_id' => $origin,
            'created_at' => self::TIME,
        ];
    }

    public static function observationData(ImportBatch $batch, int $execution, int $ordinal = 0): array
    {
        return [
            'organization_id' => $batch->organization_id,
            'data_source_id' => $batch->data_source_id,
            'normalization_execution_id' => $execution,
            'import_batch_id' => $batch->id,
            'parsing_revision' => $batch->published_revision,
            'import_row_id' => self::row($batch, $ordinal),
            'outcome' => 'rejected',
            'issue_codes' => '{excess_precision}',
            'recorded_at' => self::TIME,
        ];
    }

    /** @return array{int, int} Transaction and origin IDs */
    public static function materialize(ImportBatch $batch, int $execution, int $ordinal = 0, array $facts = [], array $evidence = []): array
    {
        return DB::transaction(function () use ($batch, $execution, $ordinal, $facts, $evidence): array {
            $origin = self::reserveObservation();
            $transaction = DB::table('financial_transactions')->insertGetId([...self::transactionData($batch, $execution, $origin), ...$facts]);
            DB::table('transaction_observations')->insert([
                ...self::observationData($batch, $execution, $ordinal),
                'id' => $origin, 'financial_transaction_id' => $transaction, 'outcome' => 'materialized', 'issue_codes' => '{}',
                ...$evidence,
            ]);

            return [$transaction, $origin];
        });
    }
}
