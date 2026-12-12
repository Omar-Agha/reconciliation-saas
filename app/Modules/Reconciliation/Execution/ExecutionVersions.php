<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Execution;

use App\Modules\Reconciliation\Models\ConfigurationVersion;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Runs\RunSemantics;
use App\Modules\Transactions\Queries\PublishedInputs;
use LogicException;

final class ExecutionVersions
{
    public static function supportsPins(ReconciliationRun $run): bool
    {
        return $run->engine_version === RunSemantics::ENGINE_VERSION
            && $run->limit_version === RunSemantics::LIMIT_VERSION
            && $run->projection_edition === PublishedInputs::PROJECTION_EDITION
            && $run->strategy_version === MatchingPolicy::STRATEGY_VERSION;
    }

    public static function policyFailure(ReconciliationRun $run): ?ExecutionFailure
    {
        if (! self::supportsPins($run)) {
            return ExecutionFailure::UnsupportedVersion;
        }
        $version = ConfigurationVersion::query()->where('organization_id', $run->organization_id)
            ->where('configuration_id', $run->configuration_id)->find($run->configuration_version_id);
        if ($version === null) {
            return ExecutionFailure::InvalidContract;
        }
        try {
            $version->policy();
        } catch (LogicException) {
            return ExecutionFailure::UnsupportedVersion;
        }

        return null;
    }

    /** @return array<string,int> */
    public static function loaded(): array
    {
        return [
            'policy_schema' => MatchingPolicy::SCHEMA_VERSION, 'strategy' => MatchingPolicy::STRATEGY_VERSION,
            'engine' => RunSemantics::ENGINE_VERSION, 'projection' => PublishedInputs::PROJECTION_EDITION,
            'processing_limits' => RunSemantics::LIMIT_VERSION,
        ];
    }
}
