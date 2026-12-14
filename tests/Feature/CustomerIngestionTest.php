<?php

declare(strict_types=1);

use App\Filament\Customer\Ingestion\MappingInputs;
use App\Filament\Customer\Resources\ImportBatchResource\Pages\CreateImport;
use App\Filament\Customer\Resources\ImportBatchResource\Pages\ListImports;
use App\Filament\Customer\Resources\ImportBatchResource\Pages\ViewImport;
use App\Filament\Customer\Resources\MappingTemplateResource\Pages\ViewMappingTemplate;
use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Actions\ImportWorkLease;
use App\Modules\Ingestion\Actions\ManageMappingTemplates;
use App\Modules\Ingestion\Actions\UploadImportBatch;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Jobs\ParseImportBatch;
use App\Modules\Ingestion\Jobs\ValidateImportBatch;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\MappingVersion;
use App\Modules\Ingestion\Queries\ImportPreviewQuery;
use App\Modules\Ingestion\Queries\IngestionOverviewQuery;
use App\Modules\Ingestion\Storage\PruneTemporaryUploads;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Actions\RegisterTransactionSourceContract;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Normalization\SourceIdentityBasis;
use App\Modules\Transactions\Queries\CustomerSourceIdentity;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Fixtures\Ingestion\PublishedImport;
use Tests\Fixtures\Ingestion\Workbook;

const UI_LEDGER = "date,amount,currency,id\n2026-02-14,12.3400,USD,0001\n";

beforeEach(function (): void {
    Storage::fake('ingestion');
});

function ingestionPanelActor(User $actor, DataSource $source): void
{
    test()->actingAs($actor);
    Filament::setCurrentPanel(Filament::getPanel('customer'));
    Filament::setTenant($source->organization);
}

/** @return array{User,DataSource} */
function ingestionPanelSource(): array
{
    $owner = User::factory()->create();
    $source = DataSource::factory()->for(createTestOrganization($owner))->create(['name' => 'Synthetic Orders']);

    return [$owner, $source];
}

function runCustomerStage(ImportBatch $batch, string $stage): void
{
    $batch->refresh();
    Bus::dispatchSync(match ($stage) {
        'parse' => new ParseImportBatch($batch->organization_id, $batch->id, $batch->processing_revision),
        'validate' => new ValidateImportBatch($batch->organization_id, $batch->id, $batch->processing_revision),
    });
}

function exampleMappingState(array $bindings = []): array
{
    return ['bindings' => $bindings + ['transaction_date' => 1, 'amount' => 2, 'currency' => 3],
        'currency_mode' => 'mapped', 'settings' => ['date_format' => 'Y-m-d', 'amount_mode' => 'signed',
            'positive_direction' => 'credit', 'decimal_separator' => '.']];
}

it('opens source-specific upload with a locked source and reuses canonical evidence', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $other = DataSource::factory()->for($source->organization)->create();
    ingestionPanelActor($owner, $source);
    expect(fn () => Livewire::test(CreateImport::class, ['source' => (string) $source->id])->set('sourceId', $other->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    Livewire::test(CreateImport::class, ['source' => (string) $source->id])
        ->set('data.file', [UploadedFile::fake()->createWithContent('invalid.csv', "\0\x01")])
        ->call('create')->assertHasFormErrors(['file']);

    Livewire::test(CreateImport::class, ['source' => (string) $source->id])
        ->set('data.file', [UploadedFile::fake()->createWithContent('orders.csv', UI_LEDGER)])
        ->call('create')->assertHasNoFormErrors();
    $batch = ImportBatch::query()->sole();
    expect($batch->data_source_id)->toBe($source->id);
    Livewire::test(CreateImport::class)
        ->fillForm(['data_source_id' => $source->id])
        ->set('data.file', [UploadedFile::fake()->createWithContent('copy.csv', UI_LEDGER)])
        ->call('create')->assertRedirect('/app/'.$source->organization_id.'/imports/'.$batch->id);
    expect(ImportBatch::count())->toBe(1)
        ->and(AuditEvent::query()->where('action', AuditAction::ImportBatchCreated->value)->count())->toBe(1);
});

it('queues parsing and validation through actions and resumes on fresh requests', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $batch = app(UploadImportBatch::class)->execute($owner, $source->organization_id, $source->id,
        UploadedFile::fake()->createWithContent('orders.csv', UI_LEDGER))->batch;
    ingestionPanelActor($owner, $source);
    Livewire::test(ViewImport::class, ['record' => $batch->id])
        ->callAction('parser', data: ['header' => 1, 'delimiter' => ','])->assertHasNoActionErrors();
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Parsing);
    $queuedSpinner = '/<svg(?=[^>]*data-processing-state="queued")(?=[^>]*class="[^"]*\bfi-loading-indicator\b)[^>]*>/';
    $parsing = $this->get('/app/'.$source->organization_id.'/imports/'.$batch->id)->assertOk()
        ->assertSee('wire:poll.5s.visible', false);
    expect($parsing->getContent())->toMatch($queuedSpinner);
    runCustomerStage($batch, 'parse');
    Livewire::test(ViewImport::class, ['record' => $batch->id])
        ->assertSee('Awaiting mapping')->callAction('mapping', data: exampleMappingState())->assertHasNoActionErrors();
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Validating);
    $validating = $this->get('/app/'.$source->organization_id.'/imports/'.$batch->id)->assertOk()
        ->assertSee('wire:poll.5s.visible', false)
        ->assertDontSee('Refresh status');
    expect($validating->getContent())->toMatch($queuedSpinner);
    runCustomerStage($batch, 'validate');
    $validation = $batch->refresh()->current_validation_id;
    Livewire::test(ViewImport::class, ['record' => $batch->id])
        ->callAction('confirmImport', arguments: ['validation' => $validation])->assertHasNoActionErrors()
        ->assertRedirect('/app/'.$source->organization_id.'/imports/'.$batch->id);
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Prepared);
    $this->get('/app/'.$source->organization_id.'/imports/'.$batch->id)->assertOk()
        ->assertSee('Preparation details')->assertDontSee('Confirm preparation')->assertDontSee('wire:poll.5s.visible', false)
        ->assertDontSee('data-processing-state=', false)->assertDontSee('Refresh status');
    $this->get('/app/'.$source->organization_id.'/data-sources/'.$source->id)->assertOk()->assertSee('Source import history')->assertSee('orders.csv');
});

