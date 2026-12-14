<?php

declare(strict_types=1);

use App\Filament\Customer\Reconciliation\Forms;
use App\Filament\Customer\Reconciliation\Pages\ListReconciliationConfigurations;
use App\Filament\Customer\Reconciliation\Pages\ListReconciliationMatches;
use App\Filament\Customer\Reconciliation\Pages\ListReconciliationRuns;
use App\Filament\Customer\Reconciliation\Pages\ViewReconciliationConfiguration;
use App\Filament\Customer\Reconciliation\Pages\ViewReconciliationRun;
use App\Models\User;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Reconciliation\Actions\ApplyReconciliation;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Execution\ExecutionFailure;
use App\Modules\Reconciliation\Execution\ExecutionLifecycle;
use App\Modules\Reconciliation\Execution\ExecutionState;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Queries\ReconciliationDecision;
use App\Modules\Reconciliation\Queries\ReconciliationReport;
use App\Modules\Reconciliation\Queries\Runs;
use App\Modules\Reconciliation\Runs\RunRequest;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Transactions\Money\CurrencyCatalog;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Fixtures\Reconciliation\ApplyFixture;
use Tests\Fixtures\Reconciliation\RunExecutionFixture as Execution;
use Tests\Fixtures\Reconciliation\RunFixture;

function reconciliationPanel(RunFixture $fixture, ?User $actor = null): string
{
    test()->actingAs($actor ?? $fixture->actor);
    Filament::setCurrentPanel(Filament::getPanel('customer'));
    Filament::setTenant($fixture->left->fixture->source->organization);

    return '/app/'.$fixture->organizationId;
}

afterEach(function (): void {
    if (Schema::hasTable('reconciliation_run_executions')) {
        DB::statement('TRUNCATE reconciliation_purposes CASCADE');
    }
});

it('lists scoped resources and publishes immutable policies through the customer actions', function (): void {
    $fixture = RunFixture::create();
    $path = reconciliationPanel($fixture);
    $this->get($path.'/reconciliation-configurations')->assertOk()->assertSee('Independent exports');
    $this->get($path.'/reconciliation-runs')->assertOk();
    $this->get($path.'/reconciliation-matches')->assertOk();
    $input = ['name' => 'Provider bank', 'purpose' => 'provider_settlement',
        'left_source' => $fixture->left->fixture->source->id, 'right_source' => $fixture->right->fixture->source->id,
        'independent_confirmation' => true];
    Livewire::test(ListReconciliationConfigurations::class)->callAction('create_configuration', data: $input)->assertHasNoActionErrors();
    $created = DB::table('reconciliation_configurations')->where('name', 'Provider bank')->sole();
    expect($created->status)->toBe('draft');
    $page = ['record' => $created->id];
    Livewire::test(ViewReconciliationConfiguration::class, $page)->callAction('publish',
        data: ['direction_pairs' => ['credit_debit'], 'max_forward_days' => 3])->assertHasNoActionErrors();
    $this->get($path.'/reconciliation-configurations/'.$created->id)->assertOk()->assertSee('Current version');
    $admin = User::factory()->create();
    addTestMember($fixture->left->fixture->source->organization, $admin, OrganizationRole::Admin);
    reconciliationPanel($fixture, $admin);
    Livewire::test(ViewReconciliationConfiguration::class, $page)->callAction('publish',
        data: ['direction_pairs' => ['credit_credit'], 'max_forward_days' => 0])->assertHasNoActionErrors();
    expect(DB::table('reconciliation_configuration_versions')->where('configuration_id', $created->id)->orderBy('version_number')
        ->pluck('max_forward_days')->all())->toBe([3, 0]);
    Livewire::test(ViewReconciliationConfiguration::class, $page)->callAction('archive')->assertHasNoActionErrors();
    Livewire::test(ViewReconciliationConfiguration::class, $page)->assertActionHidden('start')->assertActionVisible('reactivate');
    Livewire::test(ViewReconciliationConfiguration::class, $page)->callAction('reactivate')->assertHasNoActionErrors();
    foreach ([OrganizationRole::Analyst, OrganizationRole::Viewer] as $role) {
        $other = User::factory()->create();
        addTestMember($fixture->left->fixture->source->organization, $other, $role);
        reconciliationPanel($fixture, $other);
        Livewire::test(ListReconciliationConfigurations::class)->assertActionHidden('create_configuration');
        Livewire::test(ViewReconciliationConfiguration::class, $page)->assertActionHidden('publish');
    }
});

