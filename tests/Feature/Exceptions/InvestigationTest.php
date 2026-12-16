<?php

declare(strict_types=1);

use App\Filament\Customer\Exceptions\ViewExceptionCase;
use App\Filament\Customer\Reconciliation\Pages\ViewReconciliationFindings;
use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Exceptions\CaseQueries;
use App\Modules\Exceptions\ReviewAction;
use App\Modules\Exceptions\ReviewCases;
use App\Modules\Reconciliation\Actions\ApplyReconciliation;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Execution\ExecutionFailure;
use App\Modules\Reconciliation\Execution\ExecutionLifecycle;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Runs\RunRequest;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Exceptions\OrdersAndStripe;
use Tests\Fixtures\Reconciliation\ApplyFixture;
use Tests\Fixtures\Reconciliation\FinancialProcess;
use Tests\Fixtures\Reconciliation\RunExecutionFixture;
use Tests\Fixtures\Reconciliation\RunFixture;

afterEach(function (): void {
    // TestCase permits migrations only in the dedicated test database.
    if (Schema::hasTable('exception_cases')) {
        DB::statement('TRUNCATE exception_cases, exception_occurrences, exception_activities');
        DB::statement('TRUNCATE reconciliation_purposes CASCADE');
    }
});

function reviewUuid(): string
{
    return (string) Str::uuid();
}

function reviewMember(): int
{
    return app(TenantContext::class)->membership()->id;
}

function reviewPanel(RunFixture $fixture, ?User $actor = null): string
{
    test()->actingAs($actor ?? $fixture->actor);
    Filament::setCurrentPanel(Filament::getPanel('customer'));
    Filament::setTenant($fixture->left->fixture->source->organization);

    return '/app/'.$fixture->organizationId;
}

/** @return array<string,string> */
function reviewFinancialFingerprints(): array
{
    $fingerprints = [];
    foreach (['reconciliation_configurations', 'reconciliation_configuration_versions', 'reconciliation_runs',
        'reconciliation_run_executions', 'reconciliation_run_records', 'reconciliation_run_findings', 'reconciliation_matches',
        'reconciliation_match_participants', 'reconciliation_purposes', 'financial_transactions', 'normalization_executions',
        'transaction_observations', 'import_batches', 'import_rows', 'import_validations', 'import_parse_publications', 'audit_events'] as $table) {
        $filter = $table === 'audit_events' ? "WHERE action <> 'exception.activity'" : '';
        $fingerprints[$table] = DB::scalar("SELECT md5(coalesce(string_agg(to_jsonb(t)::text, ',' ORDER BY to_jsonb(t)::text), '')) FROM {$table} t {$filter}");
    }
    foreach (Storage::disk('ingestion')->allFiles() as $file) {
        $fingerprints['original:'.$file] = hash('sha256', Storage::disk('ingestion')->get($file));
    }

    return $fingerprints;
}

