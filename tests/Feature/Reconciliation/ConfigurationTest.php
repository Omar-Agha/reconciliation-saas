<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\DataSources\Enums\DataSourceClassification as Classification;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\ConfigurationStatus;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose as Purpose;
use App\Modules\Reconciliation\Policy\SourceRole;
use App\Modules\Reconciliation\Queries\Configurations;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function reconciliationDraft(User $user, DataSource $left, DataSource $right, Purpose $purpose = Purpose::OrderCollection): int
{
    return app(ManageConfigurations::class)->createDraft(
        $user, 'Monthly evidence', $purpose, $left->id, $purpose->leftRole(), $right->id, $purpose->rightRole(), true,
    );
}

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->organization = createTestOrganization($this->owner);
    $this->left = DataSource::factory()->for($this->organization)->create(['classification' => Classification::Orders]);
    $this->right = DataSource::factory()->for($this->organization)->create(['classification' => Classification::PaymentProvider]);
    $this->tenant = app(TenantContext::class);
    $this->manage = app(ManageConfigurations::class);
    $this->read = app(Configurations::class);
});

it('publishes atomically, treats reordered identical policy as idempotent and versions a reversion', function (): void {
    $this->tenant->runForMember($this->owner, $this->organization->id, function (): void {
        $id = reconciliationDraft($this->owner, $this->left, $this->right);
        expect($this->read->find($this->owner, $id)->status)->toBe(ConfigurationStatus::Draft)
            ->and($this->read->activePolicy($this->owner, $id))->toBeNull();
        $first = $this->manage->publishAndActivate($this->owner, $id, MatchingPolicy::fromInput(['direction_pairs' => ['credit_credit', 'debit_credit']]));
        $same = $this->manage->publishAndActivate($this->owner, $id, MatchingPolicy::fromInput(['direction_pairs' => ['debit_credit', 'credit_credit']]));
        $second = $this->manage->publishAndActivate($this->owner, $id, new MatchingPolicy(8, 3));
        $third = $this->manage->publishAndActivate($this->owner, $id, $first->policy);

        $this->manage->rename($this->owner, $id, 'Renamed configuration');
        $this->left->update(['name' => 'Renamed source']);
        $detail = $this->read->find($this->owner, $id);
        expect($first->number)->toBe(1)->and($same->id)->toBe($first->id)
            ->and($second->number)->toBe(2)->and($third->number)->toBe(3)
            ->and($detail->name)->toBe('Renamed configuration')
            ->and($detail->left['name'])->toBe('Renamed source')
            ->and($detail->left['role'])->toBe(SourceRole::Orders)
            ->and($detail->activePolicy->id)->toBe($third->id)
            ->and($this->read->version($this->owner, $id, 1)->policy->attributes())->toBe($third->policy->attributes())
            ->and($this->read->versions($this->owner, $id, afterVersion: 1, limit: 1)[0]->id)->toBe($second->id)
            ->and($this->read->page($this->owner, afterId: $id))->toBe([])
            ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(0);
        $audit = DB::table('audit_events')->where('action', AuditAction::ReconciliationPolicyPublished->value)
            ->orderBy('id')->get();
        expect($audit)->toHaveCount(3)->and($audit[0]->actor_user_id)->toBe($this->owner->id)
            ->and(json_decode($audit[0]->metadata, true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
                'version_id' => $first->id, 'version_number' => 1, 'strategy_code' => MatchingPolicy::STRATEGY,
            ]);
    });
});

it('retains the unordered pair after archival and permits different purposes with affirmed valid roles', function (): void {
    $this->left->update(['classification' => Classification::Other]);
    $this->right->update(['classification' => Classification::Other]);
    $this->tenant->runForMember($this->owner, $this->organization->id, function (): void {
        $id = reconciliationDraft($this->owner, $this->left, $this->right);
        expect(fn () => reconciliationDraft($this->owner, $this->left, $this->right))->toThrow(ValidationException::class)
            ->and(fn () => reconciliationDraft($this->owner, $this->right, $this->left))->toThrow(ValidationException::class);
        $version = $this->manage->publishAndActivate($this->owner, $id, new MatchingPolicy(8));
        $this->manage->archive($this->owner, $id);
        $this->manage->archive($this->owner, $id);
        expect($this->read->find($this->owner, $id)->status)->toBe(ConfigurationStatus::Archived)
            ->and($this->read->version($this->owner, $id, 1)->id)->toBe($version->id)
            ->and(fn () => reconciliationDraft($this->owner, $this->right, $this->left))->toThrow(ValidationException::class)
            ->and(fn () => $this->manage->publishAndActivate($this->owner, $id, new MatchingPolicy(4)))->toThrow(ValidationException::class);
        $settlement = reconciliationDraft($this->owner, $this->left, $this->right, Purpose::ProviderSettlement);
        expect($settlement)->not->toBe($id)->and($this->read->find($this->owner, $settlement)->right['role'])->toBe(SourceRole::BankAccount)
            ->and(DB::table('reconciliation_purposes')->orderBy('purpose_code')->pluck('allocation_revision')->all())->toBe([0, 0]);

        $this->right->archive($this->owner);
        $this->right->save();
        expect($this->read->find($this->owner, $id)->right['archived'])->toBeTrue()
            ->and(fn () => $this->manage->reactivate($this->owner, $id))->toThrow(ValidationException::class);
        $this->right->restore();
        $this->right->save();
        $this->manage->reactivate($this->owner, $id);
        expect($this->read->find($this->owner, $id)->status)->toBe(ConfigurationStatus::Active)
            ->and($this->read->activePolicy($this->owner, $id)->id)->toBe($version->id);
    });
});

