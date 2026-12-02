<?php

declare(strict_types=1);

use App\Filament\Customer\Resources\DataSourceResource\Pages\CreateDataSource;
use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\DataSources\Enums\DataSourceClassification;
use App\Modules\DataSources\Enums\DataSourceStatus;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\DataSources\Queries\DataSourceQuery;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

it('establishes tenant context for Livewire form authorization and attaches application validation to the field', function (): void {
    $owner = User::factory()->create();
    $organization = createTestOrganization($owner);
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('customer'));
    Filament::setTenant($organization);

    Livewire::test(CreateDataSource::class)
        ->fillForm(['name' => 'Livewire Source', 'classification' => 'orders', 'timezone' => 'Unknown/Zone'])
        ->call('create')
        ->assertHasFormErrors(['timezone'])
        ->fillForm(['timezone' => 'Europe/Paris'])
        ->call('create')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('data_sources', ['organization_id' => $organization->id, 'name' => 'Livewire Source', 'timezone' => 'Europe/Paris']);
    expect(fn () => app(TenantContext::class)->organization())->toThrow(AuthorizationException::class);
});

it('creates and updates organization-owned sources and audits only changed field names', function (): void {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $organization = createTestOrganization($owner);
    $foreign = createTestOrganization($owner, 'Foreign Workspace');
    addTestMember($organization, $admin, OrganizationRole::Admin);
    $context = app(TenantContext::class);
    $sources = app(ManageDataSources::class);

    $source = $context->runForMember($owner, $organization->id, fn () => $sources->create($owner, [
        'name' => '  Acquirer  ', 'classification' => 'payment_provider', 'default_currency' => ' eur ',
        'timezone' => 'Europe/Paris', 'account_label' => 'Synthetic account', 'organization_id' => $foreign->id,
        'status' => 'archived',
    ]));
    expect($source->organization_id)->toBe($organization->id)
        ->and($source->name)->toBe('Acquirer')
        ->and($source->classification)->toBe(DataSourceClassification::PaymentProvider)
        ->and($source->status)->toBe(DataSourceStatus::Active)
        ->and($source->default_currency)->toBe('EUR');

    $settings = ['name' => 'Updated Acquirer', 'classification' => 'payment_provider', 'organization_id' => $foreign->id];
    $updated = $context->runForMember($admin, $organization->id, function () use ($sources, $admin, $source, $settings): DataSource {
        $sources->update($admin, $source->id, $settings);

        return $sources->update($admin, $source->id, $settings);
    });
    expect($updated->id)->toBe($source->id)->and($updated->organization_id)->toBe($organization->id)
        ->and($updated->name)->toBe('Updated Acquirer')->and($updated->default_currency)->toBe('EUR');
    $this->assertDatabaseHas('audit_events', ['action' => AuditAction::DataSourceCreated->value, 'actor_user_id' => $owner->id, 'organization_id' => $organization->id, 'target_id' => (string) $source->id]);
    $audit = AuditEvent::query()->where('action', AuditAction::DataSourceUpdated->value)->sole();
    expect($audit->actor_user_id)->toBe($admin->id)->and($audit->metadata)->toBe(['changed_fields' => 'name']);
});

it('rejects invalid source settings before writing or recording an audit event', function (array $input, array $fields): void {
    $owner = User::factory()->create();
    $organization = createTestOrganization($owner);

    expect(fn () => app(TenantContext::class)->runForMember($owner, $organization->id, fn () => app(ManageDataSources::class)->create($owner, $input)))
        ->toThrow(function (ValidationException $exception) use ($fields): void {
            expect(array_keys($exception->errors()))->toBe($fields);
        });
    $this->assertDatabaseCount('data_sources', 0);
    $this->assertDatabaseMissing('audit_events', ['action' => AuditAction::DataSourceCreated->value]);
})->with([
    'required settings' => [[], ['name', 'classification']],
    'invalid classification' => [['name' => 'Demo', 'classification' => 'webhook'], ['classification']],
    'invalid defaults' => [['name' => 'Demo', 'classification' => 'orders', 'default_currency' => 'U12', 'timezone' => 'Moon/Base'], ['default_currency', 'timezone']],
]);

it('archives and restores the same source while retaining history and protecting archived settings', function (): void {
    $owner = User::factory()->create();
    $organization = createTestOrganization($owner);
    $source = DataSource::factory()->for($organization)->create(['name' => 'Archive Example']);
    $sources = app(ManageDataSources::class);

    app(TenantContext::class)->runForMember($owner, $organization->id, function () use ($owner, $source, $sources): void {
        $archived = $sources->archive($owner, $source->id);
        expect($archived->status)->toBe(DataSourceStatus::Archived)->and($archived->archived_by_user_id)->toBe($owner->id);
        expect(app(DataSourceQuery::class)->forActor($owner)->findOrFail($source->id)->name)->toBe('Archive Example');
        $sources->archive($owner, $source->id);
        expect(fn () => $sources->update($owner, $source->id, ['name' => 'New name', 'classification' => 'orders']))->toThrow(ValidationException::class);
        expect(fn () => $sources->create($owner, ['name' => 'Archive example', 'classification' => 'orders']))->toThrow(ValidationException::class);
        $restored = $sources->restore($owner, $source->id);
        expect($restored->id)->toBe($source->id)->and($restored->status)->toBe(DataSourceStatus::Active)->and($restored->archived_at)->toBeNull();
        $sources->restore($owner, $source->id);
    });

    $this->assertDatabaseCount('data_sources', 1);
    expect(AuditEvent::query()->where('action', AuditAction::DataSourceArchived->value)->count())->toBe(1);
    expect(AuditEvent::query()->where('action', AuditAction::DataSourceRestored->value)->count())->toBe(1);
    $this->assertDatabaseMissing('audit_events', ['action' => AuditAction::DataSourceUpdated->value]);
});

