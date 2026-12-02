# Phase 1 recovery checklist

## Starting point

The recovery began on the unborn `main` branch. The documentation, application, and both dependency lockfiles existed as untracked files. Composer and npm packages were installed locally. PostgreSQL, Redis, and Mailpit were running in Compose. The development database already had the five migrations applied and synthetic fixtures. Recovery uses `reconciliation_test` for destructive test setup and retains the development database.

The interrupted suite recorded 17 passes and four failures. The failures involved the just-verified user in a repeated test request, an invitation conflict response, PostgreSQL's native commit-time exception, and the verification redirect for an unverified platform account. The implementation and the intended contracts must both be checked before interpreting those failures.

## Requirements and evidence

| Area | Recovery baseline | Current status | Implementation and evidence |
| --- | --- | --- | --- |
| 1. Laravel and Git | PARTIAL | COMPLETE | Root bootstrap and Composer install hooks ran. Git ignore rules and the initial change set were reviewed. Both lockfiles are included in the Phase 1 baseline. |
| 2. Compatible dependencies | PARTIAL | COMPLETE | `composer.json`, `composer.lock`, `package.json`, `package-lock.json`. Strict Composer validation, PHP platform requirements, `composer install`, `npm ci`, and both advisory checks passed. |
| 3. PostgreSQL and constraints | IMPLEMENTED BUT UNVERIFIED | COMPLETE | `config/database.php` and all five migrations. PostgreSQL 18.7 connected, migration status reported all five applied, and Pest exercised the PostgreSQL constraints on `reconciliation_test`. |
| 4. Redis, queues, Horizon, scheduler | IMPLEMENTED BUT UNVERIFIED | COMPLETE | `config/queue.php`, `config/horizon.php`, `HorizonServiceProvider`, `routes/console.php`. Redis 8.12.0, running Horizon, scheduled metric snapshots, authorized dashboard/API access, and real queued invitation delivery verified. |
| 5. Modular architecture and scope | COMPLETE | COMPLETE | `app/Modules/` contains only Identity and Access, Tenancy, and Audit. Entry points delegate to domain actions. |
| 6. Registration, login, logout, verification, reset, account management | PARTIAL | COMPLETE | Public identity controllers and Vue pages. Pest and Chrome verified account entry points, verification, reset and profile workflows. Pest checked password confirmation for email changes and audit redaction. |
| 7. Organization creation and onboarding | IMPLEMENTED BUT UNVERIFIED | COMPLETE | `CreateOrganization` commits the organization, owner, and audit together. Chrome verified the new-account flow. Pest forced an audit failure and verified rollback. |
| 8. Membership, role changes, removal, switching | IMPLEMENTED BUT UNVERIFIED | COMPLETE | Tenancy actions and customer team pages. Chrome exercised organization switching, team roles, removal and immediate loss of access. Pest checked membership uniqueness and foreign record rejection. |
| 9. Invitations, expiry, verified email, single use | PARTIAL | COMPLETE | Invitation actions and public adapter. Pest checked expiration, verified email binding, replay, revocation, conflict responses and foreign IDs. Chrome exercised delivery and acceptance via Mailpit. |
| 10. Tenant roles and privilege escalation | IMPLEMENTED BUT UNVERIFIED | COMPLETE | `OrganizationRole`, `OrganizationPermission`, `OrganizationAccess`. Pest covered all four roles and rejected privilege escalation. Chrome verified role-aware navigation and protected pages. |
| 11. Exactly one owner and atomic transfer | PARTIAL | COMPLETE | The generated unique key and deferred FK reject a second owner or an ownerless commit. Pest and Chrome verified transfer. Pest checked owner protection and audit. |
| 12. Tenant context and isolation | IMPLEMENTED BUT UNVERIFIED | COMPLETE | `TenantContext`, `CustomerAccess`, and scoped reads and mutations. Pest and Chrome rejected cross-tenant access and tested distinct roles across memberships. Pest verified finally cleanup. |
| 13. Background job context | IMPLEMENTED BUT UNVERIFIED | COMPLETE | `EstablishTenantContext` and `SendOrganizationInvitation`. Pest checked missing scope, foreign jobs and restored member context. Horizon processed an actual invitation job. |
| 14. Customer Filament panel | IMPLEMENTED BUT UNVERIFIED | COMPLETE | Customer provider, dashboard, onboarding entry, settings, team and invitations. Chrome exercised tenant controls and shared account entry points. |
| 15. Platform Filament panel | PARTIAL | COMPLETE | Platform provider, database-backed dashboard and read-only tables. Pest checked ordinary, owner, unverified and platform accounts. Chrome verified the lists, counts and access boundaries. |
| 16. Platform privilege provisioning | IMPLEMENTED BUT UNVERIFIED | COMPLETE | `ProvisionPlatformAdministrator`. Pest verified grants require an existing verified target, duplicate grants create one audit record, and platform authority grants no tenant role. |
| 17. Public Inertia/Vue/Tailwind website | IMPLEMENTED BUT UNVERIFIED | COMPLETE | Public layout and pages under `resources/js/`. Chrome verified the compiled homepage, authentication, onboarding and invitation forms. |
| 18. Audit | IMPLEMENTED BUT UNVERIFIED | COMPLETE | `RecordAuditEvent` and audit migration. Pest verified transaction rollback, actor attribution, required action records, and secret exclusion. The app exposes no audit write endpoints to members. |
| 19. Fixtures, seeders, factories | IMPLEMENTED BUT UNVERIFIED | COMPLETE | `DevelopmentSeeder` and factories. Read-only SQL verified the four roles, two memberships for one account, and a separate platform user. Pest verified the seeder refuses a non-local environment. |
| 20. Pest suite and isolation | DEFECTIVE | COMPLETE | PostgreSQL-backed suite ran on `reconciliation_test`. Final result was 24 passed, 0 failed, 180 assertions. |
| 21. Frontend type check and production build | IMPLEMENTED BUT UNVERIFIED | COMPLETE | `npm run typecheck` and `npm run build` passed after `npm ci`. Vite 8.4.1 transformed 602 modules and generated the manifest. |
| 22. Environment and documentation | PARTIAL | COMPLETE | `.env.example`, Compose, README, architecture, decisions, roadmap and this record. Compose validation, full route listing, Pint and configured Larastan passed. |