it('shows eligible worksheets and parses the explicit selection', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $workbook = Workbook::create(multiple: true);
    try {
        $batch = app(UploadImportBatch::class)->execute($owner, $source->organization_id, $source->id,
            new UploadedFile(stream_get_meta_data($workbook)['uri'], 'ledger.xlsx', test: true))->batch;
    } finally {
        fclose($workbook);
    }
    ingestionPanelActor($owner, $source);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->mountAction('parser')->assertSet('setup.worksheets', ['Ledger', 'Other'])
        ->fillForm(['header' => 1, 'worksheet' => 'Other'])->callMountedAction()->assertHasNoActionErrors();
    runCustomerStage($batch, 'parse');
    expect($batch->refresh()->parser_metadata['worksheet']['name'])->toBe('Other');
});

it('bounds preview rows and escapes untrusted source data for evidence readers', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $csv = "date,amount,currency,<em>header</em>\n";
    for ($i = 1; $i <= 12; $i++) {
        $csv .= '2026-02-14,12.34,USD,<script>fixtureRow'.$i."end</script>\n";
    }
    $batch = PublishedImport::create($owner, $source, $csv);
    $analyst = User::factory()->create();
    $viewer = User::factory()->create();
    addTestMember($source->organization, $analyst, OrganizationRole::Analyst);
    addTestMember($source->organization, $viewer, OrganizationRole::Viewer);
    $path = '/app/'.$source->organization_id.'/imports/'.$batch->id.'?source=1';
    $this->actingAs($owner)->get($path)->assertOk()->assertSee('<script>fixtureRow1end</script>')
        ->assertDontSee('<script>fixtureRow1end</script>', false)->assertDontSee('fixtureRow11end');
    $this->get($path.'&rows=2')->assertOk()->assertSee('fixtureRow11end');
    foreach ([$analyst, $viewer] as $actor) {
        $this->actingAs($actor)->get($path)->assertOk()->assertSee('Raw cell values and header labels require original evidence access')
            ->assertDontSee('fixtureRow1end')->assertDontSee('<em>header</em>');
        $this->get('/app/'.$source->organization_id.'/import-batches/'.$batch->id.'/original')->assertForbidden();
    }
    $this->actingAs($owner)->get('/app/'.$source->organization_id.'/import-batches/'.$batch->id.'/original')->assertOk();
});

it('rejects foreign record routes and hides unauthorized actions while allowing tenant switching', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $foreignOrganization = createTestOrganization($owner, 'Foreign fixture');
    $foreign = DataSource::factory()->for($foreignOrganization)->create();
    $batch = PublishedImport::create($owner, $source, UI_LEDGER);
    $different = PublishedImport::create($owner, $foreign, UI_LEDGER."2026-02-15,9,CAD,0002\n");
    ingestionPanelActor($owner, $source);
    Livewire::test(ListImports::class)->assertCanSeeTableRecords([$batch])->assertCanNotSeeTableRecords([$different]);
    $this->get('/app/'.$source->organization_id.'/imports/'.$different->id)->assertNotFound();
    $this->get('/app/'.$source->organization_id.'/imports/create/source/'.$foreign->id)->assertNotFound();
    ingestionPanelActor($owner, $foreign);
    Livewire::test(ListImports::class)->assertCanSeeTableRecords([$different])->assertCanNotSeeTableRecords([$batch]);
    $viewer = User::factory()->create();
    addTestMember($source->organization, $viewer, OrganizationRole::Viewer);
    ingestionPanelActor($viewer, $source);
    $this->get('/app/'.$source->organization_id.'/imports/create')->assertForbidden();
    Livewire::test(ViewImport::class, ['record' => $batch->id])->assertActionHidden('mapping')->call('mountAction', 'mapping');
    expect($batch->refresh()->current_validation_id)->toBeNull();
    $platform = User::factory()->platformAdministrator()->create();
    $this->actingAs($platform)->get('/app/'.$source->organization_id.'/imports/'.$batch->id)->assertNotFound();
});

it('publishes a version, rejects reordered layouts, and uses the version for compatible imports', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $batch = PublishedImport::create($owner, $source, UI_LEDGER);
    $incompatible = PublishedImport::create($owner, $source, "amount,date,currency,id\n12.34,2026-02-14,USD,0001\n");
    $template = app(TenantContext::class)->runForMember($owner, $source->organization_id,
        fn () => app(ManageMappingTemplates::class)->create($owner, $source->id, 'Reusable QA Mapping'));
    ingestionPanelActor($owner, $source);
    Livewire::test(ViewMappingTemplate::class, ['record' => $template->id])->mountAction('publishVersion')
        ->fillForm(['batch' => $batch->id])->fillForm(exampleMappingState())->callMountedAction()->assertHasNoActionErrors();
    $version = MappingVersion::query()->sole();
    expect($version->mapping_template_id)->toBe($template->id);
    Livewire::test(ViewImport::class, ['record' => $incompatible->id])->callAction('savedMapping', data: ['version' => $version->id]);
    expect($incompatible->refresh()->current_validation_id)->toBeNull();
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('savedMapping', data: ['version' => $version->id])->assertHasNoActionErrors();
    expect($batch->refresh()->currentValidation->mapping_version_id)->toBe($version->id);
});