it('keeps the mounted admission intent stable, gates progress and reads only the sealed report', function (): void {
    $fixture = ApplyFixture::pair(3);
    $base = reconciliationPanel($fixture);
    $view = Livewire::test(ViewReconciliationConfiguration::class, ['record' => $fixture->configurationId])->mountAction('start');
    $uuid = $view->get('mountedActions.0.data.request_uuid');
    expect($uuid)->toBeString()->not->toBeEmpty();
    $input = ['left_from' => '2026-09-17', 'left_through' => '2026-09-18', 'currency_code' => 'USD', 'independent' => false, 'request_uuid' => $uuid];
    $view->setActionData($input)->callMountedAction()->assertHasNoActionErrors();
    Livewire::test(ViewReconciliationConfiguration::class, ['record' => $fixture->configurationId])->callAction('start', data: $input)
        ->assertHasNoActionErrors();
    $run = DB::table('reconciliation_runs')->sole();
    expect($run->right_from)->toBe($run->left_from)->and($run->right_through)->toBe($run->left_through);
    $url = $base.'/reconciliation-runs/'.$run->id;
    $this->get($url)->assertOk()->assertSee('wire:poll.5s', false)->assertSee('Waiting for processing')->assertSee('Completed report unavailable')->assertSee('data-processing-state="queued"', false)->assertDontSee('Refresh status');
    $this->get($url.'/summary')->assertNotFound();
    $result = $fixture->asMember(fn () => app(Runs::class)->find($fixture->actor, $run->id));
    Execution::deliver(Execution::reserve($result));
    $this->get($url)->assertOk()->assertDontSee('wire:poll.5s', false)->assertSee('Accepted matches 3')->assertDontSee('Refresh status')->assertDontSee('data-processing-state=', false);
    $this->get($url.'/summary')->assertOk()->assertSee('Accepted match groups: 3')->assertSee('3 accepted participants')->assertSee('15.00 USD');
    $this->get($url.'/findings?outcome=unmatched')->assertOk()->assertSee('No findings match these filters');
    $this->get($url.'/findings?outcome=accepted')->assertOk()->assertSee('5.00 USD');
    $match = DB::table('reconciliation_matches')->first();
    $this->get($base.'/reconciliation-matches/'.$match->id)->assertOk()->assertSee('No current eligibility hold')->assertSee('View transaction and accepted evidence');
    $this->get($base.'/reconciliation-matches?run='.$run->id)->assertOk()->assertSee('5.00 USD');
});

