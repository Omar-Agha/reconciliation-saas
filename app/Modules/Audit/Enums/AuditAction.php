<?php

declare(strict_types=1);

namespace App\Modules\Audit\Enums;

enum AuditAction: string
{
    case OrganizationCreated = 'organization.created';
    case OrganizationUpdated = 'organization.updated';
    case InvitationCreated = 'organization.invitation.created';
    case InvitationAccepted = 'organization.invitation.accepted';
    case InvitationRevoked = 'organization.invitation.revoked';
    case MemberRoleChanged = 'organization.member.role_changed';
    case MemberRemoved = 'organization.member.removed';
    case OwnershipTransferred = 'organization.ownership.transferred';
    case PlatformAdministratorProvisioned = 'platform.administrator.provisioned';
    case AccountEmailChanged = 'account.email.changed';
    case AccountPasswordChanged = 'account.password.changed';
    case DataSourceCreated = 'data_source.created';
    case DataSourceUpdated = 'data_source.updated';
    case DataSourceArchived = 'data_source.archived';
    case DataSourceRestored = 'data_source.restored';

    /** @return list<string> */
    public function metadataKeys(): array
    {
        return match ($this) {
            self::InvitationCreated => ['role'],
            self::InvitationAccepted => ['role', 'membership_id'],
            self::InvitationRevoked => ['reason'],
            self::MemberRoleChanged => ['member_user_id', 'previous_role', 'role'],
            self::MemberRemoved => ['member_user_id', 'role'],
            self::OwnershipTransferred => ['previous_owner_user_id', 'owner_user_id'],
            self::DataSourceUpdated => ['changed_fields'],
            default => [],
        };
    }
}
