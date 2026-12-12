<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Runs;

use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Transactions\Enums\EligibilityReason;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Queries\PublishedInput;
use stdClass;

final readonly class CapturedInput
{
    /**
     * @param  array{minor_units:string,currency:string,scale:int}  $money
     * @param  list<EligibilityReason>  $ineligibility
     */
    public function __construct(
        public RunSide $side,
        public int $sourceId,
        public int $transactionId,
        public int $creationSequence,
        public int $creationExecutionId,
        public int $originObservationId,
        public string $civilDate,
        public array $money,
        public ?TransactionDirection $direction,
        public ?string $reference,
        public bool $referenceAmbiguous,
        public ?int $referenceObservationId,
        public ?string $instant,
        public bool $instantAmbiguous,
        public ?int $instantObservationId,
        public array $ineligibility,
        public bool $allocationAvailable,
    ) {}

    /** @return array<string, int|string|bool|null> */
    public static function columns(ReconciliationRun $run, RunSide $side, PublishedInput $input, bool $available): array
    {
        return [
            'organization_id' => $run->organization_id,
            'run_id' => $run->id,
            'side' => $side->value,
            'source_id' => $input->sourceId,
            'transaction_id' => $input->transactionId,
            'creation_sequence' => $input->creationSequence,
            'creation_execution_id' => $input->creationExecutionId,
            'origin_observation_id' => $input->originObservationId,
            'civil_date' => $input->civilDate,
            'amount_minor' => (string) $input->amount->minorUnits(),
            'currency_code' => $input->amount->currencyCode(),
            'currency_scale' => $input->amount->scale(),
            'direction' => $input->direction?->value,
            'reference_value' => $input->reference->value(),
            'reference_ambiguous' => $input->reference->isAmbiguous(),
            'reference_observation_id' => $input->reference->observationId,
            'occurred_at' => $input->instant?->value,
            'instant_ambiguous' => $input->instantAmbiguous,
            'instant_observation_id' => $input->instant?->observationId,
            'ineligibility_mask' => self::reasonMask($input->ineligibility),
            'allocation_available' => $available,
        ];
    }

    /** @param list<EligibilityReason> $reasons */
    public static function reasonMask(array $reasons): int
    {
        $mask = 0;
        foreach ($reasons as $reason) {
            $mask |= self::reasonBit($reason);
        }

        return $mask;
    }

    /** @internal Hydrate only a scoped captured record with the UTC instant selected explicitly. */
    public static function fromRow(stdClass $row): self
    {
        $reasons = array_values(array_filter(EligibilityReason::cases(),
            static fn (EligibilityReason $reason): bool => ($row->ineligibility_mask & self::reasonBit($reason)) !== 0));

        return new self(
            RunSide::from($row->side), $row->source_id, $row->transaction_id, $row->creation_sequence,
            $row->creation_execution_id, $row->origin_observation_id, $row->civil_date,
            ['minor_units' => (string) $row->amount_minor, 'currency' => $row->currency_code, 'scale' => $row->currency_scale],
            $row->direction === null ? null : TransactionDirection::from($row->direction),
            $row->reference_value, $row->reference_ambiguous, $row->reference_observation_id,
            $row->instant_utc, $row->instant_ambiguous, $row->instant_observation_id, $reasons, $row->allocation_available,
        );
    }

    private static function reasonBit(EligibilityReason $reason): int
    {
        return match ($reason) {
            EligibilityReason::PublishedConflict => 1,
            EligibilityReason::PublishedTrustedKeyRejection => 2,
            EligibilityReason::ZeroAmount => 4,
            EligibilityReason::RowIdentity => 8,
        };
    }
}