it('keeps matches visible after failed Apply, and allows only the exact executor or an adopting administrator', function (): void {
    $fixture = ApplyFixture::pair(2);
    $run = ApplyFixture::evaluated($fixture);
    $claim = Execution::claim($fixture, Execution::reserve($run));
    $base = reconciliationPanel($fixture);
    $this->get($base.'/reconciliation-runs/'.$run->id)->assertOk()->assertSee('data-processing-state="active"', false)->assertDontSee('Refresh status');
    $lifecycle = app(ExecutionLifecycle::class);
    $fixture->asMember(function () use ($fixture, $run, $claim, $lifecycle): void {
        app(ApplyReconciliation::class)->execute($fixture->actor, $run->id, $lifecycle->page($claim));
        app(ApplyReconciliation::class)->execute($fixture->actor, $run->id, $lifecycle->page($claim));
    });
    $lifecycle->finish($claim, ExecutionFailure::FinancialInvariant);
    $base = reconciliationPanel($fixture);
    $url = $base.'/reconciliation-runs/'.$run->id;
    $this->get($url)->assertOk()->assertSee('2 accepted matches remain authoritative')->assertSee('Refresh status')->assertDontSee('wire:poll.5s', false)->assertDontSee('data-processing-state=', false);
    $this->get($url.'/summary')->assertNotFound();
    Livewire::test(ViewReconciliationRun::class, ['record' => $run->id])->assertActionVisible('retry_run')->assertActionHidden('cancel_run');
    $admin = User::factory()->create();
    addTestMember($fixture->left->fixture->source->organization, $admin, OrganizationRole::Admin);
    reconciliationPanel($fixture, $admin);
    Livewire::test(ViewReconciliationRun::class, ['record' => $run->id])->assertActionVisible('adopt_run')
        ->assertActionHidden('retry_run')->callAction('adopt_run')->assertHasNoActionErrors();
    expect(Execution::execution($run)->state)->toBe(ExecutionState::Pending)
        ->and(Execution::execution($run)->actor_user_id)->toBe($admin->id)
        ->and(DB::table('reconciliation_matches')->count())->toBe(2);
});

it('rejects foreign identifiers across direct routes and prevents viewer execution', function (): void {
    $fixture = ApplyFixture::pair();
    $foreign = ApplyFixture::pair();
    $run = ApplyFixture::evaluated($foreign);
    $run = ApplyFixture::completed($foreign, ApplyFixture::applied($foreign, $run));
    $match = DB::table('reconciliation_matches')->sole();
    $base = reconciliationPanel($fixture);
    foreach (['/reconciliation-configurations/'.$foreign->configurationId, '/reconciliation-runs/'.$run->id,
        '/reconciliation-runs/'.$run->id.'/findings', '/reconciliation-runs/'.$run->id.'/summary', '/reconciliation-matches/'.$match->id,
        '/reconciliation-matches?run='.$run->id] as $path) {
        $this->get($base.$path)->assertNotFound();
    }
    $viewer = User::factory()->create();
    addTestMember($fixture->left->fixture->source->organization, $viewer, OrganizationRole::Viewer);
    reconciliationPanel($fixture, $viewer);
    Livewire::test(ListReconciliationRuns::class)->assertActionHidden('start');
    Livewire::test(ListReconciliationMatches::class)->assertCountTableRecords(0);
    $this->get($base.'/reconciliation-runs')->assertOk();
});

it('rejects same-source and foreign selections and stale admission data through the forms', function (): void {
    $fixture = RunFixture::create();
    $foreign = RunFixture::create();
    reconciliationPanel($fixture);
    $left = $fixture->left->fixture->source->id;
    $fields = ['name' => 'Forged pair', 'purpose' => 'provider_settlement', 'left_source' => $left, 'independent_confirmation' => true];
    foreach ([$left, $foreign->right->fixture->source->id] as $right) {
        Livewire::test(ListReconciliationConfigurations::class)->callAction('create_configuration', data: $fields + ['right_source' => $right]);
    }
    expect(DB::table('reconciliation_configurations')->where('name', 'Forged pair')->count())->toBe(0);
    $form = ['left_from' => '2026-09-17', 'left_through' => '2026-09-18', 'independent' => false,
        'currency_code' => 'USD', 'request_uuid' => (string) Str::uuid()];
    $invalid = [
        ['configuration_id' => $foreign->configurationId] + $form,
        ['configuration_id' => $fixture->configurationId, 'left_through' => '2028-09-18'] + $form,
        ['configuration_id' => $fixture->configurationId, 'currency_code' => 'ZZZ'] + $form,
    ];
    foreach ($invalid as $data) {
        Livewire::test(ListReconciliationRuns::class)->callAction('start', data: $data);
    }
    expect(DB::table('reconciliation_runs')->count())->toBe(0);
});

