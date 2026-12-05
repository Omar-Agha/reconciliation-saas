# Phase 3.5.1.1 ingestion compatibility and failure investigation

## Scope and baseline

Started at `fdc45f9148bdf45f0780bbbc08441e7254cf0e4d` on `main`. Phase 3.5.1 reported 331 PostgreSQL tests and 2,635 assertions. This checkpoint authorizes investigation and design. Production parser, UI, database and queue behavior are outside the change scope.

The pre-existing changes in `AGENTS.md`, `app/Providers/HorizonServiceProvider.php` and `bootstrap/providers.php` had a combined Git diff SHA-256 of `bdd48b3a229a8d0f3fa36a2fdda1b5e84c2ead9f3fd10240b8b203af813bb646`.

| Investigation unit | Completed evidence |
| --- | --- |
| Identify the development import and failure | Read-only PostgreSQL, registered evidence verification, audit, Horizon history, application log review and worker process inspection. |
| Reproduce and compare with Phase 3.5.1 | Same registered bytes produced the same failure with an isolated v1 worker, then published successfully after ordinary retry with a v2 worker. Reviewed the archived browser result and performed an independent workbook structure check. |
| Review compatibility and fixture gaps | Current and proposed row and file semantics, security limits, historical replay and a bounded regression plan are recorded in [the compatibility policy](INGESTION-COMPATIBILITY.md). |
| Design reprocessing and document approval gates | Compared three options and recorded proposed persistence, authorization, lifecycle and implementation checkpoints in [the reprocessing design](IMPORT-REPROCESSING-DESIGN.md). Architectural approval is pending. |

## Development incident

The development worker was stale. The application admitted a v2 parse, but the worker still had the v1 version guard. That guard returns `parse_unsupported` before reading the registered workbook. Isolated execution reproduced the exact guard failure, and the same import succeeded on ordinary retry with the capable worker.

| Field | Verified value |
| --- | --- |
| Batch, organization and data source | Import **52**, organization **23**, source **20** named `data source 2` |
| Registered original | `payments-ingestion-test-2.xlsx`, 7,901 bytes, SHA-256 `42d11d07941d5321481fe59c013a4ab7758b364e18c2acb9bd1cacc7a2d02502` |
| Parser inputs | XLSX parser **v2**, worksheet `Payments`, header at physical row **1** |
| Work and publication | Job revision **2**, failed batch processing revision **3**, attempt **1**, no published revision or stored rows |
| Failure shown to the customer | `parse_unsupported` renders “The workbook uses an unsupported structure or feature.” |

