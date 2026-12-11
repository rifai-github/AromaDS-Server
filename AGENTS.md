# AGENTS.md

Scope: `server/`.

## Application

Laravel 12 application on PHP 8.2. It contains both:

- a Blade/session-auth ERP web app
- JSON APIs used by `../mobile`

Primary manifests/config:

- `composer.json`: Laravel 12, Sanctum, DomPDF, Excel, Predis, FPDI/FPDF, QR code packages.
- `package.json`: Vite, Tailwind CSS v4, Laravel Vite plugin, Axios, Concurrently, `pdf-lib`.
- `bootstrap/app.php`: Laravel 12 routing, middleware aliases, Sanctum stateful API setup, scheduler.
- `phpunit.xml`: PHPUnit 11 with SQLite in-memory test env; `tests/` is present (~140 files under `Feature/` and `Unit/`).
- `docker-compose.yml`: app, nginx, MySQL 8.0, Redis, phpMyAdmin, MailHog.

## Staging Server Testing

- url: http://103.247.11.46/
- Use `Playwright` for direct dashboard testing: open the local/staging dashboard URL, log in with the correct role account, navigate the affected page, perform the relevant action, and inspect the resulting UI state.
- When using `Playwright`, take a fresh snapshot after navigation, form submissions, modal opens, or dynamic updates before interacting with new elements.
- Default credential for dashboard : password123
- Test with realistic staging/local data that matches the reported scenario, including the correct user role and permission set.
- When investigating staging data, prefer read-only checks first: route/controller inspection, logs, database selects, and dashboard reproduction steps.
- If staging access or a command requires approval, request it and explain the purpose of the check.

## Real Folder Structure

Main directories:

- `app/Http/Controllers/`: ERP and API controllers grouped by domain.
- `app/Http/Controllers/Api/Mobile/`: mobile technician API controllers.
- `app/Http/Middleware/`: permission, role, data restriction, logging, frozen account, multi-login, mobile auth, performance middleware.
- `app/Http/Requests/`: form request classes for Company, Finance, Reports.
- `app/Models/`: Eloquent models for ERP domains; `app/Models/Finance/` contains finance-specific models.
- `app/Services/`: domain services and shared services.
- `app/Repositories/`: repositories for Company, Finance, Reports, Other modules plus `BaseRepository`.
- `app/Console/Commands/`: imports, audits, repairs, performance commands, invoice/contract schedule commands.
- `routes/web.php`: web ERP routes and AJAX-style endpoints.
- `routes/api.php`: public APIs, Sanctum APIs, mobile APIs, report APIs, alternate/legacy mobile routes.
- `routes/console.php`: closure Artisan commands, including user utilities and repair commands.
- `resources/views/`: Blade views under `auth`, `company`, `finance`, `marketing`, `operational`, `warehouse`, `reports`, `system`, `settings`, `tax`, and related folders.
- `resources/css/app.css`: Tailwind CSS v4 source.
- `resources/js/app.js`: imports `bootstrap.js`.
- `database/seeders/`: permission, role, company, inventory, finance, tax, marketing, warehouse seeders.
- `database/migrations/`: incremental migrations only (~25 files, 2026-05 onward); base schema not reproducible from them.
- `scripts/` and `database/scripts/`: one-off repair/audit/import scripts.

Controller domain folders currently include:

- `Api`: `MobileController`, `RegionController`, `TechnicianController`, `UserPhotoController`, `BaseApiController`.
- `Api/Mobile`: `JobController`, `MaterialVerificationController`, `OperationalController`, `SerialNumberController`.
- `Company`: company, branch, customer, contact, supplier, tax, bank/payment, access management controllers.
- `Finance`: invoice, invoice follow-up/form, billing group, bank receipt/webhook, tax, e-materai, commission, period, cost center, currency controllers.
- `Marketing`: prospect/survey/quotation/contract/job advice/lost unit/pipeline/aroma change/renewal/removal/switching controllers.
- `Operational`: job schedule, team, building/floor/unit/room, material issue assignment, service history, technician location, job report/signature/route controllers.
- `Warehouse`: inventory issuing/receiving/request, product/rental/stock/serial/unit-on-wall/warehouse controllers.
- `Reports`, `System`, `Settings`, `Other`, `Performance`, `Technician`, `Master`.

## Key Server Modules

Mobile API:

- `Api\Mobile\JobController` handles mobile job list/detail, rooms, materials, start work, complete room, photos, signatures, QR/unit scan, scanned unit save, leave, verification, arrived location, serial validation, serial swap.
- `Api\Mobile\MaterialVerificationController` verifies technician warehouse pickup. Its code updates `InventoryIssuing` and `JobSchedule` states around material pickup.
- `Api\Mobile\SerialNumberController` checks serial number existence/status, product metadata, warehouse, and active `UnitOnWall` use before material verification.
- `Api\Mobile\OperationalController` contains older mobile endpoints for jobs, start/complete job, location update, temperature, and job reports.

