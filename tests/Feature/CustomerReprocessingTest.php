<?php

declare(strict_types=1);

use App\Filament\Customer\Resources\ImportBatchResource\Pages\ViewImport;
use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\Ingestion\Actions\ImportWorkLease;
use App\Modules\Ingestion\Actions\ManageImportBatchLifecycle;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Tenancy\Enums\OrganizationRole;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Fixtures\Ingestion\ReprocessingFixture;

beforeEach(function (): void {
    Storage::fake('ingestion');
    config(['ingestion.reprocessing.enabled' => true]);
});

function reprocessingImportPage(ReprocessingFixture $fixture, User $actor): string
{
    test()->actingAs($actor);
    Filament::setCurrentPanel(Filament::getPanel('customer'));
    Filament::setTenant($fixture->source->organization);

    return '/app/'.$fixture->batch->organization_id.'/imports/'.$fixture->batch->id;
}

it('limits reprocessing guidance and exact publication inspection to the established customer roles', function (): void {
    $fixture = ReprocessingFixture::create();
    foreach ([OrganizationRole::Admin, OrganizationRole::Analyst, OrganizationRole::Viewer] as $role) {
        $member = User::factory()->create();
        addTestMember($fixture->source->organization, $member, $role);
        $path = reprocessingImportPage($fixture, $member);
        $response = $this->get($path)->assertOk()->assertSee('Parsing publication history');
        if ($role === OrganizationRole::Admin) {
            $response->assertSee('Updated parser available')->assertSee('Reprocess with updated parser');
        } else {
            $response->assertDontSee('Updated parser available')->assertDontSee('Reprocess with updated parser');
        }
        if ($role === OrganizationRole::Viewer) {
            $this->get($path.'?publication=2')->assertForbidden();
        }
    }
    $path = reprocessingImportPage($fixture, $fixture->actor);
    $this->get($path.'?publication=99')->assertNotFound();
    $this->get($path.'?publication=2')->assertOk()->assertSee('Showing source rows from publication 2')->assertSee('PAY-005');
    $foreign = createTestOrganization($fixture->actor, 'Other organization');
    $this->get('/app/'.$foreign->id.'/imports/'.$fixture->batch->id.'?publication=2')->assertNotFound();

    config(['ingestion.reprocessing.enabled' => false]);
    $this->get($path)->assertOk()->assertDontSee('Updated parser available')->assertDontSee('Reprocess with updated parser');
});

it('binds confirmation to its server-side intent and ignores forged import and profile arguments', function (): void {
    $fixture = ReprocessingFixture::create();
    $foreign = ReprocessingFixture::create(false);
    $path = reprocessingImportPage($fixture, $fixture->actor);
    $page = Livewire::test(ViewImport::class, ['record' => $fixture->batch->id])
        ->call('mountAction', 'startReprocessing');
    $page->assertSet('reprocessingIntent.workflow', 2);
    $intent = $page->get('reprocessingIntent');
    expect($intent['base'])->toBe(2)->and($intent['workflow'])->toBe(2);
    expect(fn () => $page->set('reprocessingIntent.uuid', (string) Str::uuid()))->toThrow(CannotUpdateLockedPropertyException::class);

    $page->set('mountedActions.0.data.confirmed', true)->call('callMountedAction', [
        'sourceId' => $foreign->source->id, 'batchId' => $foreign->batch->id, 'parserVersion' => 999,
    ]);
    $batch = $fixture->batch->refresh();
    expect($batch->status)->toBe(ImportBatchStatus::Parsing)
        ->and($batch->reprocess_parser_version)->toBe(2)
        ->and($batch->reprocess_request_id)->toBe($intent['uuid'])
        ->and($foreign->batch->refresh()->reprocess_request_id)->toBeNull();
    $this->get($path)->assertOk()->assertSee('Waiting for worker or delivery')->assertSee('Publication 2 remains current')
        ->assertDontSee('Configure mapping')->assertDontSee('Cancel import');

    ReprocessingFixture::deliver($batch);
    $this->get($path)->assertOk()->assertSee('Reprocessing completed')->assertSee('Parser v1 published 5 rows. Parser v2 published 4 rows.')
        ->assertSee('Sample of skipped source positions: 6')->assertDontSee('wire:poll.5s.visible', false);
    $this->get($path.'?publication=2')->assertOk()->assertSee('Showing source rows from publication 2');
    expect(AuditEvent::query()->where('action', AuditAction::ImportReprocessingStarted->value)->count())->toBe(1);
});