it('publishes a version after a reactive import selection without manually submitting form defaults', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $batch = PublishedImport::create($owner, $source, UI_LEDGER);
    $template = app(TenantContext::class)->runForMember($owner, $source->organization_id,
        fn () => app(ManageMappingTemplates::class)->create($owner, $source->id, 'Reactive form mapping'));
    ingestionPanelActor($owner, $source);

    Livewire::test(ViewMappingTemplate::class, ['record' => $template->id])->mountAction('publishVersion')
        ->set('mountedActions.0.data.batch', (string) $batch->id)
        ->set('mountedActions.0.data.bindings.transaction_date', '1')
        ->set('mountedActions.0.data.bindings.amount', '2')
        ->set('mountedActions.0.data.bindings.currency', '3')
        ->set('mountedActions.0.data.settings.positive_direction', 'credit')
        ->callMountedAction()->assertHasNoActionErrors();

    $version = MappingVersion::query()->sole();
    expect($version->mapping_template_id)->toBe($template->id)
        ->and($version->configuration['bindings'])->toEqual(['transaction_date' => 1, 'amount' => 2, 'currency' => 3])
        ->and($version->configuration['settings'])->toMatchArray([
            'amount_mode' => 'signed', 'positive_direction' => 'credit', 'date_format' => 'Y-m-d', 'decimal_separator' => '.',
        ]);
});

it('resets a draft when the published import changes and keeps earlier versions intact', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $batch = PublishedImport::create($owner, $source, UI_LEDGER);
    $reordered = PublishedImport::create($owner, $source, "amount,date,currency,id\n12.34,2026-02-14,USD,0001\n");
    $manager = app(ManageMappingTemplates::class);
    [$template, $first] = app(TenantContext::class)->runForMember($owner, $source->organization_id,
        function () use ($manager, $owner, $source, $batch): array {
            $template = $manager->create($owner, $source->id, 'Versioned draft mapping');
            $first = $manager->publishVersion($owner, $source->id, $template->id, $batch->id, MappingInputs::configuration(exampleMappingState()));

            return [$template, $first];
        });
    ingestionPanelActor($owner, $source);

    Livewire::test(ViewMappingTemplate::class, ['record' => $template->id])->mountAction('publishVersion')
        ->set('mountedActions.0.data.batch', (string) $batch->id)
        ->set('mountedActions.0.data.bindings.transaction_date', '1')
        ->set('mountedActions.0.data.bindings.amount', '2')
        ->set('mountedActions.0.data.bindings.currency', '3')
        ->set('mountedActions.0.data.settings.positive_direction', 'debit')
        ->set('mountedActions.0.data.batch', (string) $reordered->id)
        ->assertSet('mountedActions.0.data.bindings.transaction_date', null)
        ->assertSet('mountedActions.0.data.bindings.amount', null)
        ->assertSet('mountedActions.0.data.bindings.currency', null)
        ->assertSet('mountedActions.0.data.settings.positive_direction', null)
        ->callMountedAction()->assertHasFormErrors([
            'bindings.transaction_date' => 'required', 'bindings.amount' => 'required', 'bindings.currency' => 'required',
            'settings.positive_direction' => 'required',
        ])
        ->assertSet('mountedActions.0.data.settings.date_format', 'Y-m-d')
        ->set('mountedActions.0.data.bindings.transaction_date', '2')
        ->set('mountedActions.0.data.bindings.amount', '1')
        ->set('mountedActions.0.data.bindings.currency', '3')
        ->set('mountedActions.0.data.settings.positive_direction', 'credit')
        ->callMountedAction()->assertHasNoFormErrors();

    $second = MappingVersion::query()->where('version_number', 2)->sole();
    expect($second->mapping_template_id)->toBe($template->id)
        ->and($second->configuration['bindings'])->toEqual(['transaction_date' => 2, 'amount' => 1, 'currency' => 3])
        ->and($second->structure_signature)->not->toBe($first->structure_signature)
        ->and(MappingVersion::query()->findOrFail($first->id)->configuration)->toEqual($first->configuration);
});

it('rejects foreign published imports and unauthorized template publication', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $foreign = DataSource::factory()->for(createTestOrganization($owner, 'Foreign fixture'))->create();
    $foreignBatch = PublishedImport::create($owner, $foreign, UI_LEDGER);
    $template = app(TenantContext::class)->runForMember($owner, $source->organization_id,
        fn () => app(ManageMappingTemplates::class)->create($owner, $source->id, 'Scoped mapping'));
    ingestionPanelActor($owner, $source);

    Livewire::test(ViewMappingTemplate::class, ['record' => $template->id])->mountAction('publishVersion')
        ->set('mountedActions.0.data.batch', (string) $foreignBatch->id)
        ->assertDontSee('Required financial fields')
        ->callMountedAction()->assertHasFormErrors(['batch']);

    $analyst = User::factory()->create();
    addTestMember($source->organization, $analyst, OrganizationRole::Analyst);
    ingestionPanelActor($analyst, $source);
    Livewire::test(ViewMappingTemplate::class, ['record' => $template->id])->assertActionHidden('publishVersion')
        ->call('mountAction', 'publishVersion');
    expect(MappingVersion::query()->count())->toBe(0);
});

it('reports retained diagnostics, allows remapping, and rejects stale confirmation', function (): void {
    [$owner, $source] = ingestionPanelSource();
    config(['ingestion.validation.detail_rows' => 1]);
    $batch = PublishedImport::create($owner, $source, "date,bad,currency,amount\n2026-02-14,invalid,USD,9.50\n2026-02-15,invalid,USD,10.00\n");
    ingestionPanelActor($owner, $source);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('mapping', data: exampleMappingState());
    runCustomerStage($batch, 'validate');
    $previous = $batch->refresh()->current_validation_id;
    $path = '/app/'.$source->organization_id.'/imports/'.$batch->id.'/validation/'.$previous;
    $this->get($path.'?severity=error&field=amount&code=row.invalid_amount')->assertOk()
        ->assertSee('Additional diagnostic details were omitted')->assertSee('row.invalid_amount')->assertSee('Source row 2')->assertDontSee('Source row 3');
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('mapping', data: exampleMappingState(['amount' => 4]));
    runCustomerStage($batch, 'validate');
    $current = $batch->refresh()->current_validation_id;
    expect($current)->not->toBe($previous);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('confirmImport', arguments: ['validation' => $previous]);
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Ready);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('confirmImport', arguments: ['validation' => $current]);
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Prepared);
});

