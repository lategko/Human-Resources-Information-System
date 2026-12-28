# HRIS Complete System Audit

**Audit started:** 2026-12-01
**Scope:** Laravel HRIS source, database, routes, UI, security, workflows, tests, and existing workspace changes

## Audit status

- Baseline architecture inspection: completed
- Employee module: source reviewed and verified by lifecycle tests
- Leave module: source reviewed and verified by 53 focused workflow tests
- Attendance module: source reviewed and verified by focused workplace tests
- Database: migration inventory and local migration status verified
- UI and responsive behavior: login page visually checked; authenticated-page viewport testing remains incomplete
- Security: source review completed for authentication, authorization, uploads, backups, sessions, and sensitive views
- Performance: source and build review completed; runtime load testing remains incomplete

## Existing verified areas

- Laravel routes load: 120 routes were listed successfully.
- Full application test suite completed successfully in the baseline run.
- The focused workplace assignment suite passes 9 tests and 82 assertions.
- The complete suite passes 236 tests and 2,887 assertions, with 1 environment-dependent test skipped.
- The Vite production build succeeds.
- Laravel route caching succeeds.
- PHP source parsing succeeds.
- Employee lifecycle testing covers create, update, search, report export, archive, attendance history, and leave history.
- Leave workflow testing passes 53 feature tests and 409 assertions, covering submissions, approvals, document rules, credit limits, routing, overlap, self-review restrictions, and resubmission.
- Route middleware and role middleware are consistently applied to protected HR operations.

## Initial module findings

### Employee module

- The employee directory is role-scoped for office heads.
- Employee update and archive operations use policies and route middleware.
- Employee personal editing is limited to permitted contact and address fields.
- Sensitive salary and government-ID fields are not displayed to office heads or ordinary employees.
- The `employment_status` validation is consistent with the form and excludes archive-only status.

### Leave module

- Leave applications enforce applicant ownership, status checks, overlap checks, entitlement checks, document rules, and approval-state transitions.
- The workflow includes separate routes for employee, office-head, HRMO, mayor, and authorized alternate approvers.
- Approval records are created with state history and audit logging.
- Sensitive leave documents use a dedicated policy check.
- Resubmission now re-runs policy entitlement validation in addition to credits and overlap checks.
- Overlapping leave submissions now return the error beside the start-date field through normal form validation.

### Database

- Core tables use primary keys, foreign keys, unique constraints, indexes, restrict/null/cascade rules, and soft deletes for employees.
- A pending `reason` migration was added for workplace assignments and applied locally.
- Migration and production deployment checks remain necessary before fresh-install verification.

## Outstanding baseline risks to verify

1. Confirm role navigation and direct-URL restrictions for every role.
2. Inspect for N+1 queries and repeated records in large employee, leave, attendance, and report pages.
3. Verify mobile layouts using browser testing at 320, 360, 390, 430, 768, 1024, 1366, and 1920 pixels.
4. Verify fresh migrations and a fresh seeded database.
5. Inspect file uploads for MIME, size, storage-path, and authorization handling.
6. Verify no CSRF, password, backup, download, or audit-log bypass exists.

## Final summary

### FIXED

- Removed the workplace assignment reason field from department, bulk, and individual assignment forms.
- Removed the workplace assignment reason column from the assignment history table display.
- Made workplace assignment reason database columns nullable through a migration.
- Fixed leave resubmission to re-run annual/policy entitlement validation.
- Changed overlapping leave applications to produce a field-level start-date validation error.
- Added a safe `.env.example` for fresh installations.
- Disabled Laravel debug mode in the active environment.

### IMPROVED

- Documented the complete audit baseline and verification state.
- Preserved existing workplace assignment, employee archive, leave approval, and role-routing workflows.
- Refined all existing Lucide icons with consistent stroke weight and optical sizing.
- Enhanced sidebar icons and active navigation states with restrained cyan accents and premium spacing.
- Improved existing account, logout, topbar, button, table, and profile-dropdown icon treatment without adding icon elements.

