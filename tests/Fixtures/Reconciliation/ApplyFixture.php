<?php

declare(strict_types=1);

namespace Tests\Fixtures\Reconciliation;

use App\Modules\Reconciliation\Actions\AdvanceMatching;
use App\Modules\Reconciliation\Actions\ApplyReconciliation;
use App\Modules\Reconciliation\Actions\FinalizeReconciliation;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Financial\AppliedPage;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunStage;

final class ApplyFixture
{
    public static function pair(int $count = 1): RunFixture
    {
        $fixture = RunFixture::create(stableRight: true);
        $left = $right = '';
        for ($i = 1; $i <= $count; $i++) {
            $left .= "2026-09-17,5,USD,L{$i},K{$i},,,,,,C\n";
            $right .= "2026-09-17,5,USD,R{$i},K{$i},,,,,,C\n";
        }
        $fixture->publish($fixture->left->prepare($left));
        $fixture->publish($fixture->right->prepare($right));

        return $fixture;
    }

    public static function evaluated(RunFixture $fixture, ?RunDetails $run = null): RunDetails
    {
        $current = $run ?? $fixture->admit();

        return $fixture->asMember(function () use ($fixture, $current): RunDetails {
            while ($current->stage === RunStage::LoadingInputs) {
                $current = app(LoadRunInputs::class)->execute($fixture->actor, $current->id);
            }
            while ($current->matchingStage !== MatchingStage::Evaluated) {
                $current = app(AdvanceMatching::class)->execute($fixture->actor, $current->id);
            }

            return $current;
        });
    }

    public static function step(RunFixture $fixture, RunDetails $run): AppliedPage
    {
        return $fixture->asMember(fn () => app(ApplyReconciliation::class)->execute($fixture->actor, $run->id));
    }

    public static function applied(RunFixture $fixture, RunDetails $run): RunDetails
    {
        do {
            $result = self::step($fixture, $run);
        } while ($result->run->financialStage === FinancialStage::Applying);

        return $result->run;
    }

    public static function completed(RunFixture $fixture, RunDetails $run): RunDetails
    {
        return $fixture->asMember(function () use ($fixture, $run): RunDetails {
            do {
                $current = app(FinalizeReconciliation::class)->execute($fixture->actor, $run->id);
            } while ($current->financialStage === FinancialStage::Reporting);

            return $current;
        });
    }
}