it('requires independent sources, the declared orientation, appropriate classifications and current ownership', function (): void {
    $foreign = DataSource::factory()->for(createTestOrganization(User::factory()->create()))->create();
    $this->tenant->runForMember($this->owner, $this->organization->id, function () use ($foreign): void {
        expect(fn () => reconciliationDraft($this->owner, $this->left, $this->left))->toThrow(ValidationException::class)
            ->and(fn () => reconciliationDraft($this->owner, $this->left, $foreign))->toThrow(ValidationException::class)
            ->and(fn () => reconciliationDraft($this->owner, $this->right, $this->left))->toThrow(ValidationException::class)
            ->and(fn () => $this->manage->createDraft($this->owner, 'Missing confirmation', Purpose::OrderCollection,
                $this->left->id, SourceRole::Orders, $this->right->id, SourceRole::PaymentProvider, false))->toThrow(ValidationException::class)
            ->and(fn () => $this->manage->createDraft($this->owner, 'Wrong role', Purpose::OrderCollection,
                $this->left->id, SourceRole::BankAccount, $this->right->id, SourceRole::PaymentProvider, true))->toThrow(ValidationException::class);
        $this->right->archive($this->owner);
        $this->right->save();
        expect(fn () => reconciliationDraft($this->owner, $this->left, $this->right))->toThrow(ValidationException::class)
            ->and(DB::table('reconciliation_purposes')->count())->toBe(0);
    });
});

it('rejects policies outside the approved inputs', function (array $input): void {
    expect(fn () => MatchingPolicy::fromInput($input))->toThrow(ValidationException::class);
})->with([
    [['direction_pairs' => []]],
    [['direction_pairs' => ['credit_none']]],
    [['direction_pairs' => ['credit_credit', 'credit_credit']]],
    [['direction_pairs' => ['credit_credit'], 'max_forward_days' => -1]],
    [['direction_pairs' => ['credit_credit'], 'max_forward_days' => 4]],
    [['direction_pairs' => ['credit_credit'], 'max_forward_days' => null]],
    [['direction_pairs' => ['credit_credit'], 'max_forward_days' => '2']],
    [['direction_pairs' => ['credit_credit'], 'amount_tolerance' => 0]],
    [['direction_pairs' => ['credit_credit'], 'strategy_code' => 'exact_amount_date']],
    [['direction_pairs' => ['credit_credit'], 'enable_fallback' => true]],
]);

it('enforces tenant membership and exposes history to Analyst and Viewer only through read authority', function (): void {
    $id = $this->tenant->runForMember($this->owner, $this->organization->id, fn () => reconciliationDraft($this->owner, $this->left, $this->right));
    $admin = User::factory()->create();
    addTestMember($this->organization, $admin, OrganizationRole::Admin);
    $this->tenant->runForMember($admin, $this->organization->id,
        fn () => $this->manage->publishAndActivate($admin, $id, new MatchingPolicy(8)));
    foreach ([OrganizationRole::Analyst, OrganizationRole::Viewer] as $role) {
        $reader = User::factory()->create();
        $member = addTestMember($this->organization, $reader, $role);
        $this->tenant->runForMember($reader, $this->organization->id, function () use ($reader, $member, $id): void {
            expect($this->read->versions($reader, $id))->toHaveCount(1)
                ->and(fn () => $this->manage->rename($reader, $id, 'Forbidden'))->toThrow(AuthorizationException::class);
            $member->delete();
            expect(fn () => $this->read->find($reader, $id))->toThrow(AuthorizationException::class);
        });
    }

    $this->tenant->runForMember($admin, $this->organization->id, function () use ($admin, $id): void {
        DB::table('users')->where('id', $admin->id)->update(['email_verified_at' => null]);
        expect(fn () => $this->manage->rename($admin, $id, 'Forbidden'))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->read->find($admin, $id))->toThrow(AuthorizationException::class);
    });
    $platform = User::factory()->create(['is_platform_admin' => true]);
    expect(fn () => $this->tenant->runForMember($platform, $this->organization->id, fn () => $this->read->find($platform, $id)))
        ->toThrow(AuthorizationException::class);
    $other = createTestOrganization($platform);
    $this->tenant->runForMember($platform, $other->id, function () use ($platform, $id): void {
        expect($this->read->page($platform))->toBe([])
            ->and(fn () => $this->read->find($platform, $id))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $this->manage->archive($platform, $id))->toThrow(ModelNotFoundException::class);
    });
});

