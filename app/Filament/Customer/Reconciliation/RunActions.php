<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\ReconciliationRunResource;
use App\Filament\Customer\Transactions\TransactionDisplay;
use App\Models\User;
use App\Modules\Reconciliation\Actions\AdmitRun;
use App\Modules\Reconciliation\Actions\CancelReconciliation;
use App\Modules\Reconciliation\Actions\RetryReconciliation;
use App\Modules\Reconciliation\Execution\RetryIntent;
use App\Modules\Reconciliation\Queries\ConfigurationDetails;
use App\Modules\Reconciliation\Queries\ExecutionStatus;
use App\Modules\Reconciliation\Queries\ReconciliationExecutionStatus;
use App\Modules\Reconciliation\Runs\RunRequest;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use LogicException;

final class RunActions
{
    public static function start(?ConfigurationDetails $configuration = null, bool $eligible = true): Action
    {
        return Action::make('start')->label(__('reconciliation.start'))
            ->visible(fn (): bool => $eligible && app(CustomerAccess::class)->allows(OrganizationPermission::ExecuteReconciliation))
            ->modalWidth('3xl')->modalDescription(__('reconciliation.transaction_period_help'))
            ->modalSubmitActionLabel(__('reconciliation.start'))->schema(Forms::admission($configuration))
            ->action(function (array $data, Action $action) use ($configuration): void {
                try {
                    $request = new RunRequest(
                        $configuration->id ?? TransactionDisplay::filterId($data['configuration_id'] ?? null) ?? 0,
                        (string) $data['left_from'], (string) $data['left_through'],
                        (string) ($data['independent'] ? ($data['right_from'] ?? '') : $data['left_from']),
                        (string) ($data['independent'] ? ($data['right_through'] ?? '') : $data['left_through']),
                        $data['currency_code'] ?? null, (string) $data['request_uuid'],
                    );
                    $run = app(CustomerAccess::class)->run(fn (User $actor) => app(AdmitRun::class)->execute($actor, $request));
                    $action->redirect(ReconciliationRunResource::getUrl('view', ['record' => $run->id]));
                } catch (ValidationException $failure) {
                    self::invalid($failure, $action);
                }
            });
    }

    public static function status(int $run): ExecutionStatus
    {
        return app(CustomerAccess::class)->run(fn (User $actor): ExecutionStatus => app(ReconciliationExecutionStatus::class)->forRun($actor, $run));
    }

    /** @return list<Action> */
    public static function controls(ExecutionStatus $status): array
    {
        $run = $status->run->id;

        return array_map(fn (string $intent): Action => Action::make($intent)->label(__('reconciliation.'.$intent))
            ->color($intent === 'cancel_run' ? 'danger' : 'gray')->requiresConfirmation()
            ->modalDescription(__('reconciliation.'.$intent.'_help'))
            ->visible(fn (): bool => self::may($status, $intent))
            ->action(function (Action $action) use ($run, $intent): void {
                try {
                    app(CustomerAccess::class)->run(function (User $actor) use ($run, $intent): void {
                        if ($intent === 'cancel_run') {
                            app(CancelReconciliation::class)->execute($actor, $run);
                        } else {
                            app(RetryReconciliation::class)->execute($actor, $run, $intent === 'retry_run' ? RetryIntent::Retry : RetryIntent::Adopt);
                        }
                    });
                } catch (LogicException) {
                    Notification::make()->title(__('reconciliation.'.$intent.'_unavailable'))->warning()->send();
                }
                $action->redirect(ReconciliationRunResource::getUrl('view', ['record' => $run]));
            }), ['cancel_run', 'retry_run', 'adopt_run']);
    }

    public static function may(ExecutionStatus $status, string $intent): bool
    {
        return app(CustomerAccess::class)->run(function (User $actor, TenantContext $tenant) use ($status, $intent): bool {
            $role = $tenant->membership()->role;
            if (! $role->allows(OrganizationPermission::ExecuteReconciliation)) {
                return false;
            }
            $owns = $status->actorId === $actor->id && $status->membershipId === $tenant->membership()->id;

            return match ($intent) {
                'cancel_run' => $owns && $status->cancellationAvailable,
                'retry_run' => $owns && $status->retryEligible,
                'adopt_run' => ! $owns && $status->retryEligible && in_array($role, [OrganizationRole::Owner, OrganizationRole::Admin], true),
                default => false,
            };
        });
    }

    public static function invalid(ValidationException $failure, Action $action): void
    {
        Notification::make()->title($failure->getMessage())->warning()->send();
        $action->halt();
    }
}