### VERIFIED

- 120 application routes load successfully.
- Laravel route caching succeeds.
- 236 automated tests pass with 2,887 assertions.
- 53 leave workflow tests pass with 409 assertions.
- 9 workplace/GPS attendance tests pass with 82 assertions.
- Vite production assets build successfully.
- PHP source files parse successfully.
- All migrations currently applied locally are recorded as ran.
- Authentication, role middleware, policies, CSRF forms, local upload storage, backup encryption, and sensitive document checks were source-reviewed.
- The login page was visually checked at desktop browser size and uses responsive login breakpoints.

### NOT YET TESTED

- Authenticated role-by-role browser testing for every major page.
- Real mobile/tablet viewport interaction testing on all eight requested widths.
- Live MySQL fresh-migration installation.
- Production HTTPS deployment with the active environment set to production.
- Live mail delivery and external geocoding response behavior.
- Runtime load/N+1 profiling under production-size datasets.
- Database backup restore against a disposable copy.

### REQUIRES ATTENTION

- Set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, database credentials, mail credentials, and HTTPS cookie settings before production deployment.
- Keep database backups, employee imports, leave documents, and user profile photos outside public web storage.
- Review the very large shared CSS asset for future maintainability; multiple historical overrides exist, and the current build remains functional.
- Perform authenticated visual regression testing after deployment, especially for 320px to 430px mobile widths and 768px to 1024px tablet layouts.
- Rotate any credentials that have ever been stored or exposed in logs, screenshots, or chat if they are not known to be safe placeholders.

## Modified files

- `app/Http/Controllers/AttendanceController.php`
- `app/Http/Controllers/LeaveApplicationController.php`
- `app/Services/AttendanceWorkplaceAssignmentService.php`
- `resources/views/attendance/index.blade.php`
- `database/migrations/2026_12_01_100200_make_attendance_assignment_reasons_nullable.php`

## Leave Policy Management redesign

### FIXED
- Replaced the all-policies JSON-heavy page with a selected-leave-type workspace.
- Added editable leave name, leave code display, status, and employee guidance fields.
- Added understandable entitlement, filing, credit, carry-over, and HRMO eligibility controls.
- Added an editable mandatory/optional document checklist manager.
- Moved raw JSON to a collapsed advanced policy section.
- Added unsaved-change protection and clearer save feedback.

### PRESERVED
- Existing leave-type routes and update endpoint.
- Existing `required_documents` arrays and `rules` JSON structure.
- Existing application fields, conditional required documents, and unknown JSON properties.
- Existing leave application and approval workflows.

### VERIFIED
- 3 Leave Policy Management tests passed with 24 assertions.
- 53 leave workflow tests passed with 409 assertions.
- Frontend assets build successfully.
- `tests/Feature/HrisWorkflowTest.php`
- `.env.example`
- `AUDIT_REPORT.md`

## Modified files from the preceding workplace assignment correction

- `app/Http/Controllers/AttendanceController.php`
- `app/Services/AttendanceWorkplaceAssignmentService.php`
- `resources/views/attendance/index.blade.php`
- `database/migrations/2026_12_01_100200_make_attendance_assignment_reasons_nullable.php`

---

## Current comprehensive re-audit — 2026-12-15

### Executive summary

The current checkout is a substantial Laravel HRIS with implemented employee, leave, attendance, reporting, administration, and encrypted database-backup workflows. Source review and automated verification show that many important controls are present. The system should not be treated as production-ready until the confirmed credential and report-access findings below are addressed and deployment recovery controls are verified.

**No Critical finding was confirmed.** The most urgent findings are:

