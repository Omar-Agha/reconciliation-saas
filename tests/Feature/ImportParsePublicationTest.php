<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Ingestion\Actions\ImportWorkLease;
use App\Modules\Ingestion\Actions\StartImportParsing;
use App\Modules\Ingestion\Actions\UploadImportBatch;
use App\Modules\Ingestion\Models\ImportParsePublication;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Queries\ImportPreviewQuery;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Ingestion\PublishedImport;
use Tests\Fixtures\Transactions\PersistenceFixture;

it('requires an exact original, live revision, accurate cardinality and atomic current pointer', function (): void {
    $fixture = PersistenceFixture::create();
    $source = $fixture->source;
    $owner = $fixture->actor;
    $batch = app(UploadImportBatch::class)->execute($owner, $source->organization_id, $source->id,
        UploadedFile::fake()->createWithContent('ledger.csv', "date,amount\n2026-12-05,1.00\n"))->batch;
    $batch = app(TenantContext::class)->runForMember($owner, $source->organization_id, fn () => app(StartImportParsing::class)
        ->execute($owner, $batch->id, ['header' => 1, 'delimiter' => ',']));
    ImportWorkLease::claim($batch, (string) Str::uuid());
    $data = [
        'organization_id' => $batch->organization_id, 'data_source_id' => $batch->data_source_id,
        'import_batch_id' => $batch->id, 'parsing_revision' => $batch->processing_revision,
        'parser_version' => $batch->parser_version, 'parser_config' => $batch->getRawOriginal('parser_config'),
        'parser_metadata' => '{}', 'header_evidence' => '{}', 'record_count' => 0,
        'file_sha256' => $batch->file_sha256, 'file_size' => $batch->file_size,
        'evidence_verified_at' => now(), 'published_at' => now(), 'actor_label' => 'fixture',
    ];

    foreach ([
        ['organization_id' => $batch->organization_id + 1],
        ['data_source_id' => $batch->data_source_id + 1],
        ['import_batch_id' => $batch->id + 1],
        ['parsing_revision' => $batch->processing_revision + 1],
        ['file_sha256' => str_repeat('0', 64)],
    ] as $invalid) {
        expect(fn () => DB::table('import_parse_publications')->insert($invalid + $data))
            ->toThrow(QueryException::class, 'live first parse of the canonical original');
    }
    expect(fn () => DB::table('import_parse_publications')->insert(['record_count' => 1] + $data))
        ->toThrow(QueryException::class, 'row count does not match');
    expect(fn () => DB::table('import_batches')->where('id', $batch->id)->update([
        'published_revision' => $batch->processing_revision, 'status' => 'awaiting_mapping',
        'parser_metadata' => '{"record_count":0,"header":{}}',
        'parse_due_at' => null, 'parse_attempt_token' => null, 'parse_lease_until' => null,
    ]))->toThrow(QueryException::class, 'metadata must match');
    expect(fn () => DB::transaction(fn () => DB::table('import_parse_publications')->insert($data)))
        ->toThrow(PDOException::class, 'atomic current pointer');
    expect(fn () => DB::transaction(function () use ($batch, $data): void {
        DB::table('import_parse_publications')->insert($data);
        DB::table('import_batches')->where('id', $batch->id)->update([
            'published_revision' => $batch->processing_revision, 'status' => 'awaiting_mapping',
            'parser_metadata' => '{"record_count":42,"header":{}}',
        ]);
    }))->toThrow(QueryException::class, 'metadata must match');
    expect(ImportParsePublication::query()->count())->toBe(0)
        ->and($batch->refresh()->published_revision)->toBeNull();
});