it('triages the first and repeat Orders and Stripe findings without changing financial or source evidence', function (): void {
    $orders = OrdersAndStripe::create();
    $fixture = $orders->fixture;
    $first = $orders->run();
    $repeat = $orders->run();
    $before = reviewFinancialFingerprints();
    [$left, $right] = [$orders->id('ORD002'), $orders->id('PAY002')];

    $review = $fixture->asMember(function () use ($fixture, $first, $repeat, $left, $right): array {
        $actor = $fixture->actor;
        $member = reviewMember();
        $cases = app(ReviewCases::class);
        $created = $cases->finding($actor, $member, reviewUuid(), $first->id, RunSide::Right, $right);
        $id = $created['case'];
        $firstOccurrence = $created['occurrence'];
        expect($cases->finding($actor, $member, reviewUuid(), $first->id, RunSide::Left, $left))->toBe($created)
            ->and($cases->finding($actor, $member, reviewUuid(), $repeat->id, RunSide::Left, $left))->toBe($created);
        $attached = $cases->finding($actor, $member, reviewUuid(), $repeat->id, RunSide::Left, $left, 1);
        expect($attached['version'])->toBe(2)->and($attached['occurrence'])->not->toBe($firstOccurrence);
        $cases->work($actor, $member, reviewUuid(), $id, 2, $firstOccurrence, ReviewAction::Assign, ['assignee' => $member]);
        $cases->work($actor, $member, reviewUuid(), $id, 3, $firstOccurrence, ReviewAction::Acknowledge);
        $cases->work($actor, $member, reviewUuid(), $id, 4, $firstOccurrence, ReviewAction::Classify, ['classification' => 'amount_difference']);
        $key = reviewUuid();
        $work = fn (string $text) => $cases->work($actor, $member, $key, $id, 5, $firstOccurrence, ReviewAction::Note, ['note' => $text]);
        expect($work('<b>Private discrepancy note</b>'))->toBe($work('<b>Private discrepancy note</b>'));
        expect(fn () => $work('changed intent'))->toThrow(HttpException::class, 'different submission');
        $resolved = $cases->work($actor, $member, reviewUuid(), $id, 6, $firstOccurrence, ReviewAction::Resolve,
            ['reason' => 'explained', 'explanation' => 'Verified outside reconciliation.']);
        $detail = app(CaseQueries::class)->detail($actor, $id, null);
        expect($resolved['version'])->toBe(7)
            ->and((string) $detail['finding']->delta_minor)->toBe('-500')
            ->and($detail['claims'])->toBe([])
            ->and($detail['case']->assignee_membership_id)->toBe($member);
        expect(fn () => $cases->work($actor, $member, reviewUuid(), $id, 7, $firstOccurrence, ReviewAction::Note, ['note' => 'closed']))->toThrow(HttpException::class);
        $new = $cases->work($actor, $member, reviewUuid(), $id, 7, $attached['occurrence'], ReviewAction::Reopen,
            ['reason' => 'reconsider', 'explanation' => 'Review the repeat run.']);
        expect($new['version'])->toBe(8)
            ->and(app(CaseQueries::class)->detail($actor, $id, null)['case']->assignee_membership_id)->toBeNull();

        return $created;
    });
    expect(reviewFinancialFingerprints())->toBe($before)
        ->and(DB::table('exception_cases')->count())->toBe(1)
        ->and(DB::table('exception_occurrences')->count())->toBe(2)
        ->and(DB::table('exception_activities')->count())->toBe(8)
        ->and(DB::table('audit_events')->where('action', AuditAction::ExceptionActivity->value)->count())->toBe(8)
        ->and(DB::table('audit_events')->whereRaw("metadata::text LIKE '%Private discrepancy note%'")->exists())->toBeFalse();
    $base = reviewPanel($fixture);
    $this->get($base.'/exceptions')->assertOk()->assertSee('Independent exports')->assertSee('Reported pair');
    $this->get($base.'/exceptions/'.$review['case'])->assertOk()->assertSee('Historical outcome')
        ->assertSee('Private discrepancy note')->assertDontSee('<b>Private discrepancy note</b>', false)
        ->assertSee('Current allocation')->assertSee('5.00');
});

