# Customer reconciliation workflow

## Local activation

Use the repository's existing installed dependencies, customer panel, PostgreSQL, Redis and private evidence disk. Phase 4.6 adds queries and Filament pages with no schema migration of its own. Confirm the Phase 4.5 execution migration is installed with `php artisan migrate:status`. On an environment you intend to upgrade, apply pending migrations through the normal deployment process. Automated verification uses disposable databases.

Run the existing Horizon process and `php artisan schedule:work` in development. The scheduler recovers eligible reconciliation work every ten seconds and can wait until the next minute to start its first sub-minute loop. For a deployment, recycle Horizon under its process manager with `php artisan horizon:terminate` and probe the loaded worker with `php artisan reconciliation:capabilities --worker`. Check the worker-side `reconciliation.worker_capabilities` entry for the loaded policy schema, strategy, engine, projection and processing-limit versions. `RECONCILIATION_WORKER_RELEASE` is a release label. Check each release pool during a rolling update.

Open the organization in the customer panel. Under **Reconciliation**, choose **Configurations**, **Reconciliation runs**, or **Matches**. Owner and Admin can manage configurations. Verified users with execution permission can start a run. The exact current executor can cancel before Apply or retry a resumable execution. Owner and Admin can explicitly take over an eligible execution from another member. Viewer access is read-only. Source file access continues to require the existing original-evidence permission on the import workflow. Transaction links open the existing normalized details and accepted evidence lineage.

## Manual acceptance

1. Create two independent Data Sources. For Order collection, use merchant Orders on the left and Payment provider collections on the right. For Provider settlement, use Payment provider on the left and Bank account on the right. Register stable identity for each source using the issuing system or account and the three ID guarantees. Map External ID to the source’s transaction identifier and Transaction reference to the shared business reference.
2. Prepare two Excel worksheets with `Date`, `Amount`, `Currency`, `External ID`, `Reference` and `Direction` columns. Store IDs and references as text, and map dates consistently. Use the same date, such as 2026-09-17, USD and Credit for the rows below. Keep source-specific external IDs unique. Each amount represents the source's primary value.
3. Upload each file to its own source. Choose the worksheet and header, map the columns, validate and prepare both imports. For a signed amount, choose what positive amounts indicate and enable direction verification if your file has a column that can check it. For stable identity normalization, map External ID and confirm uniqueness in the mapping. Normalize and wait for both source publications. Preserve the original uploads and use the accepted observation lineage to inspect mapping results.
4. Create an Order collection configuration, confirm independence and roles, and publish Credit / Credit with Same calendar day. Start a run for 2026-09-17 on both sides. A freshly opened admission has a new intent. Repeated submission of the same form uses the same admission UUID and returns the original run.
5. Check committed counts and the status transitions. Use **Historical report** after publication, check findings by side, and open the authoritative match. Browse to each participant's existing transaction and accepted evidence. Compare this with a Viewer account, where original-file access follows the existing import policy.
6. Repeat for compatible provider settlements and bank amounts. A bank export with row-only identity should be disclosed on the configuration and its records should appear as ineligible. A later source conflict should show a current hold on the match while the original report and accepted claim stay on record.
7. For pre-Apply cancellation, open a pending run and confirm **Cancel run**. If execution reaches Apply first, refresh and check the remaining committed state. Review the recovery walkthrough for the authorized retry and takeover actions. Customer use requires no direct database edits.

| Orders external ID | Orders reference | Orders amount | Collections external ID | Collections reference | Collections amount |
| ------------------ | ---------------- | ------------: | ----------------------- | --------------------- | -----------------: |
| ORD-100            | RCPT-100         |         25.40 | PAY-70                  | RCPT-100              |              25.40 |
| ORD-101            | RCPT-101         |         12.00 | PAY-71                  | RCPT-101              |              12.01 |
| ORD-102            | RCPT-102         |          8.00 | PAY-72                  | RCPT-200              |               9.00 |
| ORD-103            | RCPT-103         |         15.10 | PAY-73                  | RCPT-103              |              15.10 |
|                    |                  |               | PAY-74                  | RCPT-103              |              15.10 |

Expect one accepted group with two participants, one financial discrepancy pair, an unmatched row on each side, and ambiguous competing evidence for RCPT-103. Add a separate KWD pair with three fractional digits to verify currency and stored scale. Empty runs publish a report with zero groups and no percentage.

[Verification and capacity status](PHASE-4.6-STATUS.md) · [Phase 4.5 recovery procedures](PHASE-4.5-RECOVERY.md)
