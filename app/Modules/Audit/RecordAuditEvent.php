<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

final class RecordAuditEvent
{
    /** @param array<string, int|string|bool|null> $metadata */
    public function execute(
        AuditAction $action,
        Model $target,
        ?User $actor = null,
        ?Organization $organization = null,
        array $metadata = [],
        ?string $actorLabel = null,
    ): AuditEvent {
        return AuditEvent::query()->create([
            'actor_user_id' => $actor?->getKey(),
            'actor_label' => $actorLabel,
            'organization_id' => $organization?->getKey(),
            'action' => $action,
            'target_type' => $target->getMorphClass(),
            'target_id' => (string) $target->getKey(),
            'metadata' => Arr::only($metadata, $action->metadataKeys()),
        ]);
    }
}
