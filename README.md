# MedCalibrate API — Medical Device Calibration Management Platform (Backend)

Laravel 9 REST API for managing calibration requests, field work, calibration reports, technical review, final approval, and certificate issuance for medical devices. It is intended as the single backend for a React dashboard/customer portal and a Flutter field-engineer app.

- **API base URL:** `http://localhost:8000/api/v1`
- **Discovery endpoint:** `GET /` → JSON with `name`, `version`, `base_url`, `health`, `docs`
- **Full API contract:** [`docs/api-contract.md`](docs/api-contract.md) — endpoints, payloads, validation rules, error catalog, workflow rules, offline/idempotency behavior, seeded data, and contract boundaries
- **Auth:** Laravel Sanctum personal access tokens (`Authorization: Bearer <token>`)
- **Transport:** JSON (UTF-8); `multipart/form-data` only for equipment document upload
- **Timezone:** UTC everywhere; timestamps are serialized as ISO-8601 UTC

This README covers setup, configuration, demo accounts, testing, features, and known limitations. For request/response details always use `docs/api-contract.md`.

---

## 1. Stack

| Component | Version / choice |
|---|---|
| PHP | 8.0.30 (`C:\xampp\php\php.exe`) with `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `iconv`, `ctype`, `json`, `tokenizer`, `xml` |
| Framework | Laravel 9.52.24 |
| Auth | Laravel Sanctum 2.15.1 (personal access tokens, no expiry) |
| Database | MariaDB 10.4.32 via XAMPP (MySQL-compatible); automated tests also run on SQLite `:memory:` |
| Tests | PHPUnit 9.6.39 |
| PDF certificates | Built-in dependency-free writer (`app/Support/SimplePdf.php`), no external packages |

No extra Composer packages were added beyond the stock Laravel 9 + Sanctum dependencies (this environment could not install new packages). `vendor/` is already present in this workspace; if it is missing, run `composer install` with Composer available for PHP 8.0.

---

## 2. Setup (Windows / XAMPP, PowerShell)

Run all commands from the backend directory:

```powershell
cd C:\xampp\htdocs\medical-calibration-platform\backend
```

### 2.1 Start MariaDB and create the databases

Start MySQL in the XAMPP Control Panel (or `C:\xampp\mysql\bin\mysqld.exe`), then:

```powershell
& C:\xampp\mysql\bin\mysql.exe -uroot -e "CREATE DATABASE IF NOT EXISTS medical_calibration CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE DATABASE IF NOT EXISTS medical_calibration_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

`medical_calibration` is the app database; `medical_calibration_test` is only needed if you want to run the test suite against MySQL (the default suite uses in-memory SQLite).

### 2.2 Configure the environment

```powershell
Copy-Item .env.example .env
& C:\xampp\php\php.exe artisan key:generate
```

`.env.example` defaults (edit `.env` if your MariaDB credentials differ):

```ini
APP_NAME="MedCalibrate API"
APP_URL=http://localhost:8000
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=medical_calibration
DB_USERNAME=root
DB_PASSWORD=
CORS_ALLOWED_ORIGINS=*
```

Secrets and environment-specific values live only in `.env` (never committed); `.env.example` contains placeholders/defaults only. Certificates and uploaded equipment documents are stored on private disks under `storage/app/certificates` and `storage/app/equipment-documents` and are served only through authenticated, access-controlled controller endpoints — no `storage:link` is required.

### 2.3 Migrate and seed

```powershell
& C:\xampp\php\php.exe artisan migrate:fresh --seed --force
```

> On this XAMPP MariaDB setup, DDL (`migrate:fresh`) is slow — allow a couple of minutes. All seeded dates are relative to the day you seed, so re-run this command whenever you want a fresh, date-current demo dataset (it drops and recreates all tables).

### 2.4 Serve

```powershell
& C:\xampp\php\php.exe artisan serve --host=127.0.0.1 --port=8000
```

### 2.5 Verify

```powershell
Invoke-RestMethod http://localhost:8000/

$body = @{ email = 'admin@calibpro.test'; password = 'Password123!'; device_name = 'readme-check' } | ConvertTo-Json
$login = Invoke-RestMethod -Method Post -Uri http://localhost:8000/api/v1/auth/login -ContentType 'application/json' -Body $body
$headers = @{ Authorization = "Bearer $($login.data.token)" }
Invoke-RestMethod -Uri http://localhost:8000/api/v1/dashboard/admin -Headers $headers
```

---

## 3. Demo accounts

All seeded users share the password **`Password123!`**. These are fictional demo credentials for local use only.

