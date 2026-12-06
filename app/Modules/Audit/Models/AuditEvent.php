<?php

declare(strict_types=1);

namespace App\Modules\Audit\Models;

use App\Modules\Audit\Enums\AuditAction;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $actor_user_id
 * @property array<string, mixed> $metadata
 * @property AuditAction $action
 */
final class AuditEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'actor_user_id', 'actor_label', 'organization_id', 'action', 'target_type', 'target_id', 'metadata',
    ];

    protected function casts(): array
    {
        return ['action' => AuditAction::class, 'metadata' => 'array'];
    }
}
