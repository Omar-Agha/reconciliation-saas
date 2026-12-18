<?php

declare(strict_types=1);

namespace App\Modules\Exceptions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $organization_id
 * @property int $configuration_id
 * @property string $purpose_code
 * @property string $kind
 * @property ?int $left_transaction_id
 * @property ?int $right_transaction_id
 * @property ?int $match_id
 * @property CaseStatus $status
 * @property int $version
 * @property ?Classification $classification
 * @property ?int $assignee_membership_id
 * @property ?int $assignee_user_id
 * @property CarbonImmutable $activity_at
 */
final class ExceptionCase extends Model
{
    public $timestamps = false;

    /** @return list<int> */
    public function transactions(): array
    {
        return array_values(array_filter([$this->left_transaction_id, $this->right_transaction_id]));
    }

    /** @param array<int,int> $claims Active transaction => match in this purpose. */
    public function coveringDecision(array $claims): ?int
    {
        $decision = null;
        foreach ($this->transactions() as $id) {
            $claim = $claims[$id] ?? null;
            if ($claim === null || $claim === $this->match_id || ($decision !== null && $decision !== $claim)) {
                return null;
            }
            $decision = $claim;
        }

        return $decision;
    }

    public function requiresExplanation(ReviewAction $action, int|string|null $selection): bool
    {
        return match ($action) {
            ReviewAction::Assign => $this->assignee_membership_id !== null && $this->assignee_membership_id !== $selection,
            ReviewAction::Classify => $selection === Classification::Other->value
                || ($this->classification !== null && $this->classification->value !== $selection),
            default => in_array($action, [ReviewAction::Resolve, ReviewAction::Reopen], true),
        };
    }

    protected function casts(): array
    {
        return ['status' => CaseStatus::class, 'classification' => Classification::class, 'activity_at' => 'immutable_datetime'];
    }
}
