<?php

declare(strict_types=1);

use App\Filament\Customer\Resources\DataSourceResource\Pages\ListDataSources;
use App\Filament\Customer\Resources\DataSourceResource\Pages\ViewDataSource;
use App\Filament\Customer\Resources\FinancialTransactionResource\Pages\ListTransactions;
use App\Filament\Customer\Resources\FinancialTransactionResource\Pages\ViewTransaction;
use App\Filament\Customer\Resources\ImportBatchResource\Pages\ViewImport;
use App\Filament\Customer\Resources\NormalizationRunResource\Pages\ViewNormalizationRun;
use App\Filament\Customer\Transactions\SourceIdentityAction;
use App\Filament\Customer\Transactions\TransactionDisplay;
use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Queries\PreparedImportQuery;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Jobs\NormalizePreparedImport;
use App\Modules\Transactions\Models\NormalizationExecution;
use App\Modules\Transactions\Models\TransactionSourceContract;
use App\Modules\Transactions\Normalization\CommitNormalization;
use App\Modules\Transactions\Normalization\NormalizationLifecycle;
use App\Modules\Transactions\Queries\CustomerObservationHistory;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Fixtures\Transactions\ExecutionFixture as Execution;
use Tests\Fixtures\Transactions\NormalizationFixture;

beforeEach(fn () => Bus::fake([NormalizePreparedImport::class]));

function transactionPanelActor(DataSource $source, User $actor): string
{
    test()->actingAs($actor);
    Filament::setCurrentPanel(Filament::getPanel('customer'));
    Filament::setTenant($source->organization);

    return '/app/'.$source->organization_id;
}

function transactionMember(DataSource $source, OrganizationRole $role): User
{
    $user = User::factory()->create();
    $source->organization->memberships()->create(['user_id' => $user->id, 'role' => $role]);

    return $user;
}

function registerStableIdentity(): array
{
    return ['mode' => 'stable_external', 'namespace' => 'private-provider-namespace',
        'identifier_meaning' => 'One posted transaction', 'unique_ids' => true, 'persistent_ids' => true,
        'non_reused_ids' => true, 'confirm' => true];
}

it('registers a permanent identity contract through the source page for authorized roles', function (OrganizationRole $role): void {
    $owner = User::factory()->create();
    $source = DataSource::factory()->for(createTestOrganization($owner))->create();
    transactionPanelActor($source, $role === OrganizationRole::Owner ? $owner : transactionMember($source, $role));
    Livewire::test(ViewDataSource::class, ['record' => $source->id])
        ->callAction('registerIdentity', data: registerStableIdentity())->assertHasNoActionErrors()
        ->assertSee('private-provider-namespace')->assertActionHidden('registerIdentity');
    expect(TransactionSourceContract::query()->where('data_source_id', $source->id)->sole()->identity_mode->value)->toBe('stable_external');
})->with([OrganizationRole::Owner, OrganizationRole::Admin]);

it('requires explicit permanent ID confirmations and audits the generated contractual basis once', function (): void {
    $owner = User::factory()->create();
    $source = DataSource::factory()->for(createTestOrganization($owner))->create(['account_label' => 'Main settlement account']);
    transactionPanelActor($source, $owner);
    $component = Livewire::test(ViewDataSource::class, ['record' => $source->id])->mountAction('registerIdentity')
        ->assertSet('mountedActions.0.data.namespace', 'Main settlement account')
        ->assertSet('mountedActions.0.data.unique_ids', false)
        ->assertSet('mountedActions.0.data.persistent_ids', false)
        ->assertSet('mountedActions.0.data.non_reused_ids', false)
        ->setActionData(['persistent_ids' => false] + registerStableIdentity())
        ->callMountedAction()->assertHasActionErrors(['persistent_ids' => 'accepted']);
    expect(TransactionSourceContract::count())->toBe(0);
    $component->setActionData(registerStableIdentity())->callMountedAction()->assertHasNoActionErrors();
    $contract = TransactionSourceContract::query()->sole();
    expect(json_decode($contract->identity_basis, true, flags: JSON_THROW_ON_ERROR))->toBe([
        'namespace' => 'private-provider-namespace',
        'identifier_meaning' => 'One posted transaction',
        'lifetime' => SourceIdentityAction::CONFIRMED_ASSURANCE,
    ]);
    $event = AuditEvent::query()->where('action', AuditAction::TransactionSourceContractApproved->value)->sole();
    expect($event->actor_user_id)->toBe($owner->id)->and($event->metadata)->toMatchArray([
        'identity_mode' => 'stable_external', 'data_source_id' => $source->id, 'contract_version' => 1,
    ]);
});

