<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Execution;

use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunStage;

enum ProcessingStage: string
{
    case Load = 'load_inputs';
    case Search = 'search';
    case Evaluate = 'evaluate';
    case Apply = 'apply';
    case Report = 'report';

    public static function forRun(ReconciliationRun $run): ?self
    {
        if ($run->stage === RunStage::Failed || in_array($run->financial_stage, [FinancialStage::Cancelled, FinancialStage::Completed], true)) {
            return null;
        }
        if ($run->stage === RunStage::LoadingInputs) {
            return self::Load;
        }

        return match ($run->matching_stage) {
            MatchingStage::AwaitingSearch, MatchingStage::Searching => self::Search,
            MatchingStage::Evaluating => self::Evaluate,
            MatchingStage::Evaluated => in_array($run->financial_stage, [FinancialStage::AwaitingApply, FinancialStage::Applying], true)
                ? self::Apply : self::Report,
        };
    }
}