it('retains archived source history and resumes cancelled work', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $batch = PublishedImport::create($owner, $source, UI_LEDGER);
    ingestionPanelActor($owner, $source);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('cancel');
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Cancelled);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('retry');
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::AwaitingMapping);
    $unstarted = app(UploadImportBatch::class)->execute($owner, $source->organization_id, $source->id,
        UploadedFile::fake()->createWithContent('unstarted.csv', UI_LEDGER."2026-02-15,9,CAD,0002\n"))->batch;
    app(TenantContext::class)->runForMember($owner, $source->organization_id,
        fn () => app(ManageDataSources::class)->archive($owner, $source->id));
    $this->get('/app/'.$source->organization_id.'/imports/create/source/'.$source->id)->assertNotFound();
    Livewire::test(ViewImport::class, ['record' => $unstarted->id])->assertActionHidden('parser');
    Livewire::test(ViewImport::class, ['record' => $unstarted->id])->callAction('cancel');
    Livewire::test(ViewImport::class, ['record' => $unstarted->id])->assertActionHidden('retry')
        ->assertSee('Restore the data source before starting, resuming, or confirming this import.');
    $this->get('/app/'.$source->organization_id.'/data-sources/'.$source->id)->assertOk()->assertSee('Total imports')->assertSee('ledger.csv')
        ->assertDontSee('New import');
    $this->get('/app/'.$source->organization_id)->assertOk()->assertSee('Active data sources')->assertSee('ledger.csv')->assertSee('Requires attention');
});

it('counts active sources and real stage totals only within the selected dashboard organization', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $foreign = DataSource::factory()->for(createTestOrganization($owner, 'Isolation QA'))->create();
    $batch = PublishedImport::create($owner, $source, UI_LEDGER);
    PublishedImport::create($owner, $foreign, UI_LEDGER);
    $waiting = app(UploadImportBatch::class)->execute($owner, $source->organization_id, $source->id,
        UploadedFile::fake()->createWithContent('next.csv', UI_LEDGER."2026-02-15,9,CAD,0002\n"))->batch;
    ingestionPanelActor($owner, $source);
    Livewire::test(ViewImport::class, ['record' => $waiting->id])->callAction('parser', data: ['header' => 1, 'delimiter' => ',']);
    $overview = app(TenantContext::class)->runForMember($owner, $source->organization_id,
        fn () => app(IngestionOverviewQuery::class)->forActor($owner));
    expect($overview)->toMatchArray(['sources' => 1, 'total' => 2, 'attention' => 1, 'processing' => 1, 'prepared' => 0])
        ->and($overview['recent']->modelKeys())->toBe([$waiting->id, $batch->id]);
    $this->get('/app/'.$source->organization_id)->assertOk()->assertSee('next.csv')->assertSee('Requires attention');
});

it('keeps abandoned temporary upload cleanup outside the evidence disk', function (): void {
    $temporary = Storage::fake('ingestion-temporary');
    $temporary->put('uploads/1/old.csv', UI_LEDGER);
    $temporary->put('uploads/2/recent.csv', UI_LEDGER);
    Storage::disk('ingestion')->put('uploads/1/old.csv', UI_LEDGER);
    touch($temporary->path('uploads/1/old.csv'), time() - 172800);
    app(PruneTemporaryUploads::class)();
    $temporary->assertMissing('uploads/1/old.csv');
    $temporary->assertExists('uploads/2/recent.csv');
    Storage::disk('ingestion')->assertExists('uploads/1/old.csv');
});

it('shows bounded mapped samples with grouped evaluator diagnostics and optional empty values', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $admin = User::factory()->create();
    $analyst = User::factory()->create();
    addTestMember($source->organization, $admin, OrganizationRole::Admin);
    addTestMember($source->organization, $analyst, OrganizationRole::Analyst);
    $batch = PublishedImport::create($owner, $source, "date,amount,currency,id\nwrong,invalid,USD,0001\n2026-12-03,invalid,USD,\n2026-12-03,12.3400,USD\n"
        .str_repeat("2026-12-03,50.00,USD,\n", 3));
    $configuration = MappingInputs::configuration(exampleMappingState(['external_id' => 4]));
    $previewFor = fn (User $actor) => app(TenantContext::class)->runForMember($actor, $source->organization_id,
        fn () => app(ImportPreviewQuery::class)->mapped($actor, $batch->id, $configuration));

    foreach ([$owner, $admin] as $actor) {
        $preview = $previewFor($actor);
        expect($preview['rows'])->toHaveCount(5)
            ->and(array_column($preview['rows'], 'errors'))->toBe([2, 1, 0, 0, 0])
            ->and(array_column($preview['rows'], 'warnings'))->toBe([0, 0, 1, 0, 0])
            ->and($preview['rows'][1]['missing'])->toBe([])
            ->and($preview['rows'][2]['missing'])->toBe(['external_id']);
        expect(view('filament.customer.ingestion.mapped-preview', compact('preview'))->render())->toContain(
            'Mapped sample', 'Valid sample rows', '12.3400', '0001', 'Empty', 'Source rows 2, 3', 'Source row 2',
            'The amount does not match the configured decimal or sign rules.',
            'The value does not specify a valid, unambiguous date or time in the selected format.',
            'Check the amount column, separators, and amount convention against the export.',
            'This row has a different positional width from the header.',
        );
    }

    expect(fn () => $previewFor($analyst))->toThrow(AuthorizationException::class);
    expect($batch->refresh()->current_validation_id)->toBeNull();
});