it('lists and filters each scoped identity state and offers registration only on eligible rows', function (): void {
    $stable = NormalizationFixture::create();
    $row = NormalizationFixture::create(false, $stable);
    $owner = $stable->fixture->actor;
    $unconfigured = DataSource::factory()->for($stable->fixture->source->organization)->create(['name' => 'Unconfigured feed']);
    $foreign = DataSource::factory()->for(createTestOrganization(User::factory()->create()))->create();
    transactionPanelActor($stable->fixture->source, $owner);
    $action = TestAction::make('registerIdentity')->table($unconfigured);
    $table = Livewire::test(ListDataSources::class)->assertSee('Transaction identity')->assertSee('Stable external identity')
        ->assertSee('Row identity')->assertSee('Not configured')->assertCountTableRecords(3)
        ->assertActionVisible($action)->assertActionHidden(TestAction::make('registerIdentity')->table($stable->fixture->source));
    foreach (['stable_external' => $stable->fixture->source, 'row_only' => $row->fixture->source, 'unconfigured' => $unconfigured] as $mode => $expected) {
        $table->set('tableFilters.transaction_identity.value', $mode)->assertCountTableRecords(1)->assertSee($expected->name);
    }
    $table->callAction($action, data: ['mode' => 'row_only', 'confirm' => true])->assertHasNoActionErrors()
        ->assertCountTableRecords(0);
    expect(TransactionSourceContract::query()->where('data_source_id', $unconfigured->id)->sole()->identity_mode->value)->toBe('row_only');
    $this->get('/app/'.$stable->fixture->source->organization_id.'/data-sources/'.$foreign->id)->assertNotFound();
    $another = DataSource::factory()->for($stable->fixture->source->organization)->create();
    transactionPanelActor($stable->fixture->source, transactionMember($stable->fixture->source, OrganizationRole::Analyst));
    Livewire::test(ListDataSources::class)->assertActionHidden(TestAction::make('registerIdentity')->table($another));
});

it('denies registration at the Livewire boundary to readers and for archived sources', function (): void {
    $owner = User::factory()->create();
    $source = DataSource::factory()->for(createTestOrganization($owner))->create();
    foreach ([OrganizationRole::Analyst, OrganizationRole::Viewer] as $role) {
        transactionPanelActor($source, transactionMember($source, $role));
        Livewire::test(ViewDataSource::class, ['record' => $source->id])
            ->call('mountAction', 'registerIdentity', registerStableIdentity())
            ->call('callMountedAction')->assertSee('Identity contract missing');
    }
    app(TenantContext::class)->runForMember($owner, $source->organization_id, fn () => app(ManageDataSources::class)->archive($owner, $source->id));
    transactionPanelActor($source, $owner);
    Livewire::test(ViewDataSource::class, ['record' => $source->id])->call('mountAction', 'registerIdentity')->call('callMountedAction');
    expect(TransactionSourceContract::count())->toBe(0);
});

