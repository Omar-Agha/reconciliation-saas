<?php

declare(strict_types=1);

namespace Tests\Fixtures\Reconciliation;

use App\Models\User;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Reconciliation\Actions\AdmitRun;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Runs\RunRequest;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Jobs\NormalizePreparedImport;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\Fixtures\Transactions\ExecutionFixture;
use Tests\Fixtures\Transactions\NormalizationFixture;

final readonly class RunFixture
{
    public function __construct(
        public NormalizationFixture $left,
        public NormalizationFixture $right,
        public User $actor,
        public int $organizationId,
        public int $configurationId,
        public int $versionId,
    ) {}

    public static function create(ReconciliationPurpose $purpose = ReconciliationPurpose::OrderCollection, bool $stableRight = false): self
    {
        Bus::fake([NormalizePreparedImport::class]);
        $left = NormalizationFixture::create();
        $right = NormalizationFixture::create($stableRight, $left);
        $actor = $left->fixture->actor;
        $org = $left->fixture->source->organization_id;

        return app(TenantContext::class)->runForMember($actor, $org, function () use ($left, $right, $actor, $org, $purpose): self {
            $manage = app(ManageConfigurations::class);
            $id = $manage->createDraft($actor, 'Independent exports', $purpose,
                $left->fixture->source->id, $purpose->leftRole(), $right->fixture->source->id, $purpose->rightRole(), true);
            $version = $manage->publishAndActivate($actor, $id, new MatchingPolicy(8));

            return new self($left, $right, $actor, $org, $id, $version->id);
        });
    }

    /** @template T @param \Closure(): T $callback @return T */
    public function asMember(\Closure $callback): mixed
    {
        return app(TenantContext::class)->runForMember($this->actor, $this->organizationId, $callback);
    }

    public function request(?string $uuid = null, ?string $currency = null): RunRequest
    {
        return new RunRequest($this->configurationId, '2026-09-17', '2026-10-10', '2026-09-17', '2026-10-11',
            $currency, $uuid ?? (string) Str::uuid());
    }

    public function admit(?RunRequest $request = null): RunDetails
    {
        return $this->asMember(fn () => app(AdmitRun::class)->execute($this->actor, $request ?? $this->request()));
    }

    public function publish(ImportBatch $batch, bool $stable = true): void
    {
        $execution = ExecutionFixture::start($batch, $this->actor, $stable);
        ExecutionFixture::deliver($this->organizationId, $execution->id);
    }
}