1. **High — Current mail username and password values in the ignored local `.env.example` match values in repository history.** Treat them as compromised; rotate/revoke them and review mail-provider activity.
2. **High — Leave-credit application CSV endpoints expose sensitive leave reasons to roles that cannot see those details in the normal leave workflow.**
3. **High — Database backups do not include private file uploads, so a database-only restore can leave document references without their files.**

No application-code remediation was made for this audit. The only report change is this appended section. No employee, leave, or user records were edited or deleted. A fresh protected backup and its audit event were added while verifying the local backup workflow; the existing backups were not removed.

### Scope and environment

- Reviewed Laravel routes, middleware, controllers, models, policies, form validation, migrations, Blade templates, JavaScript/CSS, configuration templates, tests, backup/restore code, and project documentation.
- Local environment reviewed: Windows/XAMPP, Laravel 12, PHP 8.2+, MariaDB 10.4.32.
- `php artisan route:list` reported **125 routes**.
- Migration status reported **37 ran and 0 pending**.
- The active `.env` was not read or changed. The ignored `.env.example` was inspected for configuration risks; its secret values are not reproduced here.
- Aggregate duplicate-key checks returned zero duplicate groups for user email/username, employee number/biometric ID, attendance employee/date, and leave-credit employee/type. No row-level personal data was output.
- This review does not certify the production host, HTTPS configuration, mail provider, Windows Task Scheduler, or production-scale performance.

### System overview and implemented workflows

| Area | Current implementation and audit status |
|---|---|
| Authentication | Login, logout, password reset/change, session handling, throttling, and privileged-role MFA are implemented. Logout confirmation is present on the account controls and has a regression test. Employee accounts do not require MFA; assess that policy against municipal risk requirements. |
| Employees | Admin-managed employee lifecycle, archive rather than destructive removal, role-scoped access, search, profile, and related attendance/leave views are implemented. Sensitive profile fields are restricted in the reviewed views. Lifecycle tests exist. |
| Employee import | Workbook import supports staged review/validation and commit workflows. `BiometricCsvImportService` exists, but no HTTP route/controller/UI connects it to a user workflow; the claimed biometric import is not end-to-end available. |
| Departments and positions | Create/update and active/inactive management are implemented. Physical deletion is avoided where it could break historical relationships. |
| Leave applications and approvals | Submission, eligibility/overlap checks, workflow transitions, assigned review, alternate reviewers, cancellation/resubmission, document handling, and audit events are implemented. Sensitive leave detail is hidden in the normal show/print workflow, as covered by a feature test. |
| Leave credits and requirements | Balances, ledger/accrual, imports, policy/document requirements, and related reports are implemented. The CSV authorization issue below bypasses the intended sensitive-detail boundary. |
| Attendance | GPS/geofence check-in/out, workplace assignment, schedules, exception records, and admin corrections are implemented. GPS input is client-supplied and is not strong anti-spoofing evidence. Exception files are stored privately, but no reviewer download workflow was found. |
| Reports | Paginated report screens and CSV exports exist. Export access and spreadsheet formula handling need remediation. |
| Office head availability and holidays | Reviewer availability/routing and holiday calendar management are represented in routes and application logic. |
| Users and permissions | Admin-managed users and four roles (`admin`, `office_head`, `mayor`, `employee`) are used with route middleware and policies. HRMO duties are represented by `admin`; there is no separate HRMO role. Confirm this matches the organization’s intended separation of duties. |
| Audit logs | Admin-only, read-oriented log screens and application audit events exist. Logs are still in the application database; there is no demonstrated immutable or off-host sink, and failed login attempts are not comprehensively recorded. |
| System settings and backups | Workweek/reviewer settings and database backup management are implemented. The backup service includes encryption, integrity checks, locking, protected recovery backups, and restore rollback logic. |
| Payroll/deductions | No end-to-end payroll or salary-deduction workflow was found. Existing project documentation treats payroll/deductions as outside the current system scope; do not add without an approved HR/business requirement. |

### Security and reliability findings

#### High

**H-1 — Mail credentials exposed in repository history**

