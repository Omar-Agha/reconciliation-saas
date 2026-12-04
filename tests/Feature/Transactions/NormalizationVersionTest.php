<?php

declare(strict_types=1);

use App\Modules\Ingestion\Queries\PreparedImportQuery;
use App\Modules\Ingestion\Validation\FinancialEvaluators;
use App\Modules\Ingestion\Validation\FinancialRowEvaluator;
use App\Modules\Ingestion\Validation\FinancialRowValidator;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Actions\RetryNormalization;
use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Jobs\NormalizePreparedImport;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Normalization\CommitNormalization;
use App\Modules\Transactions\Normalization\NormalizationLifecycle;
use App\Modules\Transactions\Normalization\NormalizationRules;
use App\Modules\Transactions\Normalization\NormalizerV1;
use App\Modules\Transactions\Normalization\NormalizerVersions;
use App\Modules\Transactions\Normalization\PreparedRow;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Transactions\ExecutionFixture as Execution;
use Tests\Fixtures\Transactions\PersistenceFixture;

final readonly class ExecutionEvaluatorTwo implements FinancialRowEvaluator
{
    private FinancialRowValidator $base;

    public function __construct(array $bindings, array $settings)
    {
        $this->base = new FinancialRowValidator($bindings, $settings);
    }

    public function interpret(array $cells, bool $isRepeatedId = false): array
    {
        $row = $this->base->interpret($cells, $isRepeatedId);
        if (isset($row['values']['amount'])) {
            $row['values']['amount'] = '8.125';
        }

        return $row;
    }
}

beforeEach(fn () => Bus::fake([NormalizePreparedImport::class]));

function useNormalizationVersionTwo(): void
{
    app()->instance(FinancialEvaluators::class, new FinancialEvaluators(2, [
        1 => FinancialRowValidator::class,
        2 => ExecutionEvaluatorTwo::class,
    ]));
    $rules = Mockery::mock(NormalizationRules::class);
    $rules->allows('normalize')->andReturnUsing(
        fn (PreparedRow $row, TransactionIdentityMode $mode, int $edition) => app(NormalizerV1::class)->normalize($row, $mode, $edition),
    );
    app()->instance(NormalizerVersions::class, new NormalizerVersions(app(NormalizerV1::class), [2 => $rules], 2));
    app()->instance(CurrencyCatalog::class, new CurrencyCatalog([
        2 => ['USD' => [['from' => '2026-09-17', 'until' => null, 'scale' => 3]]],
    ], 2));
}

it('replays the admitted evaluator, normalizer and catalog after defaults change mid-execution', function (): void {
    $fixture = PersistenceFixture::create(false);
    $batch = $fixture->prepare('pinned-before-change', 35, false);
    $first = Execution::start($batch, $fixture->actor);
    $org = $batch->organization_id;
    app(TenantContext::class)->runForOrganization($org, function () use ($org, $first): void {
        $lifecycle = app(NormalizationLifecycle::class);
        $claim = $lifecycle->claim($org, $first->id, 1);
        $page = app(PreparedImportQuery::class)->normalizationPage($claim);
        $claim = app(CommitNormalization::class)->page($claim, $page, hrtime(true) + 10_000_000_000);
        $lifecycle->yield($claim);
    });

    useNormalizationVersionTwo();
    expect(Execution::start($batch, $fixture->actor)->id)->toBe($first->id);
    $now = $fixture->prepare('new-defaults', 1, false);
    $second = Execution::start($now, $fixture->actor);
    expect(Execution::execution($second->id)->normalizer_version)->toBe(2)
        ->and(Execution::execution($second->id)->catalog_version)->toBe(2);
    Execution::deliver($org, $first->id);
    Execution::deliver($org, $second->id);
    expect(DB::table('financial_transactions')->where('created_in_execution_id', $first->id)->where('currency_scale', 2)
        ->where('amount_minor', 100)->count())->toBe(35)
        ->and(DB::table('financial_transactions')->where('created_in_execution_id', $second->id)->where('currency_scale', 3)
            ->where('amount_minor', 8125)->count())->toBe(1);
});

it('fails closed for missing historical implementations and retries with the original pins', function (string $implementation, NormalizationFailure $code): void {
    useNormalizationVersionTwo();
    $fixture = PersistenceFixture::create(false);
    $batch = $fixture->prepare('historical-implementation', 1, false);
    $request = Execution::start($batch, $fixture->actor);
    $pinFields = ['import_batch_id', 'import_validation_id', 'parsing_revision', 'source_sequence', 'normalizer_version',
        'catalog_version', 'requested_at', 'requested_by_user_id', 'mapping_attested_by_user_id', 'mapping_attested_at'];
    $execution = Execution::execution($request->id);
    $before = $execution->only($pinFields);

    match ($implementation) {
        'evaluator' => app()->instance(FinancialEvaluators::class, new FinancialEvaluators),
        'normalizer' => app()->instance(NormalizerVersions::class, new NormalizerVersions(app(NormalizerV1::class))),
        'catalog' => app()->instance(CurrencyCatalog::class, new CurrencyCatalog),
    };
    Execution::deliver($batch->organization_id, $request->id);
    expect(Execution::execution($request->id)->failure_code)->toBe($code)
        ->and(Execution::execution($request->id)->published_at)->toBeNull()
        ->and(DB::table('transaction_observations')->count())->toBe(0);

    useNormalizationVersionTwo();
    $retry = app(TenantContext::class)->runForMember($fixture->actor, $batch->organization_id,
        fn () => app(RetryNormalization::class)->execute($fixture->actor, $batch->data_source_id, $request->id));
    expect($retry->workRevision)->toBe(2)->and(Execution::execution($request->id)->only($pinFields))->toEqual($before);
    Execution::deliver($batch->organization_id, $request->id, 2);
    expect(Execution::execution($request->id)->status)->toBe(NormalizationStatus::Completed);
})->with([
    ['evaluator', NormalizationFailure::PreparedContract],
    ['normalizer', NormalizationFailure::NormalizerUnavailable],
    ['catalog', NormalizationFailure::CatalogUnavailable],
]);