it('switches amount conventions on the shared form and publishes only the relevant settings', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $batch = PublishedImport::create($owner, $source, "date,amount,currency,direction,debit,credit\n2026-12-03,150.25,USD,CRE,,150.25\n");
    $manager = app(ManageMappingTemplates::class);
    $template = app(TenantContext::class)->runForMember($owner, $source->organization_id,
        fn () => $manager->create($owner, $source->id, 'Shared amount conventions'));
    ingestionPanelActor($owner, $source);
    $path = 'mountedActions.0.data.';
    Livewire::test(ViewMappingTemplate::class, ['record' => $template->id])->mountAction('publishVersion')
        ->set($path.'batch', (string) $batch->id)
        ->assertSet($path.'settings.amount_mode', 'signed')
        ->set($path.'settings.positive_direction', 'debit')
        ->set($path.'settings.amount_mode', 'unsigned')
        ->assertSet($path.'settings.positive_direction', null)
        ->assertSet($path.'settings.amount_mode', 'unsigned')
        ->set($path.'bindings.direction', '4')
        ->set($path.'settings.debit_code', 'OUT')
        ->set($path.'settings.credit_code', 'IN')
        ->set($path.'settings.amount_mode', 'paired')
        ->assertSet($path.'bindings.direction', null)
        ->assertSet($path.'settings.debit_code', null)
        ->assertSet($path.'settings.credit_code', null)
        ->assertSet($path.'settings.amount_mode', 'paired')
        ->set($path.'bindings.transaction_date', '1')
        ->set($path.'bindings.currency', '3')
        ->set($path.'bindings.debit', '5')
        ->set($path.'bindings.credit', '6')
        ->set($path.'settings.pair_policy', 'one_populated')
        ->callMountedAction()->assertHasNoFormErrors();
    $version = MappingVersion::query()->sole();
    expect($version->configuration['bindings'])->toEqual(['transaction_date' => 1, 'currency' => 3, 'debit' => 5, 'credit' => 6])
        ->and($version->configuration['settings'])->not->toHaveKeys(['positive_direction', 'debit_code', 'credit_code']);

    $unsigned = exampleMappingState(['direction' => 4]);
    $unsigned['settings']['amount_mode'] = 'unsigned';
    $unsigned['settings']['debit_code'] = 'DEB';
    $unsigned['settings']['credit_code'] = 'CRE';
    unset($unsigned['settings']['positive_direction']);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('mapping', data: $unsigned)->assertHasNoFormErrors();
    runCustomerStage($batch, 'validate');
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Ready);
});

it('displays historical positional labels from the original header only to evidence roles', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $viewer = User::factory()->create();
    addTestMember($source->organization, $viewer, OrganizationRole::Viewer);
    $batch = PublishedImport::create($owner, $source, "fixture heading,fixture heading,,reference\n2026-12-03,12.34,USD,ORDER-1\n");
    ingestionPanelActor($owner, $source);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('mapping', data: exampleMappingState());
    runCustomerStage($batch, 'validate');
    $path = '/app/'.$source->organization_id.'/imports/'.$batch->id.'/validation/'.$batch->refresh()->current_validation_id;
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('mapping', data: exampleMappingState(['reference' => 4]));
    runCustomerStage($batch, 'validate');
    $this->get($path)->assertOk()->assertSee('Historical validation')
        ->assertSee('Column 1 · fixture heading')->assertSee('Column 2 · fixture heading')->assertSee('Column 3 · Empty header')
        ->assertSee('Signed amount')->assertSee('Credit')->assertDontSee('Column 4 · reference');
    $this->actingAs($viewer)->get($path)->assertOk()->assertSee('Column 1')->assertDontSee('fixture heading');
});

it('shows persisted processing feedback without transitioning delayed work', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $batch = app(UploadImportBatch::class)->execute($owner, $source->organization_id, $source->id,
        UploadedFile::fake()->createWithContent('processing.csv', UI_LEDGER))->batch;
    ingestionPanelActor($owner, $source);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('parser', data: ['delimiter' => ',', 'header' => 1]);
    $path = '/app/'.$source->organization_id.'/imports/'.$batch->id;
    $this->get($path)->assertOk()->assertSee('Awaiting a worker')->assertDontSee('Refresh status')->assertSee('data-processing-state="queued"', false)
        ->assertSee('wire:poll.5s.visible', false)->assertSee('Cancel import');
    $batch->refresh();
    ImportWorkLease::claim($batch, (string) Str::uuid());
    $this->get($path)->assertOk()->assertSee('Current attempt started')->assertSee('Parsing your file')->assertSee('data-processing-state="active"', false)->assertDontSee('Refresh status')->assertDontSee($batch->parse_attempt_token);
    $this->travel(4)->minutes();
    $this->get($path)->assertOk()->assertSee('Waiting for another attempt')->assertSee('Taking longer than expected')
        ->assertSee('data-processing-state="retry"', false)->assertDontSee('Refresh status');
    $other = PublishedImport::create($owner, $source, UI_LEDGER."2026-12-08,2,USD,0002\n");
    Livewire::test(ViewImport::class, ['record' => $other->id])->callAction('mapping', data: exampleMappingState())->assertHasNoActionErrors();
    ImportWorkLease::claim($other->refresh(), (string) Str::uuid());
    $this->get('/app/'.$source->organization_id.'/imports/'.$other->id)->assertOk()->assertSee('Validating financial records')
        ->assertSee('data-processing-state="active"', false)->assertSee('wire:poll.5s.visible', false)->assertDontSee('Refresh status');
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Parsing);
});