- **Evidence:** The current non-placeholder `MAIL_USERNAME` and `MAIL_PASSWORD` values in the locally ignored [`.env.example`](./.env.example) were compared without printing them; exact matches exist in multiple commits in Git history. The file is ignored in the current checkout, but ignoring it now does not remove historical copies.
- **Impact:** If still valid, the account could be used for unauthorized mail sending and, depending on provider permissions, broader account access. Repository visibility and credential validity were not established.
- **Remediation:** Revoke/rotate the credentials immediately, inspect provider sign-in and sending logs, replace all sample copies with placeholders, and coordinate any history cleanup with repository owners. History rewriting alone is not a substitute for rotation.

**H-2 — Sensitive leave information exposed through CSV exports**

- **Evidence:** [the report routes](./routes/web.php) allow `admin`, `office_head`, and `mayor`; [ReportController](./app/Http/Controllers/ReportController.php) exposes the `applications` export and writes `policy_details.justifiable_reason` without a sensitive-leave check. Office Heads are limited to their department in the credit filter, but Mayor queries are not similarly narrowed. The report UI hides some links, which does not protect direct route access. Existing tests verify sensitive details are hidden on ordinary leave pages, but do not cover export-role access.
- **Impact:** A user with an otherwise valid lower-scope account can directly download sensitive reasons for leave applications, including sensitive categories such as VAWC. This bypasses the restriction enforced in the normal leave detail/print workflow.
- **Remediation:** Enforce report-type authorization in the controller/policy, not only in the view; apply the same record scope as the relevant workflow; omit or redact sensitive reasons and categories for unauthorized users. Add direct-URL tests for each role and sensitive category.

**H-3 — Database backups omit private files**

- **Evidence:** The backup service exports the database only. Private leave/attendance documents and other uploaded files are stored separately; project documentation notes that a separate file backup is required.
- **Impact:** Restoring a valid database backup without a matching file backup can leave employee or leave records with missing supporting documents. A correct SQL restore alone therefore does not recover the complete HRIS.
- **Remediation:** Define and implement a separately encrypted, integrity-checked file backup with aligned retention/snapshot identifiers, access controls, and a tested coordinated restore procedure. Document the present database-only recovery limitation until that exists.

#### Medium

**M-1 — Backup deletion lacks fresh password verification.** The admin-only delete action has a confirmation prompt and protects the latest verified and pre-restore safety backups, but does not request the administrator’s current password as restore does. Add reauthentication, preserve the current restore/lock protections, and test that a backup being restored cannot be deleted.

**M-2 — Backup deletion audit ordering can misstate outcomes.** The delete/prune audit event is recorded before filesystem removal. If removal fails or is partial, the audit record can describe deletion before the file is actually gone. Record requested/started and completed/failed outcomes distinctly, and test partial filesystem failures.

**M-3 — CSV formula injection.** CSV exports pass user-originated text (including names, remarks, and reasons) directly to `fputcsv`. Spreadsheet applications may interpret formula-leading cells as executable formulas when opened. Neutralize formula-leading values at export and add tests for common spreadsheet formula prefixes.

**M-4 — Production session cookie setting is unsafe if copied unchanged.** [`.env.example`](./.env.example) explicitly sets `SESSION_SECURE_COOKIE=false`. This is suitable only for local HTTP; if copied into an HTTPS production environment, the session cookie may lack the `Secure` attribute. Set it to true in production deployment configuration and verify cookie flags over HTTPS. The active local environment is not production.

**M-5 — Audit coverage and tamper resistance are incomplete.** Successful application actions are audited and logs are admin-readable, but failed login/security events are not comprehensively recorded and the database log is not immutable against database-level administrators or compromise. Add carefully scoped security-event logging and an off-host/append-only retention strategy appropriate to municipal policy.