it('declares retry wait, cancels eligible work, and rejects a Livewire modal after membership revocation', function (): void {
    $fixture = ApplyFixture::pair();
    $run = $fixture->admit();
    $base = reconciliationPanel($fixture);
    DB::table('reconciliation_run_executions')->where('run_id', $run->id)->update([
        'available_at' => DB::raw("clock_timestamp() + interval '30 seconds'"),
        'due_at' => DB::raw("clock_timestamp() + interval '30 seconds'"),
    ]);
    $this->get($base.'/reconciliation-runs/'.$run->id)->assertOk()->assertSee('Waiting to retry')->assertSee('wire:poll.5s', false)
        ->assertSee('data-processing-state="retry"', false)->assertDontSee('Refresh status');
    Livewire::test(ViewReconciliationRun::class, ['record' => $run->id])->callAction('cancel_run')->assertHasNoActionErrors();
    $this->get($base.'/reconciliation-runs/'.$run->id)->assertOk()->assertSee('Cancelled')->assertDontSee('wire:poll.5s', false)->assertDontSee('Refresh status');
    $analyst = User::factory()->create();
    $membership = addTestMember($fixture->left->fixture->source->organization, $analyst, OrganizationRole::Analyst);
    reconciliationPanel($fixture, $analyst);
    $admission = Livewire::test(ViewReconciliationConfiguration::class, ['record' => $fixture->configurationId])->mountAction('start');
    $membership->delete();
    $admission->callMountedAction()->assertStatus(403);
    $platform = User::factory()->create(['is_platform_admin' => true]);
    $this->actingAs($platform)->get($base.'/reconciliation-runs')->assertNotFound();
    expect(DB::table('reconciliation_matches')->count())->toBe(0);
});

it('keyset pages and filters sealed findings without exposing foreign finding identifiers', function (): void {
    $fixture = ApplyFixture::pair(27);
    $run = ApplyFixture::evaluated($fixture);
    $run = ApplyFixture::completed($fixture, ApplyFixture::applied($fixture, $run));
    $base = reconciliationPanel($fixture);
    $url = $base.'/reconciliation-runs/'.$run->id.'/findings?outcome=accepted&side=left';
    $first = $this->get($url)->assertOk()->assertSee('Next page');
    preg_match('/href="([^"]*finding_page=[^"]+)"/', $first->getContent(), $links);
    $next = html_entity_decode($links[1]);
    $this->get($next)->assertOk()->assertSee('Previous page')->assertDontSee('Next page');
    $finding = DB::table('reconciliation_run_findings')->where('run_id', $run->id)->where('side', 'left')->orderBy('position')->first();
    $this->get($url.'&finding='.$finding->transaction_id)->assertOk()->assertSee('Candidate samples')->assertSee('View counterpart transaction');
    $this->get(str_replace('side=left', 'side=right', $url).'&finding='.$finding->transaction_id)->assertNotFound();
});

