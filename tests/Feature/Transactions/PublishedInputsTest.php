<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Enums\EligibilityReason;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Jobs\NormalizePreparedImport;
use App\Modules\Transactions\Queries\PublishedInputs;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Transactions\ExecutionFixture as Execution;
use Tests\Fixtures\Transactions\NormalizationFixture as Fixture;

it('freezes two source cutoffs across a real concurrent publication and checks current holds separately', function (): void {
    Bus::fake([NormalizePreparedImport::class]);
    $left = Fixture::create();
    $right = Fixture::create(false, $left);
    $owner = $left->fixture->actor;
    $leftId = $left->fixture->source->id;
    $rightId = $right->fixture->source->id;
    $org = $left->fixture->source->organization_id;

    $base = $left->prepare("2026-09-17,90071992547409.93,USD,0001,base,,,,,,C\n2026-09-17,12.00,USD,0002,,,,,,,C\n2026-09-17,13.00,USD,0003,,,,,,,C\n");
    $independent = $right->prepare("2026-09-17,0,JPY,0001,,,,,,,\n", false);
    $replacement = $left->prepare("2026-09-17,90071992547409.93,USD,0001,alternate,,,,,,C\n2026-09-17,99.00,USD,0002,,,,,,,C\n2026-09-17,13.001,USD,0003,,,,,,,C\n2026-09-17,14.00,USD,0004,,,,,,,C\n");
    foreach ([[$base, true], [$independent, false]] as [$batch, $stable]) {
        $execution = Execution::start($batch, $owner, $stable);
        Execution::deliver($org, $execution->id);
    }
    $later = Execution::start($replacement, $owner, true);
    $inputs = app(PublishedInputs::class);
    $asOwner = fn (Closure $callback) => app(TenantContext::class)->runForMember($owner, $org, $callback);

    config(['database.connections.boundary_reader' => config('database.connections.pgsql')]);
    $writer = DB::connection('pgsql');
    $writer->beginTransaction();
    try {
        Execution::deliver($org, $later->id);
        expect(Execution::auditCount('published', $later->id))->toBe(1);

        DB::setDefaultConnection('boundary_reader');
        $boundary = $asOwner(fn () => $inputs->capture($owner, $leftId, $rightId));
        $first = $asOwner(fn () => $inputs->page($owner, $boundary, $leftId, '2026-09-17', '2026-09-17', 'USD', limit: 1))[0];
        expect($boundary->sourceSequences)->toMatchArray([$leftId => 1, $rightId => 1])
            ->and($first->amount->jsonSerialize())->toBe(['minor_units' => '9007199254740993', 'currency' => 'USD', 'scale' => 2])
            ->and($first->direction)->toBe(TransactionDirection::Credit)
            ->and($first->reference->value())->toBe('base')
            ->and($first->reference->observationId)->toBe($first->originObservationId)
            ->and($first->instant)->toBeNull()
            ->and($first->ineligibility)->toBe([]);
        $writer->commit();

        $after = ['date' => $first->civilDate, 'id' => $first->transactionId];
        $rest = $asOwner(fn () => $inputs->page($owner, $boundary, $leftId, '2026-09-17', '2026-09-17', after: $after));
        $unchanged = $asOwner(fn () => $inputs->page($owner, $boundary, $leftId, '2026-09-17', '2026-09-17'));
        $rightPage = $asOwner(fn () => $inputs->page($owner, $boundary, $rightId, '2026-09-17', '2026-09-17'));
        $fresh = $asOwner(fn () => $inputs->capture($owner, $leftId, $rightId));
        $expanded = $asOwner(fn () => $inputs->page($owner, $fresh, $leftId, '2026-09-17', '2026-09-17'));

        expect($rest)->toHaveCount(2)
            ->and($rest[0]->ineligibility)->toBe([])
            ->and($rest[1]->ineligibility)->toBe([])
            ->and($unchanged[0]->reference->value())->toBe('base')
            ->and($rightPage)->toHaveCount(1)
            ->and($rightPage[0]->transactionId)->not->toBe($first->transactionId)
            ->and($rightPage[0]->amount->jsonSerialize())->toBe(['minor_units' => '0', 'currency' => 'JPY', 'scale' => 0])
            ->and($rightPage[0]->ineligibility)->toBe([EligibilityReason::ZeroAmount, EligibilityReason::RowIdentity])
            ->and($fresh->sourceSequences)->toMatchArray([$leftId => 2, $rightId => 1])
            ->and($expanded)->toHaveCount(4)
            ->and($expanded[0]->reference->isAmbiguous())->toBeTrue()
            ->and($expanded[0]->reference->observationId)->toBeNull()
            ->and($asOwner(fn () => $inputs->currentEligibility($owner, $boundary, $leftId, $rest[0]->transactionId)))->toBe([EligibilityReason::PublishedConflict])
            ->and($asOwner(fn () => $inputs->currentEligibility($owner, $boundary, $leftId, $rest[1]->transactionId)))->toBe([EligibilityReason::PublishedTrustedKeyRejection])
            ->and($asOwner(fn () => $inputs->currentEligibility($owner, $boundary, $leftId, $expanded[3]->transactionId)))->toBeNull()
            ->and($asOwner(fn () => $inputs->currentEligibility($owner, $boundary, $leftId, $rightPage[0]->transactionId)))->toBeNull();
    } finally {
        if ($writer->transactionLevel() > 0) {
            $writer->rollBack();
        }
        DB::setDefaultConnection('pgsql');
        DB::purge('boundary_reader');
    }
});

it('authorizes every read and captures empty sources without using a foreign source', function (): void {
    $fixture = Fixture::create();
    $same = Fixture::create(false, $fixture);
    $foreign = Fixture::create();
    $source = $fixture->fixture->source;
    $viewer = User::factory()->create();
    $membership = addTestMember($source->organization, $viewer, OrganizationRole::Viewer);
    $inputs = app(PublishedInputs::class);
    app(TenantContext::class)->runForMember($viewer, $source->organization_id, function () use ($inputs, $viewer, $membership, $source, $same, $foreign): void {
        $boundary = $inputs->capture($viewer, $source->id, $same->fixture->source->id);
        expect($boundary->sourceSequences)->toMatchArray([$source->id => 0, $same->fixture->source->id => 0])
            ->and($inputs->page($viewer, $boundary, $source->id, '2026-09-01', '2026-09-30'))->toBe([])
            ->and(fn () => $inputs->capture($viewer, $source->id, $foreign->fixture->source->id))->toThrow(AuthorizationException::class)
            ->and(fn () => $inputs->page($viewer, $boundary, $foreign->fixture->source->id, '2026-09-01', '2026-09-30'))->toThrow(AuthorizationException::class);
        $membership->delete();
        expect(fn () => $inputs->page($viewer, $boundary, $source->id, '2026-09-01', '2026-09-30'))->toThrow(AuthorizationException::class)
            ->and(fn () => $inputs->currentEligibility($viewer, $boundary, $source->id, 1))->toThrow(AuthorizationException::class);
    });
});