**M-6 — Attendance location is a proximity signal, not proof of presence.** Coordinates and reported accuracy are supplied by the browser and checked for range/geofence, but the client can spoof them. Do not use GPS alone as strong evidence for disciplinary or payroll decisions; document this limitation and consider approved corroborating controls.

**M-7 — Private attendance exception files have no reviewer retrieval path.** Files are accepted and stored on the private disk, but no authorized download route or UI was found. Add policy-checked retrieval and audit logging, or remove the upload if the evidence cannot be used. Do not expose the private storage directory publicly.

#### Low / operational

- **Sidebar information architecture:** The current sidebar has static groups and whole-sidebar collapse rather than independently expandable groups. It does not fully implement the requested separate HR Operations, Leave Administration, System Administration, and My Account groupings. Improve with keyboard-accessible expandable groups, visible section boundaries, active states, and responsive scrolling while preserving the existing visual identity.
- **Backup history scaling:** Backup history is not paginated; performance may degrade as retained manifests accumulate. Paginate or cap the rendered history before the backup count becomes large.
- **CSS maintainability:** The shared stylesheet is large (about 12,500 lines / 283 KB) with layered overrides. The current build succeeds, but changes carry regression risk; consolidate incrementally with visual tests rather than a broad redesign.
- **Biometric import:** The service exists but is not exposed as a complete workflow. Either wire it through authorization, validation, review, and audit tests after approval, or correct documentation that implies it is currently usable.
- **Role model:** `admin` currently covers HRMO functions. This is not automatically a defect, but the municipality should confirm that a separate HRMO role or separation of duties is not required.

### Backup and restoration investigation

**Reported error:** “The MySQL dump client could not open a TCP/IP connection to 127.0.0.1:3306 … error 2004 … socket (10106).”

- The failure is **not reproducible in the current environment**. The configured database endpoint is reachable on `127.0.0.1:3306`; MariaDB is listening; the configured dump client and server are MariaDB 10.4.32; and PHP does not disable process execution.
- A manual backup of the currently configured HRIS database was created and independently verified successfully. The protected backup was kept.
- The isolated MariaDB integration test passed **1 test / 20 assertions**, exercising real dump/verification/restore behavior and rollback handling without restoring over the HRIS database.
- No matching `10106` diagnostic was found in the available Laravel logs. The exact historical trigger therefore cannot be proven from current evidence.
- Windows socket code `10106` is `WSAEPROVIDERFAILEDINIT`; it indicates a Winsock provider initialization failure, not simply that MariaDB is not listening. The backup service currently groups it with generic TCP connection errors, producing an overly broad diagnosis. Preserve and report the raw OS/client error and distinguish provider initialization from refused/unreachable connections; do not suppress the failure.
- Backup artifacts are encrypted, integrity-checked, stored privately, and protected by a service lock. Restore creates a pre-restore safety backup and has rollback handling. Failed command paths return failure rather than a success-shaped result.
- Laravel’s scheduler lists scheduled backup events, but no matching Windows Task Scheduler job was found in the accessible task list. Automatic execution on this host is **not verified**; the integration test’s scheduled-source invocation is not proof that Windows invokes Laravel’s scheduler.
- Backup deletion remains subject to M-1 and M-2. Database backups do not cover uploaded files (H-3).

### Database and performance

- All **37 migrations are applied**, with no pending migration reported. Core tables use foreign keys and business-key uniqueness for employee number, biometric ID, department/position relationships, attendance employee/date, and employee/leave-type credit rows.
- Aggregate checks found no duplicate groups for the selected user, employee, attendance, and leave-credit keys. This is not a full row-level data-quality audit; no personal values were emitted.
- Application queries predominantly use Eloquent/query-builder binding. Transactions and uniqueness constraints protect key leave-credit and attendance operations from common partial-write/duplicate cases.
- List views generally paginate; backup history is an exception. No production-sized dataset, query profiler, concurrency load, or N+1 benchmark was run, so performance conclusions are source-based rather than load-test results.
- Database credentials, live user access, and deployment network restrictions were not assessed by reading the active `.env` or inspecting a production host.

