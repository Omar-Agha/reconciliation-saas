<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Actions;

use App\Modules\Ingestion\Queries\PreparedImportQuery;
use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Normalization\CommitNormalization;
use App\Modules\Transactions\Normalization\NormalizationAuthority;
use App\Modules\Transactions\Normalization\NormalizationClaimLost;
use App\Modules\Transactions\Normalization\NormalizationException;
use App\Modules\Transactions\Normalization\NormalizationLifecycle;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use App\Modules\Transactions\Normalization\NormalizerVersions;
use Illuminate\Support\Facades\Log;
use Throwable;

/** @internal Handles one delivery slice under the middleware's organization-only context. */
final readonly class RunNormalization
{
    private const SLICE_NS = 30_000_000_000;

    private const PAGE_START_MARGIN_NS = 12_000_000_000;

    private const PAGE_BUDGET_NS = 8_000_000_000;

    private const PUBLICATION_MARGIN_NS = 5_000_000_000;

    public function __construct(
        private NormalizationLifecycle $lifecycle,
        private NormalizationAuthority $authority,
        private PreparedImportQuery $prepared,
        private CommitNormalization $commit,
        private NormalizerVersions $versions,
        private CurrencyCatalog $catalog,
    ) {}

    public function execute(int $organizationId, int $executionId, int $revision): void
    {
        $started = hrtime(true);
        $deadline = $started + self::SLICE_NS;
        $scope = ['organization_id' => $organizationId, 'execution_id' => $executionId, 'work_revision' => $revision];
        try {
            $claim = $this->lifecycle->claim($organizationId, $executionId, $revision);
        } catch (Throwable) {
            Log::warning('normalization.claim_unavailable', $scope);

            return;
        }
        if ($claim === null) {
            return;
        }

        try {
            $execution = $this->authority->transaction(fn () => $this->authority->live($claim)->first())
                ?? throw new NormalizationClaimLost;
            $this->versions->resolve($execution->normalizer_version);
            if (! $this->catalog->supports($execution->catalog_version)) {
                throw new NormalizationException(NormalizationFailure::CatalogUnavailable);
            }

            while ($deadline - hrtime(true) >= self::PAGE_START_MARGIN_NS) {
                $pageDeadline = hrtime(true) + self::PAGE_BUDGET_NS;
                $page = $this->prepared->normalizationPage($claim);
                $pageWriteStarted = hrtime(true);
                $claim = $this->commit->page($claim, $page, $pageDeadline);
                Log::debug('normalization.page_committed', $scope + [
                    'last_source_position' => $claim->cursor, 'row_count' => count($page->rows),
                    'transaction_ms' => (int) ((hrtime(true) - $pageWriteStarted) / 1_000_000),
                ]);

                if ($page->exhausted) {
                    if ($deadline - hrtime(true) >= self::PUBLICATION_MARGIN_NS) {
                        $publicationStarted = hrtime(true);
                        $this->commit->publish($claim);
                        Log::info('normalization.published', $scope + [
                            'transaction_ms' => (int) ((hrtime(true) - $publicationStarted) / 1_000_000),
                        ]);

                        return;
                    }

                    break;
                }
            }

            $this->lifecycle->yield($claim);
        } catch (NormalizationClaimLost) {
            Log::debug('normalization.claim_lost', $scope);
        } catch (Throwable $failure) {
            if ($failure instanceof NormalizationStorageException && $failure->sqlState === 'P3401') {
                Log::debug('normalization.claim_lost', $scope);

                return;
            }

            $code = match (true) {
                $failure instanceof NormalizationException => $failure->failure,
                $failure instanceof NormalizationStorageException && $failure->retryable() => null,
                default => NormalizationFailure::PreparedContract,
            };

            try {
                $this->lifecycle->fail($claim, $code);
                Log::notice('normalization.processing_failed', $scope + ['reason' => $code === null ? 'retryable_storage' : $code->value]);
            } catch (Throwable) {
                Log::warning('normalization.failure_unrecorded', $scope);
            }
        } finally {
            Log::debug('normalization.slice_finished', $scope + [
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
                'peak_php_bytes' => memory_get_peak_usage(true),
            ]);
        }
    }
}