it('binds stable admission to the displayed Prepared import and exact validation with explicit assurance', function (): void {
    $fixture = NormalizationFixture::create();
    $source = $fixture->fixture->source;
    $owner = $fixture->fixture->actor;
    $batch = $fixture->fixture->prepare('approved');
    $other = $fixture->prepare("2026-12-01,25.00,USD,0002,,,,,,,C\n", bindings: [
        'transaction_date' => 1, 'amount' => 2, 'currency' => 3, 'external_id' => 4,
    ]);
    foreach ([OrganizationRole::Analyst, OrganizationRole::Viewer] as $role) {
        transactionPanelActor($source, transactionMember($source, $role));
        Livewire::test(ViewImport::class, ['record' => $batch->id])->call('mountAction', 'normalize', ['assure' => true])->call('callMountedAction');
    }
    expect(NormalizationExecution::count())->toBe(0);

    transactionPanelActor($source, $owner);
    $first = Livewire::test(ViewImport::class, ['record' => $batch->id])->mountAction('normalize')
        ->assertSet('mountedActions.0.data.assure', false)
        ->assertMountedActionModalSee('Start normalization')->assertMountedActionModalSee('New transactions')
        ->assertMountedActionModalSee('Normalization cannot be cancelled after it starts.')
        ->callMountedAction()->assertHasActionErrors(['assure']);
    $second = Livewire::test(ViewImport::class, ['record' => $batch->id])->mountAction('normalize');
    $first->setActionData(['assure' => true])->callMountedAction()->assertHasNoActionErrors();
    $second->setActionData(['assure' => true])->callMountedAction();
    Livewire::test(ViewImport::class, ['record' => $other->id])->mountAction('normalize')
        ->assertMountedActionModalSee('Transaction reference unmapped');
    Livewire::test(ViewImport::class, ['record' => $other->id])
        ->callAction('normalize', data: ['assure' => true], arguments: [
            'batchId' => $batch->id, 'sourceId' => 99999, 'validationId' => $batch->current_validation_id,
        ])->assertHasNoActionErrors();
    $execution = NormalizationExecution::query()->where('import_batch_id', $batch->id)->sole();
    expect($execution->import_validation_id)->toBe($batch->current_validation_id)
        ->and($execution->mapping_attested_by_user_id)->toBe($owner->id)
        ->and(Execution::auditCount('requested', $execution->id))->toBe(1)
        ->and(NormalizationExecution::query()->where('import_batch_id', $other->id)->sole()->import_validation_id)->toBe($other->current_validation_id)
        ->and($batch->refresh()->status)->toBe(ImportBatchStatus::Prepared);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->assertActionHidden('normalize')->assertSee('Waiting for worker or delivery');
});

it('allows analysts to start row identity and retry a failed archived run, and denies revoked or stale actions', function (): void {
    $fixture = NormalizationFixture::create(false);
    $source = $fixture->fixture->source;
    $owner = $fixture->fixture->actor;
    $batch = $fixture->fixture->prepare('row-head', stable: false);
    $follower = $fixture->fixture->prepare('row-follower', stable: false);
    $analyst = transactionMember($source, OrganizationRole::Analyst);
    $viewer = transactionMember($source, OrganizationRole::Viewer);
    $revoked = transactionMember($source, OrganizationRole::Analyst);

    transactionPanelActor($source, $viewer);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->call('mountAction', 'normalize')->call('callMountedAction');
    expect(NormalizationExecution::count())->toBe(0);
    $path = transactionPanelActor($source, $analyst);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->mountAction('normalize')
        ->assertMountedActionModalSee('Each distinct published source row')
        ->assertMountedActionModalDontSee('A previously unseen trusted External ID');
    foreach ([$batch, $follower] as $input) {
        Livewire::test(ViewImport::class, ['record' => $input->id])->assertActionVisible('normalize')
            ->call('mountAction', 'normalize')->call('callMountedAction')->assertHasNoErrors();
    }
    $head = NormalizationExecution::query()->where('import_batch_id', $batch->id)->sole();
    $next = NormalizationExecution::query()->where('import_batch_id', $follower->id)->sole();
    app(TenantContext::class)->runForOrganization($batch->organization_id, function () use ($batch, $head): void {
        $lifecycle = app(NormalizationLifecycle::class);
        $claim = $lifecycle->claim($batch->organization_id, $head->id, 1);
        $lifecycle->fail($claim, NormalizationFailure::PreparedContract);
    });
    app(TenantContext::class)->runForMember($owner, $source->organization_id, fn () => app(ManageDataSources::class)->archive($owner, $source->id));
    $this->get($path.'/normalization-runs/'.$next->id)->assertOk()->assertSee('The earlier run has failed')->assertSee('Refresh status')->assertSee('data-processing-state="retry"', false)
        ->assertDontSee('wire:poll.5s.visible', false);
    $this->get($path.'/normalization-runs/'.$head->id)->assertOk()->assertDontSee('wire:poll.5s.visible', false)
        ->assertDontSee('Refresh status')->assertDontSee('data-processing-state=', false);

    transactionPanelActor($source, $viewer);
    Livewire::test(ViewNormalizationRun::class, ['record' => $head->id])->call('mountAction', 'retryNormalization')->call('callMountedAction');
    expect($head->refresh()->status)->toBe(NormalizationStatus::Failed);

    transactionPanelActor($source, $revoked);
    $mounted = Livewire::test(ViewNormalizationRun::class, ['record' => $head->id])->mountAction('retryNormalization');
    $source->organization->memberships()->where('user_id', $revoked->id)->delete();
    $mounted->call('callMountedAction')->assertForbidden();
    expect($head->refresh()->status)->toBe(NormalizationStatus::Failed);

    transactionPanelActor($source, $analyst);
    $stale = Livewire::test(ViewNormalizationRun::class, ['record' => $head->id])->mountAction('retryNormalization');
    Livewire::test(ViewNormalizationRun::class, ['record' => $head->id])->callAction('retryNormalization')->assertHasNoActionErrors();
    $stale->call('callMountedAction');
    expect($head->refresh()->status)->toBe(NormalizationStatus::Pending)
        ->and($head->work_revision)->toBe(2)
        ->and(Execution::auditCount('retried', $head->id))->toBe(1);
});

