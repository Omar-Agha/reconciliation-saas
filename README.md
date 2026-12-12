# Reconciliation Workspace

A Laravel workspace for comparing financial records from independent systems. Phase 1 provides accounts, organization onboarding and team management, platform administration, and the audit history those operations generate. The [roadmap](docs/ROADMAP.md) defines later financial modules.

## Local setup

Use PHP 8.4.1 or later in the PHP 8 series, Composer 2, Node.js 22.12 or later, npm, and Docker Compose. PHP needs `pdo_pgsql`, `intl`, `mbstring`, `xml`, `zip`, `pcntl`, and `posix`, along with the standard Laravel extensions. The Compose services run on both Apple Silicon and x86 Linux. `composer check-platform-reqs` checks requirements on the installed PHP runtime.

From the project root on first setup, copy the example and generate a local database password. Start PostgreSQL, Redis, and Mailpit before running the migration.

```bash
cp .env.example .env
php -r '$path=".env"; file_put_contents($path, str_replace("DB_PASSWORD=\n", "DB_PASSWORD=".bin2hex(random_bytes(24))."\n", file_get_contents($path))); chmod($path, 0600);'
docker compose up -d --wait
composer install
php artisan key:generate
php artisan migrate
npm ci
```

Start the application, assets, worker, and scheduler in separate terminals.

```bash
php artisan serve --host=127.0.0.1 --port=8000
npm run dev
php artisan horizon
php artisan schedule:work
```

Alternatively, run `npm run build` to serve the compiled public frontend without a Vite process. Composer publishes the Filament assets. If Composer scripts were skipped, run `php artisan filament:assets` before browsing the panels.

Keep `schedule:work` running alongside Horizon. Laravel runs normalization recovery every ten seconds inside each minute and the ingestion dispatchers on their existing minute schedule. See the [scheduler operating procedure](docs/PHASE-3.6.1-RECOVERY.md#operations).

| Surface                 | Local address                                                              |
| ----------------------- | -------------------------------------------------------------------------- |
| Public home             | [http://127.0.0.1:8000](http://127.0.0.1:8000)                             |
| Customer panel          | [http://127.0.0.1:8000/app](http://127.0.0.1:8000/app)                     |
| Organization onboarding | [http://127.0.0.1:8000/onboarding](http://127.0.0.1:8000/onboarding)       |
| Platform administration | [http://127.0.0.1:8000/admin](http://127.0.0.1:8000/admin)                 |
| Horizon                 | [http://127.0.0.1:8000/admin/horizon](http://127.0.0.1:8000/admin/horizon) |
| Mailpit                 | [http://127.0.0.1:18025](http://127.0.0.1:18025)                           |

Use the configured `APP_URL` for sign-in and signed email links. Verification and password reset emails arrive in Mailpit. Organization invitations are sent by the Horizon worker. Invites expire after seven days. The same role and address can be submitted again to retry an undelivered invitation. Revoke a pending invitation before issuing one with a different role.

## Accounts and fixtures

Register through the website and verify the account before creating or joining an organization. Operators with trusted shell access can grant platform privileges to an existing verified account. The command asks for confirmation and writes an audit event.

```bash
php artisan platform:grant-admin operator@example.test
```

For synthetic organizations, four tenant roles, a multi-organization member, and a separate platform user, explicitly run the development seeder. It is restricted to `APP_ENV=local` and prints a generated password for the synthetic accounts on first creation.

```bash
php artisan db:seed --class=DevelopmentSeeder
```

## Customer ingestion QA

Open **Data Management → Imports** in the customer panel. Choose an active source, upload a fixture, configure parsing, and wait for Horizon to publish the rows. Map the positional columns, queue validation, and review the exact successful revision before confirming preparation. A batch URL resumes the last committed stage. Owners and Admins can also inspect raw values and download originals.

Use the [manual ingestion QA fixtures](tests/Fixtures/Ingestion/manual/README.md) for CSV, worksheet selection, mapping compatibility, formula markers, and error correction. Keep both Horizon and the scheduler running. To exercise dispatch immediately in development, run the scheduler's `ingestion:parse-pending` and `ingestion:validate-pending` Artisan commands after the corresponding actions commit.

Set PHP `upload_max_filesize` to at least the configured ingestion file limit and `post_max_size` above it for multipart overhead. Any HTTP server or proxy must permit that request size. For the default 25 MiB limit, a local development alternative to `artisan serve` is:

```bash
cd public
php -d upload_max_filesize=25M -d post_max_size=26M -S 127.0.0.1:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
```

The private Livewire upload disk is separate from original evidence. Its abandoned files expire after 24 hours and the scheduler sweeps them hourly.

## Verification commands

Compose initializes a dedicated `reconciliation_test` database on its first start. Pest rebuilds that database during the suite. If using a separate PostgreSQL server, create `reconciliation_test` and grant the configured test user permission to migrate it. The tests reject other database names and cached configuration.

```bash
composer validate --strict
composer check-platform-reqs
composer audit
npm audit
php artisan migrate:status
composer test
composer lint
composer analyse
npm run typecheck
npm run build
php artisan route:list
php artisan horizon:status
php artisan schedule:list
```

The Compose file is for local services bound to loopback. The production target is a Linux VPS with Docker Compose. Production deployment, TLS termination, secrets, backups, and service supervision are release work in Phase 9.

See the [Phase 1 verification record](docs/PHASE-1-STATUS.md) for the suite, infrastructure, and browser results.