it('presents the immutable Orders and Stripe accounting and links repeat findings to earlier decisions', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $fixture->left->fixture->source->update(['name' => 'Orders']);
    $fixture->right->fixture->source->update(['name' => 'Stripe']);
    $fixture->publish($fixture->left->prepare(<<<'CSV'
        2026-12-01,100.00,USD,ORD001,REF001,,,,,,C
        2026-12-01,200.00,USD,ORD002,REF002,,,,,,C
        2026-12-02,300.00,USD,ORD003,REF003,,,,,,C
        2026-12-02,400.00,USD,ORD004,REF004,,,,,,C
        2026-12-03,500.00,USD,ORD005,REF005,,,,,,C

        CSV));
    $fixture->publish($fixture->right->prepare(<<<'CSV'
        2026-12-01,100.00,USD,PAY001,REF001,,,,,,C
        2026-12-01,195.00,USD,PAY002,REF002,,,,,,C
        2026-12-02,300.00,USD,PAY003,REF003,,,,,,C
        2026-12-02,300.00,USD,PAY004,REF003,,,,,,C
        2026-12-03,600.00,USD,PAY005,REF006,,,,,,C
        2026-12-03,500.00,USD,PAY006,REF005,,,,,,C

        CSV));
    $base = reconciliationPanel($fixture);
    $result = app(FinancialResults::class);
    $getReport = function () use ($fixture, $result): ReconciliationReport {
        $request = new RunRequest($fixture->configurationId, '2026-12-01', '2026-12-03', '2026-12-01', '2026-12-03', null, (string) Str::uuid());
        $run = $fixture->admit($request);
        Execution::deliver(Execution::reserve($run));

        return $fixture->asMember(fn () => $result->report($fixture->actor, $run->id));
    };
    $first = $getReport();
    $matches = DB::table('reconciliation_matches')->orderBy('id')->get()->all();
    $claims = DB::table('reconciliation_match_participants')->orderBy('match_id')->orderBy('side')->get()->all();
    $repeat = $getReport();
    expect($first->run->acceptedCount)->toBe(2)->and($first->run->withheldCount)->toBe(0)
        ->and($repeat->run->acceptedCount)->toBe(0)->and($repeat->run->withheldCount)->toBe(0)
        ->and(DB::table('reconciliation_matches')->count())->toBe(2)
        ->and(DB::table('reconciliation_match_participants')->count())->toBe(4)
        ->and(DB::table('reconciliation_matches')->orderBy('id')->get()->all())->toEqual($matches)
        ->and(DB::table('reconciliation_match_participants')->orderBy('match_id')->orderBy('side')->get()->all())->toEqual($claims);
    foreach ($claims as $claim) {
        expect($claim->primary_minor)->toBe($claim->allocated_minor)
            ->and($claim->run_id)->toBe($first->run->id)
            ->and($claim->closed_revision)->toBeNull();
    }

    foreach ([$first, $repeat] as $report) {
        $unit = $report->comparison()['USD:2'];
        expect($unit['sides']['left'])->toMatchArray(['admitted' => 5, 'unresolved' => 3, 'unresolved_minor' => '90000', 'primary_minor' => '150000', 'discrepancies' => 1, 'signed_delta_minor' => '-500'])
            ->and($unit['sides']['right'])->toMatchArray(['admitted' => 6, 'unresolved' => 4, 'unresolved_minor' => '139500', 'primary_minor' => '199500', 'discrepancies' => 0])
            ->and($unit['outcomes']['ambiguous']['left']['records'])->toBe(1)
            ->and($unit['outcomes']['ambiguous']['right']['records'])->toBe(2)
            ->and($unit['outcomes']['unmatched']['left']['records'])->toBe(1)
            ->and($unit['outcomes']['unmatched']['right']['records'])->toBe(1)
            ->and($unit['outcomes'][$report === $first ? 'accepted' : 'already_reconciled']['left']['records'])->toBe(2)
            ->and($unit['outcomes'][$report === $first ? 'accepted' : 'already_reconciled']['right']['records'])->toBe(2)
            ->and($unit['outcomes'][$report === $first ? 'accepted' : 'already_reconciled']['left']['primary_minor'])->toBe('60000')
            ->and($unit['outcomes'][$report === $first ? 'accepted' : 'already_reconciled']['right']['primary_minor'])->toBe('60000');
        $this->get($base.'/reconciliation-runs/'.$report->run->id.'/summary')->assertOk()
            ->assertSee('2 of 5 records reconciled')->assertSee('2 of 6 records reconciled')->assertSee('-5.00 USD')
            ->assertSee('900.00 USD')->assertSee('1,395.00 USD')->assertDontSee('495.00 USD');
    }
    $findings = $base.'/reconciliation-runs/'.$first->run->id.'/findings';
    $this->get($findings.'?side=right')->assertOk()->assertSee('Stripe amount minus Orders amount')->assertSee('-5.00 USD');
    $ambiguousId = DB::table('reconciliation_run_findings')->where(['run_id' => $first->run->id, 'side' => 'left', 'outcome' => 'ambiguous'])->value('transaction_id');
    $this->get($findings.'?finding='.$ambiguousId)->assertOk()->assertSee('Known candidates for this record: 2')->assertSee('PAY003')->assertSee('PAY004');
    $run = $base.'/reconciliation-runs/'.$repeat->run->id;
    $this->get($run)->assertOk()->assertSee('This run found records reconciled by earlier decisions');
    $this->get($run.'/findings?outcome=already_reconciled')->assertOk()->assertSee('Earlier accepted match');
    $this->get($base.'/reconciliation-matches')->assertOk()->assertSee('REF001')->assertSee('REF005')->assertDontSee('REF002');

    $firstDecision = $fixture->asMember(fn () => $result->decisions($fixture->actor, $first->run->id)[0]);
    expect(ReconciliationDecision::evidenceStatus($firstDecision->leftCurrent, $firstDecision->rightCurrent))
        ->toBe('unavailable');
    $firstMatch = $base.'/reconciliation-matches/'.$firstDecision->id;
    $this->get($firstMatch)->assertOk()->assertSee('ORD001')->assertSee('PAY001');
    foreach ([OrganizationRole::Admin, OrganizationRole::Analyst, OrganizationRole::Viewer] as $role) {
        $reader = User::factory()->create();
        addTestMember($fixture->left->fixture->source->organization, $reader, $role);
        reconciliationPanel($fixture, $reader);
        $matchResponse = $this->get($firstMatch)->assertOk()->assertSee('REF001')->assertSee('No current dispute detected');
        $sourceResponse = $this->get($base.'/transactions')->assertOk()->assertSee('Source Transactions');
        if ($role === OrganizationRole::Admin) {
            $matchResponse->assertSee('ORD001')->assertSee('PAY001');
            $sourceResponse->assertSee('ORD001')->assertSee('PAY001');
        } else {
            $matchResponse->assertDontSee('ORD001')->assertDontSee('PAY001');
            $sourceResponse->assertDontSee('ORD001')->assertDontSee('PAY001');
        }
    }
});

