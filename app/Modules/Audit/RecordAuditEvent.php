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

    /**
     * @param  list<array{target:Model, metadata:array<string, int|string|bool|null>}>  $entries
     */
    public function executeBatch(AuditAction $action, User $actor, Organization $organization, array $entries): void
    {
        $timestamp = (new AuditEvent)->freshTimestampString();
        $rows = [];
        foreach ($entries as $entry) {
            $rows[] = [
                'actor_user_id' => $actor->id,
                'organization_id' => $organization->id,
                'action' => $action->value,
                'target_type' => $entry['target']->getMorphClass(),
                'target_id' => (string) $entry['target']->getKey(),
                'metadata' => json_encode(Arr::only($entry['metadata'], $action->metadataKeys()), JSON_THROW_ON_ERROR),
                'created_at' => $timestamp,
            ];
        }
        AuditEvent::query()->insert($rows);
    }
}