it('keeps ongoing disputes and committed matches from an unpublished report visible', function (): void {
    $orders = OrdersAndStripe::create();
    $fixture = $orders->fixture;
    $run = ApplyFixture::evaluated($fixture);
    $claim = RunExecutionFixture::claim($fixture, RunExecutionFixture::reserve($run));
    $lifecycle = app(ExecutionLifecycle::class);
    $fixture->asMember(function () use ($fixture, $run, $claim, $lifecycle): void {
        app(ApplyReconciliation::class)->execute($fixture->actor, $run->id, $lifecycle->page($claim));
        app(ApplyReconciliation::class)->execute($fixture->actor, $run->id, $lifecycle->page($claim));
    });
    $lifecycle->finish($claim, ExecutionFailure::FinancialInvariant);
    $match = DB::table('reconciliation_matches')->where('left_transaction_id', $orders->id('ORD001'))->value('id');
    $first = $fixture->asMember(fn () => app(ReviewCases::class)->match($fixture->actor, reviewMember(), reviewUuid(), $match));
    $orders->dispute();
    $before = reviewFinancialFingerprints();
    $fixture->asMember(function () use ($fixture, $run, $match, $first, $orders): void {
        $actor = $fixture->actor;
        expect(app(FinancialResults::class)->report($actor, $run->id))->toBeNull();
        expect(fn () => app(ReviewCases::class)->finding($actor, reviewMember(), reviewUuid(), $run->id, RunSide::Left, $orders->id('ORD002')))
            ->toThrow(HttpException::class);
        $attached = app(ReviewCases::class)->match($actor, reviewMember(), reviewUuid(), $match, 1);
        expect($attached['case'])->toBe($first['case'])->and($attached['occurrence'])->not->toBe($first['occurrence']);
        app(ReviewCases::class)->work($actor, reviewMember(), reviewUuid(), $attached['case'], 2, $attached['occurrence'], ReviewAction::Acknowledge);
        $detail = app(CaseQueries::class)->detail($actor, $first['case'], $attached['occurrence']);
        expect($detail['currentStatus'])->toBe('disputed')
            ->and(array_values($detail['claims']))->toBe([$match, $match])
            ->and(json_decode($detail['selectedEvidence']->evidence, true)['right']['holds'])->toBe(['published_conflict']);
    });
    expect(reviewFinancialFingerprints())->toBe($before);
    $this->get(reviewPanel($fixture).'/exceptions/'.$first['case'])->assertOk()
        ->assertSee('Historical report unpublished')->assertSee('Later evidence disputed');
});

it('enforces access on routes, commands, assignment, rejoined members and scoped occurrence relationships', function (): void {
    // Create the primary fixture last so its originals survive the fixture disk reset.
    $other = OrdersAndStripe::create();
    $otherRun = $other->run();
    $orders = OrdersAndStripe::create();
    $fixture = $orders->fixture;
    $run = $orders->run();
    $case = $fixture->asMember(fn () => app(ReviewCases::class)->finding($fixture->actor, reviewMember(), reviewUuid(), $run->id, RunSide::Left, $orders->id('ORD002')));
    $foreign = $other->fixture->asMember(fn () => app(ReviewCases::class)->finding($other->fixture->actor, reviewMember(), reviewUuid(), $otherRun->id, RunSide::Left, $other->id('ORD002')));
    $organization = $fixture->left->fixture->source->organization;
    $analyst = User::factory()->create();
    $restricted = User::factory()->create();
    $member = addTestMember($organization, $analyst, OrganizationRole::Analyst);
    addTestMember($organization, $restricted, OrganizationRole::Viewer);
    addTestMember($other->fixture->left->fixture->source->organization, $analyst, OrganizationRole::Viewer);
    $key = reviewUuid();

    $batch = DB::table('import_batches')->where('organization_id', $fixture->organizationId)->orderBy('id')->value('id');
    $original = route('import-batches.original', ['organization' => $fixture->organizationId, 'batch' => $batch]);
    $this->get(reviewPanel($fixture, $restricted).'/exceptions')->assertForbidden();
    $this->get($original)->assertForbidden();
    $this->get(reviewPanel($fixture, $analyst).'/exceptions/'.$foreign['case'])->assertNotFound();
    $this->get($original)->assertForbidden();
    $this->get(reviewPanel($fixture, $analyst).'/exceptions/'.$case['case'].'?occurrence='.$foreign['occurrence'])->assertNotFound();
    $this->get(reviewPanel($other->fixture, $analyst).'/exceptions')->assertForbidden();
    $admin = User::factory()->create();
    addTestMember($organization, $admin, OrganizationRole::Admin);
    $this->get(reviewPanel($fixture, $admin).'/exceptions/'.$case['case'])->assertOk();
    $this->get($original)->assertOk();

    $fixture->asMember(function () use ($fixture, $case, $foreign, $member): void {
        expect(fn () => app(ReviewCases::class)->work($fixture->actor, reviewMember(), reviewUuid(), $case['case'], 1, $foreign['occurrence'], ReviewAction::Acknowledge))
            ->toThrow(RecordNotFoundException::class);
        expect(fn () => app(ReviewCases::class)->work($fixture->actor, reviewMember(), reviewUuid(), $case['case'], 1,
            $case['occurrence'], ReviewAction::Assign, ['assignee' => $member->id + 100000]))
            ->toThrow(ModelNotFoundException::class);
        app(ReviewCases::class)->work($fixture->actor, reviewMember(), reviewUuid(), $case['case'], 1, $case['occurrence'], ReviewAction::Assign, ['assignee' => $member->id]);
    });
    $command = fn () => app(TenantContext::class)->runForMember($analyst, $fixture->organizationId,
        fn () => app(ReviewCases::class)->work($analyst, $member->id, $key, $case['case'], 2, $case['occurrence'], ReviewAction::Note, ['note' => 'Private']));
    expect($command()['version'])->toBe(3);
    $member->update(['role' => OrganizationRole::Viewer]);
    expect($command)->toThrow(AuthorizationException::class);
    $member->delete();
    expect($command)->toThrow(AuthorizationException::class);
    addTestMember($organization, $analyst, OrganizationRole::Analyst);
    expect($command)->toThrow(AuthorizationException::class);
    $this->get(reviewPanel($fixture).'/exceptions')->assertOk()->assertSee('Needs reassignment');
    expect(fn () => DB::table('exception_occurrences')->where('id', $case['occurrence'])->update(['case_id' => $foreign['case']]))->toThrow(QueryException::class);
    expect(fn () => DB::table('exception_activities')->where('case_id', $case['case'])->delete())->toThrow(QueryException::class);
});