## Security review and open verification

Settings, team and invitation mutations use the selected tenant, query records in that organization, lock the organization row, and recheck the acting membership. Platform access uses an independent flag and verified email. Ownership and invitation commits include audit recording. Queue payloads carry identifiers. Invitation links use a digest lookup, a verified recipient, and an expiring single-use record. The final suite and browser runs exercised the corresponding request, Livewire, database, and queue boundaries.

Development containers provide a local environment. A Linux VPS application deployment, production database grants and retention remain Phase 9 work. Invitation acceptance is enforced once. An interrupted worker can repeat its notification if SMTP accepts it before delivery is recorded. No mandatory Phase 1 blocker remains.

## Recovery progress

- PostgreSQL 18.7 and the existing five migrations were verified. The suite passed all 21 cases after matching the invitation conflict, PostgreSQL constraint error, and verification redirect contracts. The verification action refreshes the authenticated user after its transaction.
- Composer lockfile validation, platform checks, installation scripts and audit passed. The installed frontend dependency tree and npm advisory check passed.
- Redis 8.12.0, active Horizon, Horizon metrics snapshots and the registered scheduler were verified. The queue fallback now uses Redis and dispatches committed work by default.
- Chrome verified customer login, dashboard, organization rename, and team role changes. Ownership transfer and the remaining browser flows are being verified.
- The expanded suite passed 22 tests and 172 assertions. Chrome verified registration, signed email verification, onboarding, an invitation sent by Horizon to Mailpit, verified invitation acceptance, viewer restrictions, password recovery, and a profile update. Pint, Larastan, `npm ci`, TypeScript, and the production build passed.

- Verified both directions of ownership transfer, membership removal, organization switching, platform dashboard counts and lists, Horizon dashboard and API access, and the shared account menu and logout. The synthetic owner and fixture settings were restored after the browser tests.

## Final acceptance

Phase 1 satisfies the mandatory development acceptance criteria and is ready for architectural review. Verification used PHP 8.5.12, Laravel 13.45.0, Filament 5.12.4, Inertia Laravel 3.8.0, Horizon 5.52.0, Pest 5.3.7, Vue 3.5.46, Inertia Vue 3.11.0, Tailwind 4.3.5, TypeScript 5.9.3, and Vite 8.4.1. The Linux VPS deployment and future financial modules follow their roadmap phases.
