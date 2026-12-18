<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Exceptions\ReviewForm;
use App\Filament\Customer\Reconciliation\Display;
use App\Filament\Customer\Resources\ExceptionCaseResource;
use App\Filament\Customer\Resources\ReconciliationMatchResource;
use App\Models\User;
use App\Modules\Exceptions\CaseQueries;
use App\Modules\Exceptions\ReviewCases;
use App\Modules\Reconciliation\Models\ReconciliationMatch;
use App\Modules\Reconciliation\Queries\CustomerFindings;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Queries\ReconciliationDecision;
use App\Modules\Reconciliation\Queries\Runs;
use App\Modules\Transactions\Queries\CustomerTransactionCatalog;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

final class ViewReconciliationMatch extends ViewRecord
{
    protected static string $resource = ReconciliationMatchResource::class;

    protected string $view = 'filament.customer.reconciliation.match';

    // This read-only page has no record form. Keep projections out of the Livewire snapshot.
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [];
    }

    public function getTitle(): string
    {
        $reference = $this->getRecord()->getAttribute('reference_value');

        return $reference === null ? __('reconciliation.match_number', ['id' => $this->getRecord()->getKey()]) : (string) $reference;
    }

    /** @var array<string,mixed>|null */
    private ?array $viewData = null;

    protected function getViewData(): array
    {
        if ($this->viewData !== null) {
            return $this->viewData;
        }
        $record = $this->getRecord();
        abort_unless($record instanceof ReconciliationMatch, 404);
        $id = (int) $record->getKey();

        return $this->viewData = app(CustomerAccess::class)->run(function (User $actor) use ($record, $id): array {
            $decision = app(FinancialResults::class)->decisions($actor, $record->run_id, $id - 1, 1, current: true)[0] ?? null;
            abort_unless($decision !== null && $decision->id === $id, 404);
            $inputs = app(CustomerFindings::class)->participants($actor, $record->run_id, $decision->left, $decision->right);

            $mayReview = ExceptionCaseResource::canViewAny();
            $run = $mayReview ? app(Runs::class)->find($actor, $record->run_id) : null;
            $reviewCase = $run ? app(CaseQueries::class)->forMatch($actor, $run, $decision) : null;
            $related = $run ? app(CaseQueries::class)->related($actor, $run,
                [$decision->left, $decision->right], $reviewCase?->id)->limit(5)->get()->all() : [];

            return ['reviewCase' => $reviewCase, 'relatedReviews' => $related,
                'mayReview' => $mayReview, 'decision' => $decision, 'left' => $inputs[$decision->left], 'right' => $inputs[$decision->right],
                'leftName' => $record->getAttribute('left_name'), 'rightName' => $record->getAttribute('right_name'),
                'configurationName' => $record->getAttribute('configuration_name'),
                'purpose' => $record->getAttribute('purpose_code'),
                'currentStatus' => ReconciliationDecision::evidenceStatus($decision->leftCurrent, $decision->rightCurrent),
                'externalIds' => app(CustomerTransactionCatalog::class)->externalIdentifiers($actor, [$decision->left, $decision->right]),
                'decisionTime' => Display::decisionTime(CarbonImmutable::parse($decision->decidedAt)),
                'actorName' => User::query()->whereKey($decision->actorId)->value('name'),
                'policy' => app(Runs::class)->policyVersion($actor, $record->run_id)];
        });
    }

    public function investigateAction(): Action
    {
        $id = (int) $this->getRecord()->getKey();

        return ReviewForm::intake(fn () => $this->getViewData())
            ->schema([ReviewForm::intent(fn (User $actor): array => ['match', $id, $this->getViewData()['reviewCase']?->version])])
            ->action(function (array $data, Action $action) use ($id): void {
                ReviewForm::submit($data['intent'], $action, function (User $actor, int $member, string $uuid, array $context) use ($id): array {
                    abort_unless($context[0] === 'match' && $context[1] === $id, 403);

                    return app(ReviewCases::class)->match($actor, $member, $uuid, $id, $context[2] === null ? null : (int) $context[2]);
                });
            });
    }
}
