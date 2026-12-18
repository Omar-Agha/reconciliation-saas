<?php

declare(strict_types=1);

namespace App\Modules\Exceptions;

use App\Models\User;
use App\Modules\Reconciliation\Matching\CandidateProof;
use App\Modules\Reconciliation\Queries\CustomerFindings;
use App\Modules\Reconciliation\Queries\CustomerReconciliation;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Queries\InvestigationEvidence;
use App\Modules\Reconciliation\Queries\ReconciliationDecision;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Queries\Runs;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Transactions\Queries\CustomerTransactionCatalog;
use App\Modules\Transactions\Queries\PublishedInputs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class CaseQueries
{
    public function __construct(
        private InvestigationAccess $access,
        private Runs $runs,
        private CustomerFindings $findings,
        private FinancialResults $results,
        private InvestigationEvidence $evidence,
        private PublishedInputs $published,
        private CustomerReconciliation $customer,
        private CustomerTransactionCatalog $transactions,
    ) {}

    /** @return Builder<ExceptionCase> */
    public function cases(User $actor): Builder
    {
        $member = $this->access->member($actor);

        return ExceptionCase::query()->where('exception_cases.organization_id', $member->organization_id);
    }

    /** @return list<string> */
    private function investigatorRoles(): array
    {
        return array_column(array_filter(OrganizationRole::cases(), fn (OrganizationRole $role): bool => $role->allows(OrganizationPermission::ViewFinancialRecords) && $role->allows(OrganizationPermission::InvestigateExceptions)), 'value');
    }

    /** @return Builder<ExceptionCase> */
    private function assigned(User $actor): Builder
    {
        return $this->cases($actor)->leftJoin('organization_memberships as assigned', fn (JoinClause $join) => $join
            ->on('assigned.organization_id', 'exception_cases.organization_id')
            ->on('assigned.id', 'exception_cases.assignee_membership_id')->on('assigned.user_id', 'exception_cases.assignee_user_id')
            ->whereIn('assigned.role', $this->investigatorRoles()))
            ->leftJoin('users as assignee', fn (JoinClause $join) => $join->on('assignee.id', 'assigned.user_id')->whereNotNull('assignee.email_verified_at'))
            ->select('exception_cases.*', 'assignee.name as assignee_name');
    }

    /** @return Builder<ExceptionCase> */
    public function listing(User $actor): Builder
    {
        return $this->assigned($actor)
            ->join('reconciliation_configurations as configuration', fn (JoinClause $join) => $join
                ->on('configuration.organization_id', 'exception_cases.organization_id')->on('configuration.id', 'exception_cases.configuration_id'))
            ->joinLateral(DB::table('exception_occurrences as linked')
                ->select('linked.run_id', 'linked.id')->whereColumn('linked.organization_id', 'exception_cases.organization_id')
                ->whereColumn('linked.case_id', 'exception_cases.id')->orderByDesc('linked.id')->limit(1), 'latest')
            ->joinLateral($this->evidence->summaries($actor)
                ->whereColumn('i.organization_id', 'exception_cases.organization_id')->whereColumn('i.run_id', 'latest.run_id')
                ->whereRaw('i.transaction_id = coalesce(exception_cases.left_transaction_id, exception_cases.right_transaction_id)')
                ->limit(1), 'summary')
            // Carbon's display string loses microseconds. The cursor needs the original PostgreSQL sort value.
            ->addSelect('exception_cases.activity_at as cursor_activity', 'configuration.name as configuration_name', 'latest.run_id as latest_run_id', 'latest.id as latest_id',
                'summary.reference_value', 'summary.outcome', 'summary.delta_minor', 'summary.amount_minor', 'summary.currency_code', 'summary.currency_scale');
    }

    /** @param Builder<ExceptionCase> $query */
    public function search(Builder $query, string $search): void
    {
        $search = trim($search);
        $id = filter_var(str_starts_with($search, '#') ? substr($search, 1) : $search, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false && str_starts_with($search, '#')) {
            $query->where('exception_cases.id', $id);

            return;
        }
        $query->where(function (Builder $scope) use ($id, $search): void {
            $scope->where('summary.reference_value', 'ilike', CustomerReconciliation::namePattern($search));
            if ($id !== false) {
                $scope->orWhere('exception_cases.id', $id);
            }
        });
    }

    /** A command can commit this receipt between two reads.
     * @phpstan-impure
     */
    public function recordedAction(User $actor, string $uuid): ?string
    {
        $member = $this->access->member($actor);

        return DB::table('exception_activities')->where('organization_id', $member->organization_id)
            ->where('actor_user_id', $member->user_id)->where('membership_id', $member->id)->where('request_uuid', $uuid)->value('action');
    }

    /** @return array<int,string> */
    public function assignees(User $actor, ?string $search = null, ?int $id = null): array
    {
        return DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organization_id', $this->access->member($actor)->organization_id)
            ->whereIn('m.role', $this->investigatorRoles())->whereNotNull('u.email_verified_at')
            ->when($id !== null, fn (QueryBuilder $query) => $query->where('m.id', $id))
            ->when($search !== null && $search !== '', fn (QueryBuilder $query) => $query->where('u.name', 'ilike', '%'.addcslashes(mb_substr($search, 0, 100), '\\%_').'%'))
            ->orderBy('u.name')->orderBy('m.id')->limit(25)->pluck('u.name', 'm.id')->all();
    }

    /** @param array<string,int> $identity
     * @return Builder<ExceptionCase>
     */
    private function withAttachment(User $actor, array $identity): Builder
    {
        return $this->assigned($actor)->addSelect(['attached_id' => DB::table('exception_occurrences')
            ->whereColumn('organization_id', 'exception_cases.organization_id')->whereColumn('case_id', 'exception_cases.id')
            ->where($identity)->select('id')->limit(1)]);
    }

    public function forFinding(User $actor, ReviewSubject $subject): ?ExceptionCase
    {
        return $this->withAttachment($actor, $subject->findingKey())->where($this->qualifiedKey($subject))->first();
    }

    /** @return array<string,int|string|null> */
    private function qualifiedKey(ReviewSubject $subject): array
    {
        $key = [];
        foreach ($subject->key() as $column => $value) {
            $key['exception_cases.'.$column] = $value;
        }

        return $key;
    }

    public function forMatch(User $actor, RunDetails $run, ReconciliationDecision $decision): ?ExceptionCase
    {
        $scope = $decision->leftCurrentCutoff !== null && $decision->rightCurrentCutoff !== null
            ? $this->withAttachment($actor, ReviewSubject::observationKey($decision, $this->evidence->revision($actor, $run)))
            : $this->assigned($actor);

        return $scope->where('match_id', $decision->id)->first();
    }

    /** @param list<int> $ids @return array<int,ExceptionCase> */
    public function forMatches(User $actor, array $ids): array
    {
        abort_if(count($ids) > 50, 422);

        return $this->cases($actor)->whereIntegerInRaw('match_id', $ids)->get(['id', 'match_id', 'status'])->keyBy('match_id')->all();
    }

    /** @param list<stdClass> $rows @return array<int,ExceptionCase> */
    public function forFindings(User $actor, RunDetails $run, RunSide $side, array $rows): array
    {
        $scope = $this->withAttachment($actor, ['run_id' => $run->id])->where('configuration_id', $run->configurationId);
        abort_if(count($rows) > 25, 422);
        $subjects = [];
        foreach ($rows as $row) {
            $subject = ReviewSubject::finding($run, $side, $row);
            if ($subject !== null) {
                $subjects[$row->transaction_id] = $subject;
            }
        }
        if ($subjects === []) {
            return [];
        }
        $cases = $scope->where(function (Builder $query) use ($subjects): void {
            foreach ($subjects as $subject) {
                $query->orWhere($this->qualifiedKey($subject));
            }
        })->get()->keyBy(fn (ExceptionCase $case): string => $case->kind.':'.$case->left_transaction_id.':'.$case->right_transaction_id);
        $found = [];
        foreach ($subjects as $transaction => $subject) {
            $case = $cases->get($subject->kind.':'.$subject->left.':'.$subject->right);
            if ($case !== null) {
                $found[$transaction] = $case;
            }
        }

        return $found;
    }

    /** @param list<int> $transactions @return Builder<ExceptionCase> */
    public function related(User $actor, RunDetails $run, array $transactions, ?int $except = null): Builder
    {
        $scope = $this->listing($actor);
        abort_unless(count($transactions) <= 2 && $run->organizationId === $this->access->member($actor)->organization_id, 404);

        return $scope->where('exception_cases.purpose_code', $run->purpose->value)
            ->when($except !== null, fn (Builder $query) => $query->where('exception_cases.id', '<>', $except))
            ->where(fn (Builder $query) => $query->whereIntegerInRaw('left_transaction_id', $transactions)->orWhereIntegerInRaw('right_transaction_id', $transactions))
            ->orderByDesc('exception_cases.id');
    }

    /** @return array<string,mixed> */
    public function detail(User $actor, int $id, ?int $selected): array
    {
        $case = $this->listing($actor)->where('exception_cases.id', $id)->firstOrFail();
        $occurrences = DB::table('exception_occurrences as o')->where('o.organization_id', $case->organization_id)->where('case_id', $id);
        $occurrence = (clone $occurrences)->when($selected !== null, fn (QueryBuilder $query) => $query->where('id', $selected))
            ->orderBy('id')->firstOrFail();
        $activities = DB::table('exception_activities as a')->where('a.organization_id', $case->organization_id)->where('a.case_id', $id);
        $resolution = (clone $activities)->where('a.action', 'resolve')->orderByDesc('a.version')->first();
        $reopened = $resolution && $case->status !== CaseStatus::Resolved
            ? (clone $activities)->where('a.version', $resolution->version + 1)->where('a.action', 'reopen')->first() : null;
        $activityPage = $activities->orderByDesc('a.version')->cursorPaginate(25, ['a.*'], 'activity_page')->withQueryString();
        $names = $this->activityMembers($case, $activityPage->items());
        $linked = $occurrences->select('o.*', 's.outcome', 's.delta_minor',
            's.amount_minor', 's.currency_scale', 's.currency_code')
            ->joinLateral($this->evidence->summaries($actor)
                ->whereColumn('i.organization_id', 'o.organization_id')->whereColumn('i.run_id', 'o.run_id')
                ->where('i.transaction_id', $case->left_transaction_id ?? $case->right_transaction_id)->limit(1), 's')
            ->orderByDesc('o.id')->cursorPaginate(25, ['*'], 'occurrence_page')->withQueryString();
        $run = $this->runs->find($actor, $occurrence->run_id);
        $sources = $this->customer->runs($actor)->whereKey($run->id)->firstOrFail();
        $ids = $case->transactions();
        $captured = $this->findings->capturedRecords($actor, $run->id, $ids);
        $inputs = [];
        $eligibility = [];
        $boundary = $this->published->capture($actor, $run->left['sourceId'], $run->right['sourceId']);
        foreach ($ids as $transaction) {
            $input = $inputs[$transaction] = $captured[$transaction];
            $eligibility[$transaction] = $this->published->currentEligibility($actor, $boundary, $input->sourceId, $transaction);
        }
        $finding = $case->kind === 'match' ? null : $this->findings->find($actor, $run->id,
            $case->left_transaction_id === null ? RunSide::Right : RunSide::Left, $occurrence->anchor_id);
        $samples = $finding !== null && in_array($finding->outcome, ['ambiguous', 'search_incomplete', 'unmatched'], true)
            ? CandidateProof::fromRow($finding)->samples : [];
        $candidates = $samples === [] ? [] : $this->findings->capturedRecords($actor, $run->id, $samples);
        $decision = $case->match_id === null ? null : $this->results->decisions($actor, $run->id, $case->match_id - 1, 1, current: true)[0] ?? null;
        $currentStatus = $decision === null ? null : ReconciliationDecision::evidenceStatus($decision->leftCurrent, $decision->rightCurrent);
        $now = $this->evidence->allocations($actor, $run, $ids);
        $covering = $case->coveringDecision($now);
        $related = $this->related($actor, $run, $ids, $id)->cursorPaginate(25, ['*'], 'related_page')->withQueryString();

        return [
            'case' => $case, 'selectedEvidence' => $occurrence, 'resolution' => $resolution,
            'occurrences' => $linked, 'names' => $names, 'reopened' => $reopened,
            'leftName' => $sources->getAttribute('left_name'), 'rightName' => $sources->getAttribute('right_name'),
            'candidates' => $candidates, 'externalIds' => $this->transactions->externalIdentifiers($actor, [...$ids, ...$samples]),
            'covering' => $covering === null ? null : $this->customer->matches($actor)->whereKey($covering)->first(),
            'activities' => $activityPage, 'related' => $related, 'run' => $run, 'inputs' => $inputs, 'finding' => $finding,
            'decision' => $decision, 'currentStatus' => $currentStatus, 'claims' => $now, 'eligibility' => $eligibility,
            'capturedClaims' => $this->evidence->allocations($actor, $run, $ids, $run->allocationRevision),
            'checked' => $finding !== null && $case->kind === 'pair' ? $this->evidence->checkedFinding($actor, $run->id, $occurrence->anchor_id) : null,
        ];
    }

    /** @param list<stdClass> $items
     * @return array<int,string>
     */
    private function activityMembers(ExceptionCase $case, array $items): array
    {
        $members = [];
        foreach ($items as $entry) {
            $entry->change = json_decode($entry->changes, true, flags: JSON_THROW_ON_ERROR);
            $members[] = $entry->membership_id;
            $members[] = $entry->change['before']['assignee'] ?? null;
            $members[] = $entry->change['after']['assignee'] ?? null;
        }

        return DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organization_id', $case->organization_id)->whereNotNull('u.email_verified_at')
            ->whereIn('m.role', $this->investigatorRoles())
            ->whereIntegerInRaw('m.id', array_unique(array_filter($members)))->pluck('u.name', 'm.id')->all();
    }
}
