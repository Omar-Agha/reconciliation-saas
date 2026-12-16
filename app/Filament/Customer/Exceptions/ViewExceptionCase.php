<?php

declare(strict_types=1);

namespace App\Filament\Customer\Exceptions;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\ExceptionCaseResource;
use App\Filament\Customer\Transactions\TransactionDisplay;
use App\Models\User;
use App\Modules\Exceptions\CaseQueries;
use App\Modules\Exceptions\CaseStatus;
use App\Modules\Exceptions\Classification;
use App\Modules\Exceptions\ExceptionCase;
use App\Modules\Exceptions\ReviewAction;
use App\Modules\Exceptions\ReviewCases;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Livewire\Attributes\Url;

final class ViewExceptionCase extends ViewRecord
{
    protected static string $resource = ExceptionCaseResource::class;

    protected string $view = 'filament.customer.exceptions.case';

    #[Url]
    public ?int $occurrence = null;

    public function getTitle(): string
    {
        return __('exceptions.number', ['id' => $this->getRecord()->getKey()]);
    }

    /** @return array<string,mixed> */
    protected function getViewData(): array
    {
        return app(CustomerAccess::class)->run(fn (User $actor) => app(CaseQueries::class)
            ->detail($actor, (int) $this->getRecord()->getKey(), $this->occurrence));
    }

    protected function getHeaderActions(): array
    {
        return array_map(fn (ReviewAction $action) => $this->reviewAction($action), [
            ReviewAction::Acknowledge, ReviewAction::Assign, ReviewAction::Classify, ReviewAction::Note, ReviewAction::Resolve, ReviewAction::Reopen,
        ]);
    }

    private function reviewAction(ReviewAction $operation): Action
    {
        $case = $this->getRecord();
        abort_unless($case instanceof ExceptionCase, 404);
        $status = $case->status;

        return Action::make($operation->value)->label(__('exceptions.actions.'.$operation->value))
            ->visible(match ($operation) {
                ReviewAction::Acknowledge => $status === CaseStatus::Open,
                ReviewAction::Resolve => $status === CaseStatus::Investigating,
                ReviewAction::Reopen => $status === CaseStatus::Resolved,
                default => $status !== CaseStatus::Resolved,
            })
            ->color($operation === ReviewAction::Acknowledge ? 'primary' : 'gray')
            ->modalDescription($operation === ReviewAction::Resolve ? __('exceptions.administrative_help') : null)
            ->schema([
                ReviewForm::intent(function (User $actor) use ($operation, $case): array {
                    $detail = app(CaseQueries::class)->detail($actor, $case->id, $this->occurrence);

                    return [$operation->value, $case->id, $detail['case']->version, $detail['selectedEvidence']->id];
                }),
                ...$this->fields($operation, $case),
            ])->action(function (array $data, Action $action) use ($operation, $case): void {
                ReviewForm::submit($data['intent'], $action, function (User $actor, int $member, string $uuid, array $context) use ($operation, $case, $data): array {
                    abort_unless($context[0] === $operation->value && $context[1] === $case->id, 403);

                    return app(ReviewCases::class)->work($actor, $member, $uuid, $case->id, (int) $context[2], (int) $context[3], $operation, [
                        'assignee' => TransactionDisplay::filterId($data['assignee'] ?? null),
                        'classification' => $data['classification'] ?? null, 'note' => $data['note'] ?? null,
                        'reason' => $data['reason'] ?? null, 'explanation' => $data['explanation'] ?? null,
                        'decision' => TransactionDisplay::filterId($data['decision'] ?? null),
                    ]);
                });
            });
    }

    /** @return list<Select|Textarea|TextInput> */
    private function fields(ReviewAction $action, ExceptionCase $case): array
    {
        $explanation = Textarea::make('explanation')->label(__('exceptions.explanation'))->maxLength(500);
        $reasons = fn (array $values): array => array_combine($values, array_map(fn (string $value): string => __('exceptions.reasons.'.$value), $values));

        return match ($action) {
            ReviewAction::Assign => [
                Select::make('assignee')->label(__('exceptions.assignee'))->placeholder(__('exceptions.unassigned'))->searchable()
                    ->default($case->assignee_membership_id)
                    ->options(fn (): array => app(CustomerAccess::class)->run(fn (User $actor) => app(CaseQueries::class)->assignees($actor)))
                    ->getSearchResultsUsing(fn (string $search): array => app(CustomerAccess::class)->run(fn (User $actor) => app(CaseQueries::class)->assignees($actor, $search)))
                    ->getOptionLabelUsing(fn ($value): ?string => app(CustomerAccess::class)->run(
                        fn (User $actor) => app(CaseQueries::class)->assignees($actor, id: (int) $value)[(int) $value] ?? null)),
                $explanation->helperText(__('exceptions.assignment_reason')),
            ],
            ReviewAction::Classify => [
                Select::make('classification')->label(__('exceptions.classification'))->required()->default($case->classification?->value)
                    ->options(array_combine(array_column(Classification::cases(), 'value'),
                        array_map(fn (Classification $item) => __('exceptions.classifications.'.$item->value), Classification::cases()))),
                $explanation->helperText(__('exceptions.classification_reason')),
            ],
            ReviewAction::Note => [Textarea::make('note')->label(__('exceptions.note'))->helperText(__('exceptions.note_help'))->required()->maxLength(2000)],
            ReviewAction::Resolve => [
                Select::make('reason')->label(__('exceptions.disposition'))->options($reasons(['no_action', 'explained', 'addressed']))->required()->live(),
                $explanation->required(),
                TextInput::make('decision')->label(__('exceptions.decision_id'))->integer()->minValue(1)
                    ->visible(fn (Get $get): bool => $get('reason') === 'addressed')->required(),
            ],
            ReviewAction::Reopen => [
                Select::make('reason')->label(__('exceptions.reason'))->options($reasons(['new_evidence', 'reconsider']))->required(),
                $explanation->required(),
            ],
            default => [],
        };
    }
}
