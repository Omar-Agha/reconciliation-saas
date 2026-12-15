# Repository engineering rules

- Stay within the authorized checkpoint. Check HEAD and local changes against the approved baseline. Preserve existing work and development data. Isolate tests and benchmarks.
- Follow the [engineering workflow](docs/ENGINEERING-WORKFLOW.md) for verification, phase records, recovery and commits. Read only relevant sections. Verify applicable gates before claiming completion. Commit only authorized changes through normal hooks.
- Consult the applicable [roadmap](docs/ROADMAP.md) and phase brief for acceptance, [product](docs/PRODUCT.md) for customer scope and [architecture](docs/ARCHITECTURE.md) for module ownership. Record material design changes and rationale in [decisions](docs/DECISIONS.md).

## Implementation

- Keep the Laravel modular monolith. Put business logic in application actions or domain services. Limit controllers, Filament, Livewire and Vue to input and presentation.
- Follow Laravel conventions. Use explicit PHP types, domain terms, enums for stable states, migrations for schema changes and factories and seeders for fixtures. Justify dependencies against approved requirements.
- Start with English, translatable strings and layouts supporting Arabic and RTL.

## Integrity and access

- Authorize every tenant operation server-side against active organization membership and permissions. Scope reads and writes by organization. Use tenant-consistent foreign keys where applicable. Set and clear tenant context per job. Separate platform authority.
- Follow [financial invariants](docs/DOMAIN.md) and applicable [reconciliation invariants](docs/RECONCILIATION-INVARIANTS.md). Preserve source files, rows, normalized values and each run's rule version. Use exact arithmetic and explicit currencies.
- Protect financial writes with constraints, transactions and required locks. Make imports and jobs retry-safe. Audit manual decisions and privileged actions with actor, timestamp and reason where required.
- Keep financial files private. Authorize access and exports, validate file type and size server-side and neutralize spreadsheet formulas on export. Secure credentials and exclude sensitive payloads from logs and queue messages.