| User ID | Role | Name | Email | Org / Branch |
|---|---|---|---|---|
| 1 | `admin` | Omar Hassan | `admin@calibpro.test` | AMCS (id 1) / — |
| 2 | `customer_service` | Mona Adel | `ops@calibpro.test` | AMCS (id 1) / — |
| 3 | `field_engineer` | Karim Mostafa | `engineer1@calibpro.test` | AMCS (id 1) / — |
| 4 | `field_engineer` | Youssef Tarek | `engineer2@calibpro.test` | AMCS (id 1) / — |
| 5 | `technical_reviewer` | Dr. Salma Nabil | `reviewer@calibpro.test` | AMCS (id 1) / — |
| 6 | `final_approver` | Tarek El-Sayed | `approver@calibpro.test` | AMCS (id 1) / — |
| 7 | `customer` | Dr. Hana Samir | `customer@cairo-med.test` | CMC (id 2) / CMC-MAIN (branch 1) |
| 8 | `customer` | Dina Farouk | `customer2@alex-lab.test` | ADL (id 3) / ADL-MAIN (branch 3) |

- **AMCS (id 1)** is the calibration company (`calibration_company`); its staff have `branch_id = null`.
- **CMC (id 2)** = Cairo Medical Center, branches CMC-MAIN (1) and CMC-NASR (2).
- **ADL (id 3)** = Alexandria Diagnostics Lab, branches ADL-MAIN (3) and ADL-BORG (4).

Changing a user's role or organization in the database changes what the API allows — authorization is always enforced server-side with policies, never trusted from the client.

### Seeded data at a glance

After `migrate:fresh --seed --force`: 3 organizations, 4 branches, 8 users, 9 equipment categories, 13 equipment items, 11 calibration requests (`CR-{year}-00001` … `CR-{year}-00011`), 7 reports, 7 report reviews, 2 certificates (`CERT-{year}-00001`, `CERT-{year}-00002`), 71 audit logs, 94 notifications, 0 equipment documents, 0 tokens.

Workflow coverage in the seed:

| Request | Status | Highlights |
|---|---|---|
| 1 | `NEW` | CMC ICU monitor, priority HIGH |
| 2 | `UNDER_REVIEW` | CMC Nasr syringe pump, acknowledged |
| 3 | `CANCELLED` | ADL ultrasound, cancelled by customer |
| 4 | `SCHEDULED` | ADL chemistry analyzer, unassigned |
| 5 | `SCHEDULED` | CMC ventilator, assigned to engineer 1 |
| 6 | `IN_PROGRESS` | ADL hematology analyzer, engineer 1, draft report 1 |
| 7 | `REPORT_SUBMITTED` | CMC infusion pump, engineer 2, report 2 (key `seed-infusion-pump-v1`) |
| 8 | `TECHNICAL_REVIEW` | CMC Nasr patient monitor, engineer 2, report 3 claimed by the reviewer |
| 9 | `TECHNICALLY_APPROVED` | ADL steam sterilizer, engineer 2, report 4 awaiting final approval |
| 10 | `CERTIFICATE_ISSUED` | CMC defibrillator + ECG cart, engineer 1, reports 5 & 6, certificates 1 & 2 |
| 11 | `RETURNED_FOR_CORRECTION` | ADL centrifuge, engineer 1, report 7 returned (overall `FAIL`), no new draft yet |

Quick things to try against the seeded data (details in `docs/api-contract.md` §9.4):

- `GET /api/v1/equipment?overdue=true` as staff → equipment IDs 2 and 10. Equipment 4 has a certificate but remains `out_of_service` (approval never changes operational status).
- `GET /api/v1/reports/pending-review` as `reviewer@calibpro.test` → reports 2 and 3; as `approver@calibpro.test` → report 4; as `admin@calibpro.test` → reports 2, 3, 4.
- `customer@cairo-med.test` (CMC) sees requests 1, 2, 5, 7, 8, 10, reports 2, 3, 5, 6, and certificates 1, 2. `customer2@alex-lab.test` (ADL) sees requests 3, 4, 6, 9, 11, report 4 only, and no certificates; cross-organization access returns `403`.
- `GET /api/v1/engineers` as `admin@calibpro.test` or `ops@calibpro.test` returns the two seeded engineers (3 Karim Mostafa, 4 Youssef Tarek, both active); other roles receive `403`.
- Replaying `POST /api/v1/reports/2/submit` as `engineer2@calibpro.test` with `{"idempotency_key":"seed-infusion-pump-v1"}` → `200` with `meta.idempotent_replay = true`.
- Report 7 (returned, no draft): submitting directly returns `409 REVISION_REQUIRED`; replaying `seed-centrifuge-v1` with no draft yet returns `200` replay; after saving a draft (`PUT /reports/7/draft`), that old key returns `409 IDEMPOTENCY_KEY_REUSED` and a new key is needed.