On 2026-12-05 in Damascus time, the batch was registered at **22:02:32** and parsing was admitted at **22:02:36** with `parser_version: 2` in the audit. At **22:03:02**, the `job:parse-import-batch` actor recorded `import_batch.failed` with `failure_code: parse_unsupported`. Horizon job `cdae0905-186f-41cb-b693-1017740f9697` on queue `default` matches batch 52 and revision 2. Horizon reserved it once and marked it Completed about 85 ms later. The job handled a typed domain failure and recorded the terminal status successfully. The job was absent from Horizon's failed list. The corresponding application log window had no correlated infrastructure warning. This follows the action's typed-failure handling and its separate logging for unexpected exceptions. See [RunImportParse](../app/Modules/Ingestion/Actions/RunImportParse.php#L69).

Horizon reported running. Its development master PID was 93774, its supervisor PID was 93795, and the only observed worker PID was 93804. The worker started at **09:06:33** in the same checkout and was still present during inspection. That predates the v2 source changes and the **21:41:07** checkpoint. The working tree resolved v2 for fresh PHP processes. The previous checkpoint `d31c6fda556fb4388c2a901aff355680afd0c365` has the v1 `ParserProfile::VERSION` constant. Its `RunImportParse::parse` lines 111–112 check `$batch->parser_version !== ParserProfile::VERSION` and throw `ParseException(ParsingFailure::Unsupported)` before opening the workbook. The current action resolves the recorded version through `ParserProfile::make` and supports v1 and v2. The live job history has no release stamp. The worker's age and cwd, matching domain and queue traces, and isolated reproduction identify the deployed-code skew. A release stamp from the live job itself was unavailable. See [current parser resolution](../app/Modules/Ingestion/Actions/RunImportParse.php#L111) and [parser profiles](../app/Modules/Ingestion/Parsing/ParserProfile.php).

## Exact-byte reproduction

Used the application evidence reader to verify the registered length and SHA-256 and copy the original into private temporary storage. The replay used fresh migrated PostgreSQL, a dedicated Redis instance, private storage, and the ordinary upload, parse admission, scheduler and Horizon entry points. The worker trees were the v1 checkpoint and the current v2 checkpoint. Both consumed work on the isolated queue. The original, source, import, profile and worksheet/header selection were held fixed for the retry.

| Isolated step | Observed result |
| --- | --- |
| Upload and admit under v2 | Batch 1 entered Parsing with pinned v2 and work revision 2. SHA-256 matched development import 52 and the browser artifact. |
| Resolve the old private parse guard | The v1 process threw `ParseException` with `parse_unsupported` at `RunImportParse.php:112` before reading the workbook. |
| Run the actual v1 Horizon job | Horizon completed the job in 76.70 ms. Batch 1 entered Failed with `parse_unsupported`, one attempt, processing revision 3 and zero rows. The publication pointer stayed empty. This matches the development incident. |
| Use the existing authorized Retry and the v2 Horizon job | The same batch entered Parsing at work revision 4 with pinned v2. The job completed in 81.18 ms. Batch 1 entered Awaiting Mapping with published revision 4, four rows and no failure. The original SHA-256 was unchanged. |
| Check the published result | Physical positions 2–5, each containing four shared-string cells. Diagnostics counted five scanned data records and skipped position 6. Audit recorded the failure, retry and successful v2 publication. |

To repeat in QA, configure both code checkpoints to use the same disposable database, queue and private disk. Migrate with the current checkpoint and use a test organization with an authorized Owner. Admit the registered specimen using `UploadImportBatch` and `StartImportParsing` on v2. Dispatch with `php artisan ingestion:parse-pending` and consume once with `php artisan horizon:work redis --queue=default --once` from the v1 checkpoint. Verify the failed status, audit and zero publication. Use `ManageImportBatchLifecycle::retry` on the same import. Dispatch again and consume once from the v2 checkpoint. Compare the positions, types, skipped count and SHA-256 with the table above. Keep the exact specimen in restricted storage and restrict output to structural facts, safe codes and source positions.

### Phase 3.5.1 browser comparison

The archived browser result recorded the same SHA-256 for the manual workbook. Its worker supported the admitted v2 profile. That run published positions 2–5 and skipped 6. The four rows prepared and produced three normalized transactions and one `excess_precision` rejection. The precision outcome is a later financial-policy decision. The synthetic workbook with fictional compatible values materialized all four rows. See [Phase 3.5.1 browser verification](PHASE-3.5.1-STATUS.md#browser-verification).

The verified package is an unencrypted Excel XLSX with one visible worksheet, `Payments`, and declared range `A1:D6`. The first five worksheet rows each have four cells with stored contents. Row 6 has four styled cell elements with absent contents. Openpyxl 3.1.5, used read-only with external links disabled, independently found four populated strings per row in 1–5 and zero populated values in row 6. A direct application parser comparison under the pinned v1 and v2 profiles also matched the worksheet coordinates. Both emitted four shared-string cells per row at positions 2–5. V1 emitted four `empty` cells at 6 and v2 skipped that position. The application parser and pinned financial evaluator determine accepted evidence. The matching digest confirms the file identity. The capable worker accepted the original worksheet, header and parser inputs.

### Historical parser v1 publication

Import **49** is on source **19**, `7ake shop`, in the same development organization and has the same original SHA-256. It was parsed with v1 at **21:00:02** on 2026-12-05. Its immutable publication revision **2** contains five source rows, including row 6. The current batch is Awaiting Mapping and has an Invalid validation affecting one row from its earlier workflow. This is the preserved v1 outcome. The existing retry can recover the unpublished import 52 once serviced by a capable worker. Reprocessing the already-published import 49 with v2 requires the proposed publication history mechanism and explicit approval. Both workflows retain their respective source and canonical identities. See [reprocessing options](IMPORT-REPROCESSING-DESIGN.md#options).

## Failure presentation review

Upload rejection, parse failure, invalid validation and normalization outcomes occur at distinct stages. The parser shows a finite message from a failure enum, but the same generic Unsupported code can represent a worker that cannot resolve a profile or an unsupported workbook feature. Preserve historical codes and audit events. Use distinct, translatable stage labels and safe messages for future failures, with actions shown only to roles authorized to perform them.

| Stage and condition | Proposed customer guidance and action |
| --- | --- |
| Upload, file type, unreadable container or size | “Choose a supported CSV or XLSX file within the upload size limit.” For a format or container rejection, ask for a new unencrypted export from the source application. When a size cap is known, display its configured value. Report registration only when the file is durably registered. |
| Parsing, worker cannot run the saved profile | Use a distinct code such as `parse_version_unavailable` for positively identified profile resolution failures. “This import is waiting for a compatible parser. Your original file is saved.” Show Retry when the service is ready and the user may retry. Offer a safe import reference for support. |
| Parsing, legacy generic Unsupported | “This file could not be parsed. It may use an unsupported feature or require service attention.” Offer a safe reference. Support verifies the code and worker release before advising a file change. |
| Parsing, positively identified unsupported feature, malformed structure or encoding | Ask for a new unencrypted CSV or XLSX export when relevant. For CSV encoding guidance, name a supported encoding. For irrecoverable format/structure rejection, retain the registered original and ask for a corrected export. |
| Parsing, worksheet or header | “Select a worksheet to continue” for ambiguous selection. For a formula header, ask for the correct literal header row or a corrected source file. Guidance follows the authorized configuration and evidence visibility rules. |
| Parsing, configured limit | “This file exceeded a parsing limit.” Name the safe limit category when it is known. When suggesting splitting an export, ask for separate date ranges that avoid overlapping records. Keep all existing limits enforced. |
| Parsing, evidence missing, unreadable or checksum mismatch | For a temporary read failure, show that processing is pending or allow retry after the service recovers. For missing or mismatched evidence, ask the user to contact support with the import reference. Preserve the original registration and block publication. |
| Validation, invalid financial rows | “Review the validation issues before preparing this import.” Show safe counts and physical positions, mapped field labels and issue codes to authorized readers. Guide them to check the mapping, format, literal cell or required value, then run fresh validation. Ready is reserved for a successful, current validation that is eligible for confirmation. |
| Validation, infrastructure, processing limit or contract | Differentiate a recoverable execution error, a bounded validation rejection and a contract failure. Offer retry only for supported recovery and direct the others to the appropriate mapping or support action. An interrupted or failed validation never authorizes preparation. |
| Normalization, execution failure | Show the normalization stage and whether a committed Prepared run is waiting or retryable. Give authorized Retry when applicable and direct unsupported historical contracts or unavailable versions/catalogs to support. Keep the Prepared evidence and pinned settings. |
| Normalization, completed row outcomes | Report completed materialized, observed, conflict and rejected counts. Direct users to the permitted details for a conflict or precision rejection. Keep exact values and never round a rejected amount automatically. |

Safe summaries and support references should carry tenant-scoped IDs, stage, allowlisted diagnostic codes and versions. Raw cell values, exception messages, private paths, credentials and workbook contents stay behind their existing access boundaries. Operator-only diagnostics can associate the safe codes with the loaded release and profile. See [parse failures](../app/Modules/Ingestion/Enums/ParsingFailure.php), [validation diagnostics](../app/Modules/Ingestion/Enums/ValidationDiagnostic.php) and [normalization failure messages](../lang/en/transactions.php).

## Operational proposal and approval boundaries

Before a future web release admits a new default parser version, deploy compatible workers, gracefully recycle long-lived Horizon workers and verify readiness on the actual queue workers. Prove support for every admitted pinned version on each queue group. Record the loaded release and capabilities in operator-visible evidence. Pause admission of the new version or drain mixed worker pools during a cutover. Add a check that a workload arriving at an older worker gets a safe, distinguishable failure and can use the existing retry after a capable deployment. Use the same scoped release checks for rollback. The development worker and batch 52 were left running and Failed respectively during this investigation.

The proposed historical model keeps one canonical import and adds immutable parsing publications. The required work is an additive backfill, scoped PostgreSQL references, staged work and fencing, exact revision-bound validation, and atomic promotion with evidence retention. The design proposes authorized roles and records open choices about eligible states, archive semantics, parser transitions, retry history, retention and rollback. Prepared and normalized evidence retain their database protections. The compatibility matrix preserves initial parser limits and existing security gates. Phase 3.6, the inherited release gates, and the reported 680 ms page-write p95 against the 250 ms target remain open. See [implementation checkpoints](IMPORT-REPROCESSING-DESIGN.md#proposed-checkpoints-and-decisions) and [the Phase 3.5.1 status](PHASE-3.5.1-STATUS.md).

## Verification and data preservation

- The exact-byte replay completed in isolated PostgreSQL, Redis and private storage. The independent ZIP and spreadsheet checks agree on the relevant structure. Existing synthetic tests provide browser-independent oracles for the row policy.
- The focused parser, blank-row and replay unit checks passed **49 tests and 129 assertions**. The guarded PostgreSQL blank-row, parsing and Prepared replay checks passed **20 tests and 204 assertions**.
- Before and after read-only PostgreSQL checks produced the same scoped fingerprint `72be3c0669ef015f0b22093bb54627322016764d05c5f64b15e56ecab4746dc9` covering batch records, source rows, validations and batch audit events for imports 49 and 52. Reverification of the registered workbook confirmed the same SHA-256 and 7,901 bytes. Development financial records were read only.
- Removed the disposable database, Redis process and temporary workbook copies after verification.
- The inherited local changes are preserved. The publication mechanism, worker rollout and failure wording are proposals pending architectural approval.
