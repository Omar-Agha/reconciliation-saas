# Repository engineering instructions

## Scope and design

- Implement the active roadmap phase and its approved requirements. Record material design changes and their rationale in [docs/DECISIONS.md](docs/DECISIONS.md).
- Keep the application a Laravel modular monolith. Follow module ownership in [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) and put business logic in focused application actions or domain services. Keep controllers, Filament resources, Livewire components, and Vue components focused on input and presentation.
- Use explicit PHP types, domain terminology, and enums for stable states. Follow Laravel conventions and justify each new dependency against an active requirement.

## Data integrity and access

- Authorize every tenant operation server-side against the acting user's membership and permission for the active organization. Scope reads and writes by organization, use tenant-consistent foreign keys where applicable, and establish and clear tenant context for each job. Treat platform permissions as a separate authority.
- Preserve source files, source rows, normalized financial values, and the rule version used by each run. Use exact arithmetic with explicit currencies and follow the financial invariants in [docs/DOMAIN.md](docs/DOMAIN.md).
- Protect financial writes with database constraints, transactions, and locking where required. Keep imports and queued work safe to retry. Record manual decisions and privileged actions with an actor, reason where required, and timestamp.
- Keep financial files private, authorize access and exports, and validate file type and size server-side. Store credentials securely, keep sensitive payloads out of operational logs and queue messages, and neutralize spreadsheet formulas in exports.

## Verification

- Use migrations for schema changes and factories and seeders for development fixtures. Use Pest for business-critical behavior and regression coverage. Preserve existing assertions and run the relevant checks before handoff.
- Cover cross-tenant access through direct requests, job execution, and database relationships. Exercise retry and concurrency behavior against PostgreSQL when persistence guarantees matter.
- Use English for the initial interface, keep user-facing strings translatable, and use layouts that can support Arabic and right-to-left reading order.

## Project references

- [Product](docs/PRODUCT.md) defines customer workflows and MVP boundaries.
- [Architecture](docs/ARCHITECTURE.md) defines modules, interfaces, tenancy, and infrastructure.
- [Domain](docs/DOMAIN.md) defines financial terms, invariants, and the preliminary model.
- [Roadmap](docs/ROADMAP.md) defines phase scope and acceptance criteria.
- [Decisions](docs/DECISIONS.md) tracks design rationale and open questions.

## Code formatting

- Run `composer install` and `npm ci` after cloning. npm installs the Husky hook automatically. Run `npm run prepare` to reinstall it.
- The pre-commit hook runs Pint and Prettier on staged files, stages the formatting changes, and preserves unstaged edits. A formatter error blocks the commit.
- Run `npm run format` to format the codebase manually. Use the project's EditorConfig, Prettier, and Laravel Pint settings in your editor. The VS Code workspace selects Prettier and Laravel Pint when their extensions are installed.