it('enforces tenant foreign keys, case-insensitive naming, classification and archive attribution in PostgreSQL', function (): void {
    $owner = User::factory()->create();
    $first = createTestOrganization($owner);
    $second = createTestOrganization($owner);
    $fields = ['name' => 'Ledger', 'classification' => 'accounting_ledger'];

    $id = DB::table('data_sources')->insertGetId($fields + ['organization_id' => $first->id]);
    DB::table('data_sources')->insert($fields + ['organization_id' => $second->id]);
    expect(fn () => DB::table('data_sources')->insert(['name' => 'ledger', 'classification' => 'other', 'organization_id' => $first->id]))->toThrow(UniqueConstraintViolationException::class);
    expect(fn () => DB::table('data_sources')->insert($fields + ['organization_id' => PHP_INT_MAX]))->toThrow(QueryException::class);
    expect(fn () => DB::table('data_sources')->where('id', $id)->update(['classification' => 'invalid']))->toThrow(QueryException::class, 'data_sources_valid_classification');
    expect(fn () => DB::table('data_sources')->where('id', $id)->update(['archived_at' => now()]))->toThrow(QueryException::class, 'data_sources_archive_attribution');
    expect(fn () => DB::table('data_sources')->where('id', $id)->update(['default_currency' => 'usd']))->toThrow(QueryException::class, 'data_sources_valid_currency');
    expect(DataSource::query()->findOrFail($id)->status)->toBe(DataSourceStatus::Active);
});

it('rolls back source changes if audit cannot be committed', function (): void {
    $owner = User::factory()->create();
    $organization = createTestOrganization($owner);
    $source = DataSource::factory()->for($organization)->create();
    DB::statement("ALTER TABLE audit_events ADD CONSTRAINT reject_source_archive_for_test CHECK (action <> 'data_source.archived')");

    expect(fn () => app(TenantContext::class)->runForMember($owner, $organization->id, fn () => app(ManageDataSources::class)->archive($owner, $source->id)))
        ->toThrow(QueryException::class);
    expect($source->refresh()->status)->toBe(DataSourceStatus::Active);
    $this->assertDatabaseMissing('audit_events', ['action' => AuditAction::DataSourceArchived->value]);
});

it('allows analysts and viewers to read their sources and denies write actions and URLs', function (OrganizationRole $role): void {
    $actor = User::factory()->create();
    $organization = createTestOrganization(User::factory()->create());
    addTestMember($organization, $actor, $role);
    $source = DataSource::factory()->for($organization)->create(['name' => 'Visible Demo Source']);
    $sources = app(ManageDataSources::class);

    app(TenantContext::class)->runForMember($actor, $organization->id, function () use ($actor, $source, $sources): void {
        expect(app(DataSourceQuery::class)->forActor($actor)->sole()->id)->toBe($source->id);
        expect(fn () => $sources->create($actor, []))->toThrow(AuthorizationException::class);
        expect(fn () => $sources->update($actor, $source->id, []))->toThrow(AuthorizationException::class);
        expect(fn () => $sources->archive($actor, $source->id))->toThrow(AuthorizationException::class);
        expect(fn () => $sources->restore($actor, $source->id))->toThrow(AuthorizationException::class);
    });

    $path = '/app/'.$organization->id.'/data-sources';
    $this->actingAs($actor)->get($path)->assertOk()->assertSee('Visible Demo Source');
    $this->get($path.'/'.$source->id)->assertOk();
    $this->get($path.'/create')->assertForbidden();
    $this->get($path.'/'.$source->id.'/edit')->assertForbidden();
})->with([OrganizationRole::Analyst, OrganizationRole::Viewer]);

it('isolates resource lookups from other tenants and platform privileges and exposes no delete operation', function (): void {
    $owner = User::factory()->create();
    $organization = createTestOrganization($owner);
    $foreign = createTestOrganization($owner, 'Another Workspace');
    $own = DataSource::factory()->for($organization)->create(['name' => 'Own source']);
    $other = DataSource::factory()->for($foreign)->create(['name' => 'Foreign source']);
    $platform = User::factory()->platformAdministrator()->create();
    $path = '/app/'.$organization->id.'/data-sources';

    app(TenantContext::class)->runForMember($owner, $organization->id, function () use ($owner, $own, $other): void {
        expect(Gate::forUser($owner)->allows('delete', $own))->toBeFalse();
        expect(Gate::forUser($owner)->allows('view', $other))->toBeFalse();
        expect(fn () => app(ManageDataSources::class)->archive($owner, $other->id))->toThrow(ModelNotFoundException::class);
    });

    $this->actingAs($owner)->get($path)->assertOk()->assertSee('Own source')->assertDontSee('Foreign source');
    $this->get($path.'/'.$other->id)->assertNotFound();
    $this->get($path.'/unexpected-id')->assertNotFound();
    $this->get('/app/invalid-organization/data-sources')->assertNotFound();
    $this->delete($path.'/'.$own->id)->assertMethodNotAllowed();
    $this->actingAs($platform)->get($path)->assertNotFound();
    expect(Gate::forUser($platform)->allows('viewAny', DataSource::class))->toBeFalse();
    $this->assertDatabaseCount('data_sources', 2);
});
