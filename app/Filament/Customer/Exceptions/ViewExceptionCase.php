<?php

declare(strict_types=1);

namespace App\Filament\Customer\Exceptions;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Reconciliation\Display;
use App\Filament\Customer\Resources\ExceptionCaseResource;
use App\Filament\Customer\Transactions\TransactionDisplay;
use App\Models\User;
use App\Modules\Exceptions\CaseQueries;
use App\Modules\Exceptions\CaseStatus;
use App\Modules\Exceptions\Classification;
use App\Modules\Exceptions\ExceptionCase;
use App\Modules\Exceptions\InvestigationAccess;
use App\Modules\Exceptions\ReviewAction;
use App\Modules\Exceptions\ReviewCases;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Livewire\Attributes\Url;

final class ViewExceptionCase extends ViewRecord
{
    protected static string $resource = ExceptionCaseResource::class;

    protected string $view = 'filament.customer.exceptions.case';

    #[Url]
    public ?int $occurrence = null;

    /** @var array<string,mixed>|null Request-local, never dehydrated into Livewire. */
    private ?array $detail = null;

    // This read-only page has no record form. Keep projections out of the Livewire snapshot.
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [];
    }

    public function getTitle(): string
    {
        $data = $this->getViewData();

        return __('exceptions.number', ['id' => $data['case']->id]).' — '.InvestigationDisplay::subject($data['finding']?->outcome);
    }

    /** @return array<string,mixed> */
    protected function getViewData(): array
    {
        return $this->detail ??= app(CustomerAccess::class)->run(fn (User $actor) => app(CaseQueries::class)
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
        $label = __('exceptions.actions.'.$operation->value);

        return Action::make($operation->value)->label($label)
            ->visible(match ($operation) {
                ReviewAction::Acknowledge => $status === CaseStatus::Open,
                ReviewAction::Resolve => $status === CaseStatus::Investigating,
                ReviewAction::Reopen => $status === CaseStatus::Resolved,
                default => $status !== CaseStatus::Resolved,
            })
            ->color($operation === ReviewAction::Acknowledge ? 'primary' : 'gray')
            ->modalWidth($operation === ReviewAction::Resolve ? Width::Large : Width::Medium)
            ->modalAutofocus()
            ->modalHeading($operation === ReviewAction::Acknowledge ? __('exceptions.confirm_acknowledge', ['id' => $case->id]) : $label)
            ->modalDescription(function () use ($operation): string {
                $occurrence = $this->getViewData()['selectedEvidence'];

                return __('exceptions.occurrence', ['id' => $occurrence->id, 'run' => $occurrence->run_id]).' · '.__('exceptions.help.'.$operation->value);
            })
            ->modalSubmitActionLabel($label)
            ->schema(fn (): array => [
                ReviewForm::intent(function () use ($operation, $case): array {
                    $detail = $this->getViewData();

                    return [$operation->value, $case->id, $detail['case']->version, $detail['selectedEvidence']->id,
                        $operation === ReviewAction::Resolve ? $detail['covering']?->getKey() : null];
                }),
                ...$this->fields($operation, $case),
            ])->action(function (array $data, Action $action) use ($operation, $case): void {
                ReviewForm::submit($data['intent'], $action, function (User $actor, int $member, string $uuid, array $context) use ($operation, $case, $data): array {
                    abort_unless($context[0] === $operation->value && $context[1] === $case->id, 403);
                    $addressed = ($data['reason'] ?? null) === 'addressed';
                    abort_if($addressed && (! ($data['confirm_decision'] ?? false) || ! isset($context[4])), 409, __('exceptions.decision_unavailable'));

                    return app(ReviewCases::class)->work($actor, $member, $uuid, $case->id, (int) $context[2], (int) $context[3], $operation, [
                        'assignee' => TransactionDisplay::filterId($data['assignee'] ?? null),
                        'classification' => $data['classification'] ?? null, 'note' => $data['note'] ?? null,
                        'reason' => $data['reason'] ?? null, 'explanation' => $data['explanation'] ?? null,
                        'decision' => $addressed ? (int) $context[4] : null,
                    ]);
                }, $operation === ReviewAction::Assign && blank($data['assignee'] ?? null));
            });
    }

    /** @return list<Select|Textarea|Radio|Checkbox> */
    private function fields(ReviewAction $action, ExceptionCase $case): array
    {
        $required = fn (Get $get): bool => $case->requiresExplanation($action, match ($action) {
            ReviewAction::Assign => TransactionDisplay::filterId($get('assignee')),
            ReviewAction::Classify => $get('classification'),
            default => null,
        });
        $explanation = Textarea::make('explanation')->label(__($action === ReviewAction::Resolve ? 'exceptions.resolution_explanation' : 'exceptions.explanation'))
            ->maxLength(500)->required($required)->validationMessages(['required' => __('exceptions.reason_required')]);
        $reasons = fn (array $values): array => array_combine($values, array_map(fn (string $value): string => __('exceptions.reasons.'.$value), $values));

        return match ($action) {
            ReviewAction::Assign => [
                Select::make('assignee')->label(__('exceptions.assignee'))->placeholder(__('exceptions.unassigned'))->searchable()->live()
                    ->default($case->assignee_membership_id)->required($case->assignee_membership_id === null)
                    ->notIn(array_filter([$case->assignee_membership_id]))->validationMessages(['not_in' => __('exceptions.same_assignee')])
                    ->hintAction(Action::make('assignMe')->label(__('exceptions.mine_action'))->action(function (Set $set): void {
                        $set('assignee', app(CustomerAccess::class)->run(fn (User $actor) => app(InvestigationAccess::class)->member($actor)->id));
                    }))
                    ->options(fn (): array => app(CustomerAccess::class)->run(fn (User $actor) => app(CaseQueries::class)->assignees($actor)))
                    ->getSearchResultsUsing(fn (string $search): array => app(CustomerAccess::class)->run(fn (User $actor) => app(CaseQueries::class)->assignees($actor, $search)))
                    ->getOptionLabelUsing(fn ($value): ?string => app(CustomerAccess::class)->run(
                        fn (User $actor) => app(CaseQueries::class)->assignees($actor, id: (int) $value)[(int) $value] ?? null)),
                $explanation->helperText(fn (Get $get) => __($required($get) ? 'exceptions.assignment_reason' : 'exceptions.optional')),
            ],
            ReviewAction::Classify => [
                Select::make('classification')->label(__('exceptions.classification'))->required()->live()->default($case->classification?->value)
                    ->notIn(array_filter([$case->classification?->value]))->validationMessages(['not_in' => __('exceptions.same_classification')])
                    ->options(array_combine(array_column(Classification::cases(), 'value'),
                        array_map(fn (Classification $item) => __('exceptions.classifications.'.$item->value), Classification::cases()))),
                $explanation->helperText(fn (Get $get) => __($required($get) ? 'exceptions.classification_reason' : 'exceptions.optional')),
            ],
            ReviewAction::Note => [Textarea::make('note')->label(__('exceptions.note'))->helperText(__('exceptions.note_help'))->required()->maxLength(2000)],
            ReviewAction::Resolve => [
                Radio::make('reason')->label(__('exceptions.disposition'))->options($reasons(['no_action', 'explained', 'addressed']))->required()->live()
                    ->descriptions([
                        'no_action' => __('exceptions.no_action_help'),
                        'explained' => __('exceptions.explained_help'),
                        'addressed' => __($this->getViewData()['covering'] ? 'exceptions.addressed_help' : 'exceptions.no_decision'),
                    ])
                    ->disableOptionWhen(fn (string $value): bool => $value === 'addressed' && ! $this->getViewData()['covering'])
                    ->validationMessages(['in' => __('exceptions.decision_unavailable')]),
                Checkbox::make('confirm_decision')->label(fn (): string => $this->decisionLabel())
                    ->visible(fn (Get $get): bool => $get('reason') === 'addressed')->accepted()->required(),
                $explanation,
            ],
            ReviewAction::Reopen => [
                Select::make('reason')->label(__('exceptions.reason'))->options($reasons(['new_evidence', 'reconsider']))->required(),
                $explanation,
            ],
            default => [],
        };
    }

    private function decisionLabel(): string
    {
        $match = $this->getViewData()['covering'];
        if (! $match) {
            return __('exceptions.decision_unavailable');
        }

        return implode(' · ', [
            __('exceptions.confirm_decision', ['id' => $match->getKey()]), $match->reference_value,
            Display::amount((string) $match->left_minor, $match->currency_scale, $match->currency_code),
            $match->left_name, $match->right_name, InvestigationDisplay::time($match->decided_at),
        ]);
    }
}