it('does not disclose provisionally committed facts, holds or outcome breakdown before publication', function (): void {
    $fixture = NormalizationFixture::create();
    $source = $fixture->fixture->source;
    $actor = $fixture->fixture->actor;
    $first = $fixture->prepare("2026-12-04,1.00,USD,hidden-key,visible-ref,,,,-0.01,,C\n");
    $run = Execution::start($first, $actor, true);
    $tenant = app(TenantContext::class);
    $commit = app(CommitNormalization::class);
    $claim = $tenant->runForOrganization($source->organization_id, function () use ($first, $run, $commit) {
        $claim = app(NormalizationLifecycle::class)->claim($first->organization_id, $run->id, 1);

        return $commit->page($claim, app(PreparedImportQuery::class)->normalizationPage($claim), hrtime(true) + 10_000_000_000);
    });
    $id = DB::table('financial_transactions')->sole()->id;
    $path = transactionPanelActor($source, $actor);
    $this->get($path.'/transactions/'.$id)->assertNotFound();
    $this->get($path.'/transactions')->assertOk()->assertSee('No published transactions found');
    $this->get($path.'/normalization-runs/'.$run->id)->assertOk()->assertSee('1 of 1 verified rows processed')
        ->assertSee('All rows are processed. Publication is still pending.')->assertDontSee('Published results')->assertDontSee('hidden-key')
        ->assertSee('data-processing-state="active"', false)->assertDontSee('Refresh status');
    $tenant->runForOrganization($source->organization_id, fn () => $commit->publish($claim));

    $later = $fixture->prepare("2026-12-04,2.00,USD,hidden-key,,,,,,,C\n2026-12-04,3.00,USD,new-hidden-key,,,,,,,C\n");
    $other = Execution::start($later, $actor, true);
    $tenant->runForOrganization($source->organization_id, function () use ($later, $other, $commit): void {
        $claim = app(NormalizationLifecycle::class)->claim($later->organization_id, $other->id, 1);
        $commit->page($claim, app(PreparedImportQuery::class)->normalizationPage($claim), hrtime(true) + 10_000_000_000);
    });
    $this->get($path.'/transactions/'.$id)->assertOk()->assertSee('Eligible')->assertDontSee('Published conflict hold');
    $this->get($path.'/normalization-runs/'.$other->id)->assertOk()->assertDontSee('Published issues')->assertDontSee('new-hidden-key');
});

