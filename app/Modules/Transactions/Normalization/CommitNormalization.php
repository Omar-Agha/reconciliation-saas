<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Ingestion\Queries\PreparedNormalizationPage;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Enums\NormalizationStatus;
use Illuminate\Support\Facades\DB;

/** @internal Atomic financial checkpoints and publication. */
final readonly class CommitNormalization
{
    public function __construct(
        private NormalizationAuthority $authority,
        private WriteNormalizationOutcome $writer,
        private RecordAuditEvent $audit,
        private TenantContext $tenant,
    ) {}

    public function page(NormalizationClaim $claim, PreparedNormalizationPage $page, int $deadline): NormalizationClaim
    {
        return $this->authority->transaction(function () use ($claim, $page, $deadline): NormalizationClaim {
            [$scope, $execution] = $this->authority->lockLive($claim);
            $cursor = $claim->cursor;
            $counts = $execution->outcomeCounts();
            if ($page->expectedRowCount !== $execution->expected_row_count || $page->evaluatorVersion !== $claim->pin->evaluatorVersion
                || ($execution->input_exhausted && (! $page->exhausted || $page->rows !== []))) {
                throw new NormalizationException;
            }
            if ($execution->input_exhausted) {
                return $claim;
            }

            foreach ($page->rows as $row) {
                $this->checkDeadline($deadline);
                if ($row->position <= $cursor) {
                    throw new NormalizationException;
                }
                $outcome = $this->writer->write($claim, $row, requireNew: true);

                $cursor = $row->position;
                $counts[$outcome->outcome->value.'_count']++;
            }

            $total = array_sum($counts);
            if ($total > $execution->expected_row_count || $page->exhausted !== ($total === $execution->expected_row_count)) {
                throw new NormalizationException;
            }

            $this->checkDeadline($deadline);
            if ($scope->update([
                ...$counts,
                'last_source_position' => $cursor,
                'input_exhausted' => $page->exhausted,
                'consecutive_failures' => $cursor > $claim->cursor ? 0 : $execution->consecutive_failures,
            ]) !== 1) {
                throw new NormalizationClaimLost;
            }

            return $claim->at($cursor);
        });
    }

    public function publish(NormalizationClaim $claim): void
    {
        $this->authority->transaction(function () use ($claim): void {
            [$scope, $execution] = $this->authority->lockLive($claim);
            $counts = $execution->outcomeCounts();
            if (! $execution->input_exhausted || array_sum($counts) !== $execution->expected_row_count) {
                throw new NormalizationException;
            }

            $observations = DB::table('transaction_observations')->where('organization_id', $execution->organization_id)
                ->where('normalization_execution_id', $execution->id)->where('data_source_id', $execution->data_source_id)
                ->where('import_batch_id', $execution->import_batch_id)->where('parsing_revision', $execution->parsing_revision)
                ->selectRaw('outcome, count(*) as total')->groupBy('outcome')->pluck('total', 'outcome');
            foreach ($counts as $counter => $count) {
                if ((int) $observations->get(substr($counter, 0, -6), 0) !== $count) {
                    throw new NormalizationException;
                }
            }

            $this->audit->execute(AuditAction::NormalizationPublished, $execution, organization: $this->tenant->organization(), metadata: [
                'work_revision' => $execution->work_revision, ...$counts,
            ], actorLabel: 'job:normalize-prepared-import');

            $status = $counts['conflict_count'] + $counts['rejected_count'] === 0
                ? NormalizationStatus::Completed : NormalizationStatus::CompletedWithIssues;
            if ($scope->update([
                'status' => $status->value, 'published_at' => DB::raw('clock_timestamp()'),
                'lease_token' => null, 'lease_until' => null, 'claim_start_position' => null,
                'available_at' => null, 'next_dispatch_at' => null,
            ]) !== 1) {
                throw new NormalizationClaimLost;
            }
        });
    }

    private function checkDeadline(int $deadline): void
    {
        if (hrtime(true) >= $deadline) {
            throw new NormalizationStorageException('57014');
        }
    }
}