it('rechecks archive and membership when a rendered reprocessing confirmation is submitted', function (bool $revoke): void {
    $fixture = ReprocessingFixture::create();
    $admin = User::factory()->create();
    $membership = addTestMember($fixture->source->organization, $admin, OrganizationRole::Admin);
    reprocessingImportPage($fixture, $admin);
    $page = Livewire::test(ViewImport::class, ['record' => $fixture->batch->id])
        ->call('mountAction', 'startReprocessing')->set('mountedActions.0.data.confirmed', true);
    if ($revoke) {
        $membership->delete();
        $page->call('callMountedAction')->assertForbidden();
    } else {
        $fixture->asMember(fn () => app(ManageDataSources::class)->archive($fixture->actor, $fixture->source->id));
        $page->call('callMountedAction');
    }
    expect($fixture->batch->refresh()->reprocess_request_id)->toBeNull();
})->with([false, true]);

it('rejects a stale confirmation when the batch changes after the dialog opens', function (): void {
    $fixture = ReprocessingFixture::create();
    reprocessingImportPage($fixture, $fixture->actor);
    $page = Livewire::test(ViewImport::class, ['record' => $fixture->batch->id])
        ->call('mountAction', 'startReprocessing')->set('mountedActions.0.data.confirmed', true);
    $fixture->asMember(fn () => app(ManageImportBatchLifecycle::class)->cancel($fixture->actor, $fixture->batch->id));
    $page->call('callMountedAction');
    expect($fixture->batch->refresh()->status)->toBe(ImportBatchStatus::Cancelled)
        ->and($fixture->batch->reprocess_request_id)->toBeNull();
});

it('updates the reprocessing poll when the lease or publication changes and rechecks membership', function (): void {
    $fixture = ReprocessingFixture::create();
    $batch = $fixture->admit((string) Str::uuid());
    $admin = User::factory()->create();
    $membership = addTestMember($fixture->source->organization, $admin, OrganizationRole::Admin);
    reprocessingImportPage($fixture, $admin);
    $page = Livewire::test(ViewImport::class, ['record' => $batch->id])->assertSee('Waiting for worker or delivery')
        ->assertSeeHtml('data-processing-state="queued"')->assertDontSee('Refresh status');
    $waiting = $page->get('reprocessingPollState');
    $page->call('pollReprocessing')->assertSet('reprocessingPollState', $waiting);
    expect(fn () => $page->set('reprocessingPollState', 'forged'))->toThrow(CannotUpdateLockedPropertyException::class);

    DB::transaction(fn () => ImportWorkLease::claim(ImportBatch::query()->lockForUpdate()->findOrFail($batch->id), (string) Str::uuid()));
    $page->call('pollReprocessing')->assertNotSet('reprocessingPollState', $waiting)->assertSee('Reprocessing is active')
        ->assertSeeHtml('data-processing-state="active"')->assertDontSee('Refresh status');

    $membership->delete();
    $page->call('pollReprocessing')->assertForbidden();

    DB::table('import_batches')->where('id', $batch->id)->update(['parse_lease_until' => null, 'parse_attempt_token' => null]);
    ReprocessingFixture::deliver($batch);
    reprocessingImportPage($fixture, $fixture->actor);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->call('pollReprocessing')
        ->assertSet('reprocessingPollState', null)->assertSee('Reprocessing completed');
});