The demo dataset is fictional and created for development/demo purposes.

---

## 4. Running the tests

### Default: SQLite in-memory (fast, ~14 s here)

`phpunit.xml` sets `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:`, so the suite needs no database server and does not touch `medical_calibration`:

```powershell
& C:\xampp\php\php.exe vendor\phpunit\phpunit\phpunit --colors=never
```

### MySQL/MariaDB mode (uses `medical_calibration_test`)

Environment variables set in the process override `phpunit.xml`:

```powershell
$env:DB_CONNECTION = 'mysql'
$env:DB_DATABASE = 'medical_calibration_test'
& C:\xampp\php\php.exe vendor\phpunit\phpunit\phpunit --colors=never
Remove-Item Env:DB_CONNECTION, Env:DB_DATABASE
```

In this XAMPP environment the MySQL-mode suite takes about 2.5 minutes because of slow DDL; run it in the background or with a long timeout. Never point `DB_DATABASE` at `medical_calibration` for tests — the suite uses `RefreshDatabase` and wipes the database it connects to.

### Last verified results

| Check | Result |
|---|---|
| PHPUnit on SQLite `:memory:` | `OK (73 tests, 2018 assertions)` in 18.1 s |
| PHPUnit on MariaDB `medical_calibration_test` | `OK (73 tests, 2018 assertions)` in 1 min 44 s |
| End-to-end HTTP smoke run against `php artisan serve` (106 checks covering auth, RBAC, isolation, workflow, idempotency, certificates, notifications, audit, dashboards) | `PASSED: 106  FAILED: 0` |

Test suites live in `tests/Feature` (`AuthTest`, `AuthorizationTest`, `OrganizationIsolationTest`, `CalibrationRequestTest`, `CalibrationWorkflowTest`, `EquipmentTest`, `EngineerDirectoryTest`, `DashboardTest`, `NotificationTest`, `AuditLogTest`) and `tests/Unit`.

> The HTTP smoke run mutates the main database. Restore the pristine demo state afterwards with `php artisan migrate:fresh --seed --force` (or restore a backup of `medical_calibration`).

---

## 5. Features

### Authentication & authorization
- `POST /api/v1/auth/login` (email + password + optional `device_name`) returns a Sanctum Bearer token; `POST /auth/logout` deletes the current token; `GET /auth/me` returns the authenticated profile.
- Roles: `admin`, `customer_service`, `field_engineer`, `technical_reviewer`, `final_approver`, `customer`.
- All authorization is server-side: Laravel policies per resource plus role middleware for dashboards, the engineer task list, and audit logs. Deactivated users are blocked on login and on existing tokens (`403 ACCOUNT_DISABLED`).
- Organization/branch isolation: customers only see their organization's requests, reports, equipment, certificates, and appointments; staff access follows role policies; customer users cannot read drafts, returned reports, or internal data.
- Throttling: login `20/min` per `lower(email)|ip`; API `120/min` per authenticated user id (or IP).
- CORS for `api/*` driven by `CORS_ALLOWED_ORIGINS` (comma-separated origins or `*`), Bearer-token only (`supports_credentials = false`).

### Equipment & organizations
- Organizations, branches, equipment categories, and equipment CRUD (creates/updates; no deletes).
- Equipment list filters including `overdue` (`true`/`false`), operational status, organization, branch, category, and search; equipment detail, calibration history, and per-equipment documents.
- Equipment document upload (`pdf`, `jpg`, `jpeg`, `png`, `doc`, `docx`, max 5 MB / 5120 KB with extension + MIME checks), download, and delete on a private disk.
- Equipment `operational_status` is managed explicitly and is never changed automatically by approvals or certificates.

### Calibration requests
- Request creation with 1–50 equipment items (each becomes its own report when work is created), priority, and customer/branch validation; request list/show with scoping and filters.
- Workflow actions: `acknowledge`, `schedule` (creates a `SCHEDULED` appointment, cancelling a prior scheduled one on reschedule), `assign-engineer` (records assignment history), `cancel` (staff for `NEW`/`UNDER_REVIEW`/`SCHEDULED`, customers for own `NEW`/`UNDER_REVIEW`).
- Engineer directory: `GET /api/v1/engineers` (`admin`, `customer_service`) lists all users with role `field_engineer` for assignment screens, ordered by name then id, with `is_active` (e.g. `is_active=true` for assignable engineers) and `search` (name/email/phone) filters and standard pagination. Non-engineer users are never returned and other roles get `403`.
- Request status is always derived server-side; clients never send status values.