it('serializes competing starts, evidence attachment and versioned edits through PostgreSQL', function (): void {
    $orders = OrdersAndStripe::create();
    $fixture = $orders->fixture;
    $first = $orders->run();
    $second = $orders->run();
    $left = $orders->id('ORD002');
    $right = $orders->id('PAY002');
    $actor = $fixture->actor;
    $member = $fixture->asMember(fn () => reviewMember());
    $worker = function (string $name, string $mode, int $target, int $subject, ?int $version) use ($fixture, $actor, $member): Process {
        return new Process([PHP_BINARY, base_path('tests/Fixtures/Exceptions/process.php'), $name, $mode, (string) $actor->id,
            (string) $fixture->organizationId, (string) $member, (string) $target, (string) $subject, $version === null ? '-' : (string) $version],
            base_path(), timeout: 12);
    };
    $start = $worker('exception_start', 'finding', $first->id, $right, null);
    $attach = $worker('exception_attach', 'finding', $second->id, $right, 1);
    try {
        $firstResult = DB::transaction(function () use ($fixture, $actor, $member, $first, $left, $start): array {
            $result = $fixture->asMember(fn () => app(ReviewCases::class)->finding($actor, $member, reviewUuid(), $first->id, RunSide::Left, $left));
            FinancialProcess::waitForLock($start, 'exception_start', 'exception_cases');

            return $result;
        });
        expect(FinancialProcess::result($start))->toBe($firstResult);
        $secondResult = DB::transaction(function () use ($fixture, $actor, $member, $second, $left, $attach): array {
            $result = $fixture->asMember(fn () => app(ReviewCases::class)->finding($actor, $member, reviewUuid(), $second->id, RunSide::Left, $left, 1));
            FinancialProcess::waitForLock($attach, 'exception_attach', 'exception_cases');

            return $result;
        });
        expect(FinancialProcess::result($attach))->toBe($secondResult);
        $note = $worker('exception_note', 'note', $firstResult['case'], $firstResult['occurrence'], 2);
        DB::transaction(function () use ($fixture, $actor, $member, $firstResult, $note): void {
            $fixture->asMember(fn () => app(ReviewCases::class)->work($actor, $member, reviewUuid(), $firstResult['case'],
                2, $firstResult['occurrence'], ReviewAction::Note, ['note' => 'Winning edit']));
            FinancialProcess::waitForLock($note, 'exception_note', 'exception_cases');
        });
        expect(FinancialProcess::result($note))->toBe(['status' => 409])
            ->and(DB::table('exception_cases')->count())->toBe(1)
            ->and(DB::table('exception_occurrences')->count())->toBe(2)
            ->and(DB::table('exception_activities')->orderBy('version')->pluck('version')->all())->toBe([1, 2, 3]);
    } finally {
        $start->stop();
        $attach->stop();
        ($note ?? null)?->stop();
    }
});

