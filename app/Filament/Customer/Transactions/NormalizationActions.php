<?php

declare(strict_types=1);

namespace App\Filament\Customer\Transactions;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\ImportBatchResource;
use App\Filament\Customer\Resources\NormalizationRunResource;
use App\Models\User;
use App\Modules\Transactions\Actions\RetryNormalization;
use App\Modules\Transactions\Actions\StartNormalization;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Normalization\NormalizationException;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use App\Modules\Transactions\Queries\CustomerNormalizationAdmission;
use App\Modules\Transactions\Queries\CustomerNormalizationRun;
use App\Modules\Transactions\Queries\NormalizationAdmission;
use App\Modules\Transactions\Queries\NormalizationStatusQuery;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;

final class NormalizationActions
{
    public static function admission(int $batchId): ?NormalizationAdmission
    {
        return app(CustomerAccess::class)->run(fn (User $actor): ?NormalizationAdmission => app(CustomerNormalizationAdmission::class)->find($actor, $batchId));
    }

    public static function run(int $runId): CustomerNormalizationRun
    {
        return app(CustomerAccess::class)->run(fn (User $actor): CustomerNormalizationRun => app(NormalizationStatusQuery::class)->customerRun($actor, $runId));
    }

    public static function start(int $batchId): Action
    {
        return Action::make('normalize')->label(__('transactions.normalize'))->icon(Heroicon::OutlinedPlay)
            ->authorize(fn (): bool => self::admission($batchId)?->canStart === true)
            ->requiresConfirmation()->modalWidth('4xl')->stickyModalFooter()
            ->modalHeading(__('transactions.start_normalization'))
            ->modalDescription(__('transactions.normalization_review_intro'))
            ->modalSubmitActionLabel(__('transactions.start_normalization'))
            ->modalContent(fn (): View => view('filament.customer.transactions.confirm-normalization', app(CustomerAccess::class)->run(
                fn (User $actor): array => app(CustomerNormalizationAdmission::class)->review($actor, $batchId),
            )))
            ->schema(fn (): array => self::admission($batchId)?->source?->mode === TransactionIdentityMode::StableExternal
                ? [Checkbox::make('assure')->default(false)->label(__('transactions.attest'))->accepted()->required()]
                : [])
            ->action(function (array $data, Action $action) use ($batchId): void {
                $admission = self::admission($batchId);
                if ($admission?->executionId !== null) {
                    return;
                }
                abort_unless($admission?->canStart && $admission->pin !== null && $admission->source !== null, 403);

                try {
                    $pin = $admission->pin;
                    $assure = $admission->source->mode === TransactionIdentityMode::StableExternal
                        && in_array($data['assure'] ?? null, [true, 1, '1'], true);
                    app(CustomerAccess::class)->run(fn (User $actor) => app(StartNormalization::class)
                        ->execute($actor, $pin->sourceId, $pin->batchId, $pin->validationId, $assure));
                } catch (NormalizationException|NormalizationStorageException $exception) {
                    Notification::make()->danger()->title(__('transactions.admission_error'))->send();
                    $action->halt();
                }

                Notification::make()->success()->title(__('transactions.requested'))->send();
            });
    }

    /** @param \Closure(): ?int $executionId */
    public static function retry(\Closure $executionId): Action
    {
        $source = fn (?int $id): ?int => $id === null ? null : app(CustomerAccess::class)->run(
            fn (User $actor): ?int => app(NormalizationStatusQuery::class)->retrySource($actor, $id),
        );

        return Action::make('retryNormalization')->label(__('transactions.retry'))->icon(Heroicon::OutlinedArrowPath)
            ->authorize(fn (): bool => $source($executionId()) !== null)
            ->requiresConfirmation()->modalDescription(__('transactions.retry_explanation'))->modalSubmitActionLabel(__('transactions.retry'))
            ->action(function (Action $action) use ($executionId, $source): void {
                $id = $executionId();
                $sourceId = $source($id);
                abort_unless($id !== null && $sourceId !== null, 403);

                try {
                    app(CustomerAccess::class)->run(fn (User $actor) => app(RetryNormalization::class)->execute($actor, $sourceId, $id));
                } catch (NormalizationException|NormalizationStorageException $exception) {
                    Notification::make()->danger()->title(__('transactions.retry_error'))->send();
                    $action->halt();
                }

                Notification::make()->success()->title(__('transactions.retry_requested'))->send();
            });
    }

    public static function runUrl(int $id): string
    {
        return NormalizationRunResource::getUrl('view', ['record' => $id]);
    }

    public static function sourceEvidenceUrl(int $id): string
    {
        return ImportBatchResource::getUrl('view', ['record' => $id, 'source' => 1]).'#source-preview';
    }

    public static function importUrl(int $id, ?int $validationId = null): string
    {
        return $validationId === null
            ? ImportBatchResource::getUrl('view', ['record' => $id])
            : ImportBatchResource::getUrl('validation', ['record' => $id, 'validation' => $validationId]);
    }
}