it('shows exact current blocking diagnostics and safely marks only retained source preview rows', function (): void {
    config(['ingestion.validation.detail_rows' => 1]);
    [$owner, $source] = ingestionPanelSource();
    $batch = PublishedImport::create($owner, $source, "date,amount,currency,id\n,,,retained-private-row\n2026-12-04,wrong,USD,unretained-private-row\n");
    ingestionPanelActor($owner, $source);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('mapping', data: exampleMappingState());
    runCustomerStage($batch, 'validate');
    $validation = $batch->refresh()->current_validation_id;
    $path = '/app/'.$source->organization_id.'/imports/'.$batch->id;
    $errors = $path.'/validation/'.$validation;
    $this->get($path)->assertOk()->assertSee('4 blocking errors')->assertSee('2 affected source rows')
        ->assertSee('Sample of retained blocking diagnostics')->assertSee('Check the mapped date column.')
        ->assertSee('Some diagnostic details were omitted.')->assertSee($errors.'?severity=error#row-diagnostics', false)
        ->assertDontSee('retained-private-row');

    $this->get($path.'?source=1')->assertOk()->assertSee('retained-private-row')->assertSee('unretained-private-row')
        ->assertSee('3 blocking errors')->assertSee('Mapped field needs attention')
        ->assertSee($errors.'?severity=error&amp;position=2#row-diagnostics', false)
        ->assertDontSee('position=3#row-diagnostics', false);
    $this->get($errors.'?severity=error&position=2')->assertOk()->assertSee('Showing diagnostics for source row 2.')
        ->assertSee('Check the mapped date column.');
    $viewer = User::factory()->create();
    addTestMember($source->organization, $viewer, OrganizationRole::Viewer);
    $this->actingAs($viewer)->get($path.'?source=1')->assertOk()->assertSee('4 blocking errors')
        ->assertDontSee('retained-private-row')->assertDontSee('Mapped field needs attention')->assertDontSee('Upload corrected file');

    ingestionPanelActor($owner, $source);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('mapping', data: exampleMappingState());
    $this->get($path)->assertOk()->assertDontSee('Sample of retained blocking diagnostics');
});

it('uploads corrected bytes to the locked source and preserves duplicate identity and original evidence', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $bad = "date,amount,currency,id\n2026-12-04,wrong,USD,0001\n";
    $batch = PublishedImport::create($owner, $source, $bad);
    ingestionPanelActor($owner, $source);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('mapping', data: exampleMappingState());
    runCustomerStage($batch, 'validate');
    $before = $batch->refresh()->getRawOriginal();
    $path = '/app/'.$source->organization_id.'/imports/create/source/'.$source->id.'/correct/'.$batch->id;
    $options = ['source' => (string) $source->id, 'correction' => (string) $batch->id];

    $this->get($path)->assertOk()->assertSee('Upload corrected file')->assertSee('The original import and evidence remain');
    expect(fn () => Livewire::test(CreateImport::class, $options)->set('correctionId', $batch->id + 1))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    Livewire::test(CreateImport::class, $options)->set('data.file', [UploadedFile::fake()->createWithContent('same.csv', $bad)])
        ->call('create')->assertRedirect('/app/'.$source->organization_id.'/imports/'.$batch->id);
    expect(ImportBatch::count())->toBe(1);
    Livewire::test(CreateImport::class, $options)
        ->set('data.file', [UploadedFile::fake()->createWithContent('fixed.csv', str_replace('wrong', '3.50', $bad))])
        ->call('create')->assertHasNoFormErrors();
    $new = ImportBatch::query()->where('id', '<>', $batch->id)->sole();
    expect($new->data_source_id)->toBe($source->id)->and($new->file_sha256)->not->toBe($batch->file_sha256)
        ->and($batch->refresh()->getRawOriginal())->toBe($before)
        ->and(Storage::disk('ingestion')->get($batch->object_key))->toBe($bad);

    $foreign = DataSource::factory()->for(createTestOrganization(User::factory()->create()))->create();
    $this->get('/app/'.$source->organization_id.'/imports/create/source/'.$foreign->id.'/correct/'.$batch->id)->assertNotFound();
    $viewer = User::factory()->create();
    addTestMember($source->organization, $viewer, OrganizationRole::Viewer);
    $this->actingAs($viewer)->get($path)->assertForbidden();

    ingestionPanelActor($owner, $source);
    $stale = Livewire::test(CreateImport::class, $options);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('cancel');
    $stale->call('create')->assertForbidden();
    expect(ImportBatch::count())->toBe(2);
});

