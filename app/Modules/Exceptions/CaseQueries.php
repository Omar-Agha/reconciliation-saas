<?php

declare(strict_types=1);

namespace App\Modules\Exceptions;

use App\Models\User;
use App\Modules\Reconciliation\Queries\CustomerFindings;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Queries\InvestigationEvidence;
use App\Modules\Reconciliation\Queries\ReconciliationDecision;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Queries\Runs;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Tenancy\Enums\OrganizationRole;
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
    ) {}

    /** @return Builder<ExceptionCase> */
    public function cases(User $actor): Builder
    {
        $member = $this->access->member($actor);

        return ExceptionCase::query()->where('exception_cases.organization_id', $member->organization_id);
    }

    /** @return Builder<ExceptionCase> */
    public function listing(User $actor): Builder
    {
        $eligible = array_map(fn (OrganizationRole $role): string => $role->value,
            [OrganizationRole::Owner, OrganizationRole::Admin, OrganizationRole::Analyst]);

        return $this->cases($actor)->leftJoin('organization_memberships as assigned', fn (JoinClause $join) => $join
            ->on('assigned.organization_id', 'exception_cases.organization_id')
            ->on('assigned.id', 'exception_cases.assignee_membership_id')->on('assigned.user_id', 'exception_cases.assignee_user_id')
            ->whereIn('assigned.role', $eligible))
            ->leftJoin('users as assignee', fn (JoinClause $join) => $join->on('assignee.id', 'assigned.user_id')->whereNotNull('assignee.email_verified_at'))
            ->join('reconciliation_configurations as configuration', fn (JoinClause $join) => $join
                ->on('configuration.organization_id', 'exception_cases.organization_id')->on('configuration.id', 'exception_cases.configuration_id'))
            ->select('exception_cases.*', 'assignee.name as assignee_name', 'configuration.name as configuration_name')
            ->addSelect(['latest_run_id' => DB::table('exception_occurrences as linked')
                ->select('linked.run_id')->whereColumn('linked.organization_id', 'exception_cases.organization_id')
                ->whereColumn('linked.case_id', 'exception_cases.id')->orderByDesc('linked.id')->limit(1)]);
    }

    /** @return array<int,string> */
    public function assignees(User $actor, ?string $search = null, ?int $id = null): array
    {
        return DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organization_id', $this->access->member($actor)->organization_id)
            ->whereIn('m.role', ['owner', 'admin', 'analyst'])->whereNotNull('u.email_verified_at')
            ->when($id !== null, fn (QueryBuilder $query) => $query->where('m.id', $id))
            ->when($search !== null && $search !== '', fn (QueryBuilder $query) => $query->where('u.name', 'ilike', '%'.addcslashes(mb_substr($search, 0, 100), '\\%_').'%'))
            ->orderBy('u.name')->orderBy('m.id')->limit(25)->pluck('u.name', 'm.id')->all();
    }

    public function findForFinding(User $actor, int $runId, RunSide $side, int $transaction): ?ExceptionCase
    {
        $this->access->member($actor);
        $report = $this->results->report($actor, $runId);
        if ($report === null) {
            return null;
        }
        $subject = ReviewSubject::finding($report->run, $side, $this->findings->find($actor, $runId, $side, $transaction));

        return $subject === null ? null : $this->cases($actor)->where($subject->key())->first();
    }

    public function findForMatch(User $actor, int $match): ?ExceptionCase
    {
        return $this->cases($actor)->where('match_id', $match)->first();
    }

    /** @param list<stdClass> $rows @return array<int,ExceptionCase> */
    public function forFindings(User $actor, RunDetails $run, RunSide $side, array $rows): array
    {
        $scope = $this->cases($actor)->where('configuration_id', $run->configurationId);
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
                $query->orWhere($subject->key());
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
        $scope = $this->cases($actor);
        abort_unless(count($transactions) <= 2 && $run->organizationId === $this->access->member($actor)->organization_id, 404);

        return $scope->where('purpose_code', $run->purpose->value)
            ->when($except !== null, fn (Builder $query) => $query->where('id', '<>', $except))
            ->where(fn (Builder $query) => $query->whereIntegerInRaw('left_transaction_id', $transactions)->orWhereIntegerInRaw('right_transaction_id', $transactions))
            ->orderByDesc('id');
    }

    /** @return array<string,mixed> */
    public function detail(User $actor, int $id, ?int $selected): array
    {
        $case = $this->listing($actor)->where('exception_cases.id', $id)->firstOrFail();
        $occurrences = DB::table('exception_occurrences')->where('organization_id', $case->organization_id)->where('case_id', $id);
        $occurrence = (clone $occurrences)->when($selected !== null, fn (QueryBuilder $query) => $query->where('id', $selected))
            ->orderBy('id')->firstOrFail();
        $activities = DB::table('exception_activities as a')->where('a.organization_id', $case->organization_id)->where('a.case_id', $id);
        $resolution = $case->status === CaseStatus::Resolved ? (clone $activities)->where('a.version', $case->version)->first() : null;
        $activityPage = $activities->join('users as actor', 'actor.id', '=', 'a.actor_user_id')
            ->orderByDesc('a.version')->cursorPaginate(25, ['a.*', 'actor.name as author'], 'activity_page')->withQueryString();
        $run = $this->runs->find($actor, $occurrence->run_id);
        $ids = array_values(array_filter([$case->left_transaction_id, $case->right_transaction_id]));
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
        $decision = $case->match_id === null ? null : $this->results->decisions($actor, $run->id, $case->match_id - 1, 1, current: true)[0] ?? null;
        $currentStatus = $decision === null ? null : ReconciliationDecision::evidenceStatus($decision->leftCurrent, $decision->rightCurrent);
        $now = $this->evidence->allocations($actor, $run, $ids);
        $related = $this->related($actor, $run, $ids, $id)->cursorPaginate(25, ['*'], 'related_page')->withQueryString();

        return [
            'case' => $case, 'selectedEvidence' => $occurrence, 'resolution' => $resolution,
            'occurrences' => $occurrences->orderByDesc('id')->cursorPaginate(25, ['*'], 'occurrence_page')->withQueryString(),
            'activities' => $activityPage, 'related' => $related, 'run' => $run, 'inputs' => $inputs, 'finding' => $finding,
            'decision' => $decision, 'currentStatus' => $currentStatus, 'claims' => $now, 'eligibility' => $eligibility,
            'capturedClaims' => $this->evidence->allocations($actor, $run, $ids, $run->allocationRevision),
            'checked' => $finding !== null && $case->kind === 'pair' ? $this->evidence->checkedFinding($actor, $run->id, $occurrence->anchor_id) : null,
        ];
    }
}
