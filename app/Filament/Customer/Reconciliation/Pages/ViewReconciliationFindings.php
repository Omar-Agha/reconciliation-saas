<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Exceptions\ReviewForm;
use App\Filament\Customer\Reconciliation\Display;
use App\Filament\Customer\Reconciliation\FindingDetails;
use App\Filament\Customer\Resources\ExceptionCaseResource;
use App\Filament\Customer\Resources\ReconciliationRunResource;
use App\Models\User;
use App\Modules\Exceptions\CaseQueries;
use App\Modules\Exceptions\ReviewCases;
use App\Modules\Exceptions\ReviewSubject;
use App\Modules\Reconciliation\Financial\ApplyDisposition;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Matching\FindingOutcome;
use App\Modules\Reconciliation\Queries\CustomerFindings;
use App\Modules\Reconciliation\Queries\Runs;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Transactions\Queries\CustomerTransactionCatalog;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\Url;

final class ViewReconciliationFindings extends ViewRecord
{
    protected static string $resource = ReconciliationRunResource::class;

    protected string $view = 'filament.customer.reconciliation.findings';

    #[Url]
    public string $side = 'left';

    #[Url]
    public string $outcome = '';

    #[Url]
    public ?int $finding = null;

    // This read-only page has no record form. Keep projections out of the Livewire snapshot.
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [];
    }

    public function getTitle(): string
    {
        return __('reconciliation.findings');
    }

    /** @var array<string,mixed>|null */
    private ?array $viewData = null;

    protected function getViewData(): array
    {
        if ($this->viewData !== null) {
            return $this->viewData;
        }
        $record = $this->getRecord();
        $id = (int) $record->getKey();
        $options = Display::options('outcomes', [...FindingOutcome::cases(), ...ApplyDisposition::cases()]);
        $side = RunSide::tryFrom($this->side) ?? RunSide::Left;
        $outcome = array_key_exists($this->outcome, $options) ? $this->outcome : null;
        $query = app(CustomerFindings::class);
        $selected = $this->finding;

        return $this->viewData = app(CustomerAccess::class)->run(function (User $actor) use ($record, $id, $side, $outcome, $options, $query, $selected): array {
            $finding = $selected === null ? null : $query->find($actor, $id, $side, $selected);
            $details = $finding === null ? null : new FindingDetails($finding);
            $participants = $finding === null ? [] : array_values(array_filter([$finding->transaction_id, $finding->counterpart_id]));
            $evidence = $details === null ? [] : $query->capturedRecords($actor, $id, array_values(array_unique([...$participants, ...$details->proof->samples])));

            $page = $query->page($actor, $id, $side, $outcome);
            $published = $record->getAttribute('financial_stage') === FinancialStage::Completed;
            $review = $published && ExceptionCaseResource::canViewAny();
            $run = $review ? app(Runs::class)->find($actor, $id) : null;
            $reviews = $run === null ? [] : app(CaseQueries::class)->forFindings($actor, $run, $side, $page->items());

            $subject = $run !== null && $finding !== null ? ReviewSubject::finding($run, $side, $finding) : null;
            $reviewCase = $subject === null ? null : app(CaseQueries::class)->forFinding($actor, $subject);
            $related = $subject === null ? [] : app(CaseQueries::class)->related($actor, $subject->run,
                array_values(array_filter([$subject->left, $subject->right])), $reviewCase?->id)->limit(5)->get()->all();

            return [
                'relatedReviews' => $related,
                'matchReviews' => $review ? app(CaseQueries::class)->forMatches($actor, array_values(array_filter(
                    array_map(fn ($item) => $item->applied_match_id ?? $item->previous_match_id, $page->items())))) : [],
                'reviews' => $reviews, 'mayReview' => $review,
                'reviewable' => $subject !== null, 'reviewCase' => $reviewCase,
                'runId' => $id, 'selectedSide' => $side, 'options' => $options, 'selectedOutcome' => $outcome,
                'ready' => $record->getAttribute('matching_stage') === MatchingStage::Evaluated,
                'published' => $record->getAttribute('financial_stage') === FinancialStage::Completed,
                'leftName' => $record->getAttribute('left_name'), 'rightName' => $record->getAttribute('right_name'),
                'sourceName' => $record->getAttribute($side->value.'_name'),
                'findings' => $page,
                'selected' => $finding, 'details' => $details, 'evidence' => $evidence,
                'externalIds' => app(CustomerTransactionCatalog::class)->externalIdentifiers($actor, array_keys($evidence)),
            ];
        });
    }

    public function investigateAction(): Action
    {
        $run = (int) $this->getRecord()->getKey();
        $side = RunSide::tryFrom($this->side) ?? RunSide::Left;
        $finding = $this->finding;

        return ReviewForm::intake(fn () => $this->getViewData())
            ->schema([ReviewForm::intent(function (User $actor) use ($run, $side, $finding): array {
                abort_if($finding === null, 404);
                $data = $this->getViewData();
                abort_unless($data['reviewable'], 404);
                $case = $data['reviewCase'];

                return ['finding', $run, $side->value, $finding, $case?->version];
            })])->action(function (array $data, Action $action) use ($run): void {
                ReviewForm::submit($data['intent'], $action, function (User $actor, int $member, string $uuid, array $context) use ($run): array {
                    abort_unless($context[0] === 'finding' && $context[1] === $run && $context[2] === $this->side && $context[3] === $this->finding, 403);

                    return app(ReviewCases::class)->finding($actor, $member, $uuid, $run, RunSide::from((string) $context[2]),
                        (int) $context[3], $context[4] === null ? null : (int) $context[4]);
                });
            });
    }
}