### UI/UX and responsive verification

- The public home and login pages were checked at CSS viewport widths 320, 360, 390, 430, 768, 1024, 1366, and 1920 pixels. No horizontal overflow was observed at those widths.
- Authenticated role pages and the full sidebar were not browser-tested at those widths. The sidebar grouping/collapse gaps above remain recommendations, not visually verified defects on every screen.
- Preserve the current HIRS branding, colors, typography, and existing confirmation patterns. A full redesign is not recommended before the security and recovery issues are resolved.

### Verification results

| Check | Result |
|---|---|
| Full Laravel test suite | **257 passed, 1 skipped, 3,031 assertions** |
| Real isolated MariaDB backup/restore integration | **1 passed, 20 assertions** |
| Manual backup of configured local HRIS database | Created and integrity verification succeeded; backup retained |
| Vite production build | Passed |
| Route registration | 125 routes loaded |
| Migrations | 37 ran, 0 pending |
| Public/login responsive check | No horizontal overflow at eight tested widths |
| Actual Windows scheduled execution | Not verified |
| Production HTTPS, mail delivery, authenticated full-page responsive testing, production load testing | Not verified |

### Prioritized remediation roadmap

1. **Immediate / High:** Rotate the mail credentials found in repository history; investigate provider activity. Correct the sensitive leave-export access control and add role/sensitivity regression tests.
2. **High:** Establish encrypted, integrity-verified file backup and coordinated database-plus-file restore testing. Until then, explicitly identify recovery as database-only.
3. **Medium:** Require current-password verification for backup deletion; make deletion audit outcomes accurate under partial failure; verify Windows scheduler installation and execution with a monitored scheduled run.
4. **Medium:** Set production session cookies Secure; neutralize CSV formula cells; add missing attendance-evidence retrieval with policy checks; improve failed-login/security-event audit coverage and log retention.
5. **Low / maintainability:** Improve sidebar grouping and authenticated responsive/accessibility coverage; paginate backup history; document or complete biometric import only if required.
6. **Ongoing:** Run query/load profiling against a representative non-production dataset, and add concurrency, authorization, privacy, restore, and deployment checks to release validation.

### Test plan for the remediation phase

- Authentication: login throttling, MFA/recovery, logout confirmation, session regeneration/invalidation, password reset, and secure cookie flags.
- Authorization: direct URL and object-scope checks for every role, especially leave reports, sensitive categories, documents, employee records, and backups.
- Employee/import: CRUD/archive, workbook staging and commit, malformed files, duplicate identifiers, and authorization.
- Leave: submission and approval transitions, alternate reviewers, credits/overlap, sensitive-detail redaction in every view/export, and document access.
- Attendance: geofence boundaries, invalid/spoofed coordinates, schedule/correction permissions, private evidence download, and audit events.
- Reports: role-specific data scope, formula-leading text, escaping/encoding, large exports, and pagination.
- Backup/restore: manual and actual scheduled execution, encryption, integrity/tampering, failure status/history, deletion reauthentication/protected backups, restore rollback, and coordinated private-file recovery.
- Audit logs: privileged changes, failed authentication/security events, retention, access restrictions, and off-host immutability.
- UI: authenticated pages for each role at the eight viewport widths, keyboard navigation, focus visibility, modal confirmation, and sidebar expand/collapse behavior.
- Database/performance: fresh migration in a disposable database, constraint checks, transactional/concurrent leave-credit operations, and representative query/load profiling.

**Approval gate:** This section is the audit report, not a remediation. No application behavior or active `.env` was changed. No employee, leave, or user business records were changed; the manual backup added a backup artifact and its corresponding audit event. The user should explicitly approve the remediation scope before code changes begin.

## Remediation progress — 2026-12-15