it('protects historical rows and validation links independently of the current pointer', function (): void {
    $fixture = PersistenceFixture::create();
    $actor = $fixture->actor;
    $source = $fixture->source;
    $batch = PublishedImport::create($actor, $source, "date,amount,currency,external\ninvalid,3.01,USD,CURRENT\n");
    $invalid = $fixture->validate($batch, false);
    $batch->refresh();
    $current = $batch->currentPublication();
    $historicalRevision = $current->parsing_revision - 1;
    $row = Arr::except($current->rows()->sole()->getRawOriginal(), 'id');
    $cells = json_decode($row['cells'], true, flags: JSON_THROW_ON_ERROR);
    $cells[3]['value'] = 'HISTORICAL-SECRET';

    DB::beginTransaction();
    try {
        // Seed an older partition with DDL limited to the guarded test database.
        // The production guards and scoped FKs are active for all assertions below.
        $rowId = DB::transaction(function () use ($current, $historicalRevision, $row, $cells): int {
            DB::statement('ALTER TABLE import_rows DISABLE TRIGGER import_rows_protect');
            DB::statement('ALTER TABLE import_parse_publications DISABLE TRIGGER import_parse_publications_first_parse');
            DB::statement('ALTER TABLE import_parse_publications DISABLE TRIGGER import_parse_publications_attached');
            $rowId = DB::table('import_rows')->insertGetId([
                'processing_revision' => $historicalRevision, 'cells' => json_encode($cells, JSON_THROW_ON_ERROR),
            ] + $row);
            DB::table('import_parse_publications')->insert([
                'parsing_revision' => $historicalRevision, 'parser_version' => 1,
            ] + $current->getRawOriginal());
            DB::statement('ALTER TABLE import_rows ENABLE TRIGGER import_rows_protect');
            DB::statement('ALTER TABLE import_parse_publications ENABLE TRIGGER import_parse_publications_first_parse');
            DB::statement('ALTER TABLE import_parse_publications ENABLE TRIGGER import_parse_publications_attached');

            return $rowId;
        });
        $validation = [
            'parsing_revision' => $historicalRevision, 'revision' => $invalid->revision + 1,
            'request_key' => (string) Str::uuid(), 'status' => 'pending', 'summary' => null, 'completed_at' => null,
        ] + Arr::except($invalid->getRawOriginal(), 'id');
        foreach ([
            ['organization_id' => $batch->organization_id + 1],
            ['data_source_id' => $batch->data_source_id + 1],
            ['import_batch_id' => $batch->id + 1],
            ['parsing_revision' => $current->parsing_revision + 1],
        ] as $unlinked) {
            expect(fn () => DB::transaction(fn () => DB::table('import_validations')->insert($unlinked + $validation)))
                ->toThrow(QueryException::class, 'import_validations_evidence_fk');
        }
        $validationId = DB::table('import_validations')->insertGetId($validation);
        $issues = DB::table('import_validation_errors')->where('import_validation_id', $invalid->id)->sole();
        DB::table('import_validation_errors')->insert([
            'organization_id' => $batch->organization_id, 'import_batch_id' => $batch->id, 'import_validation_id' => $validationId,
            'import_row_id' => $rowId, 'parsing_revision' => $historicalRevision, 'issues' => $issues->issues,
        ]);

        DB::table('import_validations')->where('id', $validationId)->update(
            Arr::only($invalid->getRawOriginal(), ['status', 'summary', 'completed_at']),
        );

        $partition = DB::table('import_parse_publications')->where('import_batch_id', $batch->id)->where('parsing_revision', $historicalRevision);
        expect(fn () => DB::transaction(fn () => (clone $partition)->update(['actor_label' => 'tampered'])))->toThrow(QueryException::class, 'publications are immutable')
            ->and(fn () => DB::transaction(fn () => (clone $partition)->delete()))->toThrow(QueryException::class, 'publications are immutable')
            ->and(fn () => DB::transaction(fn () => DB::table('import_rows')->insert(['processing_revision' => $historicalRevision, 'source_position' => 99] + $row)))
            ->toThrow(QueryException::class, 'Published source rows are immutable')
            ->and(fn () => DB::transaction(fn () => DB::table('import_rows')->where('id', $rowId)->update(['cells' => '[]'])))
            ->toThrow(QueryException::class, 'Source row values are immutable')
            ->and(fn () => DB::transaction(fn () => DB::table('import_rows')->where('id', $rowId)->delete()))
            ->toThrow(QueryException::class, 'Published source rows are immutable')
            ->and(fn () => DB::transaction(fn () => DB::statement('TRUNCATE import_rows CASCADE')))
            ->toThrow(QueryException::class, 'Published source rows are immutable');

        $staleBatch = $batch->replicate();
        $staleBatch->id = $batch->id;
        $staleBatch->processing_revision = $historicalRevision;
        expect(ImportRow::query()->staged($staleBatch)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table('import_batches')->where('id', $batch->id)->update(['published_revision' => $historicalRevision])))
            ->toThrow(QueryException::class, 'Published import structure is immutable')
            ->and(fn () => DB::transaction(fn () => DB::table('import_batches')->where('id', $batch->id)->update(['current_validation_id' => $validationId])))
            ->toThrow(QueryException::class, 'import_batches_current_validation_fk')
            ->and(fn () => DB::transaction(fn () => DB::table('import_parse_publications')->insert(['parsing_revision' => 999] + $current->getRawOriginal())))
            ->toThrow(QueryException::class, 'live first parse');

        $preview = app(ImportPreviewQuery::class);
        $tenant = app(TenantContext::class);
        expect($tenant->runForMember($actor, $batch->organization_id, fn () => $preview->source($actor, $batch->id)->items()[0]->cells[3]['value']))
            ->toBe('CURRENT')
            ->and($tenant->runForMember($actor, $batch->organization_id, fn () => $preview->source($actor, $batch->id, $validationId, 2)->items()[0]->id))
            ->toBe($rowId);
        $other = createTestOrganization($actor, 'Other organization');
        expect(fn () => $tenant->runForMember($actor, $other->id, fn () => $preview->source($actor, $batch->id, $validationId)))
            ->toThrow(ModelNotFoundException::class);

        $url = '/app/'.$batch->organization_id.'/imports/'.$batch->id.'/validation/'.$validationId.'?position=2&source=1';
        $this->actingAs($actor)->get($url)->assertOk()
            ->assertSee('Parser v1, publication '.$historicalRevision)->assertSee('HISTORICAL-SECRET')->assertDontSee('CURRENT');
        $viewer = User::factory()->create();
        addTestMember($source->organization, $viewer, OrganizationRole::Viewer);
        expect(fn () => $tenant->runForMember($viewer, $batch->organization_id, fn () => $preview->source($viewer, $batch->id, $validationId)))
            ->toThrow(AuthorizationException::class);
        $this->actingAs($viewer)->get($url)->assertOk()
            ->assertSee('Parser v1, publication '.$historicalRevision)->assertDontSee('HISTORICAL-SECRET')->assertDontSee('CURRENT');
    } finally {
        DB::rollBack();
    }
});

it('preserves the Prepared publication and confirmation across direct mutations', function (): void {
    $batch = PersistenceFixture::create()->prepare('immutable', stable: false);
    expect(fn () => DB::table('import_batches')->where('id', $batch->id)->update(['published_revision' => null, 'parser_metadata' => null]))
        ->toThrow(QueryException::class, 'Prepared imports are immutable')
        ->and($batch->currentValidation->publication()->parsing_revision)->toBe($batch->published_revision);
});
