<?php

declare(strict_types=1);

namespace App\Modules\Exceptions;

use App\Modules\Reconciliation\Financial\ApplyDisposition;
use App\Modules\Reconciliation\Queries\ReconciliationDecision;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Runs\RunSide;
use stdClass;

final readonly class ReviewSubject
{
    public function __construct(
        public RunDetails $run,
        public string $kind,
        public ?int $left,
        public ?int $right,
        public ?int $match = null,
    ) {}

    public static function finding(RunDetails $run, RunSide $side, stdClass $finding): ?self
    {
        if (in_array($finding->outcome, ['discrepancy', ApplyDisposition::EligibilityChanged->value,
            ApplyDisposition::RequiredReferenceChanged->value, ApplyDisposition::AllocationUnavailable->value], true)) {
            return new self($run, 'pair', $side === RunSide::Left ? $finding->transaction_id : $finding->counterpart_id,
                $side === RunSide::Right ? $finding->transaction_id : $finding->counterpart_id);
        }
        if (! in_array($finding->outcome, ['unmatched', 'ambiguous', 'search_incomplete', 'ineligible'], true)) {
            return null;
        }

        return new self($run, 'record', $side === RunSide::Left ? $finding->transaction_id : null,
            $side === RunSide::Right ? $finding->transaction_id : null);
    }

    /** @return array{run_id:int,anchor_id:int} */
    public function findingKey(): array
    {
        return ['run_id' => $this->run->id, 'anchor_id' => $this->left ?? $this->right];
    }

    /** @return array{left_cutoff:int,right_cutoff:int,allocation_revision:int} */
    public static function observationKey(ReconciliationDecision $decision, int $revision): array
    {
        abort_if($decision->leftCurrentCutoff === null || $decision->rightCurrentCutoff === null, 404);

        return ['left_cutoff' => $decision->leftCurrentCutoff, 'right_cutoff' => $decision->rightCurrentCutoff, 'allocation_revision' => $revision];
    }

    /** @return array{organization_id:int,configuration_id:int,purpose_code:string,kind:string,left_transaction_id:?int,right_transaction_id:?int,match_id:?int} */
    public function key(): array
    {
        return [
            'organization_id' => $this->run->organizationId,
            'configuration_id' => $this->run->configurationId,
            'purpose_code' => $this->run->purpose->value,
            'kind' => $this->kind,
            'left_transaction_id' => $this->left,
            'right_transaction_id' => $this->right,
            'match_id' => $this->match,
        ];
    }
}