Operational:

- `Operational\JobScheduleController` is the main web ERP job schedule controller. It includes assignment, material assignment/unassignment, BA date/file handling, force majeure, suspend/DPF, material return, room assignment, team assignment, periodic job endpoints, and report/print paths.
- `app/Services/Operational/JobMaterialCompletionService.php` finalizes materials/serials when jobs are completed and marks install-free item usage.
- `app/Services/Operational/ServiceSchedulingService.php` generates service schedules.

Warehouse:

- `Warehouse\InventoryIssuingController`, `InventoryReceivingController`, `InventoryRequestController`, `SerialNumberController`, `UnitOnWallController`, and related controllers own inventory movement and serial/unit state for the ERP.
- `app/Services/Warehouse/InventoryIssuingService.php` supports issuing workflows.

Finance:

- Finance services include `InvoiceGenerationService`, `BillingGroupService`, `BankReceiptService`, `VirtualAccountImportService`, `VirtualAccountExportService`, `TaxSettingService`, `CommissionCalculationService`, and related payment/period/cost center services.
- Namespaced finance models live in `app/Models/Finance/`, including `Invoice`, `InvoiceDetail`, `BillingGroup`, `VirtualAccount`, `TaxInvoice`, `BankReceipt`, and commission/payment models.

Shared services:

- `AccessControlService`: login/access restrictions.
- `SingleSessionManager`: single-session handling used by auth.
- `DocumentNumberService`: document/job/invoice style numbering support.
- `PhotoUploadService`, `DigitalSignatureService`, `GPSLocationService`, `QRCodeScannerService`, `SmartScentApiService`, `MobileSyncService`.

## Job Type & Display Label Rules (CLIENT-CONFIRMED — do not change)

Official, client-approved status labels and document codes. Load-bearing business rules — **do not rename labels, change doc-code prefixes, or alter derivation logic without explicit user approval.** Keep this table and the code in sync.

| Rental Type | Event | Status label (`display_type`) | Doc code |
|---|---|---|---|
| — | Install Free | `Install Free` | IF |
| — | Remove Free | `Remove Free` | RF |
| **Unit + Refill** | Install (initial) | `Install (IR)` | IR |
| | First service | `Service Pertama (CSR)` | CSR |
| | Subsequent service — ad-hoc (`service`) | `Service` | CSR |
| | Subsequent service — periodic (`service_routine`) | `Service Routine` | CSR |
| | Remove | `Remove` | RV |
| **Unit Only** | First install | `Install (IR)` | IR |
| | Subsequent check periods | `Job Check` | IR |
| | Remove | `Remove` | RV |
| **Refill Only** | First service | `Service Pertama (CSR)` | CSR |
| | Subsequent service — ad-hoc (`service`) | `Service` | CSR |
| | Subsequent service — periodic (`service_routine`) | `Service Routine` | CSR |

Implementation facts to preserve:

- **`Job Check` is the client-confirmed label for Unit Only follow-up/check jobs.** The database still stores these jobs as valid service enum values (`service_first` / `service_routine`) because production has no separate `check` enum, but `JobSchedule::getDisplayTypeAttribute()` derives `Job Check` when the linked rental flow is Unit Only only.
- **Why `Job Check` was reintroduced:** dropped 20 Jun 2026 (`ff8ca48`), **restored 3 Jul 2026 (`27be706` "Restore unit-only Job Check flow")** — the current state on `develop`. Do not "fix" it back from memory; verify `app/Models/JobSchedule.php`. Latest client feedback on the Jayadi CT mixed-rental case (`JKT-CA/26-06/0001`) confirmed that one room can contain both Unit + Refill and Unit Only rentals. Unit + Refill must continue through the CSR service chain after first service, while Unit Only must continue as `Job Check` with IR document numbering after install. Do not collapse Unit Only into the CSR chain.
- **Material-flow bypass is separate and preserved.** Unit-only check jobs and remove jobs still skip material assign via `JobSchedule::skips_material_assignment` accessor + server-side `JobScheduleController::jobScheduleSkipsMaterialAssignment()`. The list UI reads `data-skips-material`; do not rely only on a display-label substring for workflow gates.
- `service` = ad-hoc/manual service; `service_routine` = auto-generated from a contract's periodic schedule (`ServiceSchedulingService` / `PeriodicJob`). Refill-bearing services render the `customer_service_report` (CSR) document; Unit Only check schedules render the `installation_report` (IR) document.
- ⚠️ **Those two types carry different labels — do not collapse them into one "Service" row again.** `getDisplayTypeAttribute()` maps `service` → `Service` and `service_routine` → `Service Routine` (plus `service_first` → `Service Pertama (CSR)`). The `Service Routine` string has been in the map since the initial commit and is asserted by `JobScheduleDisplayTypeTest::test_mixed_unit_and_refill_service_still_displays_as_service`. This table used to show a single `Service` row for both, which did not match the code (found 11 Sep 2026 via QA job `SBY-CSR/26-09/0028`, whose `display_type` is `Service Routine`). Whether the client actually wants `Service Routine` as the visible wording was never confirmed — that would be a code + test change needing explicit approval, not a doc edit.
- Unit-only periodic jobs keep the **IR** document-number prefix even though their stored `type` is `service_routine` — prefix and type intentionally differ; do not "fix" the prefix.
- Locked by `tests/Unit/JobScheduleDisplayTypeTest.php` and `tests/Feature/JobScheduleCheckMaterialBypassTest.php`. If you touch the logic, update those tests and confirm they pass.

