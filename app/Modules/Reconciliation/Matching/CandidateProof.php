<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Matching;

use stdClass;

final readonly class CandidateProof
{
    /** @param list<int> $samples */
    public function __construct(
        public SearchState $state,
        public ?int $degree,
        public array $samples,
        public int $blockers,
    ) {}

    public function sole(): ?int
    {
        return $this->degree === 1 ? $this->samples[0] : null;
    }

    /** @return list<CompetitorBlocker> */
    public function reasons(): array
    {
        return array_values(array_filter(CompetitorBlocker::cases(),
            fn (CompetitorBlocker $reason): bool => ($this->blockers & $reason->value) !== 0));
    }

    public static function fromRow(stdClass $row): self
    {
        return new self(SearchState::from($row->search_state), $row->degree,
            json_decode($row->samples_json, true, flags: JSON_THROW_ON_ERROR), $row->blockers);
    }
}
