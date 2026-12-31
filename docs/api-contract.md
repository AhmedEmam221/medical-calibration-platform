# MedCalibrate API Contract (v1)

REST API for the Medical Device Calibration Management Platform. It is the single backend for the React dashboard/customer portal and the Flutter field-engineer app.

- **Base URL:** `http://localhost:8000/api/v1` (or `${APP_URL}/api/v1`)
- **Discovery document:** `GET /` (outside `/api/v1`; no authentication)
- **Auth:** Laravel Sanctum personal access tokens sent as `Authorization: Bearer <token>`
- **Transport:** JSON (UTF-8); `multipart/form-data` only for equipment document upload
- **Timestamps:** ISO-8601 UTC, e.g. `2026-12-29T22:40:09.000000Z`; date-only fields use `YYYY-MM-DD`
- **Server timezone:** UTC (`config/app.php`)

All behavior described here is implemented and covered by the automated feature tests (`tests/Feature`, 73 tests / 2,018 assertions on SQLite and MySQL) and a 106-check HTTP smoke run against a real `php artisan serve` process.

---

## 1. Conventions

### 1.1 Headers

Send on every request:

```http
Accept: application/json
Authorization: Bearer <token>          # all endpoints except POST /auth/login and GET /
Content-Type: application/json         # omit for GET/DELETE; use multipart/form-data for uploads
```

Errors from any `/api/*` path are always JSON, even if `Accept` is missing. The API is stateless: no cookies or CSRF token are required.

### 1.2 Success envelope

```json
{
  "success": true,
  "message": "Calibration report retrieved.",
  "data": { },
  "meta": { }
}
```

- `data` is an object, an array, or `null` (logout, document deletion).
- `meta` is present only when non-empty (pagination, extra flags such as `unread_count`, `stages`, `idempotent_replay`).
- Two endpoints return raw binary downloads instead of this envelope: `GET /certificates/{certificate}/download` and `GET /equipment-documents/{equipment_document}/download`.

### 1.3 Error envelope

```json
{
  "success": false,
  "message": "Human-readable explanation.",
  "error": {
    "code": "MACHINE_READABLE_CODE",
    "details": { }
  }
}
```

`error.details` is always an object (`{}` when there is nothing to add). For validation errors it maps field names to arrays of messages:

```json
{
  "success": false,
  "message": "The given data was invalid.",
  "error": {
    "code": "VALIDATION_ERROR",
    "details": {
      "branch_id": ["The selected branch does not belong to the selected organization."],
      "measurements.0.measured_value": ["The measurements.0.measured_value field is required."]
    }
  }
}
```

### 1.4 Pagination, filters, sorting

Paginated endpoints accept `page` and `per_page` and return:

```json
"meta": {
  "current_page": 1,
  "per_page": 15,
  "total": 11,
  "last_page": 1,
  "from": 1,
  "to": 11
}
```

- Default `per_page`: **15**, except `GET /notifications` and `GET /audit-logs`, which default to **20**.
- Maximum `per_page`: **100**. Values above 100 are clamped to 100; non-numeric or `< 1` values fall back to the endpoint default.
- `from` / `to` are `null` when the page is empty.
- Query filters are validated; an invalid filter value returns `422 VALIDATION_ERROR`.
- Sorting is fixed per endpoint and documented below.
- Boolean query filters accept `1`, `0`, `true`, `false` (`"true"` / `"false"` are normalized to `1` / `0` before validation).
- Date filters accept any value passing Laravel's `date` rule (a date or a full timestamp). Values are normalized with `Carbon::parse(...)->toDateString()` and compared as UTC calendar dates against `DATE` columns / `whereDate(...)`, so `2026-12-29T23:59:59Z` and `2026-12-29` are equivalent.

### 1.5 Enumerations

| Concept | Values |
|---|---|
| User role | `admin`, `customer_service`, `field_engineer`, `technical_reviewer`, `final_approver`, `customer` |
| Organization type | `calibration_company`, `customer` |
| Equipment operational status | `operational`, `maintenance`, `out_of_service`, `retired` |
| Request priority | `LOW`, `NORMAL`, `HIGH`, `URGENT` |
| Calibration request status | `NEW`, `UNDER_REVIEW`, `SCHEDULED`, `IN_PROGRESS`, `REPORT_SUBMITTED`, `TECHNICAL_REVIEW`, `TECHNICALLY_APPROVED`, `FINAL_APPROVED`, `CERTIFICATE_ISSUED`, `RETURNED_FOR_CORRECTION`, `CANCELLED` |
| Calibration report status | `DRAFT`, `SUBMITTED`, `UNDER_TECHNICAL_REVIEW`, `RETURNED_FOR_CORRECTION`, `TECHNICALLY_APPROVED`, `FINAL_APPROVED`, `CERTIFICATE_ISSUED` |
| Report overall result | `PASS`, `FAIL`, `INCONCLUSIVE` |
| Review stage (stored) | `TECHNICAL`, `FINAL` |
| Review decision (stored) | `PENDING`, `APPROVED`, `RETURNED` |
| Review action (request body) | `approve`, `return` |
| Equipment document type | `manual`, `certificate`, `calibration_report`, `other` |
| Certificate status | `ISSUED`, `REVOKED` (no revocation endpoint exists; `REVOKED` is reserved) |
| Appointment status | `SCHEDULED`, `COMPLETED`, `CANCELLED` |

Derived sets:

- **Staff roles:** `admin`, `customer_service`, `technical_reviewer`, `final_approver`.
- **Customer-visible report statuses:** `SUBMITTED`, `UNDER_TECHNICAL_REVIEW`, `TECHNICALLY_APPROVED`, `FINAL_APPROVED`, `CERTIFICATE_ISSUED` (never `DRAFT` or `RETURNED_FOR_CORRECTION`).
- **Editable report statuses:** `DRAFT`, `RETURNED_FOR_CORRECTION`.
- **Open request statuses** (`requests.open` in dashboards): `NEW`, `UNDER_REVIEW`, `SCHEDULED`, `IN_PROGRESS`, `REPORT_SUBMITTED`, `TECHNICAL_REVIEW`, `TECHNICALLY_APPROVED`, `RETURNED_FOR_CORRECTION`.

---

## 2. Authentication, authorization, throttling, CORS

### 2.1 Tokens

- `POST /api/v1/auth/login` verifies email/password and creates a Sanctum personal access token named by `device_name` (default `api-client`). Response: `data.user` (UserResource), `data.token`, `data.token_type = "Bearer"`.
- Tokens do **not** expire (`sanctum.expiration = null`). There is no refresh-token endpoint. Each login creates a new token; clients should store it securely and call `POST /auth/logout` to delete the current token.
- `POST /auth/logout` deletes only the token used for the request. `data` is `null`.
- Every protected route uses `auth:sanctum` followed by the `active` middleware. A deactivated user is rejected with `403 ACCOUNT_DISABLED` both at login and on subsequent requests with an existing token.
- Missing, malformed, revoked, or expired token → `401 UNAUTHENTICATED`.

### 2.2 Server-side authorization

Every controller authorizes through a policy (plus `role:` middleware on dashboards and audit logs). The frontend role is never trusted.

- **Staff** (`admin`, `customer_service`, `technical_reviewer`, `final_approver`) can read all organizations, branches, categories, equipment, requests, reports, certificates, dashboards allowed to their role, and their own notifications.
- **Customers** are scoped to `organizationIds()`: their primary `organization_id` plus any organizations linked through `organization_user`. They only see their organizations' branches, equipment, requests, customer-visible reports, certificates, and related notifications. A customer requesting another organization's resource gets `403 FORBIDDEN`.
- **Field engineers** are scoped to requests they have been assigned to, **including historical (inactive) assignments**, for read access. They see equipment and branches referenced by those requests, and certificates for those requests. Operational writes (`POST /engineer/tasks/{id}/start`, `POST /calibration-requests/{id}/reports`) require an **active** assignment (`is_active = true`). After reassignment, the previous engineer keeps read-only visibility but cannot start or create reports.
- `admin` bypasses assignment/organization ownership for operational writes (admin can start any task and create reports on any request; the admin becomes the report author).

### 2.3 Role capability summary