## Catalyst Import — Product / Rental Steps Are Disabled

Catalyst import (`catalyst:import-masters`, source = SQL Server `PinkAds` via `CATALYST_SOURCE_*`) still covers 37 steps, but the ones producing Product Structure, Produk, and Rental are **switched off** since 24 Aug 2026. Those tables are now seeded from the client's `Master Product.xlsx` through the root `aroma_fresh_bootstrap.sql` — see the "Product / Rental Master Data Source" section in the root `CLAUDE.md`.

Where the switches live:

| File | Role |
|---|---|
| `CatalystMasterDataImporter::DISABLED_STEPS` | The 7 disabled steps. Enforced in `resolveSteps()`, which every path funnels through. **Empty this array to re-enable.** |
| `CatalystMasterDataImporter::noValidStepsMessage()` | Explains *why* a requested step was refused instead of the generic "No valid import steps were requested". |
| `CatalystImportConsoleService::DISABLED_COMMANDS` | Artisan commands that write to product/rental tables **without** going through the importer (`catalyst:backfill-*`, `normalize-rental-detail-duplicates`, `repair-merged-rental-details`, `bootstrap-fresh`). |
| `CatalystImportConsoleService::markDisabledActions()` | Auto-tags any console action whose commands hit a disabled step or command — 11 of 33 today. |
| `CatalystImportController::run()` | Server-side refusal, so a forged POST cannot bypass the greyed-out button. |
| `CatalystMigrationExecutor::excludedSteps()` | Full Migration exclusions = its own warehouse steps **merged with** `DISABLED_STEPS`; the list is not duplicated. |

Rules when working here:

- Do **not** re-add a manual `'disabled'` key to a console action — detection is automatic. If you add an action that legitimately must run, it will be blocked only if it references a disabled step/command.
- A step that depends on a disabled one still works: `--step=contract_rentals` resolves fine, it just no longer drags `master_rentals` in.
- ⚠️ **Rental mapping needs the `rental_code` fallback — do not route it back through the map.** The `MsProduct → master_rentals` entries in `source_import_maps` are written **only** by the disabled `master_rentals` step, so on any fresh import that map is empty and *every* row of `quotation_rentals`, `quotation_details`, and `contract_rentals` failed with "Master rental missing" — 100%, not a partial skip. That is why imported SQ and contracts had no rentals at all, and why `job_advice_rooms` (which reads those two tables) came out empty too. All three now resolve through `CatalystMasterDataImporter::resolveMasterRentalId()`, which tries the map first and falls back to `master_rentals.rental_code`. The fallback is exact, not approximate: the old `master_rentals` step used `makeKey(ProductCode)` as the map key *and* as `rental_code`. Measured against the live Catalyst source on 14 Sep 2026 — **99.9% of source rows** match (SQ 46 609/46 667, contracts 38 554/38 597; 18 unmatched codes total, several of them junk like `TEST`/`TEST2`), and **zero** codes differ by letter case alone. Locked by `tests/Feature/CatalystMasterRentalFallbackTest.php`. Re-measure any time with `php artisan catalyst:audit-rental-coverage` (read-only; needs the `sqlsrv` driver, or `--skip-source` without it).
- ⚠️ **`quotations` runs before `contracts`, so `existing_contract_id` cannot be resolved inline.** `resolveQuotationExistingContractId()` reads the `MKTContractHd → contracts` map, which is still empty at that point in a from-scratch import, so every renewal SQ got `existing_contract_id = NULL` — the "Nomor Contract" row on the SQ page is guarded on that column and disappeared entirely. The `quotation_existing_contracts` step (placed right after `contracts`) redoes the resolution once the map exists. Do not "simplify" it back into the `quotations` step. Locked by `tests/Feature/CatalystQuotationExistingContractStepTest.php`.
- `catalyst:backfill-rental-material-options` needs an `MsRentalBOMDt` export; the Excel's Material column is category-level, so `rental_detail_materials` cannot be filled from it.
- `export_warehouse_links` and `export_rental_materials` remain enabled (read-only CSV exports).
- Locked by `tests/Feature/CatalystDisabledActionTest.php` (8 tests): each disabled step is refused, `--exact-steps` too, a full run never carries one, a dependent step still runs without dragging one in, the 11 console actions are flagged automatically, unrelated actions stay enabled, and the controller refuses the POST without running any command. Update it if you change the switches.