it('projects distinct overlapping transactions and issues with exact money and authorized evidence disclosure', function (): void {
    $fixture = NormalizationFixture::create();
    $source = $fixture->fixture->source;
    $owner = $fixture->fixture->actor;
    $first = $fixture->prepare("2026-12-04,90071992547409.93,USD,restricted-external,ref-a,settle,restricted-description,,-0.01,0,C\n2026-12-04,15,JPY,other-key,,,,,,,C\n");
    $initial = Execution::start($first, $owner, true);
    Execution::deliver($first->organization_id, $initial->id);
    $later = $fixture->prepare("2026-12-04,90071992547409.93,USD,restricted-external,ref-b,settle,,,,,C\n2026-12-04,16,JPY,other-key,,,,,,,C\n2026-12-04,1.001,USD,other-rejected,,,,,,,C\n");
    $overlap = Execution::start($later, $owner, true);
    Execution::deliver($later->organization_id, $overlap->id);
    $rejected = $fixture->prepare("2026-12-04,15.1,JPY,other-key,,,,,,,C\n");
    $entirelyRejected = Execution::start($rejected, $owner, true);
    Execution::deliver($rejected->organization_id, $entirelyRejected->id);

    $tx = DB::table('financial_transactions')->where('stable_external_id', 'restricted-external')->sole();
    $held = DB::table('financial_transactions')->where('stable_external_id', 'other-key')->sole();
    $analyst = transactionMember($source, OrganizationRole::Analyst);
    $viewer = transactionMember($source, OrganizationRole::Viewer);

    $path = transactionPanelActor($source, $owner);
    $this->get($path.'/transactions/'.$tx->id)->assertOk()->assertSee('90071992547409.93 USD')->assertSee('-0.01 USD')
        ->assertSee('0.00 USD')->assertSee('Ambiguous')->assertSee('restricted-external')->assertSee('restricted-description')
        ->assertSee('Inspect original evidence');
    $this->get($path.'/transactions/'.$held->id)->assertOk()->assertSee('15 JPY')
        ->assertSee('Published conflict hold')->assertSee('Published trusted-key rejection hold');
    $this->get($path.'/normalization-runs/'.$entirelyRejected->id)->assertOk()->assertSee('Completed with issues')
        ->assertSee('Primary amount exceeds supported precision')->assertDontSee('15.1');

    transactionPanelActor($source, $analyst);
    Livewire::test(ListTransactions::class)->set('tableFilters.import.id', (string) $later->id)
        ->assertSee('90071992547409.93')->assertCountTableRecords(1);
    Livewire::test(ListTransactions::class)->set('tableFilters.import.id', (string) $rejected->id)->assertCountTableRecords(0);
    $this->get($path.'/normalization-runs/'.$overlap->id)->assertOk()->assertSee('Primary amount differs')
        ->assertSee('Primary amount exceeds supported precision')->assertDontSee('1.001')->assertDontSee('other-rejected');
    Livewire::test(ViewTransaction::class, ['record' => $tx->id])->call('$refresh')
        ->assertSee('settle')->assertDontSee('restricted-external')->assertDontSee('restricted-description')->assertDontSee('Inspect original evidence');
    $this->get($path.'/import-batches/'.$first->id.'/original')->assertForbidden();

    transactionPanelActor($source, $viewer);
    $this->get($path.'/normalization-runs/'.$overlap->id.'?issues=invalid')->assertOk()->assertSee('Published results')
        ->assertDontSee('Published issues')->assertDontSee('Primary amount differs');
    $this->get($path.'/transactions/'.$held->id)->assertOk()->assertSee('Published conflict hold');
    expect(fn () => app(TenantContext::class)->runForMember($viewer, $source->organization_id,
        fn () => app(CustomerObservationHistory::class)->issues($viewer, $overlap->id)))->toThrow(AuthorizationException::class);
});

it('uses bounded lineage and catalog pages and hides foreign records from URLs and filters', function (): void {
    $fixture = NormalizationFixture::create();
    $actor = $fixture->fixture->actor;
    $source = $fixture->fixture->source;
    $rows = '';
    for ($i = 1; $i <= 17; $i++) {
        $rows .= "2026-12-04,1.000,KWD,key-$i,,,,,,,C\n";
    }
    $batch = $fixture->prepare($rows);
    $run = Execution::start($batch, $actor, true);
    Execution::deliver($source->organization_id, $run->id);
    $tx = DB::table('financial_transactions')->where('stable_external_id', 'key-1')->sole();
    // Distinct immutable imports with one compatible observation each.
    for ($i = 0; $i < 16; $i++) {
        $next = $fixture->prepare("2026-12-04,1.000,KWD,key-1,ref-$i,,,,,,C\n");
        $extra = Execution::start($next, $actor, true);
        Execution::deliver($source->organization_id, $extra->id);
    }

    $path = transactionPanelActor($source, $actor);
    $first = $this->get($path.'/transactions/'.$tx->id)->assertOk()->assertSee('1.000 KWD')->assertSee('Next');
    preg_match('/href="([^"]+\?lineage=[^"]+)"/', $first->getContent(), $links);
    $this->get(html_entity_decode($links[1]))->assertOk()->assertSee('Previous')->assertDontSee('>Next<', false);
    $list = Livewire::test(ListTransactions::class);
    $records = $list->instance()->getTableRecords();
    expect($records->count())->toBe(15)->and($records->nextCursor())->not->toBeNull();
    $list->call('setPage', $records->nextCursor()->encode(), 'page');
    expect($list->instance()->getTableRecords()->count())->toBe(2);

    $foreign = NormalizationFixture::create(false);
    $foreignBatch = $foreign->fixture->prepare('foreign', stable: false);
    $foreignRun = Execution::start($foreignBatch, $foreign->fixture->actor);
    Execution::deliver($foreignBatch->organization_id, $foreignRun->id);
    $foreignTx = DB::table('financial_transactions')->where('organization_id', $foreignBatch->organization_id)->sole();
    $this->get($path.'/transactions/'.$foreignTx->id)->assertNotFound();
    $this->get($path.'/normalization-runs/'.$foreignRun->id)->assertNotFound();
    Livewire::test(ListTransactions::class)->set('tableFilters.import.id', (string) $foreignBatch->id)->assertCountTableRecords(0);

    $platform = User::factory()->create(['is_platform_admin' => true]);
    $this->actingAs($platform)->get($path.'/transactions')->assertNotFound();
});