it('submits the mounted Filament case actions and protects their intent from substitution', function (): void {
    $orders = OrdersAndStripe::create();
    $run = $orders->run();
    $path = reviewPanel($orders->fixture);
    $finding = $orders->id('ORD002');
    Livewire::withQueryParams(['finding' => $finding, 'side' => 'left'])
        ->test(ViewReconciliationFindings::class, ['record' => $run->id])
        ->assertSee('Start review')
        ->mountAction('investigate')->callMountedAction()->assertHasNoErrors();
    $case = DB::table('exception_cases')->sole();
    $this->get($path.'/exceptions/'.$case->id)->assertOk()->assertSee('Acknowledge');
    Livewire::test(ViewExceptionCase::class, ['record' => $case->id])
        ->mountAction('acknowledge')->fillForm(['intent' => 'substituted'])->callMountedAction()->assertStatus(403);
    expect(DB::table('exception_cases')->sole()->status)->toBe('open');
    Livewire::test(ViewExceptionCase::class, ['record' => $case->id])
        ->mountAction('acknowledge')->callMountedAction()->assertHasNoErrors();
    expect(DB::table('exception_cases')->sole()->status)->toBe('investigating');
    Livewire::test(ViewExceptionCase::class, ['record' => $case->id])
        ->mountAction('note')->fillForm(['note' => 'Escaped <script>review</script>'])->callMountedAction()->assertHasNoErrors();
    $this->get($path.'/exceptions/'.$case->id)->assertOk()->assertSee('Escaped <script>review</script>')
        ->assertDontSee('<script>review</script>', false);
});

it('allows a verified active decision as a review disposition and keeps record and match subjects separate', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $fixture->publish($fixture->left->prepare("2026-09-17,5,USD,L1,,,,,,,C\n"));
    $fixture->publish($fixture->right->prepare("2026-09-17,5,USD,R1,R,,,,,,C\n"));
    $first = ApplyFixture::completed($fixture, ApplyFixture::applied($fixture, ApplyFixture::evaluated($fixture)));
    $left = DB::table('financial_transactions')->where('stable_external_id', 'L1')->soleValue('id');
    $fixture->publish($fixture->left->prepare("2026-09-17,5,USD,L1,R,,,,,,C\n"));
    ApplyFixture::completed($fixture, ApplyFixture::applied($fixture, ApplyFixture::evaluated($fixture)));
    $match = DB::table('reconciliation_matches')->soleValue('id');
    $before = reviewFinancialFingerprints();

    $fixture->asMember(function () use ($fixture, $first, $left, $match): void {
        $cases = app(ReviewCases::class);
        $actor = $fixture->actor;
        $record = $cases->finding($actor, reviewMember(), reviewUuid(), $first->id, RunSide::Left, $left);
        $matchCase = $cases->match($actor, reviewMember(), reviewUuid(), $match);
        $cases->work($actor, reviewMember(), reviewUuid(), $record['case'], 1, $record['occurrence'], ReviewAction::Acknowledge);
        $resolve = fn (int $decision) => $cases->work($actor, reviewMember(), reviewUuid(), $record['case'], 2, $record['occurrence'],
            ReviewAction::Resolve, ['reason' => 'addressed', 'decision' => $decision, 'explanation' => 'The later run matched the transaction.']);
        expect(fn () => $resolve($match + 1))->toThrow(HttpException::class, 'does not currently cover');
        expect($resolve($match)['version'])->toBe(3);
        $detail = app(CaseQueries::class)->detail($actor, $record['case'], null);
        expect($detail['resolution']->checked_revision)->toBe(1)
            ->and($detail['resolution']->decision_id)->toBe($match)
            ->and($detail['finding']->outcome)->toBe('unmatched')
            ->and($detail['capturedClaims'])->toBe([])
            ->and($detail['claims'])->toBe([$left => $match])
            ->and($detail['related']->items()[0]->id)->toBe($matchCase['case']);
    });
    expect(reviewFinancialFingerprints())->toBe($before);
});