## API Patterns In This Codebase

Auth:

- Public `POST /api/login` and `POST /api/logout` are defined near the top of `routes/api.php`.
- `AuthController::apiLogin()` accepts `email` and `password`, finds users by email or username, validates active/frozen/access-time checks, creates a Sanctum token named `mobile-app`, and returns `status`, `message`, `token`, and `user`.
- Protected mobile routes are inside `Route::middleware('auth:sanctum')`.

Mobile routes:

- Main mobile routes are grouped as `Route::prefix('v1/mobile')->name('mobile.')` inside the Sanctum group.
- There is also a lower `Route::prefix('v1/mobile')->middleware('auth:sanctum')` block containing alternate routes for arrived-at-location, validate-serial-number, unit scan/save, serial-number check, verify, and leave.
- There is a legacy `v1/mobile` group inside the protected API block. Check for duplicate paths before adding routes.

Response shape:

- Mobile controllers commonly return JSON with `status`, `message`, and `data`.
- Dart repositories read `response.data['data']` for lists and detail objects, so preserve that shape when editing mobile endpoints.

Permissions:

- Middleware aliases are registered in `bootstrap/app.php`: `role`, `permission`, `module.access`, `data.restriction`, login/download/upload/page/report logging, and frozen-account/login-restriction checks.
- `CheckPermission` allows Admin and Management roles before checking `hasAnyPermission()`.

Scheduler:

- `bootstrap/app.php` schedules `contracts:auto-renew` and `finance:auto-generate-invoices`. `job-schedules:update-expected-dates` is deliberately unscheduled (12 Dec 2026).

## Server Side Of Mobile Job Flow

Concrete methods used by mobile:

- `getTodayJobs()` loads authenticated user team IDs, filters `JobSchedule` by active team assignments, excludes `completed`, `done_job`, `selesai`, `suspend`, `dpf`, `undone`, and `meninggalkan_lokasi`, then maps results with `mapJobToArray()`.
- `getJobDetail()` and `getJobRooms()` provide detail and room payloads for `JobDetailPage`.
- `getJobMaterials()` and `confirmMaterials()` support material checklist paths.
- `MaterialVerificationController@getMaterialsForVerification()` and `verifyMaterials()` support warehouse pickup verification and move job status toward `barang_diambil`.
- `arrivedAtLocation()` receives latitude/longitude and updates arrival state.
- `startWork()` updates work-start state.
- `validateSerialNumber()` checks scanned/manual serial numbers against the job.
- `getUnitByQrCode()` and `saveScannedUnit()` support QR/unit capture.
- `completeRoom()` receives room completion data and optional files.
- `verifyJob()` receives notes, signature, PIC name, PIC photo, and `cannot_complete_all_rooms`; helper methods in the controller handle partial completion/follow-up work.
- `leaveLocation()` and `swapSerialNumber()` support leaving and replacement flows.

## Commands

Run from `server/`:

```bash
composer install
npm install
composer run dev
php artisan serve
php artisan queue:listen --tries=1
npm run dev
npm run build
php artisan test
vendor/bin/pint
docker compose up -d
```

`composer run dev` runs Laravel serve, queue listener, Pail, and Vite via Concurrently.

## Server Safety

- `database/migrations/` holds incremental migrations only (~25 files); the base schema is not reproducible from them. Inspect SQL dumps, models, and live schema context before schema edits, and add new changes as a migration here.
- Do not run repair/backfill/import commands with write/apply options unless the user explicitly asks.
- Before editing job, room, material, serial number, verification, or partial-completion behavior, inspect `../mobile/lib/features/jobs/data/jobs_repository.dart` and `../mobile/lib/services/sync_service.dart`.
- Do not commit `.env`, `.env.backup`, SQL dumps, `dump.rdb`, storage logs, uploads, or cache contents.