it('enforces scoped relationships, immutable identity and valid policy via PostgreSQL writes', function (): void {
    $otherOwner = User::factory()->create();
    $other = createTestOrganization($otherOwner);
    $foreign = DataSource::factory()->for($other)->create();
    $this->tenant->runForMember($this->owner, $this->organization->id, function () use ($foreign, $other): void {
        $id = reconciliationDraft($this->owner, $this->left, $this->right);
        $otherRight = DataSource::factory()->for($this->organization)->create(['classification' => Classification::PaymentProvider]);
        $secondId = reconciliationDraft($this->owner, $this->left, $otherRight);
        $version = $this->manage->publishAndActivate($this->owner, $id, new MatchingPolicy(8));
        $otherVersion = $this->manage->publishAndActivate($this->owner, $secondId, new MatchingPolicy(8));
        $record = (array) DB::table('reconciliation_configurations')->find($id);
        unset($record['id'], $record['lower_source_id'], $record['higher_source_id']);
        $record['status'] = 'draft';
        $record['active_version_id'] = null;

        $policy = [...(new MatchingPolicy(8))->attributes(), 'configuration_id' => $id,
            'organization_id' => $this->organization->id, 'version_number' => 2, 'published_by_user_id' => $this->owner->id];

        foreach ([
            fn () => DB::table('reconciliation_purposes')->insert(['organization_id' => $other->id, 'purpose_code' => 'arbitrary']),
            fn () => DB::table('reconciliation_purposes')->where('organization_id', $this->organization->id)->update(['allocation_revision' => 1]),
            fn () => DB::table('reconciliation_configurations')->insert([...$record, 'right_source_id' => $foreign->id]),
            fn () => DB::table('reconciliation_configurations')->where('id', $id)->update(['purpose_code' => 'provider_settlement']),
            fn () => DB::table('reconciliation_configurations')->where('id', $id)->update(['left_source_id' => $this->right->id, 'right_source_id' => $this->left->id]),
            fn () => DB::table('reconciliation_configurations')->where('id', $id)->update(['left_role' => 'bank_account']),
            fn () => DB::table('reconciliation_configurations')->where('id', $id)->update(['active_version_id' => $otherVersion->id]),
            fn () => DB::table('reconciliation_configuration_versions')->where('id', $version->id)->update(['max_forward_days' => 3]),
            fn () => DB::table('reconciliation_configuration_versions')->where('id', $version->id)->delete(),
            fn () => DB::table('reconciliation_configuration_versions')->insert([...$policy, 'strategy_code' => 'exact_amount_date']),
            fn () => DB::table('reconciliation_configuration_versions')->insert([...$policy, 'direction_mask' => 0]),
            fn () => DB::table('reconciliation_configuration_versions')->insert([...$policy, 'max_forward_days' => 4]),
            fn () => DB::table('reconciliation_configuration_versions')->insert([...$policy, 'version_number' => 3]),
            fn () => DB::table('reconciliation_configuration_versions')->insert([...$policy, 'organization_id' => $other->id]),
            fn () => DB::table('reconciliation_configuration_versions')->insert($policy),
        ] as $invalid) {
            expect($invalid)->toThrow(QueryException::class);
        }
        expect($this->read->activePolicy($this->owner, $id)->id)->toBe($version->id);
    });
});

it('rolls back purpose, configuration, policy and activation when recording their audit fails', function (): void {
    $this->tenant->runForMember($this->owner, $this->organization->id, function (): void {
        DB::statement("ALTER TABLE audit_events ADD CONSTRAINT reject_reconciliation_audit CHECK (action <> 'reconciliation.configuration.created')");
        expect(fn () => reconciliationDraft($this->owner, $this->left, $this->right))->toThrow(QueryException::class)
            ->and(DB::table('reconciliation_purposes')->count())->toBe(0)
            ->and(DB::table('reconciliation_configurations')->count())->toBe(0);
        DB::statement('ALTER TABLE audit_events DROP CONSTRAINT reject_reconciliation_audit');
        $id = reconciliationDraft($this->owner, $this->left, $this->right);
        DB::statement("ALTER TABLE audit_events ADD CONSTRAINT reject_reconciliation_audit CHECK (action <> 'reconciliation.policy.published_and_activated')");
        expect(fn () => $this->manage->publishAndActivate($this->owner, $id, new MatchingPolicy(8)))->toThrow(QueryException::class)
            ->and($this->read->find($this->owner, $id)->status)->toBe(ConfigurationStatus::Draft)
            ->and($this->read->versions($this->owner, $id))->toBe([]);
    });
});