it('bounds populated case and activity pages and rejects unaudited transitions', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $csv = '';
    for ($i = 1; $i <= 27; $i++) {
        $csv .= "2026-09-17,5,USD,L{$i},K{$i},,,,,,C\n";
    }
    $fixture->publish($fixture->left->prepare($csv));
    $run = ApplyFixture::completed($fixture, ApplyFixture::applied($fixture, ApplyFixture::evaluated($fixture)));
    $case = $fixture->asMember(function () use ($fixture, $run): array {
        $cases = app(ReviewCases::class);
        $actor = $fixture->actor;
        $ids = DB::table('financial_transactions')->where('organization_id', $fixture->organizationId)->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            $cases->finding($actor, reviewMember(), reviewUuid(), $run->id, RunSide::Left, $id);
        }
        $first = $cases->finding($actor, reviewMember(), reviewUuid(), $run->id, RunSide::Left, $ids[0]);
        for ($v = 1; $v <= 27; $v++) {
            $cases->work($actor, reviewMember(), reviewUuid(), $first['case'], $v, $first['occurrence'], ReviewAction::Note, ['note' => "Note {$v}"]);
        }
        $detail = app(CaseQueries::class)->detail($actor, $first['case'], null);
        expect($detail['activities']->count())->toBe(25)->and($detail['activities']->hasMorePages())->toBeTrue();
        expect(fn () => DB::transaction(fn () => DB::table('exception_cases')->where('id', $first['case'])->update(['version' => 29])))
            ->toThrow(PDOException::class, 'requires audited activity');

        return $first;
    });
    $base = reviewPanel($fixture);
    $response = $this->get($base.'/exceptions/'.$case['case'])->assertOk();
    preg_match('/href="([^"]*activity_page=[^"]+)"/', $response->getContent(), $links);
    $this->get(html_entity_decode($links[1]))->assertOk()->assertSee('Note 1')->assertDontSee('Note 27');
    $this->get($base.'/exceptions')->assertOk()->assertSee('Next');
});

it('rechecks authority after a waiting organization lock and denies an unverified or platform-only actor', function (): void {
    $orders = OrdersAndStripe::create();
    $fixture = $orders->fixture;
    $run = $orders->run();
    $record = $fixture->asMember(fn () => app(ReviewCases::class)->finding($fixture->actor, reviewMember(), reviewUuid(), $run->id, RunSide::Left, $orders->id('ORD002')));
    $organization = $fixture->left->fixture->source->organization;
    $analyst = User::factory()->create();
    $member = addTestMember($organization, $analyst, OrganizationRole::Analyst);
    $unverified = User::factory()->unverified()->create();
    addTestMember($organization, $unverified, OrganizationRole::Admin);
    $platform = User::factory()->create(['is_platform_admin' => true]);

    foreach ([$unverified, $platform] as $user) {
        expect(fn () => app(TenantContext::class)->runForMember($user, $fixture->organizationId,
            fn () => app(CaseQueries::class)->cases($user)->first()))->toThrow(AuthorizationException::class);
    }
    $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/Exceptions/process.php'), 'exception_revocation', 'note',
        (string) $analyst->id, (string) $fixture->organizationId, (string) $member->id, (string) $record['case'], (string) $record['occurrence'], '1'],
        base_path(), timeout: 12);
    try {
        DB::transaction(function () use ($organization, $member, $worker): void {
            DB::table('organizations')->where('id', $organization->id)->lockForUpdate()->sole();
            FinancialProcess::waitForLock($worker, 'exception_revocation', 'organizations');
            $member->update(['role' => OrganizationRole::Viewer]);
        });
        expect(FinancialProcess::result($worker))->toBe(['status' => 403])
            ->and(DB::table('exception_activities')->count())->toBe(1);
    } finally {
        $worker->stop();
    }
});