### Field engineer tasks & calibration reports
- Engineer task list/detail and `start` (moves request `SCHEDULED → IN_PROGRESS` and starts work; requires active assignment). Reassigned-away engineers keep read-only visibility, but only the active engineer can start work or author reports.
- One report per `(request, equipment)`; versioned reports: every draft save on a returned report creates a new version, and approved/submitted versions are preserved. Locked statuses return `409 REPORT_LOCKED` / `409 INVALID_STATE_TRANSITION` — approved reports can never be silently edited.
- Draft validation for summary, calibration date (not in the future), next due date (after the calibration date), overall result (`PASS`/`FAIL`/`INCONCLUSIVE`), at least one measurement (parameter name, measured value, optional unit, reference value, tolerance bounds, and remarks), optional standards used, and optional environmental conditions (temperature and humidity). Server derives `deviation` (`measured − reference`, rounded to 6 decimals) and `passed` from tolerance bounds (one-sided bounds supported).
- Offline-friendly sync: stable integer IDs, `updated_at` timestamps, `expected_updated_at` optimistic concurrency (`409 STALE_WRITE`), and idempotent submission via `idempotency_key`:
  - same key retried after success → `200` + `meta.idempotent_replay = true` (current report state, even after later review transitions or a return with no new draft);
  - same key reused with a new unsubmitted draft → `409 IDEMPOTENCY_KEY_REUSED`;
  - returned report submitted without saving a draft first → `409 REVISION_REQUIRED`;
  - incomplete report → `422 REPORT_INCOMPLETE`.

### Review, approval, certificates
- `POST /reports/{id}/start-review` (technical reviewer/admin, not the author) claims a `SUBMITTED` report → `UNDER_TECHNICAL_REVIEW`; starting again by the same reviewer is an idempotent `200` replay, by another reviewer `409 REVIEW_ALREADY_IN_PROGRESS`.
- `POST /reports/{id}/review` records `approve`/`return` with comments (`approve` → `TECHNICALLY_APPROVED`, `return` → `RETURNED_FOR_CORRECTION`). Review decisions are stored as review records (`stage`, `decision`, `reviewer`, `comments`, timestamps) and never overwritten.
- `POST /reports/{id}/final-approval` records `approve`/`return` with comments. Approval moves the report `TECHNICALLY_APPROVED → FINAL_APPROVED → CERTIFICATE_ISSUED` in a single DB transaction, creates the certificate record and PDF, and updates the equipment's `last_calibration_date` / `next_calibration_due_date` (never its operational status). Final approval is non-repeatable (`409 INVALID_STATE_TRANSITION`).
- Separation of duties: the author engineer can never review or approve their own report (`403 SELF_APPROVAL_FORBIDDEN`); the technical approver cannot also final-approve the same report (`403 SEPARATION_OF_DUTIES_VIOLATION`); a final return clears the technical approval.
- Multi-equipment requests: request status is derived from item report statuses after every workflow step (any returned → `RETURNED_FOR_CORRECTION`; all items reported and all reports technically approved or beyond → `TECHNICALLY_APPROVED`; any under technical review → `TECHNICAL_REVIEW`; otherwise `REPORT_SUBMITTED`), and becomes `CERTIFICATE_ISSUED` only when every item report is certified.
- Certificates: list/show/download (PDF). Downloads are access-controlled and regenerate the PDF if the stored file is missing.
- Pending-review queue: `GET /reports/pending-review` returns the technical queue, final queue, or both depending on role (`technical_reviewer` → technical, `final_approver` → final, `admin` → both).

### Dashboards, notifications, audit
- Role dashboards: `GET /dashboard/admin`, `GET /dashboard/customer` (organization-scoped), `GET /dashboard/engineer`.
- In-app notifications for workflow events, always scoped to the authenticated user: list (with `unread_count`), mark one read, mark all read.
- Audit log for every state-changing operation (admin-only `GET /audit-logs`, filterable) including actor, entity, before/after values, and request context.

### Platform behavior
- Consistent JSON envelopes for success and errors (`success`, `message`, `data`, `meta`; errors add `error.code` and `error.details`); all `/api/*` errors are JSON even without `Accept: application/json`.
- Form Requests for validation, API Resources for output, Policies for authorization, Services for workflow/transaction logic, DB transactions around multi-step writes (including row locks on report transitions), and centralized status constants.
- Pagination (`page`, `per_page`, default 15; 20 for notifications/audit logs; max 100), validated filters, fixed per-endpoint sorting, UTC calendar-date comparison for date filters.

