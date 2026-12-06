<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Console;

use App\Modules\Transactions\Normalization\NormalizationAuthority;
use App\Modules\Transactions\Normalization\NormalizationLifecycle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DispatchPendingNormalizations extends Command
{
    protected $signature = 'transactions:normalize-pending';

    protected $description = 'Recover expired normalization claims and dispatch due source heads';

    public function handle(NormalizationLifecycle $lifecycle, NormalizationAuthority $authority): int
    {
        try {
            $candidates = $authority->transaction(fn () => $lifecycle->due()->orderBy('next_dispatch_at')->orderBy('id')
                ->limit(100)->get(['organization_id', 'id', 'work_revision']));
        } catch (Throwable) {
            Log::warning('normalization.recovery_scan_unavailable');
            $this->error('Could not read due normalization work.');

            return self::FAILURE;
        }
        $advanced = 0;
        $errors = 0;
        foreach ($candidates as $execution) {
            try {
                $advanced += (int) $lifecycle->recoverOrDispatch($execution->organization_id, $execution->id, $execution->work_revision);
            } catch (Throwable) {
                $errors++;
                Log::warning('normalization.recovery_unavailable', [
                    'organization_id' => $execution->organization_id, 'execution_id' => $execution->id,
                    'work_revision' => $execution->work_revision,
                ]);
            }
        }

        $this->info("Normalization recovery considered {$candidates->count()}, advanced {$advanced}, errors {$errors}.");

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