it('retains populated exception history when a down migration is attempted', function (): void {
    $orders = OrdersAndStripe::create();
    $fixture = $orders->fixture;
    $run = $orders->run();
    $before = reviewFinancialFingerprints();
    $migration = require database_path('migrations/2026_12_16_002000_create_exception_investigation.php');
    DB::transaction($migration->down(...));
    DB::transaction($migration->up(...));
    expect(reviewFinancialFingerprints())->toBe($before);
    $fixture->asMember(fn () => app(ReviewCases::class)->finding($fixture->actor, reviewMember(), reviewUuid(), $run->id, RunSide::Left, $orders->id('ORD002')));
    expect(fn () => DB::transaction($migration->down(...)))->toThrow(QueryException::class, 'Preserve recorded exception history')
        ->and(DB::table('exception_cases')->count())->toBe(1)
        ->and(DB::table('exception_activities')->count())->toBe(1)
        ->and(reviewFinancialFingerprints())->toBe($before);
});

it('reuses a subject across policy versions, filters and out-of-order visits without merging purposes', function (): void {
    $orders = OrdersAndStripe::create();
    $fixture = $orders->fixture;
    $older = $orders->run();
    $updated = $fixture->asMember(fn () => app(ManageConfigurations::class)->publishAndActivate(
        $fixture->actor, $fixture->configurationId, new MatchingPolicy(8, 1),
    ));
    $filtered = $fixture->admit($fixture->request(currency: 'USD'));
    $newer = ApplyFixture::completed($fixture, ApplyFixture::applied($fixture, ApplyFixture::evaluated($fixture, $filtered)));
    $purpose = ReconciliationPurpose::ProviderSettlement;
    $other = $fixture->asMember(function () use ($fixture, $purpose): int {
        $manager = app(ManageConfigurations::class);
        $config = $manager->createDraft($fixture->actor, 'Settlement comparison', $purpose,
            $fixture->left->fixture->source->id, $purpose->leftRole(), $fixture->right->fixture->source->id, $purpose->rightRole(), true);
        $manager->publishAndActivate($fixture->actor, $config, new MatchingPolicy(8));

        return $config;
    });
    $otherRun = $fixture->admit(new RunRequest($other, '2026-09-17', '2026-09-19',
        '2026-09-17', '2026-09-19', null, reviewUuid()));
    $settlement = ApplyFixture::completed($fixture, ApplyFixture::applied($fixture, ApplyFixture::evaluated($fixture, $otherRun)));
    $fixture->asMember(function () use ($fixture, $orders, $older, $newer, $updated, $settlement): void {
        $cases = app(ReviewCases::class);
        $actor = $fixture->actor;
        $payment = $orders->id('ORD002');
        $created = $cases->finding($actor, reviewMember(), reviewUuid(), $newer->id, RunSide::Left, $payment);
        $attached = $cases->finding($actor, reviewMember(), reviewUuid(), $older->id, RunSide::Left, $payment, 1);
        $distinct = $cases->finding($actor, reviewMember(), reviewUuid(), $settlement->id, RunSide::Left, $payment);
        $detail = app(CaseQueries::class)->detail($actor, $created['case'], null);
        expect($newer->configurationVersionId)->toBe($updated->id)
            ->and($attached['case'])->toBe($created['case'])
            ->and($detail['selectedEvidence']->id)->toBe($created['occurrence'])
            ->and($distinct['case'])->not->toBe($created['case'])
            ->and($detail['related']->items())->toBe([]);
    });
});