---

## 6. Project structure (key paths)

| Path | Purpose |
|---|---|
| `routes/api.php` | All `/api/v1` routes |
| `routes/web.php` | `GET /` discovery document |
| `docs/api-contract.md` | Complete API contract |
| `app/Support/*` | Status/role constants and `SimplePdf` certificate writer |
| `app/Services/CalibrationRequestService.php` | Request creation, acknowledge, schedule, assign, cancel |
| `app/Services/CalibrationReportService.php` | Report drafting, submission/idempotency, review, final approval |
| `app/Services/WorkflowService.php` | Transition validation, request status derivation, audit helpers |
| `app/Services/CertificateService.php` | Certificate records, PDF generation, equipment calibration dates |
| `app/Services/DashboardService.php` | Role dashboard aggregates |
| `app/Policies/*` | Per-resource authorization and scoping |
| `app/Http/Controllers/Api/V1/*` | Thin controllers returning the standard envelope |
| `app/Http/Requests/*`, `app/Http/Resources/*` | Validation and response shaping |
| `database/migrations/*`, `database/seeders/DatabaseSeeder.php` | Schema and fictional demo dataset |
| `tests/Feature/*`, `tests/Unit/*` | Automated tests |

---

## 7. Known limitations and notes

**Scope / API surface**
- No user-management endpoints: no registration, password reset, or user create/update/delete. The only user listing is the read-only engineer directory `GET /api/v1/engineers` (`admin`/`customer_service` only, `field_engineer` users only, paginated like other lists; filterable only by `is_active` and `search`, not by organization, branch, or skill). Assigning an engineer requires the ID of an existing active `field_engineer` (from `GET /api/v1/engineers?is_active=true`, the seeded IDs, or database fixtures in development).
- Each user has exactly one role.
- No refresh-token flow and no token expiry (`sanctum.expiration = null`); logout deletes only the current token. A token cannot be individually revoked through an API other than logging out with it.
- No report deletion or reopen, no certificate revocation or re-issue (`REVOKED` status and revocation fields exist in the schema/resource only), and no delete endpoints for equipment, organizations, branches, or categories.
- No endpoint to list equipment documents across equipment; documents are listed per equipment (`GET /equipment/{id}/documents`).
- Appointments stay `SCHEDULED` after work starts; `COMPLETED` exists in the enum but nothing transitions to it.
- Technical pending-review queue intentionally includes `UNDER_TECHNICAL_REVIEW` items claimed by other reviewers; the claim is enforced only when calling `start-review`.
- No OpenAPI/Swagger file; `docs/api-contract.md` is the authoritative contract.
- Audit logs and notifications are append-only with no retention/archival endpoint. Notifications are in-app only (no email or push); clients poll `GET /notifications`.
- No queues or background workers are required (`QUEUE_CONNECTION=sync`); mail uses the `log` mailer.

**Files & PDFs**
- Uploaded equipment documents: PDF/JPG/JPEG/PNG/DOC/DOCX up to 5 MB, stored privately; there is no virus/content scanning.
- Certificate PDFs are generated with a minimal built-in writer using core Helvetica fonts and WinAnsi (Windows-1252) encoding. Text is transliterated to Windows-1252 and characters outside that set cannot be rendered (JSON responses remain full UTF-8). PDF layout is intentionally basic.
- The seeded dataset normally contains no equipment documents (0 rows); upload one via the API to try that flow.

**Environment / operations**
- PHP 8.0 (end-of-life) and Laravel 9 (end of security fixes) were chosen for compatibility with the available XAMPP PHP 8.0.30; plan an upgrade (PHP 8.2+/Laravel 10+) before production use.
- In this XAMPP setup, MySQL/MariaDB DDL is slow: `migrate:fresh` and the MySQL-mode test suite take minutes. The default SQLite test suite is fast (~14 s).
- `phpunit.xml` does not force environment variables, so process-level `DB_CONNECTION`/`DB_DATABASE` override it for MySQL-mode testing; make sure it points at `medical_calibration_test`, never the app database.
- Seeded data uses dates relative to the day you run the seeder; re-seed for fresh dates. Counts that depend on "today" (e.g. `due_within_30_days`, appointments) can change as days pass without reseeding.
- CORS is Bearer-token based with `supports_credentials = false` and `CORS_ALLOWED_ORIGINS=*` by default for local development; restrict the origin list in any shared environment. Serve the API over HTTPS in production so tokens are not sent in clear text.
- The demo accounts and seeded dataset are fictional; do not reuse the demo passwords in any real deployment.