it('keeps reporting presets valid and preserves deliberate independent reporting dates', function (): void {
    $fixture = RunFixture::create();
    reconciliationPanel($fixture);
    $path = 'mountedActions.0.data.';
    $form = Livewire::test(ViewReconciliationConfiguration::class, ['record' => $fixture->configurationId])->mountAction('start');
    $form->assertMountedActionModalSee($fixture->left->fixture->source->name.' start date')
        ->set($path.'period_preset', 'last_week')->assertSet($path.'left_from', now()->subDays(6)->toDateString())
        ->set($path.'period_preset', 'previous_month')->assertSet($path.'left_through', now()->startOfMonth()->subDay()->toDateString())
        ->set($path.'independent', true)->set($path.'right_from', '2026-12-02')->set($path.'right_through', '2026-12-01')
        ->assertMountedActionModalSee('Choose a valid inclusive date range of up to 366 calendar days.')
        ->set($path.'right_through', '2026-12-03')->callMountedAction()->assertHasNoActionErrors();
    expect(DB::table('reconciliation_runs')->sole()->right_from)->toBe('2026-12-02');
});

it('describes an empty source and empty run without a coverage denominator', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $fixture->right->fixture->source->update(['name' => 'Stripe']);
    $fixture->publish($fixture->left->prepare("2026-09-17,12.00,USD,ORDER-1,REF-1,,,,,,C\n"));
    $base = reconciliationPanel($fixture);
    $onlyOrders = $fixture->admit();
    Execution::deliver(Execution::reserve($onlyOrders));
    $url = $base.'/reconciliation-runs/'.$onlyOrders->id;
    foreach ([$url, $url.'/summary'] as $path) {
        $this->get($path)->assertOk()->assertSee('No Stripe transactions were included in this run')
            ->assertDontSee('0 of 0 records reconciled');
    }

    $empty = $fixture->admit($fixture->request(currency: 'JPY'));
    Execution::deliver(Execution::reserve($empty));
    $this->get($base.'/reconciliation-runs/'.$empty->id.'/summary')->assertOk()
        ->assertSee('No financial records fell within the selected periods')->assertDontSee('0 of 0 records reconciled');
});