it('preserves signed direction verification on an existing inline mapping and clears disabled or inactive direction fields', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $batch = PublishedImport::create($owner, $source, "date,amount,currency,direction,debit,credit\n2026-02-14,12.34,USD,CRE,,12.34\n");
    ingestionPanelActor($owner, $source);
    $path = 'mountedActions.0.data.';
    $component = Livewire::test(ViewImport::class, ['record' => $batch->id])->mountAction('mapping')
        ->assertSet($path.'verify_direction', false);
    $component->set($path.'verify_direction', true)->assertSet($path.'verify_direction', true);
    $verified = exampleMappingState(['direction' => 4]);
    $verified['verify_direction'] = true;
    $verified['settings'] += ['debit_code' => 'DEB', 'credit_code' => 'CRE'];
    $component->setActionData($verified)->callMountedAction()->assertHasNoActionErrors();
    runCustomerStage($batch, 'validate');
    $validation = $batch->refresh()->validations()->findOrFail($batch->current_validation_id);
    $saved = $validation->inline_mapping;
    expect($saved['bindings']['direction'])->toBe(4)->and($saved['settings']['debit_code'])->toBe('DEB');
    $reopened = Livewire::test(ViewImport::class, ['record' => $batch->id])->mountAction('mapping')
        ->assertSet($path.'verify_direction', true)->assertSet($path.'bindings.direction', 4)
        ->assertSet($path.'settings.credit_code', 'CRE');
    $reopened->set($path.'verify_direction', false)->assertSet($path.'verify_direction', false)
        ->assertSet($path.'bindings.direction', null)->assertSet($path.'settings.debit_code', null);
    $reopened->set($path.'settings.amount_mode', 'unsigned')->set($path.'bindings.direction', 4)->set($path.'settings.credit_code', 'CRE')
        ->set($path.'settings.amount_mode', 'paired')->assertSet($path.'bindings.direction', null)
        ->set($path.'settings.amount_mode', 'signed')->assertSet($path.'verify_direction', false)->assertSet($path.'settings.credit_code', null);
    $submitted = MappingInputs::configuration(['verify_direction' => false] + array_diff_key($verified, ['verify_direction' => true]));
    expect($submitted['bindings'])->not->toHaveKey('direction')
        ->and($submitted['settings'])->not->toHaveKeys(['debit_code', 'credit_code'])
        ->and($validation->fresh()->inline_mapping)->toBe($saved);

    $version = app(TenantContext::class)->runForMember($owner, $source->organization_id, function () use ($owner, $source, $batch, $saved): MappingVersion {
        $manager = app(ManageMappingTemplates::class);
        $template = $manager->create($owner, $source->id, 'Existing signed verification');

        return $manager->publishVersion($owner, $source->id, $template->id, $batch->id, $saved);
    });
    $other = PublishedImport::create($owner, $source, "date,amount,currency,direction,debit,credit\n2026-02-15,17.00,USD,CRE,,17.00\n");
    Livewire::test(ViewImport::class, ['record' => $other->id])->callAction('savedMapping', data: ['version' => $version->id])->assertHasNoActionErrors();
    runCustomerStage($other, 'validate');
    Livewire::test(ViewImport::class, ['record' => $other->id])->mountAction('mapping')
        ->assertSet($path.'verify_direction', true)->assertSet($path.'bindings.direction', 4)
        ->assertSet($path.'settings.credit_code', 'CRE');
    expect($version->fresh()->configuration)->toBe($saved);
});

it('guides mapping from the exact source identity while leaving ingestion and reference mapping available', function (): void {
    [$owner, $stable] = ingestionPanelSource();
    $row = DataSource::factory()->for($stable->organization)->create();
    $unconfigured = DataSource::factory()->for($stable->organization)->create();
    $csv = "date,amount,currency,transaction_id,reference\n2026-02-14,12.34,USD,0001,ORDER-42\n";
    $batches = array_map(fn (DataSource $source): ImportBatch => PublishedImport::create($owner, $source, $csv), [$stable, $row, $unconfigured]);
    ingestionPanelActor($owner, $stable);
    app(TenantContext::class)->runForMember($owner, $stable->organization_id, function () use ($owner, $stable, $row): void {
        $register = app(RegisterTransactionSourceContract::class);
        $register->execute($owner, $stable->id, TransactionIdentityMode::StableExternal,
            new SourceIdentityBasis('private contract issuer', 'Posted payment ID', 'private assurance'));
        $register->execute($owner, $row->id, TransactionIdentityMode::RowOnly);
    });
    $path = 'mountedActions.0.data.';
    $identities = app(TenantContext::class)->runForMember($owner, $stable->organization_id, function () use ($owner, $row, $unconfigured): array {
        $identity = app(CustomerSourceIdentity::class);

        return [$identity->forMapping($owner, $row->id), $identity->forMapping($owner, $unconfigured->id)];
    });
    expect($identities[0]->mode)->toBe(TransactionIdentityMode::RowOnly)
        ->and($identities[1]->mode)->toBeNull()->and($identities[1]->canRegister)->toBeTrue();
    $analyst = User::factory()->create();
    addTestMember($stable->organization, $analyst, OrganizationRole::Analyst);
    $identity = app(TenantContext::class)->runForMember($analyst, $stable->organization_id,
        fn () => app(CustomerSourceIdentity::class)->forMapping($analyst, $stable->id));
    expect($identity->mappingIdentifierMeaning)->toBe('Posted payment ID')->and($identity->basis)->toBeNull()
        ->and($identity->issuerSuggestion)->toBeNull()->and($identity->canRegister)->toBeFalse();
    ingestionPanelActor($analyst, $stable);
    $mapping = Livewire::test(ViewImport::class, ['record' => $batches[0]->id])->mountAction('mapping');
    $mapping->assertMountedActionModalSee('Required for normalization')->assertMountedActionModalSee('Posted payment ID');
    Livewire::test(ViewImport::class, ['record' => $batches[1]->id])->mountAction('mapping')
        ->assertMountedActionModalDontSee('Required for normalization');
    $mapping->set($path.'bindings.external_id', '4')->assertSet($path.'settings.stable_external_id', false)
        ->set($path.'settings.stable_external_id', true)->assertSet($path.'settings.stable_external_id', true);
    $mapping->setActionData(exampleMappingState(['reference' => 5]) + ['verify_direction' => false])
        ->callMountedAction()->assertHasNoActionErrors();
    runCustomerStage($batches[0], 'validate');
    $batch = $batches[0]->refresh();
    expect($batch->status)->toBe(ImportBatchStatus::Ready)
        ->and($batch->validations()->findOrFail($batch->current_validation_id)->inline_mapping['bindings'])->toMatchArray(['reference' => 5]);
});