### Phase 1 — Credential security: complete

- Replaced the local sample’s mail credentials with placeholders, cleared the sample `APP_KEY`, replaced the database password and username with placeholders, and removed the `.env.example` ignore rule so the sanitized template is visible as a repository change. The active `.env` was not read, changed, or regenerated.
- Git-history comparison confirmed the previously present mail username and password values in multiple historical commits. Deleting the file in a later commit did not remove the earlier copies. A pattern scan found no other high-confidence cloud-token, common API-token, or private-key formats. Other credential-like matches were application validation/configuration or test fixtures; production service credentials are read from environment variables without hardcoded credential fallbacks.
- **Rotation instructions:** Revoke the exposed SMTP credential in the mail provider, review provider login/sending activity, and issue a new least-privilege app-specific credential. Put the replacement only in the deployment secret store/active `.env` (never the sample or Git), clear/rebuild Laravel’s config cache and restart long-running workers using the deployment procedure, then verify delivery and provider logs. Do not regenerate Laravel `APP_KEY` as part of SMTP rotation; existing encrypted backups and other encrypted data depend on it. If repository policy requires removing historical secret blobs, coordinate a history rewrite after rotation and notify users to refresh clones; history cleanup does not replace credential rotation.
- The SMTP credential has **not** been rotated because that requires mail-provider access. Historical copies remain in Git until any separately coordinated history rewrite. No secrets were printed during the scan or replacement.

### Phase 2 — Leave report authorization: complete

- The leave-credit CSV endpoint now requires the admin/HRMO role in route middleware and repeats the authorization check in `ReportController` before validating the report type or streaming output. General attendance, employee, and leave reports retain their existing authorized-role access.
- Regression coverage verifies that Admin/HRMO can still export the application history (including its permitted reason field) and that direct requests for sensitive application and balance exports return 403 for Office Head, Mayor, and employee roles. Office Head and Mayor generic report CSV requests remain successful.
- **Focused verification:** 3 `HrisWorkflowTest` cases passed (31 assertions); `EmployeeLifecycleTest` passed (37 assertions); after adding the employee-role direct-URL case, the targeted authorization test passed (10 assertions).
- **Files changed:** [ReportController.php](./app/Http/Controllers/ReportController.php), [web.php](./routes/web.php), and [HrisWorkflowTest.php](./tests/Feature/HrisWorkflowTest.php).

### Phase 3 — Encrypted database-and-file backups: implemented and verified

- New version-2 backups contain the gzip-compressed MySQL dump and a hash-verified ZIP inventory of private local storage plus public `profile-photos`. The ZIP remains inside the existing authenticated `CHRISBK1` encryption stream; backup metadata records bundle and file hashes, counts, and byte totals. A changed file inventory, unsafe path, symbolic link, unexpected archive entry, invalid hash, or incomplete archive stops creation/verification rather than marking it successful.
- Restore validates and stages every archived component before importing SQL, creates a pre-restore safety bundle, restores files only after SQL import succeeds, and attempts to roll back both file replacements and the database if a later restore step fails. Same-path files are replaced safely; unrelated current files are preserved. Version-1 encrypted database-only backups remain verifiable/restorable, are labeled in history, and produce an explicit restore warning that files were not included.
- Backup history now reports file coverage and integrity state. Manual/scheduled command output and success notifications describe the complete bundle. The README documents coverage, legacy behavior, restore protections, and the cross-resource consistency limitation.
- **Live repeat test:** two manual backups of the configured HRIS database were created and independently verified. Each included 17 files (1,461,477 uploaded-file bytes). The two verified backup artifacts were retained. No live database restore or reset was performed.
- **Isolated MariaDB integration:** 1 test / 34 assertions passed. It exercised the real MySQL clients against a newly created and dropped isolated database; manual and scheduled-source creation; encrypted integrity checking; rejection of a modified bundle; database rollback after invalid SQL; restoration of changed private and public files; and successful legacy version-1 restore while preserving existing files.
- **Focused file tests:** archive verification, path-traversal rejection, file recovery, and file rollback tests passed. Backup management tests also cover successful and partial deletion outcomes (16 tests / 90 assertions after the deletion audit changes).
- **Consistency limitation:** file inventory changes during archive creation are detected, but normal application database writes and filesystem changes are not protected by a single cross-resource lock. A database row and its corresponding upload can therefore be from slightly different instants during concurrent activity. Schedule backups during low-activity periods; stronger atomicity requires coordinated locking or application maintenance and remains a follow-up.