| Capability | Allowed roles |
|---|---|
| Organizations list/show | `admin`, `customer_service`, `technical_reviewer`, `final_approver`, `customer` (own organizations only); `field_engineer` → 403 |
| Create/update organization, branch, equipment category, equipment | `admin`, `customer_service` |
| Read branches, categories, equipment, certificates | All authenticated, scoped as in §2.2 |
| Upload equipment document | `admin`, `customer_service`, or `field_engineer` assigned to the equipment |
| Delete equipment document | `admin`, `customer_service` |
| Create calibration request | `admin`, `customer_service`, `customer` (own organization only) |
| Acknowledge / schedule / assign engineer | `admin`, `customer_service` |
| List engineers (`GET /engineers`) | `admin`, `customer_service` |
| Cancel request | `admin`, `customer_service` (from `NEW`/`UNDER_REVIEW`/`SCHEDULED`); `customer` (own organization, from `NEW`/`UNDER_REVIEW`) |
| Engineer task list/detail/start | `field_engineer` (own assignments; start requires active assignment), `admin` |
| Create report | `admin` or actively assigned `field_engineer` |
| Edit draft / submit report | The author engineer only (even an admin cannot edit or submit someone else's report) |
| Start / decide technical review | `technical_reviewer`, `admin`; never the report author |
| Final approval | `final_approver`, `admin`; never the report author and never the person who technically approved it |
| Pending-review queue | `technical_reviewer`, `final_approver`, `admin` |
| Notifications | Any authenticated user, own notifications only |
| Audit logs | `admin` |
| Dashboards | `GET /dashboard/admin` → `admin`; `GET /dashboard/customer` → `customer`; `GET /dashboard/engineer` → `field_engineer` |

Policy/role-middleware denials return `403 FORBIDDEN`. Domain separation-of-duties violations return `403 SELF_APPROVAL_FORBIDDEN` or `403 SEPARATION_OF_DUTIES_VIOLATION`.

### 2.4 Rate limits

| Limiter | Scope | Limit | Key |
|---|---|---|---|
| `login` | `POST /api/v1/auth/login` | 20 requests/minute | `lower(email)|ip` |
| `api` | All `/api/*` routes | 120 requests/minute | Authenticated user ID, otherwise client IP |

Exceeding either returns `429 TOO_MANY_REQUESTS` in the standard error envelope, with rate-limit headers such as `Retry-After`, `X-RateLimit-Limit`, `X-RateLimit-Remaining`, and `X-RateLimit-Reset` when provided by Laravel.

### 2.5 CORS

`config/cors.php`:

- Paths: `api/*`, `sanctum/csrf-cookie`
- Methods: `GET`, `POST`, `PUT`, `PATCH`, `DELETE`, `OPTIONS`
- Origins: `CORS_ALLOWED_ORIGINS` env value; `*` means any origin (local default). Otherwise a comma-separated allow-list.
- Allowed request headers: `*`
- Exposed response headers: `Content-Disposition`
- `supports_credentials = false` — use Bearer tokens, not cookies. `EnsureFrontendRequestsAreStateful` is disabled in `app/Http/Kernel.php`, so Sanctum cookies/CSRF are not used by this API.

---

## 3. Error catalog

| HTTP | `error.code` | When | `details` |
|---|---|---|---|
| 400 | `BAD_REQUEST` | Generic bad request | `{}` |
| 401 | `UNAUTHENTICATED` | Missing/invalid/revoked token | `{}` |
| 401 | `INVALID_CREDENTIALS` | Login email/password mismatch | `{}` |
| 403 | `ACCOUNT_DISABLED` | Inactive user at login or on an authenticated request | `{}` |
| 403 | `FORBIDDEN` | Policy or role denial | `{}`; dashboard role middleware adds `{ "required_roles": [...], "your_role": "..." }` |
| 403 | `SELF_APPROVAL_FORBIDDEN` | Author tries to start review, review, or final-approve own report | `{}` |
| 403 | `SEPARATION_OF_DUTIES_VIOLATION` | Technical approver tries to final-approve the same report | `{}` |
| 404 | `NOT_FOUND` | Unknown route or missing route-bound model; missing equipment document file | `{}` |
| 405 | `METHOD_NOT_ALLOWED` | Wrong HTTP verb for an existing path | `{}` |
| 409 | `INVALID_STATE_TRANSITION` | Action not allowed from the current status | See below |
| 409 | `ENGINEER_ALREADY_ASSIGNED` | Same engineer already active on the request | `{ "assignment_id": 1, "engineer_id": 4 }` |
| 409 | `REPORT_ALREADY_EXISTS` | A report already exists for `(calibration_request_id, equipment_id)` | `{ "calibration_request_id": 6, "equipment_id": 9 }` |
| 409 | `REPORT_LOCKED` | Draft edit attempted when report is not `DRAFT`/`RETURNED_FOR_CORRECTION` | `{ "entity": "calibration_report", "current_status": "SUBMITTED", "allowed_current_statuses": ["DRAFT", "RETURNED_FOR_CORRECTION"] }` |
| 409 | `REVISION_REQUIRED` | Submit on a returned report that has no unsubmitted draft version | `{ "entity": "calibration_report", "current_status": "RETURNED_FOR_CORRECTION", "updated_at": "..." }` |
| 409 | `IDEMPOTENCY_KEY_REUSED` | Same key reused for a new submission cycle (a newer draft exists) | `{ "entity": "calibration_report", "report_id": 1, "current_status": "...", "updated_at": "..." }` |
| 409 | `REVIEW_ALREADY_IN_PROGRESS` | Another reviewer has an active claim on the report | `{ "reviewer_id": 5 }` (`null` if no pending row found) |
| 409 | `REVIEW_NOT_STARTED` | `review` called while report is `UNDER_TECHNICAL_REVIEW` but no pending technical review exists | `{}` |
| 409 | `STALE_WRITE` | `expected_updated_at` does not equal the current report `updated_at` | See below |
| 409 | `CONFLICT` | Generic 409 fallback | `{}` |
| 422 | `VALIDATION_ERROR` | Laravel validation failure (body or query) | `{ "field": ["message", ...] }` |
| 422 | `REPORT_INCOMPLETE` | Submit when current version has no measurements or missing required header fields | `{}` |
| 422 | `FILE_UPLOAD_FAILED` | Storage failed while saving an uploaded document | `{}` |
| 422 | `UNPROCESSABLE_ENTITY` | Generic 422 fallback | `{}` |
| 429 | `TOO_MANY_REQUESTS` | Login or API rate limit exceeded | `{}` |
| 500 | `SERVER_ERROR` | Unhandled exception; when `APP_DEBUG=true` `details` is `{ "exception": "...", "file": "File.php:123" }`, otherwise `{}` | |
| other 4xx | `HTTP_ERROR` | Any other HTTP exception status not mapped above | `{}` |

`STALE_WRITE` details:

```json
{
  "entity": "calibration_report",
  "report_id": 1,
  "current_status": "DRAFT",
  "current_updated_at": "2026-12-29T22:40:09.000000Z",
  "expected_updated_at": "2026-12-29T22:39:00.000000Z"
}
```

`INVALID_STATE_TRANSITION` details vary by action:

| Action | Details |
|---|---|
| Acknowledge / schedule / cancel / start work / generic workflow | `{ "entity": "calibration_request" or "calibration_report", "current_status": "...", "target_status": "...", "allowed_transitions": [...] }` |
| Assign engineer (request not `SCHEDULED`) | `{ "entity": "calibration_request", "current_status": "...", "allowed_current_statuses": ["SCHEDULED"] }` |
| Create report (request not in an allowed status) | `{ "entity": "calibration_request", "current_status": "...", "allowed_current_statuses": ["IN_PROGRESS", "REPORT_SUBMITTED", "TECHNICAL_REVIEW", "TECHNICALLY_APPROVED", "RETURNED_FOR_CORRECTION"] }` |
| Submit report (report not editable) | `{ "entity": "calibration_report", "current_status": "...", "target_status": "SUBMITTED", "allowed_transitions": [...], "updated_at": "..." }` |
| Start review (report not `SUBMITTED`) | `{ "entity": "calibration_report", "current_status": "...", "target_status": "UNDER_TECHNICAL_REVIEW", "allowed_transitions": [...] }` |
| Review decision (report not `UNDER_TECHNICAL_REVIEW`) | `{ "entity": "calibration_report", "current_status": "...", "allowed_transitions": [...] }` |
| Final approval (report not `TECHNICALLY_APPROVED` or technical approver missing) | `{ "entity": "calibration_report", "current_status": "...", "allowed_transitions": [...] }` |

---

## 4. Resource schemas

Nested helper shapes used across resources:

```json
// userSummary
{ "id": 1, "name": "Omar Hassan", "email": "admin@calibpro.test", "role": "admin", "phone": "+20 100 000 0101" }

// organizationSummary
{ "id": 1, "name": "Apex Medical Calibration Services", "type": "calibration_company", "code": "AMCS" }

// branchSummary
{ "id": 1, "name": "Main Hospital", "code": "CMC-MAIN", "city": "Cairo" }

// equipmentSummary
{
  "id": 1, "organization_id": 2, "branch_id": 1, "category_id": 1,
  "name": "ICU Bedside Monitor 01", "manufacturer": "Philips", "model": "IntelliVue MX450",
  "serial_number": "CMC-PM-0001", "asset_tag": "CMC-AST-0001",
  "calibration_interval_months": 12,
  "last_calibration_date": "2026-01-14", "next_calibration_due_date": "2027-01-10",
  "equipment_operational_status": "operational"
}
```

All `*_at` fields are ISO-8601 UTC strings or `null`. All `*_date` fields are `YYYY-MM-DD` strings or `null`.

### 4.1 UserResource

`id`, `name`, `email`, `role`, `role_label`, `phone`, `job_title`, `is_active` (bool), `organization_id`, `branch_id`, `organization` (`{id,name,type,code}` or null), `branch` (`{id,name}` or null), `organization_ids` (int[]), `created_at`, `updated_at`.

`role_label` values: `Administrator`, `Customer Service / Operations`, `Field Engineer`, `Technical Reviewer`, `Final Approver`, `Customer`.

### 4.2 OrganizationResource

`id`, `name`, `type`, `code`, `email`, `phone`, `address`, `city`, `country`, `contact_person`, `is_active`, `branches_count`, `equipment_count`, `branches` (array of BranchResource, **only on `GET /organizations/{id}`**; omitted otherwise), `created_at`, `updated_at`.

### 4.3 BranchResource

`id`, `organization_id`, `organization` (`{id,name,type}` or null), `name`, `code`, `address`, `city`, `phone`, `contact_person`, `is_active`, `equipment_count`, `created_at`, `updated_at`.

### 4.4 EquipmentCategoryResource

`id`, `name`, `description`, `equipment_count`, `created_at`, `updated_at`.

### 4.5 EquipmentResource

`id`, `organization_id`, `branch_id`, `category_id`,
`organization` (`{id,name,type}` or null), `branch` (`{id,name,code,city}` or null), `category` (`{id,name}` or null),
`name`, `manufacturer`, `model`, `serial_number`, `asset_tag`, `calibration_interval_months`,
`last_calibration_date`, `next_calibration_due_date`, `equipment_operational_status`, `notes`,
`is_calibration_overdue` (bool; `true` when due date is before today and status is not `retired`),
`days_until_due` (int or null; negative when past due; calculated for retired equipment too),
`documents_count`, `documents` (array of EquipmentDocumentResource, **only on `GET /equipment/{id}`**; omitted otherwise),
`created_at`, `updated_at`.

### 4.6 EquipmentDocumentResource

`id`, `equipment_id`, `title`, `document_type`, `original_name`, `mime_type`, `file_size` (int, bytes), `uploaded_by` (userSummary or null), `download_url` (`/api/v1/equipment-documents/{id}/download`), `created_at`, `updated_at`.

### 4.7 CalibrationRequestResource

`id`, `request_number` (`CR-YYYY-NNNNN`),
`organization_id`, `organization` (organizationSummary or null),
`branch_id`, `branch` (`{id,name,code,city,address,phone}` or null),
`requested_by` (userSummary or null), `description`, `priority`, `status`,
`scheduled_date`, `appointment` (`{id,scheduled_date,start_time,end_time,location,status,notes}` or null — most recent appointment regardless of status),
`active_assignment` (`{id,engineer: userSummary,assigned_at,notes}` or null),
`acknowledged_at`, `acknowledged_by` (userSummary or null),
`work_started_at`, `cancellation_reason`, `cancelled_at`, `cancelled_by` (userSummary or null),
`items_count`, `items` (array):
```json
{
  "id": 1,
  "equipment_id": 1,
  "notes": null,
  "equipment": { "...equipmentSummary": true, "notes": "ICU bed 1 shared monitor..." }
}
```
`reports` (array of report summaries, newest not guaranteed; ordered as stored):
```json
{
  "id": 2, "equipment_id": 2, "engineer_id": 4, "status": "SUBMITTED",
  "overall_result": "PASS", "calibration_date": "2026-12-27", "next_due_date": "2027-12-27",
  "current_version_number": 1,
  "certificate": null,
  "updated_at": "2026-12-27T10:15:00.000000Z"
}
```
`certificates` (array of `{id, certificate_number, status, issued_at, equipment_id}`), `created_at`, `updated_at`.

Important customer filtering: for a customer caller, `reports` omits reports whose status is not customer-visible (`DRAFT`, `RETURNED_FOR_CORRECTION`); `items_count` and `items` are unchanged. `certificates` only contains issued certificates attached to the request.

### 4.8 CalibrationReportResource

`id`, `calibration_request_id`,
`request` (`{id, request_number, status, organization_id, branch_id, organization: organizationSummary, branch: branchSummary}` or null),
`equipment_id`, `equipment` (equipmentSummary or null),
`engineer_id`, `engineer` (userSummary or null),
`status`, `overall_result`, `calibration_date`, `next_due_date`,
`current_version_id`, `current_version` (CalibrationReportVersionResource or null),
`versions` (all CalibrationReportVersionResource, ordered by `version_number` ascending),
`submission_count` (int), `submitted_at` (set on every successful submission by current code, so it matches `last_submitted_at`; each version row keeps its own original `submitted_at`), `last_submitted_at` (latest submission),
`technically_approved_at`, `technically_approved_by` (userSummary or null),
`final_approved_at`, `final_approved_by` (userSummary or null),
`certificate` (CertificateRecordResource or null),
`reviews` (ReportReviewResource array, ordered by `id` ascending),
`permissions`, `created_at`, `updated_at`.

`permissions` is computed for the requesting user:

```json
{
  "can_edit": true,
  "can_submit": true,
  "can_start_review": false,
  "can_review": false,
  "can_final_approve": false
}
```

- `can_edit`: caller is the report author **and** status is `DRAFT` or `RETURNED_FOR_CORRECTION`.
- `can_submit`: `can_edit` and the current version exists and is not submitted.
- `can_start_review`: caller is not the author, has role `technical_reviewer` or `admin`, and status is `SUBMITTED`.
- `can_review`: caller is not the author, has role `technical_reviewer` or `admin`, and status is `UNDER_TECHNICAL_REVIEW`.
- `can_final_approve`: caller is not the author, has role `final_approver` or `admin`, status is `TECHNICALLY_APPROVED`, and `technically_approved_by_id != caller.id`.

These flags are advisory; the backend re-checks every action.

### 4.9 CalibrationReportVersionResource

`id`, `calibration_report_id`, `version_number`, `is_submitted` (bool), `submitted_at`, `created_by` (userSummary or null),
`calibration_date`, `next_due_date`, `overall_result`, `summary`,
`environmental_conditions` (`{temperature_c, humidity_percent}` or null),
`standards_used` (array of `{name, certificate_number?, valid_until?}` or null),
`measurements` (CalibrationMeasurementResource array ordered by `sequence`, `id`),
`created_at`, `updated_at`.

### 4.10 CalibrationMeasurementResource

`id`, `parameter_name`, `unit`, `reference_value` (float or null), `measured_value` (float), `tolerance_min` (float or null), `tolerance_max` (float or null), `deviation` (float or null), `passed` (bool or null), `remarks`, `sequence` (0-based int).

### 4.11 ReportReviewResource

`id`, `calibration_report_id`, `calibration_report_version_id`, `stage` (`TECHNICAL`/`FINAL`), `decision` (`PENDING`/`APPROVED`/`RETURNED`), `comments`, `reviewer` (userSummary or null), `started_at`, `decided_at`, `created_at`, `updated_at`.

### 4.12 CertificateRecordResource

`id`, `certificate_number` (`CERT-YYYY-NNNNN`), `verification_code` (`XXXX-XXXX-XXXX`, uppercase alphanumeric), `status`,
`issued_at`, `calibration_report_id`, `calibration_request_id`,
`request` (`{id, request_number, status}` or null),
`equipment` (equipmentSummary or null),
`organization` (`{id, name}` or null),
`issued_by` (userSummary or null),
`revoked_at`, `revocation_reason`,
`download_url` (`/api/v1/certificates/{id}/download`),
`created_at`, `updated_at`.

### 4.13 NotificationResource

`id`, `type`, `title`, `body`, `data` (object or null), `read_at`, `is_read` (bool), `created_at`, `updated_at`.

### 4.14 AuditLogResource

`id`, `action`, `description`, `user` (userSummary or null), `auditable_type` (short class name such as `CalibrationReport`, or null), `auditable_id`, `old_values` (object or null), `new_values` (object or null), `ip_address`, `user_agent`, `created_at`.

---

## 5. Endpoint reference

All paths below are relative to `/api/v1`. Unless stated otherwise, authentication and the `active` middleware are required.

### 5.1 Discovery (outside `/api/v1`)

#### `GET /`

No auth. Returns:

```json
{
  "name": "MedCalibrate API",
  "api": "REST API",
  "version": "v1",
  "base_url": "http://localhost:8000/api/v1",
  "health": "http://localhost:8000/api/v1/auth/me",
  "docs": "See docs/api-contract.md in the backend repository."
}
```

`health` points at `GET /auth/me`; it returns 401 without a token and 200 with one.

### 5.2 Authentication

#### `POST /auth/login`

Public (still subject to global api throttle + login throttle). Creates a token and writes audit event `auth.login`.

Body:

| Field | Rules |
|---|---|
| `email` | required, email, max 255 |
| `password` | required, string, max 255 |
| `device_name` | sometimes, nullable, string, max 100 (default `api-client`) |

Success `200`:

```json
{
  "success": true,
  "message": "Authenticated successfully.",
  "data": {
    "user": { "...UserResource": true },
    "token": "1|plain-text-sanctum-token",
    "token_type": "Bearer"
  }
}
```

Errors: `401 INVALID_CREDENTIALS`, `403 ACCOUNT_DISABLED`, `422 VALIDATION_ERROR`, `429 TOO_MANY_REQUESTS`.

#### `POST /auth/logout`

Deletes the current access token. Success `200`, `data: null`, message `Signed out successfully.` No request body.

#### `GET /auth/me`

Success `200`, `data` = UserResource for the authenticated user, including loaded organization and branch.

### 5.3 Dashboards

Role-restricted by `role:` middleware; wrong role returns `403 FORBIDDEN` with `details.required_roles` and `details.your_role`. No query parameters.

#### `GET /dashboard/admin` — role `admin`

```json
{
  "requests": {
    "total": 11, "open": 9,
    "by_status": { "NEW": 1, "UNDER_REVIEW": 1, "SCHEDULED": 2, "IN_PROGRESS": 1, "REPORT_SUBMITTED": 1, "TECHNICAL_REVIEW": 1, "TECHNICALLY_APPROVED": 1, "FINAL_APPROVED": 0, "CERTIFICATE_ISSUED": 1, "RETURNED_FOR_CORRECTION": 1, "CANCELLED": 1 },
    "unassigned_scheduled": 1
  },
  "reports": {
    "awaiting_technical_review": 1, "under_technical_review": 1,
    "awaiting_final_approval": 1, "returned_for_correction": 1
  },
  "equipment": {
    "total": 13,
    "by_status": { "operational": 9, "maintenance": 2, "out_of_service": 1, "retired": 1 },
    "overdue_calibration": 2, "due_within_30_days": 3
  },
  "certificates": { "total": 2, "issued": 2 },
  "organizations": { "total": 3, "customers": 2 },
  "engineers": { "active": 2 },
  "recent_requests": [ "CalibrationRequestResource[] — latest 5 by id desc" ],
  "upcoming_calibrations": [ "EquipmentResource[] — due within 30 days inclusive, non-retired, due date asc, limit 10" ]
}
```

Numbers above are the clean seeded state on a seeding date of 2026-12-30 (some depend on the date, e.g. due-within-30-days). `requests.open` sums the eight open statuses listed in §1.5.

#### `GET /dashboard/customer` — role `customer`

Scoped to `organizationIds()`.

```json
{
  "requests": { "total": 6, "open": 5, "by_status": { "...all 11 statuses...": 0 } },
  "equipment": { "total": 7, "by_status": { "...all 4 statuses...": 0 }, "overdue_calibration": 1, "due_within_30_days": 1 },
  "certificates": { "total": 2, "issued": 2 },
  "recent_requests": [ "CalibrationRequestResource[] — latest 5 by id desc, customer-filtered reports" ],
  "recent_certificates": [ "CertificateRecordResource[] — issued_at desc, limit 5" ],
  "upcoming_appointments": [
    {
      "id": 2, "calibration_request_id": 5, "request_number": "CR-2026-00005",
      "scheduled_date": "2027-01-02", "start_time": "10:00", "end_time": "12:00",
      "location": "ICU, Bed 4",
      "branch": { "id": 1, "name": "Main Hospital" }
    }
  ],
  "upcoming_calibrations": [ "EquipmentResource[] — own organization, due within 30 days inclusive, non-retired, due asc, limit 10" ]
}
```

`upcoming_appointments` contains only `SCHEDULED` appointments with `scheduled_date >= today` belonging to requests in the customer's organizations, ordered by date then start time, limit 5. Counts above are the clean seeded state for customer 1 (Cairo Medical Center): 1 overdue device (equipment 2) and 1 due within 30 days (equipment 1), because the seeded certificates already refreshed the calibration dates of equipment 4 and 5. Customer 2 (Alexandria Diagnostics Lab) has different counts.

#### `GET /dashboard/engineer` — role `field_engineer`

Scoped to the authenticated engineer.

```json
{
  "tasks": {
    "total": 4, "active": 3, "completed": 1,
    "by_status": { "...all 11 request statuses...": 0 }
  },
  "reports": {
    "total": 4, "drafts": 2,
    "by_status": { "...all 7 report statuses...": 0 }
  },
  "scheduled_visits": [ "CalibrationRequestResource[] — active assignment, status SCHEDULED, scheduled_date asc, limit 5" ],
  "active_tasks": [ "CalibrationRequestResource[] — active assignment, active statuses, id desc, limit 10" ],
  "editable_reports": [ "CalibrationReportResource[] — own reports in DRAFT/RETURNED_FOR_CORRECTION, updated_at desc, limit 10" ]
}
```

- `tasks.total` counts all requests the engineer was ever assigned to (active or historical).
- `tasks.active` sums `SCHEDULED`, `IN_PROGRESS`, `REPORT_SUBMITTED`, `TECHNICAL_REVIEW`, `TECHNICALLY_APPROVED`, `RETURNED_FOR_CORRECTION`.
- `tasks.completed` = `CERTIFICATE_ISSUED` count.
- `reports.drafts` = `DRAFT` + `RETURNED_FOR_CORRECTION`.
- Seeded numbers shown are for engineer 1 (`engineer1@calibpro.test`) on 2026-12-30.

### 5.4 Organizations

#### `GET /organizations`

Roles: `admin`, `customer_service`, `technical_reviewer`, `final_approver`, `customer` (own organizations only). `field_engineer` → 403.

Query filters: `type` (organization type), `is_active` (boolean), `search` (matches `name`, `code`, `city`; max 100), `page`, `per_page`.

Success `200`: paginated `OrganizationResource[]`, ordered by `name` asc. `branches` is omitted in the list.

#### `POST /organizations`

Roles: `admin`, `customer_service`.

Body:

| Field | Rules |
|---|---|
| `name` | required, string, max 255 |
| `type` | required, `calibration_company` or `customer` |
| `code` | sometimes, nullable, string, max 32, alpha_dash, globally unique |
| `email` | sometimes, nullable, email, max 255 |
| `phone` | sometimes, nullable, string, max 32 |
| `address` | sometimes, nullable, string, max 500 |
| `city` | sometimes, nullable, string, max 100 |
| `country` | sometimes, nullable, string, max 100 |
| `contact_person` | sometimes, nullable, string, max 255 |
| `is_active` | sometimes, boolean (DB default `true`) |

Success `201`: `OrganizationResource` (`branches` omitted). Audit: `organization.created`.

#### `GET /organizations/{organization}`

Allowed roles/scoping as list. `branches` included as `BranchResource[]` with `equipment_count`, ordered by `name` asc.

Errors: `403 FORBIDDEN` (engineer, or customer for another organization), `404 NOT_FOUND`.

#### `PUT|PATCH /organizations/{organization}`

Roles: `admin`, `customer_service`. All body fields are `sometimes`; when present, `name` is required, other fields nullable. `code` unique ignoring this organization. **`type` is immutable:** it is not part of the update request and is ignored if sent.

Success `200`: updated `OrganizationResource` (`branches` omitted). Audit: `organization.updated` only when something changed.

### 5.5 Branches

#### `GET /branches`

All authenticated roles, scoped:

- Staff: all branches.
- Customer: branches in own `organizationIds()`.
- Field engineer: branches referenced by requests they were assigned to (any assignment), or by equipment that appears on such requests.

Query: `organization_id` (int), `is_active` (boolean), `search` (`name`, `code`, `city`; max 100), `page`, `per_page`.

Success `200`: paginated `BranchResource[]`, ordered by `name` asc.

#### `POST /branches`

Roles: `admin`, `customer_service`.

| Field | Rules |
|---|---|
| `organization_id` | required, integer, exists in `organizations` |
| `name` | required, string, max 255 |
| `code` | sometimes, nullable, string, max 32, alpha_dash, unique per organization |
| `address` | sometimes, nullable, string, max 500 |
| `city` | sometimes, nullable, string, max 100 |
| `phone` | sometimes, nullable, string, max 32 |
| `contact_person` | sometimes, nullable, string, max 255 |
| `is_active` | sometimes, boolean (default `true`) |

Success `201`: `BranchResource`. Audit: `branch.created`.

#### `GET /branches/{branch}`

Allowed/scoped as list. `403` for customer of another organization or engineer not assigned to the branch. Success `200`: `BranchResource` with `organization` loaded.

#### `PUT|PATCH /branches/{branch}`

Roles: `admin`, `customer_service`. All fields `sometimes`; when present, `name` required. `code` unique per organization ignoring this branch. **`organization_id` cannot be changed** (not part of the update request; ignored if sent).

Success `200`: `BranchResource`. Audit: `branch.updated` when changed.

### 5.6 Equipment categories

#### `GET /equipment-categories`

All authenticated roles. Query: `search` (`name`, `description`; max 100), `page`, `per_page`. Success `200`: paginated `EquipmentCategoryResource[]`, ordered by `name` asc.

#### `POST /equipment-categories`

Roles: `admin`, `customer_service`. Body: `name` required string max 255 globally unique; `description` sometimes nullable string max 1000. Success `201`: `EquipmentCategoryResource` with `equipment_count = 0`. Audit: `equipment_category.created`.

#### `PUT|PATCH /equipment-categories/{equipment_category}`

Roles: `admin`, `customer_service`. Body: `name` sometimes required string max 255 unique ignoring self; `description` sometimes nullable string max 1000. Success `200`: `EquipmentCategoryResource` with current `equipment_count`. Audit: `equipment_category.updated` when changed.

There is no show or delete endpoint for categories.

### 5.7 Equipment and documents

#### `GET /equipment`

All authenticated roles, scoped:

- Staff: all equipment.
- Customer: equipment in own `organizationIds()`.
- Field engineer: equipment that is an item of any calibration request the engineer was assigned to (any assignment, active or historical).

Query filters:

| Param | Rules / behavior |
|---|---|
| `organization_id`, `branch_id`, `category_id` | optional integer |
| `equipment_operational_status` | optional enum |
| `overdue` | optional boolean. `true`: `next_calibration_due_date < today` (UTC) and status != `retired`. `false`: due date is null, **or** due date >= today, **or** status is `retired`. |
| `due_before` | optional date; non-null due date <= normalized date (includes retired equipment) |
| `search` | optional string max 100; matches `name`, `manufacturer`, `model`, `serial_number`, `asset_tag` |
| `page`, `per_page` | pagination |

Success `200`: paginated `EquipmentResource[]` ordered by `name` asc; `documents` omitted, `documents_count` included.

#### `POST /equipment`

Roles: `admin`, `customer_service`.

| Field | Rules |
|---|---|
| `organization_id` | required, integer, exists in `organizations` |
| `branch_id` | required, integer, exists in `branches`; must belong to `organization_id` (422 `branch_id`) |
| `category_id` | required, integer, exists in `equipment_categories` |
| `name` | required, string, max 255 |
| `manufacturer`, `model` | sometimes, nullable, string, max 255 |
| `serial_number` | required, string, max 120, unique per organization |
| `asset_tag` | sometimes, nullable, string, max 120 |
| `calibration_interval_months` | sometimes, integer, 1–120 (default 12) |
| `last_calibration_date` | sometimes, nullable, date, `<= today` |
| `next_calibration_due_date` | sometimes, nullable, date; if both dates given must be `>= last_calibration_date` |
| `equipment_operational_status` | sometimes, enum (default `operational`) |
| `notes` | sometimes, nullable, string, max 2000 |

Success `201`: `EquipmentResource` (`organization`, `branch`, `category` loaded; `documents_count = 0`; `documents` omitted). Audit: `equipment.created`.

#### `GET /equipment/{equipment}`

Allowed roles/scoping as list; otherwise `403`. Success `200`: `EquipmentResource` with `documents` array of EquipmentDocumentResource (ordered by `id` desc as loaded from the relation; each with `uploaded_by`).

#### `PUT|PATCH /equipment/{equipment}`

Roles: `admin`, `customer_service`. All fields `sometimes`; when present `branch_id`, `category_id`, `name`, `serial_number` are required. `branch_id` must belong to the equipment's existing organization. `serial_number` unique per organization ignoring this equipment. **`organization_id` cannot be changed** (ignored if sent). Date ordering check uses the submitted date and the existing stored value for any omitted date.

Success `200`: updated `EquipmentResource` without `documents`. Audit: `equipment.updated` when changed.

#### `GET /equipment/{equipment}/calibration-history`

Allowed roles/scoping as `GET /equipment/{equipment}`. Response is not paginated:

```json
{
  "success": true,
  "message": "Equipment calibration history retrieved.",
  "data": {
    "equipment": { "...EquipmentResource (documents omitted)": true },
    "requests": [ "CalibrationRequestResource[] — id desc, limit 100" ],
    "reports": [ "CalibrationReportResource[] — id desc, limit 100" ],
    "certificates": [ "CertificateRecordResource[] — issued_at desc, limit 100" ]
  }
}
```

Additional scoping inside the history:

- Engineer: only requests assigned to them (any assignment) that include this equipment, only reports authored by them, only certificates whose request is among those assigned requests.
- Customer: only customer-visible reports (`DRAFT`/`RETURNED_FOR_CORRECTION` omitted).
- Staff: everything for the equipment.

#### `GET /equipment/{equipment}/documents`

Allowed roles/scoping as `GET /equipment/{equipment}`. Success `200`: `data` is an **unpaginated array** of EquipmentDocumentResource ordered by `id` desc.

#### `POST /equipment/{equipment}/documents`

Permission: `admin`, `customer_service`, or `field_engineer` assigned to the equipment (any assignment, per `isAssignedToEquipment`). Content type `multipart/form-data`.

| Field | Rules |
|---|---|
| `title` | required, string, max 255 |
| `document_type` | sometimes, enum (`manual`, `certificate`, `calibration_report`, `other`; default `other`) |
| `file` | required, file, max **5120 KB (5 MB)**, extension `pdf,jpg,jpeg,png,doc,docx`, MIME type `application/pdf`, `image/jpeg`, `image/png`, `application/msword`, or `application/vnd.openxmlformats-officedocument.wordprocessingml.document` |

Success `201`: EquipmentDocumentResource. Audit: `equipment_document.uploaded`. Errors: `422 VALIDATION_ERROR` (including oversize/wrong type), `422 FILE_UPLOAD_FAILED` if storage write fails, `403 FORBIDDEN`, `404 NOT_FOUND`.

Files are stored privately on the `equipment_documents` disk (`storage/app/equipment-documents/equipment-{equipment_id}/...`); they are not web-accessible directly.

#### `GET /equipment-documents/{equipment_document}/download`

Permission: same view rules as the equipment (staff any; customer own organization; engineer assigned to the equipment). Returns raw binary download (not the JSON envelope) with the original filename and stored MIME type. If the stored file is missing → `404 NOT_FOUND` (`error.code = NOT_FOUND`).

#### `DELETE /equipment-documents/{equipment_document}`

Roles: `admin`, `customer_service`. Deletes the stored file and the database row. Success `200`: `data: null`, message `Document deleted.` Audit: `equipment_document.deleted` (recorded before deletion with equipment/title/original name). `404` if the document does not exist.

### 5.8 Calibration requests

#### `GET /calibration-requests`

All authenticated roles, scoped:

- Staff: all requests.
- Customer: `organization_id` in own `organizationIds()`.
- Field engineer: requests where they have any assignment (active or historical).

Query filters: `status` (enum), `priority` (enum), `organization_id` (int), `branch_id` (int), `scheduled_from` (date; `scheduled_date >= date`), `scheduled_to` (date; `scheduled_date <= date`), `search` (matches `request_number` or `description`; max 100), `page`, `per_page`.

Success `200`: paginated `CalibrationRequestResource[]`, ordered by `id` desc. Customer callers get report summaries filtered to customer-visible statuses.

#### `POST /calibration-requests`

Roles: `admin`, `customer_service`, `customer`.

| Field | Rules / behavior |
|---|---|
| `organization_id` | sometimes, nullable, integer. Customer: defaults to own `organization_id`; if provided it must be in `organizationIds()` or `403 FORBIDDEN`. Staff: effectively required (missing → `422` on `organization_id`), must exist. |
| `branch_id` | required, integer, exists in `branches`; must belong to the resolved organization (422 `branch_id`) |
| `description` | sometimes, nullable, string, max 2000 |
| `priority` | sometimes, enum (default `NORMAL`) |
| `equipment_ids` | required, array, 1–50 items, each distinct, integer, exists in `equipment`; every item must belong to the resolved organization and must not be `retired` (422 `equipment_ids`) |

Behavior: creates request `status = NEW` with generated `request_number` (`CR-{current UTC year}-00001`, incremented per year), creates one item per equipment, writes audit `calibration_request.created`, notifies all active `admin`/`customer_service` users except the actor (`request.created`).

Success `201`: `CalibrationRequestResource`. Errors: `403 FORBIDDEN`, `422 VALIDATION_ERROR`.

#### `GET /calibration-requests/{calibration_request}`

View policy: staff any; customer own organization; engineer any assignment (active or historical); others `403`. Success `200`: `CalibrationRequestResource`.

#### `POST /calibration-requests/{calibration_request}/acknowledge`

Roles: `admin`, `customer_service`. No body.

- Requires status `NEW`; otherwise `409 INVALID_STATE_TRANSITION`.
- Sets status `UNDER_REVIEW`, `acknowledged_at`, `acknowledged_by_id`.
- Audit `calibration_request.acknowledged`.
- Notifies active customer users of the request organization (`request.under_review`), plus the requester if the requester is non-customer and not the actor.

Success `200`: updated `CalibrationRequestResource`.

#### `POST /calibration-requests/{calibration_request}/schedule`

Roles: `admin`, `customer_service`.

| Field | Rules |
|---|---|
| `scheduled_date` | required, date, `>= today` (UTC) |
| `start_time` | sometimes, nullable, `H:i` (e.g. `09:00`) |
| `end_time` | sometimes, nullable, `H:i`; if both times given, `end_time` must be `> start_time` (422 on `end_time`) |
| `location` | sometimes, nullable, string, max 255 |
| `notes` | sometimes, nullable, string, max 1000 |

- Allowed when request status is `UNDER_REVIEW` (first schedule) or `SCHEDULED` (reschedule); otherwise `409 INVALID_STATE_TRANSITION`.
- Any existing `SCHEDULED` appointments for the request are marked `CANCELLED`; a new `SCHEDULED` appointment is created with a snapshot of branch/date/time/location/notes; request `scheduled_date` is updated; request status becomes `SCHEDULED`.
- Audit `calibration_request.scheduled`; notifies customers `request.scheduled` (and non-customer requester if different actor).
- The appointment stays `SCHEDULED` after work starts; no endpoint changes it to `COMPLETED`.

Success `200`: updated `CalibrationRequestResource`; its `appointment` field is the newly created `SCHEDULED` appointment (superseded appointments remain in the database as `CANCELLED` and appear in audit history).

#### `POST /calibration-requests/{calibration_request}/assign-engineer`

Roles: `admin`, `customer_service`.

| Field | Rules |
|---|---|
| `engineer_id` | required, integer, exists in `users`; target must have role `field_engineer` and `is_active = true` (422 `engineer_id` otherwise) |
| `notes` | sometimes, nullable, string, max 1000 |

- Request must be `SCHEDULED`; otherwise `409 INVALID_STATE_TRANSITION` with `allowed_current_statuses: ["SCHEDULED"]`.
- If the same engineer already has the active assignment → `409 ENGINEER_ALREADY_ASSIGNED`.
- Otherwise any current active assignment is deactivated (`is_active = false`, `unassigned_at` set) and the previous engineer is notified `task.unassigned`; a new active assignment is created; the new engineer is notified `task.assigned`; audit `calibration_request.engineer_assigned`.
- Reassignment can be repeated any number of times while the request remains `SCHEDULED`. Historical engineers retain read-only access.

Success `200`: updated `CalibrationRequestResource`.

#### `POST /calibration-requests/{calibration_request}/cancel`

Permission: `admin`/`customer_service` (any request), or `customer` for a request in own organization; others `403`.

Body: `cancellation_reason` required, string, min 3, max 1000.

Allowed source statuses:

- `admin` / `customer_service`: `NEW`, `UNDER_REVIEW`, `SCHEDULED`.
- `customer`: `NEW`, `UNDER_REVIEW` only (a scheduled request cannot be cancelled by the customer).

Any other status → `409 INVALID_STATE_TRANSITION` with `target_status: "CANCELLED"` and `allowed_transitions`.

Side effects: status `CANCELLED`, `cancellation_reason`, `cancelled_at`, `cancelled_by_id`; all `SCHEDULED` appointments → `CANCELLED`; all active assignments deactivated (`unassigned_at`) with `task.cancelled` notification to each engineer; audit `calibration_request.cancelled`; `request.cancelled` notification to customer users and non-customer requester (if different actor).

Success `200`: updated `CalibrationRequestResource`.

#### `POST /calibration-requests/{calibration_request}/reports`

Creates a draft report for one equipment item. See §5.10.1.

### 5.9 Engineer tasks

#### `GET /engineer/tasks`

Roles: `field_engineer`, `admin` only (`403` for all other roles). Base set: requests having at least one assignment (any engineer, active or historical).

- `field_engineer`: forced to requests with any assignment to themselves (`engineer_id` filter ignored/overridden).
- `admin`: all assigned requests; may optionally filter with `engineer_id`.

Query: `status` (request status enum), `engineer_id` (int; admin only effectively), `scheduled_from` (date), `scheduled_to` (date), `search` (`request_number`, `description`; max 100), `page`, `per_page`.

Success `200`: paginated `CalibrationRequestResource[]`, ordered by `id` desc.

#### `GET /engineer/tasks/{calibration_request}`

Roles: `admin` (any) or `field_engineer` assigned to the request (any assignment). Uses the request `view` policy, so other roles get `403`, and an unassigned engineer gets `403`; unknown ID → `404`. Success `200`: `CalibrationRequestResource`.

#### `POST /engineer/tasks/{calibration_request}/start`

Permission: `admin` or `field_engineer` with an **active** assignment. Non-admin non-active-assignee engineers receive `403 FORBIDDEN` from policy. No body.

- Request must be `SCHEDULED`; otherwise `409 INVALID_STATE_TRANSITION`.
- Sets `status = IN_PROGRESS`, `work_started_at = now()`.
- Audit `calibration_request.work_started`; notifies active `admin` and `customer_service` users except the actor (`task.started`).
- Repeating the call after success returns `409 INVALID_STATE_TRANSITION` (not idempotent).

Success `200`: updated `CalibrationRequestResource`.

### 5.10 Calibration reports and review workflow

#### 5.10.1 `POST /calibration-requests/{calibration_request}/reports`

Permission: `admin` or `field_engineer` with an **active** assignment on the request (`403` otherwise).

Body: `equipment_id` (required, integer, must exist and be an item of this request) **plus the complete report content** described in §7.1. On creation the content must already satisfy all content validation rules (except that submission-time completeness is only checked on submit; these rules guarantee completeness).

Preconditions, checked in this order:

1. Actor is admin or active assignee → else `403 FORBIDDEN`.
2. Request status is one of `IN_PROGRESS`, `REPORT_SUBMITTED`, `TECHNICAL_REVIEW`, `TECHNICALLY_APPROVED`, `RETURNED_FOR_CORRECTION` → else `409 INVALID_STATE_TRANSITION` with `allowed_current_statuses`.
3. `equipment_id` belongs to the request items → else `422 VALIDATION_ERROR` on `equipment_id`.
4. No report exists yet for `(calibration_request_id, equipment_id)` → else `409 REPORT_ALREADY_EXISTS`.

Behavior: creates `CalibrationReport` with `status = DRAFT`, `submission_count = 0`, `engineer_id = actor.id`, version 1 (`is_submitted = false`), replaces measurements, links `current_version_id`, copies header fields (`overall_result`, `calibration_date`, `next_due_date`). Writes audit `report.created`. Does not change the request status. An admin-created report is authored by the admin (who then cannot review or approve it).

Success `201`: `CalibrationReportResource` (with `current_version`, `versions`, `permissions`, etc.). Errors: `403`, `404`, `409 INVALID_STATE_TRANSITION`, `409 REPORT_ALREADY_EXISTS`, `422 VALIDATION_ERROR`.

#### 5.10.2 `GET /reports`

All authenticated roles, scoped:

- Staff: all reports; `engineer_id` filter available.
- Field engineer: only `engineer_id = caller.id` (filter forced).
- Customer: only reports in own `organizationIds()` whose status is customer-visible (`SUBMITTED`, `UNDER_TECHNICAL_REVIEW`, `TECHNICALLY_APPROVED`, `FINAL_APPROVED`, `CERTIFICATE_ISSUED`).

Query filters: `status` (report status enum), `overall_result` (enum), `equipment_id` (int), `calibration_request_id` (int), `engineer_id` (int), `page`, `per_page`.

Success `200`: paginated `CalibrationReportResource[]`, ordered by `id` desc.

#### 5.10.3 `GET /reports/pending-review`

Roles: `technical_reviewer`, `final_approver`, `admin` (`403` otherwise). Query: `stage` optional, `technical` or `final`; `page`, `per_page`.

Default `stage`:

- `technical_reviewer` (and not final_approver/admin) → `["technical"]`
- `final_approver` (and not technical_reviewer/admin) → `["final"]`
- `admin` (or any other combination reaching this policy, e.g. only admin) → `["technical", "final"]`

Any authorized role may explicitly pass the other stage.

Queues:

- **technical:** report status is `SUBMITTED` or `UNDER_TECHNICAL_REVIEW`, and `engineer_id != caller.id`. This includes reports already claimed by another reviewer (the list does not hide them; `start-review` rejects the claim with `409 REVIEW_ALREADY_IN_PROGRESS`).
- **final:** report status is `TECHNICALLY_APPROVED`, and `technically_approved_by_id` is `null` or `!= caller.id`.

Success `200`: paginated `CalibrationReportResource[]`, ordered by `id` **asc**, plus `meta.stages` (the effective stage array) alongside pagination meta.

#### 5.10.4 `GET /reports/{report}`

View policy: staff any; engineer only if `report.engineer_id = caller.id`; customer own organization and status customer-visible; otherwise `403`; unknown → `404`. Success `200`: `CalibrationReportResource`.

#### 5.10.5 `PUT|PATCH /reports/{report}/draft`

Permission: author engineer only (`report.engineer_id = caller.id`), checked by policy and service.

Body: the complete report content from §7.1 (all content fields required on every call — this is full replacement, not JSON Merge Patch), plus optional `expected_updated_at` (date, nullable).

Preconditions in exact order:

1. Actor is the report author → else `403 FORBIDDEN`.
2. If `expected_updated_at` is supplied and does not equal the stored report `updated_at` → `409 STALE_WRITE` (this check happens **before** the status check).
3. Report status must be `DRAFT` or `RETURNED_FOR_CORRECTION` → else `409 REPORT_LOCKED`.
4. Otherwise save.

Version behavior:

- If the latest version (highest `version_number`) is unsubmitted, it is overwritten in place (with a fresh measurement set).
- If the latest version is submitted (the report is `RETURNED_FOR_CORRECTION` with no newer draft yet), a **new** version `latest + 1` is created as unsubmitted, becomes `current_version_id`, and the previous submitted version remains untouched.
- Measurements are deleted and re-inserted from the request array in order (`sequence` 0-based); `deviation` and `passed` are recomputed server-side.
- Header fields (`overall_result`, `calibration_date`, `next_due_date`) are copied to the report; report `updated_at` is touched.
- Audit `report.draft_updated`.
- The report status remains `DRAFT`/`RETURNED_FOR_CORRECTION`; request status is unchanged.

Success `200`: updated `CalibrationReportResource`.

#### 5.10.6 `POST /reports/{report}/submit`

Permission: author engineer only.

Body:

| Field | Rules |
|---|---|
| `idempotency_key` | sometimes, nullable, string, max 100 |
| `expected_updated_at` | sometimes, nullable, date |

Preconditions in exact order (after author check):

1. **Replay:** if `idempotency_key` is non-empty, equals `last_submission_key`, `submission_count > 0`, and the current version is not an unsubmitted draft → `200` describing the **current** report state (even if the report has since moved on, including after being returned for correction with no new draft), with `meta.idempotent_replay = true` and message `Report submission was already processed (idempotent replay).`
2. **Key reuse:** if the key equals `last_submission_key` but the report has a new unsubmitted draft (new submission cycle) → `409 IDEMPOTENCY_KEY_REUSED`.
3. Report status must be editable (`DRAFT` or `RETURNED_FOR_CORRECTION`) → else `409 INVALID_STATE_TRANSITION` with `target_status: "SUBMITTED"` and `updated_at`.
4. If status is `RETURNED_FOR_CORRECTION` and current version is not an unsubmitted draft → `409 REVISION_REQUIRED` (client must save a draft first, which creates the new version).
5. If `expected_updated_at` is supplied and mismatches → `409 STALE_WRITE`.
6. Incomplete report (no current version, zero measurements, or missing/blank `summary`, `calibration_date`, `next_due_date`, `overall_result`) → `422 REPORT_INCOMPLETE`.
7. Transition report to `SUBMITTED`; mark current version `is_submitted = true` with its own `submitted_at = now()`; set both report `submitted_at` and `last_submitted_at` to `now()`; increment `submission_count`; set `last_submission_key = key` (or `null` if key omitted/empty); recompute request status via `syncRequestStatus()`; write audit event `report.submitted`; notify `technical_reviewer` and `admin` roles (excluding actor) with type `report.submitted`.

Note: both `submitted_at` and `last_submitted_at` on the report are overwritten on each successful submission, so they stay equal. Each version row keeps its own original `submitted_at`.

Success `200`: `CalibrationReportResource` with `meta.idempotent_replay` (`false` for a new submission, `true` for replay). Message differs for replay. Errors: `403`, `404`, `409 IDEMPOTENCY_KEY_REUSED`, `409 INVALID_STATE_TRANSITION`, `409 REVISION_REQUIRED`, `409 STALE_WRITE`, `422 REPORT_INCOMPLETE`, `422 VALIDATION_ERROR`.

Omitting `idempotency_key` sets `last_submission_key = null`, so a retry without a key is not recognized as a replay and will receive `409 INVALID_STATE_TRANSITION`.

#### 5.10.7 `POST /reports/{report}/start-review`

Roles: `technical_reviewer`, `admin`. No body.

Checks in order:

1. Policy role check → `403 FORBIDDEN`.
2. Actor is not the report author → `403 SELF_APPROVAL_FORBIDDEN`.
3. If status is already `UNDER_TECHNICAL_REVIEW`: find latest `TECHNICAL`/`PENDING` review. If its `reviewer_id = actor.id` → `200` replay with current report and `meta.idempotent_replay = true`; otherwise (`reviewer_id` another user or no pending row) → `409 REVIEW_ALREADY_IN_PROGRESS` with `details.reviewer_id`.
4. If status is not `SUBMITTED` → `409 INVALID_STATE_TRANSITION` with `target_status: "UNDER_TECHNICAL_REVIEW"`.
5. Transition report to `UNDER_TECHNICAL_REVIEW`; create a `report_reviews` row: `stage = TECHNICAL`, `decision = PENDING`, `reviewer_id = actor.id`, `calibration_report_version_id = current_version_id`, `started_at = now()`; recompute request status; audit `report.review_started`; notify the report's engineer (`report.review_started`).

Success `200`: `CalibrationReportResource` with `meta.idempotent_replay`. Message: `Technical review started.` or the replay message.

#### 5.10.8 `POST /reports/{report}/review` (technical review decision)

Roles: `technical_reviewer`, `admin`.

| Field | Rules |
|---|---|
| `decision` | required, `approve` or `return` |
| `comments` | nullable, string, max 5000; **required when `decision = return`** (422 on `comments`) |

Checks in order:

1. Policy role → `403 FORBIDDEN`.
2. Actor is not author → `403 SELF_APPROVAL_FORBIDDEN`.
3. Status must be `UNDER_TECHNICAL_REVIEW` → else `409 INVALID_STATE_TRANSITION`.
4. Latest `TECHNICAL` review with `decision = PENDING` must exist → else `409 REVIEW_NOT_STARTED`.

Behavior: the **existing pending review row** is updated (same row, not a new row): `reviewer_id = actor.id`, `decision = APPROVED` or `RETURNED`, `comments`, `decided_at = now()`. Any authorized technical reviewer/admin may record the decision once a review has been started; the recorded reviewer is the actor.

- `approve`: report → `TECHNICALLY_APPROVED`; sets `technically_approved_at`, `technically_approved_by_id = actor.id`; audit `report.technically_approved`.
- `return`: report → `RETURNED_FOR_CORRECTION`; audit `report.returned_for_correction`.
- Both: request status recomputed (may become `TECHNICAL_REVIEW`/`REPORT_SUBMITTED`/`TECHNICALLY_APPROVED`/`RETURNED_FOR_CORRECTION`); engineer and `customer_service`/`admin` roles notified (`report.technically_approved` or `report.returned_for_correction`, excluding actor).

Success `200`: `CalibrationReportResource`. After approval the report has one review row (`TECHNICAL`/`APPROVED`); after return it has one row (`TECHNICAL`/`RETURNED`).

#### 5.10.9 `POST /reports/{report}/final-approval`

Roles: `final_approver`, `admin`.

Same body rules as §5.10.8 (`decision`: `approve`/`return`; `comments` nullable max 5000, required for `return`).

Checks in order:

1. Policy role → `403 FORBIDDEN`.
2. Actor is not the author → `403 SELF_APPROVAL_FORBIDDEN`.
3. Actor is not the technical approver (`technically_approved_by_id`) → `403 SEPARATION_OF_DUTIES_VIOLATION`.
4. Status must be `TECHNICALLY_APPROVED` **and** `technically_approved_by_id` must be non-null → else `409 INVALID_STATE_TRANSITION`.

A new review row is always created with `stage = FINAL`, `decision = APPROVED` or `RETURNED`, `reviewer_id = actor.id`, `comments`, `started_at = now()`, `decided_at = now()`, linked to the current version.

**Decision `return`:**

- Report → `RETURNED_FOR_CORRECTION`.
- `technically_approved_at` and `technically_approved_by_id` are cleared (`null`).
- `final_approved_at` / `final_approved_by_id` are not set.
- Request status recomputed.
- Audit `report.final_returned`; notifications `report.final_returned` to engineer and `customer_service`/`admin` roles (excluding actor).

**Decision `approve`** (single DB transaction):

1. Report → `FINAL_APPROVED`; set `final_approved_at`, `final_approved_by_id = actor.id`.
2. Issue certificate: create `certificate_records` row (`status = ISSUED`, `issued_at = now()`, `verification_code` random unique `XXXX-XXXX-XXXX`, `issued_by_id = actor.id`, snapshot links to report/request/equipment/organization), generate PDF, update **equipment** `last_calibration_date = version.calibration_date` and `next_calibration_due_date = version.next_due_date`. **Equipment `equipment_operational_status` is never changed by approval or certificate issuance.**
3. Report → `CERTIFICATE_ISSUED`.
4. Request status: if every request item now has a report and every report is `CERTIFICATE_ISSUED`, request moves `FINAL_APPROVED` → `CERTIFICATE_ISSUED`. Otherwise request status is derived per §6.3.
5. Audit `report.final_approved`, `certificate.issued`, `equipment.calibration_dates_updated`; notifications `report.final_approved` (engineer + `customer_service`/`admin`, excluding actor) and `certificate.issued` (all active `customer` users of the request organization, excluding actor).

Success `200`: `CalibrationReportResource` (now `CERTIFICATE_ISSUED`, with embedded `certificate` and `final_approved_at`). After final approval a report has two review rows: `TECHNICAL`/`APPROVED` and `FINAL`/`APPROVED` (or `TECHNICAL`/`APPROVED` and `FINAL`/`RETURNED` after a final return).

There is no endpoint to edit an approved/submitted report; corrections happen only after a `return`, via a new draft version.

### 5.11 Certificates

#### `GET /certificates`

All authenticated roles, scoped:

- Staff: all certificates.
- Customer: `organization_id` in own `organizationIds()`.
- Field engineer: certificates whose `calibration_request_id` is a request they were assigned to (any assignment).

Query: `status` (`ISSUED`/`REVOKED`), `organization_id`, `equipment_id`, `calibration_request_id`, `issued_from` (date, `issued_at >=` normalized date), `issued_to` (date, `issued_at <=` normalized date), `search` (matches `certificate_number`, `verification_code`; max 100), `page`, `per_page`.

Success `200`: paginated `CertificateRecordResource[]`, ordered by `id` desc.

#### `GET /certificates/{certificate}`

View policy: staff any; customer own organization; engineer assigned request (any assignment); otherwise `403`; unknown `404`. Success `200`: `CertificateRecordResource`.

#### `GET /certificates/{certificate}/download`

Same permission as view. Returns raw PDF binary (not the JSON envelope):

- `Content-Type: application/pdf`
- `Content-Disposition: attachment; filename="{certificate_number}.pdf"` (CORS exposes `Content-Disposition`)
- Stored on the private `certificates` disk (`storage/app/certificates/certificate-{certificate_number}.pdf`).
- If the file record/path is missing or the file no longer exists on disk, the PDF is regenerated on demand, saved, and returned.
- PDF generation failure during issuance does not roll back the certificate; the download endpoint regenerates it later.

Errors: `401`, `403`, `404`.

There is no create/update/revoke endpoint for certificates.

### 5.12 Notifications

All endpoints operate only on the authenticated user's own notifications. There is no admin/global notification endpoint.

#### `GET /notifications`

Query: `unread` (optional boolean; `true`/`1` filters `read_at IS NULL`), `page`, `per_page` (default **20**, max 100).

Success `200`: paginated `NotificationResource[]` ordered by `id` desc, plus `meta.unread_count` (total unread for the user across all notifications, independent of the `unread` filter and page).

#### `POST /notifications/{notification}/read`

Owner only (`403 FORBIDDEN` for another user's notification; `404` if missing). Sets `read_at = now()` if currently unread; idempotent (already-read stays unchanged). Success `200`: `NotificationResource`. No audit log event.

#### `POST /notifications/read-all`

Marks all unread notifications of the caller as read. Idempotent. Success `200`:

```json
{ "success": true, "message": "All notifications marked as read.", "data": { "updated": 3 } }
```

`updated` is the number of rows changed by this call (0 on a repeat).

### 5.13 Audit logs

#### `GET /audit-logs`

Role: `admin` only (policy + `role:admin` middleware; `403` otherwise).

Query filters:

| Param | Behavior |
|---|---|
| `action` | exact match; if value ends with `*`, prefix match (e.g. `report.*`, `calibration_request.*`) |
| `user_id` | integer actor ID |
| `auditable_type` | short model name (`CalibrationReport`, `CalibrationRequest`, `Equipment`, ...) or fully-qualified class name (must contain `\` to be treated as FQCN). Exact match. |
| `auditable_id` | integer |
| `date_from` / `date_to` | dates/timestamps compared by UTC calendar date on `created_at` |
| `search` | substring match on `description`; max 100 |
| `page`, `per_page` | pagination (default **20**, max 100) |

Success `200`: paginated `AuditLogResource[]`, ordered by `id` desc.

### 5.14 Engineer directory

#### `GET /engineers`

Role: `admin` or `customer_service` (policy `UserPolicy::viewAny`; other roles receive `403 FORBIDDEN`). Returns users whose `role` is `field_engineer` — the same set accepted by `POST /calibration-requests/{id}/assign-engineer`. Non-engineer users are never returned. No audit log event.

Query filters:

| Param | Behavior |
|---|---|
| `is_active` | optional boolean (`true`/`false`/`1`/`0`). `true`/`1`: only active engineers (the ones that can be assigned). `false`/`0`: only inactive engineers. Omitted: active and inactive engineers. |
| `search` | optional string, max 100. Case-insensitive substring match against `name`, `email`, or `phone`. Empty string is ignored. |
| `page`, `per_page` | pagination (default **15**, max 100) |

Success `200`: paginated `UserResource[]` (§4.1), ordered by `name` ascending, then `id` ascending, with the standard pagination `meta`. `password` and `remember_token` are never included.

Example (`admin@calibpro.test` or `ops@calibpro.test` on clean seeded data):

```json
{
  "success": true,
  "message": "Engineers retrieved.",
  "data": [
    {
      "id": 3,
      "name": "Karim Mostafa",
      "email": "engineer1@calibpro.test",
      "role": "field_engineer",
      "role_label": "Field Engineer",
      "phone": "+20 100 000 0103",
      "job_title": "Senior Field Service Engineer",
      "is_active": true,
      "organization_id": 1,
      "branch_id": null,
      "organization": { "id": 1, "name": "Apex Medical Calibration Services", "type": "calibration_company", "code": "AMCS" },
      "branch": null,
      "organization_ids": [1],
      "created_at": "2026-12-29T22:39:14.000000Z",
      "updated_at": "2026-12-29T22:39:14.000000Z"
    },
    {
      "id": 4,
      "name": "Youssef Tarek",
      "email": "engineer2@calibpro.test",
      "role": "field_engineer",
      "role_label": "Field Engineer",
      "phone": "+20 100 000 0104",
      "job_title": "Field Service Engineer",
      "is_active": true,
      "organization_id": 1,
      "branch_id": null,
      "organization": { "id": 1, "name": "Apex Medical Calibration Services", "type": "calibration_company", "code": "AMCS" },
      "branch": null,
      "organization_ids": [1],
      "created_at": "2026-12-29T22:39:14.000000Z",
      "updated_at": "2026-12-29T22:39:14.000000Z"
    }
  ],
  "meta": { "current_page": 1, "per_page": 15, "total": 2, "last_page": 1, "from": 1, "to": 2 }
}
```

Errors: `401 UNAUTHENTICATED`, `403 ACCOUNT_DISABLED`, `403 FORBIDDEN`, `422 VALIDATION_ERROR` (invalid `is_active` or `search`), `429 TOO_MANY_REQUESTS`.

---

## 6. Workflow rules

### 6.1 Calibration request state machine

Main path (each arrow is the endpoint/action shown in the transition table below):

```
NEW ──acknowledge──► UNDER_REVIEW ──schedule──► SCHEDULED ──start──► IN_PROGRESS
    ──submit report──► REPORT_SUBMITTED ──start-review──► TECHNICAL_REVIEW
    ──technical approve──► TECHNICALLY_APPROVED ──final approve──► FINAL_APPROVED
    ──► CERTIFICATE_ISSUED
```

- `FINAL_APPROVED` is transient: `final-approval` moves the request `TECHNICALLY_APPROVED → FINAL_APPROVED → CERTIFICATE_ISSUED` inside the same transaction when all item reports are certified. Otherwise the request status is re-derived and may leave `TECHNICALLY_APPROVED`.
- Return paths: a technical return (`TECHNICAL_REVIEW → RETURNED_FOR_CORRECTION`) or a final return (`TECHNICALLY_APPROVED → RETURNED_FOR_CORRECTION`) moves the report to `RETURNED_FOR_CORRECTION`, and the derived request status becomes `RETURNED_FOR_CORRECTION` (priority 1 in §6.3). Only reports in `TECHNICALLY_APPROVED` can receive a final decision, so reports already at `CERTIFICATE_ISSUED` on the same request are unaffected. The engineer then saves a new draft version (`PUT /reports/{id}/draft`) and resubmits (`POST /reports/{id}/submit`), which re-derives the request status (`REPORT_SUBMITTED`, `TECHNICAL_REVIEW`, or `TECHNICALLY_APPROVED`, or it stays `RETURNED_FOR_CORRECTION` while another report on the request is still returned).
- Cancellation: staff (`admin`, `customer_service`) can cancel `NEW`, `UNDER_REVIEW`, or `SCHEDULED` requests; customers can cancel their own `NEW` or `UNDER_REVIEW` requests. `CANCELLED` is terminal.
- `SCHEDULED → SCHEDULED` happens when a scheduled request is re-scheduled (the previous appointment is cancelled and a new one created).
- Request status is server-derived; clients never send a status value.

Exact internal `CalibrationStatus::transitions()` map (used by `WorkflowService`):

| From | Allowed to |
|---|---|
| `NEW` | `UNDER_REVIEW`, `CANCELLED` |
| `UNDER_REVIEW` | `SCHEDULED`, `CANCELLED` |
| `SCHEDULED` | `SCHEDULED`, `IN_PROGRESS`, `CANCELLED` |
| `IN_PROGRESS` | `REPORT_SUBMITTED` |
| `REPORT_SUBMITTED` | `REPORT_SUBMITTED`, `TECHNICAL_REVIEW`, `TECHNICALLY_APPROVED`, `RETURNED_FOR_CORRECTION` |
| `TECHNICAL_REVIEW` | `REPORT_SUBMITTED`, `TECHNICAL_REVIEW`, `TECHNICALLY_APPROVED`, `RETURNED_FOR_CORRECTION` |
| `TECHNICALLY_APPROVED` | `REPORT_SUBMITTED`, `TECHNICALLY_APPROVED`, `RETURNED_FOR_CORRECTION`, `FINAL_APPROVED` |
| `RETURNED_FOR_CORRECTION` | `REPORT_SUBMITTED`, `TECHNICAL_REVIEW`, `TECHNICALLY_APPROVED`, `RETURNED_FOR_CORRECTION` |
| `FINAL_APPROVED` | `CERTIFICATE_ISSUED` |
| `CERTIFICATE_ISSUED` | none |
| `CANCELLED` | none |

All transitions go through `WorkflowService`; statuses are computed server-side, never accepted from request bodies.

### 6.2 Calibration report state machine

| From | Allowed to | Trigger |
|---|---|---|
| `DRAFT` | `SUBMITTED` | `POST /reports/{id}/submit` (author) |
| `SUBMITTED` | `UNDER_TECHNICAL_REVIEW` | `POST /reports/{id}/start-review` (technical reviewer/admin, not author) |
| `UNDER_TECHNICAL_REVIEW` | `TECHNICALLY_APPROVED` | `POST /reports/{id}/review` with `approve` |
| `UNDER_TECHNICAL_REVIEW` | `RETURNED_FOR_CORRECTION` | `POST /reports/{id}/review` with `return` |
| `RETURNED_FOR_CORRECTION` | `SUBMITTED` | draft update (creates new version) then `POST /reports/{id}/submit` |
| `TECHNICALLY_APPROVED` | `FINAL_APPROVED` | `POST /reports/{id}/final-approval` with `approve` (transient inside the transaction) |
| `TECHNICALLY_APPROVED` | `RETURNED_FOR_CORRECTION` | `POST /reports/{id}/final-approval` with `return` |
| `FINAL_APPROVED` | `CERTIFICATE_ISSUED` | automatic immediately after certificate creation in final approval |
| `CERTIFICATE_ISSUED` | none | terminal |

Editable statuses are only `DRAFT` and `RETURNED_FOR_CORRECTION`; all other statuses are locked (`409 REPORT_LOCKED` on draft edit, `409 INVALID_STATE_TRANSITION` on submit).

### 6.3 Multi-equipment requests and derived request status

A request can contain 1–50 equipment items. There is **at most one calibration report per `(request, equipment)`**. After any report submission/start-review/review/final decision (except the all-certified shortcut), `WorkflowService::deriveRequestStatus()` sets the request status using this priority:

1. Any report in `RETURNED_FOR_CORRECTION` → request `RETURNED_FOR_CORRECTION`.
2. Every request item has a report and every report is in `TECHNICALLY_APPROVED`, `FINAL_APPROVED`, or `CERTIFICATE_ISSUED` → request `TECHNICALLY_APPROVED`.
3. Any report in `UNDER_TECHNICAL_REVIEW` → request `TECHNICAL_REVIEW`.
4. Otherwise → request `REPORT_SUBMITTED`.

During final approval, if **all** reports are `CERTIFICATE_ISSUED` (and there is at least one item), the request is explicitly moved `FINAL_APPROVED` → `CERTIFICATE_ISSUED`; otherwise the derived status is applied (so a multi-item request can remain in a non-terminal derived status while some items are certified and others are still being processed).

### 6.4 Review records and separation of duties

- Technical review: `start-review` creates a row `stage=TECHNICAL, decision=PENDING, reviewer_id=starter, started_at`. `review` updates that same row to `APPROVED`/`RETURNED` with `reviewer_id = actor`, `comments`, `decided_at`. So a technically approved/returned report has exactly one review row for that stage.
- Final approval: no separate "start" call. `final-approval` creates a row `stage=FINAL` with `decision=APPROVED`/`RETURNED`, `reviewer_id = actor`, `comments`, `started_at = decided_at = now()`.
- The author engineer can never start review, record a technical decision, or final-approve their own report (`SELF_APPROVAL_FORBIDDEN`).
- The person who technically approved a report can never final-approve it (`SEPARATION_OF_DUTIES_VIOLATION`).
- Final return clears `technically_approved_at` and `technically_approved_by_id`; the corrected version must pass a new technical review (and a new final approval by someone other than the new technical approver).
- Review comments are kept on the review row; submission content is immutable once submitted and previous versions are retained forever in `versions`.

### 6.5 Side effects summary

| Action | Audit action(s) | Notification type(s) / recipients |
|---|---|---|
| Login | `auth.login` | — |
| Create request | `calibration_request.created` | `request.created` → active `admin`, `customer_service` (except actor) |
| Acknowledge | `calibration_request.acknowledged` | `request.under_review` → active customers of request org (+ non-customer requester if not actor) |
| Schedule / reschedule | `calibration_request.scheduled` | `request.scheduled` → same audience as acknowledge |
| Assign engineer | `calibration_request.engineer_assigned` | `task.unassigned` → previous engineer (if any); `task.assigned` → new engineer |
| Cancel | `calibration_request.cancelled` | `task.cancelled` → each deactivated engineer; `request.cancelled` → customers of request org (+ non-customer requester if not actor) |
| Start work | `calibration_request.work_started` | `task.started` → active `admin`, `customer_service` (except actor) |
| Create report | `report.created` | — |
| Update draft | `report.draft_updated` | — |
| Submit report | `report.submitted` | `report.submitted` → active `technical_reviewer`, `admin` (except actor) |
| Start technical review | `report.review_started` | `report.review_started` → report engineer |
| Technical approve | `report.technically_approved` | `report.technically_approved` → report engineer + `customer_service`, `admin` (except actor) |
| Technical return | `report.returned_for_correction` | `report.returned_for_correction` → same |
| Final return | `report.final_returned` | `report.final_returned` → same |
| Final approve + certificate | `report.final_approved`, `certificate.issued`, `equipment.calibration_dates_updated` | `report.final_approved` → report engineer + `customer_service`, `admin` (except actor); `certificate.issued` → active customers of request org (except actor) |
| Equipment CRUD | `equipment.created`, `equipment.updated` | — |
| Equipment document upload/delete | `equipment_document.uploaded`, `equipment_document.deleted` | — |
| Organization / branch / category CRUD | `organization.created/updated`, `branch.created/updated`, `equipment_category.created/updated` | — |

Notification delivery is in-app rows only; inactive users receive nothing. `data` payloads always include relevant IDs (e.g. `request_id`, `request_number`, `report_id`, `equipment_id`, `certificate_id`, `certificate_number`, `comments`, `review_id`).

Complete audit action list (27):

`auth.login`, `organization.created`, `organization.updated`, `branch.created`, `branch.updated`, `equipment_category.created`, `equipment_category.updated`, `equipment.created`, `equipment.updated`, `equipment_document.uploaded`, `equipment_document.deleted`, `equipment.calibration_dates_updated`, `calibration_request.created`, `calibration_request.acknowledged`, `calibration_request.scheduled`, `calibration_request.engineer_assigned`, `calibration_request.cancelled`, `calibration_request.work_started`, `report.created`, `report.draft_updated`, `report.submitted`, `report.review_started`, `report.technically_approved`, `report.returned_for_correction`, `report.final_returned`, `report.final_approved`, `certificate.issued`.

Complete notification type list (15):

`request.created`, `request.under_review`, `request.scheduled`, `request.cancelled`, `task.assigned`, `task.unassigned`, `task.started`, `task.cancelled`, `report.submitted`, `report.review_started`, `report.technically_approved`, `report.returned_for_correction`, `report.final_approved`, `report.final_returned`, `certificate.issued`.

---

## 7. Report content, calculations, idempotency, and offline sync

### 7.1 Report content payload

Used by `POST /calibration-requests/{id}/reports` (plus `equipment_id`) and `PUT|PATCH /reports/{id}/draft` (plus optional `expected_updated_at`).

```json
{
  "calibration_date": "2026-12-29",
  "next_due_date": "2027-12-29",
  "overall_result": "PASS",
  "summary": "Verified pressure, flow and alarm limits against the reference analyzer.",
  "environmental_conditions": {
    "temperature_c": 22.5,
    "humidity_percent": 45
  },
  "standards_used": [
    {
      "name": "Fluke Biomedical ESA620 Electrical Safety Analyzer",
      "certificate_number": "STD-ESA620-2026-014",
      "valid_until": "2027-08-30"
    }
  ],
  "measurements": [
    {
      "parameter_name": "Flow rate accuracy (25 mL/h)",
      "unit": "mL/h",
      "reference_value": 25.0,
      "measured_value": 24.6,
      "tolerance_min": 24.0,
      "tolerance_max": 26.0,
      "remarks": null
    }
  ]
}
```

Validation rules:

| Field | Rules |
|---|---|
| `calibration_date` | required, date, `before_or_equal: today` (UTC) |
| `next_due_date` | required, date, `after: calibration_date` |
| `overall_result` | required, `PASS` / `FAIL` / `INCONCLUSIVE` |
| `summary` | required, string, min 5, max 5000 |
| `environmental_conditions` | sometimes, nullable, array |
| `environmental_conditions.temperature_c` | sometimes, nullable, numeric, −50 to 100 |
| `environmental_conditions.humidity_percent` | sometimes, nullable, numeric, 0 to 100 |
| `standards_used` | sometimes, nullable, array, max 20 items |
| `standards_used.*.name` | required, string, max 255 |
| `standards_used.*.certificate_number` | sometimes, nullable, string, max 255 |
| `standards_used.*.valid_until` | sometimes, nullable, date |
| `measurements` | required, array, 1–200 items |
| `measurements.*.parameter_name` | required, string, max 255 |
| `measurements.*.unit` | sometimes, nullable, string, max 32 |
| `measurements.*.reference_value` | sometimes, nullable, numeric, −1,000,000,000 to 1,000,000,000 |
| `measurements.*.measured_value` | required, numeric, −1,000,000,000 to 1,000,000,000 |
| `measurements.*.tolerance_min` | sometimes, nullable, numeric, −1,000,000,000 to 1,000,000,000 |
| `measurements.*.tolerance_max` | sometimes, nullable, numeric, −1,000,000,000 to 1,000,000,000 |
| `measurements.*.remarks` | sometimes, nullable, string, max 500 |

Cross-field rules:

- If both `tolerance_min` and `tolerance_max` are present and numeric, `tolerance_min <= tolerance_max`; otherwise `422 VALIDATION_ERROR` keyed on `measurements.{index}.tolerance_max`.
- `environmental_conditions` in which every value is null/empty (or the object is null/omitted) is stored/serialized as `null`.
- `standards_used: []` is stored/serialized as `null`.

Server-derived measurement fields (any client-supplied `deviation`, `passed`, or `sequence` is ignored; these keys are not validated):

- `sequence`: zero-based position after `array_values(measurements)`.
- `deviation`: `round(measured_value - reference_value, 6)` when both are non-null, otherwise `null`.
- `passed`: `null` when there are no tolerance bounds (both null) or no measured value; otherwise `(tolerance_min === null || measured_value >= tolerance_min) && (tolerance_max === null || measured_value <= tolerance_max)`. One-sided tolerances are allowed.

### 7.2 Idempotent submission and conflict handling

- Generate a fresh `idempotency_key` (max 100 chars, e.g. UUID) per submission cycle; persist it with the pending submit operation until a definitive response is received for that key.
- Replaying the latest successful key after any later review transition still returns `200` with the **current** report state and `meta.idempotent_replay = true` (provided no newer draft version exists). This includes replaying after the report was returned for correction while no new draft has been saved yet; `submitted_at`/`last_submitted_at` are not changed by a replay.
- After a report is returned for correction, saving a new draft starts a new submission cycle: the old key now returns `409 IDEMPOTENCY_KEY_REUSED`; generate a new key for the corrected submission.
- Calling submit on a returned report without first saving a draft returns `409 REVISION_REQUIRED`.
- Ordering matters for error interpretation: stale-write is only checked after replay/key-reuse/status/return checks on submit, but before status on draft update. Always reload the report when receiving `STALE_WRITE`, `INVALID_STATE_TRANSITION`, `REPORT_LOCKED`, or `REVISION_REQUIRED`.

### 7.3 Offline-first client guidance (Flutter)

- Cache server IDs (integers) and `updated_at`; never create client-side IDs for server records except local draft keys/operation IDs.
- Only report authors can save drafts/submit. Draft updates require the full payload, so keep the entire local report draft and `expected_updated_at` of the server copy you based the edit on.
- Recommended submit flow while offline: save draft locally (and to the server when online via `PUT /reports/{id}/draft` with `expected_updated_at`), then queue `POST /reports/{id}/submit` with `{ idempotency_key, expected_updated_at }`.
- On timeout/unknown outcome: retry the exact same request with the same `idempotency_key` (and same `expected_updated_at`) until you get 200, or handle a definitive 4xx.
- Conflict playbook:
  - `200` + `meta.idempotent_replay=true`: success; replace cached report with response `data`.
  - `409 IDEMPOTENCY_KEY_REUSED`: report has a new draft cycle; reload and submit with a new key.
  - `409 REVISION_REQUIRED`: returned report needs `PUT /draft` first; save draft then submit with a new key.
  - `409 STALE_WRITE`: fetch `GET /reports/{id}`, merge local edits against the newer `updated_at`, then resubmit draft.
  - `409 REPORT_LOCKED` / `INVALID_STATE_TRANSITION`: refetch report and request; the server state moved on.
  - `422 REPORT_INCOMPLETE` / `VALIDATION_ERROR`: fix local content; do not retry unchanged.
  - `401`: token missing/revoked; re-login. `403 ACCOUNT_DISABLED`: stop sync and inform the user.
- Other write endpoints are not idempotent (e.g., scheduling twice creates two appointments, with the old one cancelled; start/cancel repeat returns 409; assign creates history). After a network timeout on those, refresh the parent resource to reconcile instead of blindly retrying.
- Timestamps from clients are parsed leniently (`date` validation) but produced strictly as ISO-8601 UTC; calendar-date comparisons are UTC.

---

## 8. Files and generated certificates

### 8.1 Equipment documents

- Allowed: PDF, JPG/JPEG, PNG, DOC, DOCX; max 5 MB (`max:5120` plus extension and MIME checks).
- Private disk `equipment_documents` → `storage/app/equipment-documents/equipment-{equipment_id}/`.
- Filenames on disk are random/hashed (Laravel `store()`); `original_name` and `mime_type` are stored in the DB.
- Downloads go through `GET /equipment-documents/{id}/download` after policy checks.
- No virus/malware scanning is performed. No seeded documents exist (all seeded equipment starts with zero documents).

### 8.2 Certificate PDF

- Generated synchronously inside the final-approval transaction by `CertificateService` using the dependency-free `App\Support\SimplePdf` writer.
- Stored privately at `storage/app/certificates/certificate-{certificate_number}.pdf`.
- Download filename: `{certificate_number}.pdf`, `Content-Type: application/pdf`.
- Contains certificate number, verification code, status, issue time (UTC), equipment details, customer/branch/calibration dates/result/engineer, measurement table (with deviation and tolerance computed values), standards used, summary, technical/final approval names and timestamps, and page footers. Long measurement tables and text paginate automatically.
- The writer uses core PDF fonts with WinAnsi encoding; non-Latin characters outside WinAnsi (e.g. Arabic, CJK) are not guaranteed to render. Emoji/special symbols may be dropped or substituted.
- If the PDF is missing at download time it is regenerated on demand (equipment calibration dates are **not** re-applied).

---

## 9. Seeded demo data (clean `migrate:fresh --seed`)

Every organization, person, email, phone, serial number, and certificate is fictional. IDs below assume a fresh database seeded in 2026; all dates in the seeder are relative to the seeding day (UTC), so due dates and some dashboard counts shift with the date. Request numbers use `CR-{year}-NNNNN` and certificates `CERT-{year}-NNNNN` for the year of seeding.

### 9.1 Organizations and branches

| Org ID | Name | Type | Code | Branches (ID, name, code) |
|---|---|---|---|---|
| 1 | Apex Medical Calibration Services | `calibration_company` | AMCS | none |
| 2 | Cairo Medical Center | `customer` | CMC | 1 Main Hospital (`CMC-MAIN`), 2 Nasr City Clinic (`CMC-NASR`) |
| 3 | Alexandria Diagnostics Lab | `customer` | ADL | 3 Main Laboratory (`ADL-MAIN`), 4 Borg El Arab Collection Point (`ADL-BORG`) |

### 9.2 Demo accounts

All seeded users share the password **`Password123!`**.

| User ID | Name | Email | Role | Org ID | Branch ID |
|---|---|---|---|---|---|
| 1 | Omar Hassan | `admin@calibpro.test` | `admin` | 1 (AMCS) | null |
| 2 | Mona Adel | `ops@calibpro.test` | `customer_service` | 1 (AMCS) | null |
| 3 | Karim Mostafa | `engineer1@calibpro.test` | `field_engineer` | 1 (AMCS) | null |
| 4 | Youssef Tarek | `engineer2@calibpro.test` | `field_engineer` | 1 (AMCS) | null |
| 5 | Dr. Salma Nabil | `reviewer@calibpro.test` | `technical_reviewer` | 1 (AMCS) | null |
| 6 | Tarek El-Sayed | `approver@calibpro.test` | `final_approver` | 1 (AMCS) | null |
| 7 | Dr. Hana Samir | `customer@cairo-med.test` | `customer` | 2 (CMC) | 1 (CMC-MAIN) |
| 8 | Dina Farouk | `customer2@alex-lab.test` | `customer` | 3 (ADL) | 3 (ADL-MAIN) |

### 9.3 Categories and equipment

Categories (IDs 1–9, in order): Patient Monitors, Infusion Pumps, Ventilators, Defibrillators, ECG & Cardiology, Laboratory Analyzers, Centrifuges, Diagnostic Imaging, Autoclaves & Sterilizers.

Equipment (IDs 1–13; all dates relative to seeding day):

| ID | Name | Org / Branch | Operational status | Due date (relative) |
|---|---|---|---|---|
| 1 | ICU Bedside Monitor 01 | CMC / 1 | `operational` | today +12 days |
| 2 | Infusion Pump IP-102 | CMC / 1 | `operational` | today −30 days (overdue) |
| 3 | Ventilator V-200 | CMC / 1 | `maintenance` | today +90 days |
| 4 | Defibrillator D-05 | CMC / 1 | `out_of_service` | seeded at today −60 days; after seeded certificate issuance: calibration date today −5 days, due date 12 months later (about today +360 days); not overdue |
| 5 | 12-Lead ECG Cart ECG-04 | CMC / 1 | `operational` | seeded at today −65 days; after seeded certificate issuance: calibration date today −5 days, due date 12 months later (about today +360 days); not overdue |
| 6 | Syringe Pump SP-118 | CMC / 2 | `operational` | today +65 days |
| 7 | Patient Monitor 02 (Nasr) | CMC / 2 | `operational` | today +180 days |
| 8 | Chemistry Analyzer CA-500 | ADL / 3 | `operational` | today +25 days |
| 9 | Hematology Analyzer HA-300 | ADL / 3 | `operational` | today +120 days |
| 10 | Benchtop Centrifuge C-12 | ADL / 3 | `operational` | today −30 days (overdue) |
| 11 | Steam Sterilizer ST-40 | ADL / 3 | `maintenance` | today +150 days |
| 12 | Ultrasound System US-7 | ADL / 4 | `operational` | today +5 days |
| 13 | Mobile X-Ray Unit XR-2 | ADL / 3 | `retired` | today −365 days |

Equipment 1–3 and 6–13 keep the calibration dates written at equipment creation. The −60/−65 day due dates of equipment 4 and 5 exist only before the seeded certificates are issued: certificate issuance (part of the seeded final approval for reports 5 and 6) copies the report's `calibration_date` (today −5 days) and `next_due_date` (that date + 12 months, about today +360 days) onto the equipment. Equipment 4 remains `out_of_service` even though it now has a certificate (proves approval never changes operational status). Consequently only equipment 2 and 10 are overdue after seeding, and equipment 4/5 are not.

### 9.4 Requests, reports, certificates

| Request ID | Number | Status | Org / Branch | Engineer | Report(s) | Notes |
|---|---|---|---|---|---|---|
| 1 | CR-{year}-00001 | `NEW` | CMC / 1 | — | — | ICU monitor, priority HIGH |
| 2 | CR-{year}-00002 | `UNDER_REVIEW` | CMC / 2 | — | — | syringe pump, acknowledged by ops |
| 3 | CR-{year}-00003 | `CANCELLED` | ADL / 4 | — | — | ultrasound, cancelled by customer |
| 4 | CR-{year}-00004 | `SCHEDULED` | ADL / 3 | unassigned | — | chemistry analyzer |
| 5 | CR-{year}-00005 | `SCHEDULED` | CMC / 1 | engineer1 (Karim) | — | ventilator |
| 6 | CR-{year}-00006 | `IN_PROGRESS` | ADL / 3 | engineer1 (active) | #1 `DRAFT` (v1) | hematology analyzer |
| 7 | CR-{year}-00007 | `REPORT_SUBMITTED` | CMC / 1 | engineer2 (Youssef) | #2 `SUBMITTED` (v1) | infusion pump, key `seed-infusion-pump-v1` |
| 8 | CR-{year}-00008 | `TECHNICAL_REVIEW` | CMC / 2 | engineer2 | #3 `UNDER_TECHNICAL_REVIEW` (v1) | patient monitor, technical review claimed by reviewer |
| 9 | CR-{year}-00009 | `TECHNICALLY_APPROVED` | ADL / 3 | engineer2 | #4 `TECHNICALLY_APPROVED` (v1) | steam sterilizer, awaiting final approval |
| 10 | CR-{year}-00010 | `CERTIFICATE_ISSUED` | CMC / 1 | engineer1 | #5 `CERTIFICATE_ISSUED` (v1, cert 1), #6 `CERTIFICATE_ISSUED` (v1, cert 2) | defibrillator + ECG cart; both CMC |
| 11 | CR-{year}-00011 | `RETURNED_FOR_CORRECTION` | ADL / 3 | engineer1 | #7 `RETURNED_FOR_CORRECTION` (v1, overall `FAIL`) | centrifuge, returned with comments; key `seed-centrifuge-v1`; no unsubmitted draft yet |

Certificates:

| ID | Number | Report | Request | Equipment | Org | Issued by |
|---|---|---|---|---|---|---|
| 1 | CERT-{year}-00001 | 5 | 10 | 4 Defibrillator D-05 | 2 CMC | approver (user 6) |
| 2 | CERT-{year}-00002 | 6 | 10 | 5 12-Lead ECG Cart ECG-04 | 2 CMC | approver (user 6) |

Clean seeded table counts: organizations 3, branches 4, users 8, equipment_categories 9, equipment 13, calibration_requests 11, calibration_reports 7, certificate_records 2, report_reviews 7, audit_logs 71, notifications 94, equipment_documents 0, personal_access_tokens 0.

Useful seeded facts for manual/API testing:

- Two overdue equipment (`overdue=true`): IDs 2 and 10; `overdue=false` returns 11 (includes retired ID 13).
- `GET /reports/pending-review` as `reviewer@calibpro.test` initially returns reports 2 (`SUBMITTED`) and 3 (`UNDER_TECHNICAL_REVIEW` claimed by the reviewer); as `approver@calibpro.test` returns report 4; as `admin@calibpro.test` returns reports 2, 3, 4.
- Customer CMC (`customer@cairo-med.test`) sees requests 1, 2, 5, 7, 8, 10; reports 2, 3, 5, 6; certificates 1, 2. Customer ADL (`customer2@alex-lab.test`) sees requests 3, 4, 6, 9, 11, report 4 only (reports 1 and 7 are hidden), and no certificates; the ADL customer receives `403` for CMC request 10, CMC report 3, CMC certificate 1, and CMC users' notifications.
- Engineer 1 dashboard initially: tasks total 4 (requests 5, 6, 10, 11), active 3, completed 1; reports total 4 (reports 1, 5, 6, 7), drafts 2 (report 1 `DRAFT` + report 7 `RETURNED_FOR_CORRECTION`).
- `GET /engineers` as `admin@calibpro.test` or `ops@calibpro.test` returns the two seeded engineers: 3 (Karim Mostafa) and 4 (Youssef Tarek), both active, ordered by name; other roles receive `403 FORBIDDEN`.
- Report 2 is already submitted with key `seed-infusion-pump-v1`; replaying `POST /reports/2/submit` as engineer2 with that key and no new draft returns `200` with `meta.idempotent_replay = true`.
- Report 7 is `RETURNED_FOR_CORRECTION` with no unsubmitted draft and seed key `seed-centrifuge-v1`:
  - submitting directly without a key, or with a different key → `409 REVISION_REQUIRED` (no draft to submit yet);
  - replaying the old key `seed-centrifuge-v1` while no draft exists → `200` with `meta.idempotent_replay = true` (step 1 of §5.10.6);
  - after `PUT /reports/7/draft` saves a draft (creating version 2), replaying the old key → `409 IDEMPOTENCY_KEY_REUSED`;
  - submitting the new draft with a fresh key → `200`, `meta.idempotent_replay = false`.

---

## 10. Contract boundaries (not implemented)

These are intentionally outside the current contract; clients must not assume endpoints for them exist:

- No user management: no registration, password reset, user create/update/delete, or general user directory endpoint. The only user listing is the read-only engineer directory `GET /engineers` (§5.14, `admin` and `customer_service` only), which returns `field_engineer` users only. User data is otherwise returned only through auth, summaries, and resource relations. Assigning an engineer requires an existing active field-engineer user ID (from `GET /engineers?is_active=true`, the seeded IDs, or DB fixtures in development).
- No refresh-token endpoint; tokens have no expiry and only logout revokes the current token.
- No report deletion, report reopen, certificate revocation, or certificate re-issue endpoint. `REVOKED` status and revocation fields exist in the schema/resource only.
- No equipment deletion, organization/branch/category deletion, or equipment document listing across equipment.
- Appointments stay `SCHEDULED` after `start`; `COMPLETED` exists in the enum but no endpoint transitions to it.
- Pending-review technical queue lists `UNDER_TECHNICAL_REVIEW` items claimed by other reviewers; claiming is enforced only by `start-review`.
- Notifications are in-app only (no email/push); clients poll `GET /notifications`.
- No virus scanning for uploaded documents; files are private and access-controlled but not content-sanitized.
- No audit/notification retention or archival endpoint.
- No seeded equipment documents.
