<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Models\User;
use App\Modules\DataSources\Enums\DataSourceClassification;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Reconciliation\ConfigurationStatus;
use App\Modules\Reconciliation\Models\Configuration;
use App\Modules\Reconciliation\Models\ReconciliationMatch;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Policy\SourceRole;
use App\Modules\Reconciliation\ReconciliationAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

final readonly class CustomerReconciliation
{
    public function __construct(private ReconciliationAccess $access) {}

    /** @return Builder<Configuration> */
    public function configurations(User $actor): Builder
    {
        return Configuration::query()->where('organization_id', $this->access->organizationForRead($actor))
            ->with(['leftSource:id,organization_id,name,classification,archived_at',
                'rightSource:id,organization_id,name,classification,archived_at', 'activeVersion']);
    }

    /** @return Builder<Configuration> */
    public function admissionConfigurations(User $actor): Builder
    {
        return $this->configurations($actor)->without('activeVersion')
            ->where('status', ConfigurationStatus::Active->value)->whereNotNull('active_version_id')
            ->whereHas('leftSource', fn (Builder $query): Builder => self::eligibleSource($query, 'left_role'))
            ->whereHas('rightSource', fn (Builder $query): Builder => self::eligibleSource($query, 'right_role'));
    }

    /** @param Builder<DataSource> $query @return Builder<DataSource> */
    private static function eligibleSource(Builder $query, string $roleColumn): Builder
    {
        return $query->whereNull('archived_at')->where(fn (Builder $query): Builder => $query
            ->where('classification', DataSourceClassification::Other->value)
            ->orWhereColumn('data_sources.classification', 'reconciliation_configurations.'.$roleColumn));
    }

    /** @return Builder<ReconciliationRun> */
    public function runs(User $actor): Builder
    {
        return ReconciliationRun::query()->where('reconciliation_runs.organization_id', $this->access->organizationForRead($actor))
            ->join('reconciliation_run_executions as e', fn (JoinClause $join) => $join
                ->on('e.organization_id', 'reconciliation_runs.organization_id')->on('e.run_id', 'reconciliation_runs.id'))
            ->join('reconciliation_configurations as c', fn (JoinClause $join) => $join
                ->on('c.organization_id', 'reconciliation_runs.organization_id')->on('c.id', 'reconciliation_runs.configuration_id'))
            ->join('reconciliation_configuration_versions as v', fn (JoinClause $join) => $join
                ->on('v.organization_id', 'reconciliation_runs.organization_id')->on('v.id', 'reconciliation_runs.configuration_version_id'))
            ->join('data_sources as ls', fn (JoinClause $join) => $join
                ->on('ls.organization_id', 'reconciliation_runs.organization_id')->on('ls.id', 'reconciliation_runs.left_source_id'))
            ->join('data_sources as rs', fn (JoinClause $join) => $join
                ->on('rs.organization_id', 'reconciliation_runs.organization_id')->on('rs.id', 'reconciliation_runs.right_source_id'))
            ->select('reconciliation_runs.id', 'reconciliation_runs.organization_id', 'reconciliation_runs.configuration_id',
                'reconciliation_runs.purpose_code', 'reconciliation_runs.admitted_at', 'reconciliation_runs.stage',
                'reconciliation_runs.matching_stage', 'reconciliation_runs.financial_stage', 'reconciliation_runs.accepted_count',
                'reconciliation_runs.left_from', 'reconciliation_runs.left_through', 'reconciliation_runs.right_from', 'reconciliation_runs.right_through',
                'e.state as execution_state', 'c.name as configuration_name', 'v.version_number as policy_number',
                'ls.name as left_name', 'rs.name as right_name')
            ->selectRaw("CASE WHEN e.state = 'pending' AND e.available_at > statement_timestamp() THEN 'waiting_retry' ELSE e.state END AS display_state");
    }

    /** @return Builder<ReconciliationMatch> */
    public function matches(User $actor): Builder
    {
        return ReconciliationMatch::query()->where('reconciliation_matches.organization_id', $this->access->organizationForRead($actor))
            ->join('reconciliation_runs as r', fn (JoinClause $join) => $join
                ->on('r.organization_id', 'reconciliation_matches.organization_id')->on('r.id', 'reconciliation_matches.run_id'))
            ->join('reconciliation_configurations as c', fn (JoinClause $join) => $join
                ->on('c.organization_id', 'r.organization_id')->on('c.id', 'r.configuration_id'))
            ->join('data_sources as ls', fn (JoinClause $join) => $join
                ->on('ls.organization_id', 'r.organization_id')->on('ls.id', 'r.left_source_id'))
            ->join('data_sources as rs', fn (JoinClause $join) => $join
                ->on('rs.organization_id', 'r.organization_id')->on('rs.id', 'r.right_source_id'))
            ->join('reconciliation_run_records as input', fn (JoinClause $join) => $join
                ->on('input.organization_id', 'reconciliation_matches.organization_id')->on('input.run_id', 'reconciliation_matches.run_id')
                ->on('input.transaction_id', 'reconciliation_matches.left_transaction_id'))
            ->select('reconciliation_matches.*', 'c.name as configuration_name', 'c.id as configuration_id',
                'ls.name as left_name', 'rs.name as right_name', 'r.left_source_id', 'r.right_source_id', 'input.reference_value');
    }

    /** @return Builder<DataSource> */
    public function sources(User $actor, SourceRole $role): Builder
    {
        return DataSource::query()->where('organization_id', $this->access->organizationForRead($actor))
            ->whereNull('archived_at')->whereIn('classification', [$role->value, DataSourceClassification::Other->value]);
    }

    public static function namePattern(string $search): string
    {
        return '%'.addcslashes(mb_substr(trim($search), 0, 100), '\\%_').'%';
    }
}