it('keeps scale, zero and signed minor units exact in the list and primary detail adapter', function (string $minor, int $scale, string $expected): void {
    expect(TransactionDisplay::exact($minor, $scale))->toBe($expected);
})->with([
    ['100', 0, '100'], ['9007199254740993', 2, '90071992547409.93'], ['9223372036854775807', 3, '9223372036854775.807'],
    ['-1', 3, '-0.001'], ['0', 2, '0.00'], ['0', 0, '0'],
]);

it('renders stored zero directions and filters the catalog by exact financial facts and eligibility', function (): void {
    $fixture = NormalizationFixture::create();
    $source = $fixture->fixture->source;
    $owner = $fixture->fixture->actor;
    $batch = $fixture->prepare("2026-12-03,0,JPY,zero-known,known-zero,,,,,,D\n"
        ."2026-12-04,0.000,KWD,,unknown-zero,,,,,,\n"
        ."2026-12-05,1.230,KWD,eligible,eligible-ref,,,,,,C\n");
    $run = Execution::start($batch, $owner, true);
    Execution::deliver($source->organization_id, $run->id);
    $path = transactionPanelActor($source, $owner);
    $known = DB::table('financial_transactions')->where('stable_external_id', 'zero-known')->sole();
    $unknown = DB::table('financial_transactions')->whereNull('stable_external_id')->sole();
    $this->get($path.'/transactions/'.$known->id)->assertOk()->assertSee('0 JPY')->assertSee('Debit')->assertSee('Zero primary amount');
    $this->get($path.'/transactions/'.$unknown->id)->assertOk()->assertSee('0.000 KWD')->assertSee('Unknown')
        ->assertSee('Uses row identity')->assertSee('Zero primary amount')->assertSee('Missing');

    Livewire::test(ListTransactions::class)->set('tableFilters.currency.code', 'kwd')
        ->set('tableFilters.civil_date.from', '2026-12-04')
        ->set('tableFilters.eligibility.value', 'yes')
        ->assertSee('eligible-ref')->assertCountTableRecords(1);
    Livewire::test(ListTransactions::class)->set('tableFilters.direction.value', 'unknown')
        ->set('tableFilters.identity.value', 'row_only')->assertSee('unknown-zero')->assertCountTableRecords(1);
    $this->get($path.'/normalization-runs/'.$run->id)->assertOk()->assertSee('Accepted row-identity fallbacks');
});

it('polls normalization through queue and retry without manual refresh and stops after publication', function (): void {
    $fixture = NormalizationFixture::create(false);
    $actor = $fixture->fixture->actor;
    $batch = $fixture->fixture->prepare('normalization-state', stable: false);
    $execution = Execution::start($batch, $actor);
    $path = transactionPanelActor($fixture->fixture->source, $actor).'/normalization-runs/'.$execution->id;

    $this->get($path)->assertOk()->assertSee('data-processing-state="queued"', false)
        ->assertSee('wire:poll.5s.visible', false)->assertDontSee('Refresh status');
    app(TenantContext::class)->runForOrganization($batch->organization_id, function () use ($batch, $execution): void {
        $lifecycle = app(NormalizationLifecycle::class);
        $lifecycle->fail($lifecycle->claim($batch->organization_id, $execution->id, 1), null);
    });
    $this->get($path)->assertOk()->assertSee('Waiting for retry')->assertSee('data-processing-state="retry"', false)
        ->assertSee('wire:poll.5s.visible', false)->assertDontSee('Refresh status');
    Execution::makeDue($execution->id);
    Execution::deliver($batch->organization_id, $execution->id, Execution::execution($execution->id)->work_revision);
    $this->get($path)->assertOk()->assertSee('Published results')->assertDontSee('data-processing-state=', false)
        ->assertDontSee('wire:poll.5s.visible', false)->assertDontSee('Refresh status');
});