it('suggests formats from the bounded typed date sample and preserves explicit format choices', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $header = $records = '';
    foreach (['A' => 'Native', 'B' => 'ISO', 'C' => 'Ambiguous', 'D' => 'Mixed', 'E' => 'Ordinary', 'F' => 'Time only'] as $column => $label) {
        $header .= '<c r="'.$column.'1" t="inlineStr"><is><t>'.$label.'</t></is></c>';
    }
    foreach ([2, 3] as $position) {
        $records .= '<row r="'.$position.'"><c r="A'.$position.'" s="1"><v>44000</v></c>'
            .'<c r="B'.$position.'" t="inlineStr"><is><t>2026-12-01</t></is></c>'
            .'<c r="C'.$position.'" t="inlineStr"><is><t>01/02/2026</t></is></c>'
            .($position === 2 ? '<c r="D2" s="1"><v>44000</v></c>' : '<c r="D3" t="inlineStr"><is><t>2026-12-01</t></is></c>')
            .'<c r="E'.$position.'"><v>44000</v></c><c r="F'.$position.'" s="2"><v>0</v></c></row>';
    }
    $styles = '<styleSheet xmlns="'.Workbook::NS.'"><cellXfs count="3"><xf numFmtId="0"/><xf numFmtId="14" applyNumberFormat="1"/>'
        .'<xf numFmtId="20" applyNumberFormat="1"/></cellXfs></styleSheet>';
    $stream = Workbook::create('<row r="1">'.$header.'</row>'.$records, overrides: ['xl/styles.xml' => $styles]);
    $batch = PublishedImport::create($owner, $source, UploadedFile::fake()->createWithContent('dates.xlsx', stream_get_contents($stream)));
    fclose($stream);

    ingestionPanelActor($owner, $source);
    $path = 'mountedActions.0.data.';
    $mapping = Livewire::test(ViewImport::class, ['record' => $batch->id])->mountAction('mapping');
    $mapping->set($path.'bindings.transaction_date', '1')->assertSet($path.'settings.date_format', 'excel_serial')
        ->assertMountedActionModalSee('sampled cells are native Excel dates');
    $mapping->set($path.'bindings.transaction_date', '2')->assertSet($path.'settings.date_format', 'Y-m-d')
        ->assertMountedActionModalSee('The sample suggests Y-m-d')->assertMountedActionModalSee('2026-12-01');
    foreach ([3, 4, 5, 6] as $column) {
        $mapping->set($path.'bindings.transaction_date', (string) $column)
            ->assertSet($path.'settings.date_format', null)->assertMountedActionModalSee('The sample did not identify one supported format');
    }
    $mapping->set($path.'settings.date_format', 'm/d/Y')->set($path.'bindings.transaction_date', '1')
        ->set($path.'settings.decimal_separator', ',')->assertSet($path.'settings.date_format', 'm/d/Y');

    $analyst = User::factory()->create();
    addTestMember($source->organization, $analyst, OrganizationRole::Analyst);
    ingestionPanelActor($analyst, $source);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->mountAction('mapping')
        ->set($path.'bindings.transaction_date', '2')->assertSet($path.'settings.date_format', 'Y-m-d')
        ->assertMountedActionModalSee('The sample suggests Y-m-d')->assertMountedActionModalDontSee('2026-12-01');
});

it('shares downstream readiness with preparation and permits a deliberate missing reference warning', function (): void {
    [$owner, $source] = ingestionPanelSource();
    $batch = PublishedImport::create($owner, $source, "date,amount,currency,id,reference\n2026-12-01,100.00,USD,ORD001,REF001\n");
    ingestionPanelActor($owner, $source);
    app(TenantContext::class)->runForMember($owner, $source->organization_id, fn () => app(RegisterTransactionSourceContract::class)
        ->execute($owner, $source->id, TransactionIdentityMode::StableExternal, new SourceIdentityBasis('Orders', 'Order ID', 'Lifetime')));
    $url = '/app/'.$batch->organization_id.'/imports/'.$batch->id;
    $mapping = exampleMappingState();
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('mapping', data: $mapping)->assertHasNoActionErrors();
    runCustomerStage($batch, 'validate');
    $this->get($url)->assertOk()->assertSee('Financial validation')->assertSee('Passed')->assertSee('Validation warnings')
        ->assertSee('Transaction reference is unmapped')->assertSee(__('ingestion.normalization_external_id_needed'));
    $mapping = exampleMappingState(['external_id' => 4]);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('mapping', data: $mapping)->assertHasNoActionErrors();
    runCustomerStage($batch, 'validate');
    $this->get($url)->assertOk()->assertSee(__('ingestion.normalization_assertion_needed'));
    $mapping['settings']['stable_external_id'] = true;
    Livewire::test(ViewImport::class, ['record' => $batch->id])->callAction('mapping', data: $mapping)->assertHasNoActionErrors();
    runCustomerStage($batch, 'validate');
    $id = $batch->refresh()->current_validation_id;
    $review = Livewire::test(ViewImport::class, ['record' => $batch->id])->mountAction('confirmImport', ['validation' => $id]);
    $review->assertMountedActionModalSee('Prepare anyway')->assertMountedActionModalSee('Transaction reference is unmapped')->assertMountedActionModalSee('ORD001');
    $modal = $review->getMountedActionModalHtml();
    expect(strpos($modal, 'id="preparation-freeze"'))->toBeGreaterThan(strpos($modal, 'class="fi-modal-footer-actions"'))
        ->and($modal)->toContain('aria-describedby="preparation-freeze"');
    $review->callMountedAction()->assertHasNoActionErrors();
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Prepared);
    Livewire::test(ViewImport::class, ['record' => $batch->id])->assertActionHidden('mapping');

    $widthWarning = PublishedImport::create($owner, $source, "date,amount,currency,id,reference\n2026-12-01,200.00,USD,ORD002,REF002,extra\n");
    $mapping['bindings']['reference'] = 5;
    Livewire::test(ViewImport::class, ['record' => $widthWarning->id])->callAction('mapping', data: $mapping)->assertHasNoActionErrors();
    runCustomerStage($widthWarning, 'validate');
    $validation = $widthWarning->refresh()->currentValidation;
    expect($validation->summary['warnings'])->toBe(1);
    Livewire::test(ViewImport::class, ['record' => $widthWarning->id])->mountAction('confirmImport', ['validation' => $validation->id])
        ->assertMountedActionModalSee('Transaction reference mapped')->assertMountedActionModalSee('Prepare anyway')
        ->callMountedAction()->assertHasNoActionErrors();
});
