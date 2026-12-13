<?php

declare(strict_types=1);

use App\Filament\Customer\Reconciliation\Pages\ListReconciliationConfigurations;
use App\Filament\Customer\Reconciliation\Pages\ListReconciliationMatches;
use App\Filament\Customer\Reconciliation\Pages\ListReconciliationRuns;
use App\Filament\Customer\Reconciliation\Pages\ViewReconciliationConfiguration;
use App\Filament\Customer\Reconciliation\Pages\ViewReconciliationRun;
use App\Models\User;
use App\Modules\Reconciliation\Actions\ApplyReconciliation;
use App\Modules\Reconciliation\Execution\ExecutionFailure;
use App\Modules\Reconciliation\Execution\ExecutionLifecycle;
use App\Modules\Reconciliation\Execution\ExecutionState;
use App\Modules\Reconciliation\Queries\Runs;
use App\Modules\Tenancy\Enums\OrganizationRole;
use Filament\Facades\Filament;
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
    $this->get($url)->assertOk()->assertSee('wire:poll.5s', false)->assertSee('Waiting for processing')->assertSee('Completed report unavailable');
    $this->get($url.'/summary')->assertNotFound();
    $result = $fixture->asMember(fn () => app(Runs::class)->find($fixture->actor, $run->id));
    Execution::deliver(Execution::reserve($result));
    $this->get($url)->assertOk()->assertDontSee('wire:poll.5s', false)->assertSee('Accepted matches 3');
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
    $lifecycle = app(ExecutionLifecycle::class);
    $fixture->asMember(function () use ($fixture, $run, $claim, $lifecycle): void {
        app(ApplyReconciliation::class)->execute($fixture->actor, $run->id, $lifecycle->page($claim));
        app(ApplyReconciliation::class)->execute($fixture->actor, $run->id, $lifecycle->page($claim));
    });
    $lifecycle->finish($claim, ExecutionFailure::FinancialInvariant);
    $base = reconciliationPanel($fixture);
    $url = $base.'/reconciliation-runs/'.$run->id;
    $this->get($url)->assertOk()->assertSee('2 accepted matches remain authoritative')->assertDontSee('wire:poll.5s', false);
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
    $this->get($base.'/reconciliation-runs/'.$run->id)->assertOk()->assertSee('Waiting to retry')->assertSee('wire:poll.5s', false);
    Livewire::test(ViewReconciliationRun::class, ['record' => $run->id])->callAction('cancel_run')->assertHasNoActionErrors();
    $this->get($base.'/reconciliation-runs/'.$run->id)->assertOk()->assertSee('Cancelled')->assertDontSee('wire:poll.5s', false);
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