it('preloads bounded eligible configurations and supported currencies while keeping search and the empty filter', function (): void {
    $fixture = RunFixture::create();
    $foreign = RunFixture::create();
    reconciliationPanel($fixture);
    $fixture->asMember(function () use ($fixture, $foreign): void {
        $manager = app(ManageConfigurations::class);
        $purpose = ReconciliationPurpose::OrderCollection;
        $organization = $fixture->left->fixture->source->organization;
        $ids = [];
        foreach (range(1, 30) as $index) {
            $source = DataSource::factory()->for($organization)->create(['classification' => 'other']);
            $id = $manager->createDraft($fixture->actor, sprintf('Retail %02d', $index), $purpose,
                $fixture->left->fixture->source->id, $purpose->leftRole(), $source->id, $purpose->rightRole(), true);
            $manager->publishAndActivate($fixture->actor, $id, new MatchingPolicy(8));
            $ids[$index] = $id;
            if ($index === 1) {
                app(ManageDataSources::class)->archive($fixture->actor, $source->id);
            } elseif ($index === 2) {
                $source->update(['classification' => 'bank_account']);
            }
        }

        $select = Forms::configuration(true);
        expect($select->isPreloaded())->toBeTrue()
            ->and($select->getOptions())->toHaveCount(25)->not->toHaveKeys([$ids[1], $ids[2], $foreign->configurationId]);
        expect($select->getSearchResults('Retail 30'))->toHaveKey($ids[30]);
        expect($select->getOptions())->not->toHaveKey($ids[30]);
        $form = Livewire::test(ListReconciliationRuns::class)->mountAction('start');
        $form->set('mountedActions.0.data.configuration_id', (string) $ids[30])->assertMountedActionModalSee('Retail 30');
    });
    $view = Livewire::test(ListReconciliationRuns::class)->mountAction('start');
    $view->assertMountedActionModalSee('All supported currencies');
    $currency = collect(Forms::admission(null))->first(
        fn ($field): bool => $field instanceof Select && $field->getName() === 'currency_code',
    );
    expect($currency->isPreloaded())->toBeTrue()
        ->and(array_keys($currency->getOptions()))->toBe(app(CurrencyCatalog::class)->supportedCodes());

    $uuid = $view->get('mountedActions.0.data.request_uuid');
    $view->setActionData(['configuration_id' => $fixture->configurationId, 'left_from' => '2026-09-17', 'left_through' => '2026-09-17',
        'independent' => false, 'currency_code' => null, 'request_uuid' => $uuid])->callMountedAction()->assertHasNoActionErrors();
    expect(DB::table('reconciliation_runs')->sole()->currency_code)->toBeNull();
});

it('shows reconciliation recovery when the recorded worker lease expires without changing execution state', function (): void {
    $fixture = RunFixture::create();
    $run = $fixture->admit();
    Execution::claim($fixture, Execution::reserve($run));
    Execution::lease($run, -2);
    $path = reconciliationPanel($fixture).'/reconciliation-runs/'.$run->id;

    $this->get($path)->assertOk()->assertSee('Waiting for worker recovery')->assertSee('data-processing-state="retry"', false)
        ->assertSee('wire:poll.5s', false)->assertDontSee('data-processing-state="active"', false)->assertDontSee('Refresh status');
    expect(Execution::execution($run)->state)->toBe(ExecutionState::Processing);
});