### Phase 4 — Windows backup reliability: current failure not reproducible

- `Test-NetConnection` to `127.0.0.1:3306` succeeded. The XAMPP `mysqldump.exe` and `mysql.exe` clients both report MariaDB 10.4.32, and two repeated live backups using the configured connection completed and verified successfully.
- Error `10106` is now handled distinctly as Windows `WSAEPROVIDERFAILEDINIT`, rather than being described as a generic MariaDB connection refusal. Error `2004` (socket creation) and `10060` (connection timeout) also have separate diagnostics; raw client detail remains available in the error/log. The Windows child-process environment explicitly supplies the required system and temporary-directory variables.
- The historical failure could not be reproduced and no matching diagnostic was found in the accessible application logs. Therefore the exact historical trigger is **not proven**; successful current connectivity does not establish what caused the earlier Winsock provider failure.
- **Automatic execution limitation:** Laravel lists the daily scheduled backup event, and the scheduled-source command passed in the isolated integration test. No Windows Task Scheduler task for this HRIS checkout was found. A similarly named task targets a different application; the HRIS scheduler state on this host is stale. OS-level automatic execution on this machine is **not verified**. Configure a Windows task running `php artisan schedule:run` each minute from the HRIS directory, as described in the README, before relying on scheduled backups.

### Phase 5 — Remaining scoped security hardening: complete

- Backup deletion now requires the signed-in administrator's current password in both the UI confirmation and backend validation. Existing operation locking, latest-verified-backup protection, and pre-restore safety-backup protection remain in force. Audit records distinguish deletion started, failed/partial, and completed; the completed event is written only after the artifacts are removed. Tests verify event ordering and simulate a partial deletion.
- Removed the explicit insecure `SESSION_SECURE_COOKIE=false` sample setting. The existing session configuration now uses its production-safe default (`APP_ENV=production` enables Secure) unless deployment explicitly overrides it.
- All report CSV rows now neutralize formula-leading text values, including employee text and sensitive leave-reason fields; numeric values remain numeric. Regression tests cover `=`, `+`, and `@` prefixes while preserving authorized leave exports.
- **Deferred Medium findings:** off-host/append-only audit retention and comprehensive failed-login/security-event logging need a municipal logging/retention destination. Attendance-exception evidence still lacks a policy-defined reviewer download workflow. These were not introduced as new functionality in this scoped remediation and remain risks to resolve separately.

### Phase 6 — Final verification

- `php artisan test --compact`: **264 passed, 1 skipped, 3,093 assertions**. The skipped case is the opt-in real-MySQL integration test, which was run separately with `HRIS_RUN_MYSQL_BACKUP_INTEGRATION_TESTS=1`: **1 passed, 34 assertions**.
- `npm run build`: passed. PHP syntax checks for changed controllers, services, and integration tests passed; `git diff --check` reported no whitespace errors (only existing Windows CRLF normalization warnings).
- The configured server and both XAMPP client binaries report MariaDB **10.4.32**. `Test-NetConnection 127.0.0.1:3306` succeeded, and the two live encrypted backups were independently verified.
- No active `.env` changes, database resets, employee deletions, or account deletions were made. Isolated integration databases and temporary file storage were cleaned up. The two verified manual backup artifacts and their normal audit records remain in protected backup storage.
