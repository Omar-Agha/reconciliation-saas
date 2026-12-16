<?php

declare(strict_types=1);

namespace App\Modules\Exceptions;

use App\Modules\Reconciliation\Financial\ApplyDisposition;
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
