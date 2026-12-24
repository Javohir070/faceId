# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

**Biocontrol** — biometric attendance and access-control admin panel. Laravel 12 + Inertia.js + React 19 (JSX), Tailwind + Ant Design 6, integrated with Hikvision Face ID devices over ISAPI. The displayed app name comes from `APP_NAME` (default `EIdora`); the system is called Biocontrol in code and docs.

**All user-facing strings, flash messages, labels, and most code comments are in Uzbek.** Match that when adding features — don't introduce English UI text. Laravel's default validation and login messages come from `lang/uz` (`validation.php` with an `attributes` map of field names, `auth.php`); `config/app.php` pins `locale` to `uz` on purpose, ignoring `APP_LOCALE`. A new form field that relies on default messages needs an entry in that `attributes` map (`UzbekValidationMessagesTest`).

## Commands

```bash
composer dev
```

Runs `php artisan serve` + `queue:listen` + `schedule:work` + `npm run dev` concurrently. Nothing needs the queue worker any more. The scheduler matters: `devices:process-removals` finishes removing deleted employees and cleared faces from terminals. Sync and transfer themselves run synchronously inside the HTTP request (see Hikvision below).

| Task | Command |
|------|---------|
| Tests | `composer test` (clears config cache first — plain `php artisan test` can pick up cached MySQL config) |
| Single test file | `php artisan test tests/Feature/Admin/EmployeeAdminTest.php` |
| Single test method | `php artisan test --filter=test_employee_can_be_created` |
| Format | `vendor/bin/pint` (default Laravel preset, no `pint.json`) |
| Build assets | `npm run build` |
| Migrate | `make m` / fresh+seed: `make m-f` |
| Clear caches | `make o-c` |

Artisan commands specific to this project:

- `devices:ping` — background online/offline check (scheduled)
- `devices:pull-events` — pull access events from devices (scheduled, backup channel)
- `devices:stream-events` — long-running realtime alertStream listener; **run in its own terminal**. The scheduler only ever starts it as `devices:stream-events --ensure` (a no-op while a manager is alive), and only when `HIKVISION_ALERT_STREAM_AUTOSTART=true` — never schedule it without `--ensure` (see the comment at the bottom of `routes/console.php`)
- `devices:pull-employees {device?}` — import employees from a device
- `devices:process-removals` — remove deleted employees from terminals that did not answer at delete time (scheduled every minute)
- `erp:push-attendance`, `erp:sync-devices`, `erp:sync-employees` — ERP integration with one organisation gateway key (`ERP_ATT_*`, `ERP_SYNC_*`), all scheduled every minute only when `ERP_ATT_ENABLED=true` (employees also need `ERP_SYNC_EMPLOYEES=true`, off by default), each with `--force` and a cache backoff (`ErpBackoff`) after 401/429/5xx/network errors. Passes and terminals go only for **one department**, `ERP_ATT_DEPARTMENT_ID` (empty = nothing is sent): the key belongs to one ERP organisation while terminals are shared, and the ERP accepts a stranger's pass as "unmatched", so it would never reach its own organisation. Other departments' passes stay unmarked; connecting several is designed in `docs/superpowers/specs/2026-12-24-erp-tashkilotlar-davomati-design.md`, not built. Passes (5/75, last 45 days, `employee_no` = a 14-digit JSHSHIR of that department's employee) go per device IP, ≤500 per request, marking `access_controller_events.erp_sent_at`/`erp_status`. Devices are registered by IP (`PUT /ext/att/v1/devices/{ip}`) through the `erp_device_syncs` outbox filled by `Device` model events, once an employee of that department has passed through them; a removed IP becomes `DISABLED`. Employees are read every `ERP_SYNC_EMPLOYEES_INTERVAL` minutes and upserted by JSHSHIR (`erp_person_id`); one missing from the list is deactivated (`erp_deactivated_at`, validity ends), never deleted, and removed from its online terminals — a third exception to "employees never auto-sync to devices". Guards skip deactivation on a partial, changing or empty list or when more than half disappear. PINFL and the key never reach the log. See [docs/erp-attendance.md](docs/erp-attendance.md)
- `employees:notify-expiry`, `telegram:daily-digest`, `telegram:set-webhook {url?}`
- `db:backup` — monthly gzipped `mysqldump` of the database into `storage/app/private/db-backups` (keeps `DB_BACKUP_KEEP`, default 12; Telegram to super-admins), scheduled on the 1st at 04:00. Separate from the daily Spatie `backup:run` (whole project + DB). Super-admins list and download them at Admin → Sozlamalar → Zaxira nusxalari (`/admin/backups`): guarded by `role:super-admin` + `password.confirm`, not by a permission row; the web server reads the files only if `DB_BACKUP_GROUP` is set. See [docs/database-backup.md](docs/database-backup.md)

## Request layering

Every admin resource follows the same chain — don't shortcut it:

```
routes/web.php  →  Controller  →  Service  →  Repository (interface)  →  Model
                     ↑ FormRequest        ↑ bound in AppServiceProvider
                     ↓ Inertia::render / redirect()->with('success'|'error')
```

- Repository interfaces live in `app/Interfaces/`, implementations in `app/Repositories/`, and the binding map is the `$repositories` array in `app/Providers/AppServiceProvider.php`. A new repository must be registered there.
- Controllers inject services via constructor promotion; they never touch Eloquent for writes.
- Validation always lives in a `FormRequest` (`app/Http/Requests/`), except list-filter validation which controllers do inline via a private `filterRules()` method (see `EmployeeController`).
- Responses to Inertia pages are `Inertia::render('Admin/<Resource>/<Page>', [...])`; mutations redirect back with a `success` or `error` flash.

## Permissions — the wiring ritual

`config/menu_permissions.php` is the single source of truth. Permission names are **Uzbek display strings** (`'Xodimlar'`, `'Qurilmalar'`), not slugs. Adding or renaming a permission-guarded resource means touching all of these:

1. `config/menu_permissions.php` — add the key
2. `routes/web.php` — `->middleware('permission:'.$menuPermissions['<key>'])`
3. `app/Http/Middleware/HandleInertiaRequests.php` — add to the shared `can` map
4. `resources/js/config/adminNav.js` — sidebar entry (filtered by `can`)
5. `resources/js/routes.js` — URL builders (see below)
6. `database/seeders/DatabaseSeeder.php` picks it up automatically from config, but existing installs need a **migration** that creates the permission row (see `2026_08_03_161000_add_groups_permission.php` for the pattern)

`super-admin` gets every permission. The `user` role is defined by `menu_permissions.user_role`: full access to employees, groups, reports, event pull, notes, schedules, sync and attendance, view-only on devices, and no categories, permissions or employee pull (`2026_11_02_120000_grant_default_user_role_permissions.php`, `2026_11_03_100000_remove_extra_permissions_from_user_role.php` and `2026_11_04_100000_grant_event_pull_to_all_roles.php` bring existing installs in line). `'Event tortish'` is its own sidebar item, granted to every role by that last migration; a scoped user can only pull from their own devices (`AssignedDevicesScope`, `VisibleDevice`).

**Action permissions.** The permission in `resources` means *view*. Creating, editing and deleting are separate permissions in `menu_permissions.actions` (`'Xodimlarni qo‘shish'`, `'Xodimlarni tahrirlash'`, `'Xodimlarni o‘chirish'`), for categories, devices, departments, groups, schedules, employees, notes, users, roles and permissions. Enforce them twice:

- **Server:** `->middlewareFor(['create', 'store'] / ['edit', 'update'] / 'destroy', 'permission:…')` on the resource route (they stack on the view permission). Extra destructive routes need the delete permission too: bulk-destroy, `employees.remove-devices`, `devices.clear`, `devices.remove-employees`. Connect, disconnect, open, restart and sync on a device need the edit permission too; only ping stays under the view permission. Employees are pulled only from the `'Xodim tortish'` page, not from a device's actions.
- **UI:** the shared `can` prop has `employees.create` / `.edit` / `.delete` keys. Pass `resource="employees"` to `PageHeader`, `TableShell`, `EmptyState`, `ResourceActions`, `ShowHeader` / `ShowPage` and they hide the buttons; elsewhere check `can['employees.delete']`.

A new action-guarded resource means a key in `actions`, the route middleware, and a migration that creates the rows (see `2026_11_02_100000_add_action_permissions.php`, which grants them to everyone holding the view permission so nobody loses access on deploy). Roles are edited as a matrix on the role form (`RoleService::permissionMatrix()`). `InteractsWithPermissions` grants a resource's action permissions along with its view permission; revoke them to test the restricted case (`ActionPermissionsTest`).

## Department scoping

`Employee`, `Report` and `Group` boot `BelongsToDepartmentScope` as a **global scope**: any user whose role is not `super-admin` (`User::isDepartmentScoped()`) only ever sees rows matching their `department_id`, and sees nothing if their `department_id` is null. `Note` has no `department_id`; it boots `BelongsToEmployeeDepartmentScope`, which applies `whereHas('employee')` so the employee's scope decides. Consequences:

- Cross-department lookups need `withoutGlobalScopes()`. Device imports are system-level facts and bypass the scope even when a scoped user starts them: `ReportService` resolves the employee and de-duplicates unscoped, and `EmployeePullService` finds existing cards unscoped (but skips, rather than edits, another department's employee).
- The `exists:` validation rule queries the table directly and **ignores global scopes** — validate references to scoped models with a closure over `Model::query()` (see `StoreNoteRequest`).
- New models holding a `department_id` should probably add the same scope; models that belong to an employee should use `BelongsToEmployeeDepartmentScope`.
- Store/update requests merge the scoped department via `App\Http\Requests\Concerns\MergesScopedDepartmentId`. The employee form and the group drawer receive `departmentLocked` and show the user's department read-only instead of a select; `DepartmentIsolationTest` walks the pages a scoped user can open and asserts another department's employee never appears.
- Delete guards counting employees (`hasEmployees` on schedules and departments) use `withoutGlobalScopes()`: general schedules are shared across departments, so a scoped count would miss other departments' employees and hit the foreign key.
- `Schedule` boots `VisibleSchedulesScope`. `department_id = null` means a general schedule: created by super-admin, visible to everyone, changed only by super-admin. A schedule with a `department_id` is created by that department's user, and any user of the department can change it. `Schedule::canBeManagedBy()` guards update and delete; other departments' schedules return 404. `Employee::schedule()` is unscoped so attendance never loses a schedule, and `schedule_id` is validated with `App\Rules\AvailableSchedule` (general or the employee's department).

`Device` boots `AssignedDevicesScope` the same way: a non-super-admin sees only devices they created (`devices.user_id`) or that are linked to them (`device_user` pivot, `User::assignedDevices()`, managed from the link icon on Admin → Foydalanuvchilar). With no logged-in user (console, queue worker, webhook) the scope is a no-op, so background channels keep working on every device. Validate device ids with `App\Rules\VisibleDevice`, not `exists:devices`. Cleanup after an employee is deleted or its face cleared uses `withoutGlobalScopes()` so it reaches every synced device, not just the ones the acting user can see.

## Hikvision integration

Full reference: [docs/hikvision-integration.md](docs/hikvision-integration.md).

Device credentials (IP, port, https, user, encrypted password) live in the `devices` table via Admin → Qurilmalar — **not in `.env`**. `config/hikvision.php` only holds timeouts, intervals, and webhook/ISAPI defaults.

`employees.card` holds the employee's **JSHSHIR** and is the terminal's `employeeNo`; events resolve to employees through it. The UI calls it "JSHSHIR", never "Karta": no physical cards are issued, so the terminal's separate Card field stays unused. A new or changed number must be exactly 14 digits, but device imports and older rows may hold other lengths, so an unchanged number is not re-validated on edit. It is personal data: Telegram messages show names only. Keep the column name, renaming it would touch the event link and every sync path.

```
Controller / Console command
        ↓
EmployeeSyncService · HikvisionDeviceService · HikvisionUserService · EmployeePullService
        ↓ (queued jobs in app/Jobs/Hikvision/)
IsapiClient          ← HTTP Digest auth wrapper around Laravel Http
        ↓
Hikvision device (ISAPI)
```

**Employees never auto-sync to devices.** Creating or editing an employee only writes the database; pushing to hardware happens exclusively through Admin → Sinxronizatsiya or a device's Sync action. Preserve this — flash messages tell operators so explicitly.

There are two deliberate exceptions. The first is the legacy API, `POST /api/legacy` (`LegacyApiService`, [docs/legacy-api.md](docs/legacy-api.md)). It reproduces the old system's `api.php` request/response format for external systems.
- `add_employee` writes to every terminal synchronously, and `delete_employee` removes from them before deleting.
- Only IPs in `LEGACY_API_ALLOWED_IPS` may call it. The IP comes from `App\Http\ClientIp` (`REMOTE_ADDR`; `X-Forwarded-For` only behind a loopback proxy), not `$request->ip()`, because `trustProxies('*')` makes `X-Forwarded-For` spoofable. Use the same helper anywhere an IP grants access.
- Scramble can't infer its raw-JSON body, so its `/docs/api` entry (request and response examples per `action`, the 403) is written by hand in `App\OpenApi\LegacyApiDocumentation`. Keep it in sync with the service.
- It bypasses global scopes.
- Its English alert strings and string-typed numbers are intentional: don't translate or "fix" them.

The second exception is the **integration API** (described below with the other outward channels): an employee added or edited through it is written to the API user's terminals in the same request.

The second outward channel is the **directory API**, `GET /api/v1/departments|groups|employees` (`App\Http\Controllers\Api\V1\DirectoryController` → `DirectoryApiService`, [docs/directory-api.md](docs/directory-api.md)). Read-only, HTTP Basic (`directory.api` → `VerifyDirectoryApiAuth`, credentials in `config/directory_api.php`; either one empty means the API is closed, never open). Raqamli Idora pulls the employee list through it and matches people by `employees.card` (JSHSHIR). It bypasses global scopes on purpose, so a department-scoped session in a browser cannot change what an external system sees. Faces are never exposed. Note for anyone mapping the two systems: a `department` here is an *organization* (Agentlik, Fond, …) and a `group` is the actual unit — the external system's "department" maps to our **group**.

The third is the **parking API**, `GET /api/parking/employees` (`App\Http\Controllers\Api\ParkingController` → `ParkingApiService`, [docs/parking-api.md](docs/parking-api.md)): only `id`, `fish`, `jshshir`, with `search` and paging. Unlike the directory API, it logs in as a **panel user**: HTTP Basic with that user's email and password, checked per request without a session (`api.user:parking` → `AuthenticateApiUser`, `Auth::guard('web')->once`; the route parameter is the `menu_permissions.api` key), and the role must hold `'Parking API'` (`menu_permissions.api`, not a menu item; its own "Tashqi API" group on the role form, left out of "Hammasini belgilash"). Failed attempts are capped per normalised email + IP (5/min) and per IP (20/min); a request without credentials gets the 401 challenge and is not counted. The service drops `BelongsToDepartmentScope` on purpose: parking covers the whole building, while the user form still makes every non-super-admin pick one department.

The fourth is the **integration API**, `GET|POST /api/integration/employees`, `GET|PUT|PATCH|DELETE /api/integration/employees/{jshshir}` and `POST /api/integration/employees/{jshshir}/extend` (`IntegrationEmployeeController` → `IntegrationEmployeeService` → `EmployeeService` + `EmployeeSyncService`, [docs/integration-api.md](docs/integration-api.md)). Other systems list their department's employees (`search` + paging, same fields as the create response; `status=expired|expiring|active|upcoming` filters through `Employee::scopeValidity()`, like the panel) and add, edit and delete employees through it. `extend` changes only `valid_from`/`valid_to` (`valid_to` must be in the future), pushes to the user's terminals like edit, and returns the new `status`. `GET /api/departments` (`Api\DepartmentController`, same middleware) returns **every** department in the `/api/v1/departments` shape, so the integration user needs no `DIRECTORY_API_USER`; department names are not personal data, employees stay department-scoped: `GET /api/departments/{id}` adds the department's employees (same list, filters and `ListIntegrationEmployeesRequest` as `/api/integration/employees`) only for the user's own department, another department is 403 `OTHER_DEPARTMENT`. `GET /api/groups` (`Api\GroupController`, optional `department_id`) is whole-organisation too, in the `/api/v1/groups` shape; `GET /api/groups/{id}` adds the employees directly in that group (not its child groups) under the same rule as `/api/departments/{id}`. `GET /api/devices` (`Api\DeviceController` → `IntegrationDeviceService::devices()`) lists only the API user's own terminals (`AssignedDevicesScope`, the same set the API writes to) with their IP (`ip`, `null` when empty) but without port or credentials; `GET /api/devices/{id}` returns one of them, any other id is 404. `GET …/{jshshir}` (`details()`) adds department/group/schedule names, validity status, the face as a `data:` URI (MIME sniffed, since stored base64 has no prefix) and the employee's terminals visible to the API user. This is the only API that returns a face; keep it out of the list.
- It uses the same panel-user login (`api.user:integration`, permission `'Integratsiya API'`) plus `EnsureApiUserHasDepartment`: a scoped user without a department gets 403 `NO_DEPARTMENT`. Write routes (POST, PUT/PATCH, extend, DELETE) give a super-admin 403 `SUPER_ADMIN` even with a department, because the scopes below are off for them and a write would reach every terminal. Read routes use `EnsureApiUserHasDepartment:read`, which lets a super-admin through (department or not) to read the whole organisation; the employee list takes `department_id` (`ListIntegrationEmployeesRequest::isOtherDepartment()` gives a scoped user 403 `OTHER_DEPARTMENT` for anyone else's) and `group_id` (employees directly in that group; `isOtherDepartmentGroup()` gives the same 403), and `/api/departments/{id}` filters employees by `{id}` explicitly since a super-admin's list is unscoped.
- Unlike parking, it keeps the global scopes on purpose. A new employee lands in the user's department, and another department's employee is a 404 (`FindsIntegrationEmployee`, in the FormRequest's `authorize()`, so 404 comes before 422). Create and edit push to the user's devices only (`AssignedDevicesScope`) via `transferOne()`.
- Delete removes the employee from every linked device through `EmployeeSyncService::removeFromLinkedDevices()`, which drops `AssignedDevicesScope` but only for the employee's own `device_employee` links. `removeFromDevices()` serves panel picks and stays scoped, and `RemoveEmployeeDevicesRequest` validates with `VisibleDevice`: unscoping it once let a forged id delete from a foreign terminal. If any device fails, the employee stays in the database and the API returns 502: nothing is left for the background, because `ok: true` means the person is off every terminal. A terminal that rejects the delete is asked whether it still has the person (`HikvisionUserService::removeUser()`, shared with the panel). Connection errors reach the panel and the API only as `EmployeeSyncService::failureMessage()` text, without the terminal's address; the raw text goes to the log.
- `POST …/employees/{jshshir}/sync` pushes one employee again to the user's terminals (409 `EMPLOYEE_INACTIVE` if ERP deactivated them), and `POST /api/devices/{id}/sync` (`IntegrationDeviceService::sync()`) pushes the department's employees to one terminal in 20-second chunks; the client repeats with `after` = `next_after` until `done`. It skips expired and ERP-deactivated employees, never removes anyone, and stops with 502 as soon as the terminal stops answering, so the unfinished employee comes first on resume. `problems` carries `employee_id` and a reason, never a name or JSHSHIR.
- The schedule comes from `INTEGRATION_API_SCHEDULE_ID` (`config/integration_api.php`; 503 if missing or not general / the user's department), and the face arrives as base64 (`App\Rules\Base64Image`).

**Device management over the API** (`POST /api/devices`, `PATCH|DELETE /api/devices/{id}`, `POST /api/devices/{id}/connect`, `GET /api/categories`; `Api\DeviceController` → `IntegrationDeviceService`) is written up with the employee endpoints in [docs/tashqi-tizim-integratsiyasi.md](docs/tashqi-tizim-integratsiyasi.md), the one document handed to an external system. `ExternalIntegrationScenarioTest` walks its sequence against a fake terminal; keep the two in step.
- The system that connects is the ERP, which also has its own sync (`erp:*`). Devices and passes coexist, but employees need one owner. Decided 2026-12-22: the ERP writes them through this API, so `ERP_SYNC_EMPLOYEES` defaults to `false`; with it on, an employee deleted over the API is recreated from the ERP list. Section 11 of the document covers it, `ErpApiCoexistenceTest` pins the behaviour. That section also gives the exact bodies Biocontrol sends to the ERP (`ErpAttendancePushService`, `ErpDeviceSyncService`); update it when they change.
- Device writes need their own permission, `'Qurilmalar API'` (`menu_permissions.api.devices`, `api.user:devices`), because passes from a listed terminal IP are trusted. Categories and both sync endpoints stay under `'Integratsiya API'`. Super-admin gets 403 here too.
- Only the user who added a device may change or delete it (403 `NOT_OWNER` for an assigned one, 404 for an invisible one; `FindsIntegrationDevice`). The same IP + port cannot be added twice, checked unscoped under a cache lock, since a duplicate would count every pass twice. `App\Rules\TerminalIp` refuses loopback, link-local and multicast addresses.
- `connect` only checks (`HikvisionDeviceService::checkConnection()`): it never writes the terminal's event address, unlike the panel's connect, and devices are created with `autoconnect = false` for the same reason. Terminals are shared, and that address may belong to another system.
- Delete leaves people on the terminal by default, like the panel's own device delete, and reports how many in `remaining`: two installs may share one terminal, so taking someone off could lock them out of the other system. The external system opts in per request with `?remove_employees=1`: every linked person (all departments, pulled ones too) and every pending removal is taken off first (`DeviceRemovalService::removeEveryone()`, 20-second chunks, 202 until `done`), and if the terminal is offline or refuses, 502 and the device stays.
- A device can vanish while someone is being pushed to it. `pushLocked()` checks the device before writing, `sync()` stops with 404, and after a `remove_employees` delete the person in flight is taken back off (`DeviceRemovalService::takeBackIfEmptied()`); after a default delete the terminal is left alone.
- Port, login and password never appear in a response; login and password never reach the log. `IsapiClient` follows redirects only to the same host, so a fake terminal cannot steer requests past `TerminalIp`. The terminal password is capped at 31 ASCII characters because its ciphertext lives in a `varchar(255)`.

All panel-user APIs (parking, integration and devices) also accept a **Sanctum token** ([docs/api-auth.md](docs/api-auth.md)).
- `POST /api/auth/token` (email + password) issues a token valid for `API_TOKEN_TTL_MINUTES` (default 24 h), and only to a user holding at least one `menu_permissions.api` permission. `DELETE /api/auth/token` revokes the token it is called with.
- `AuthenticateApiUser` takes `Authorization: Bearer` first and falls back to Basic. `App\Services\ApiUserLogin` holds the password check, the shared limiter (token issue and Basic count against the same buckets) and the token lookup (expiry, owner, `last_used_at`, `Auth::guard('web')->setUser()`). The permission is still checked on every request.
- `User::booted()` deletes a user's tokens when the password changes or the user is deleted. `sanctum:prune-expired --hours=24` runs daily.
- The `auth:sanctum` guard is not used.
- On `/docs/api`, `App\OpenApi\ApiUserAuthDocumentation` (a document and operation transformer) adds the `bearerAuth` and `basicAuth` schemes to every route with an `api.user:*` middleware, and `bearerAuth` to the token revoke route. That gives these routes a token/Basic input. Other APIs keep no security entry.

Sync, transfer, device Clear and "remove from device" run **synchronously in the request** (`set_time_limit(0)`) and report counts back in the flash. The Sinxronizatsiya page calls `POST /admin/sync/transfer-one` once per employee × device pair from a progress modal (`ProgressModal`). Event tortish works the same way: `POST /admin/reports/pull-one` reads one device × one day, stops after 20 s and returns `next_position`, and the page continues from it, because a whole range in one request exceeded nginx's 60 s (504). Xodim tortish calls `POST /admin/employees/pull-one` per device × page of employees (`EmployeePullService::pullPage()`, 10 s checked between employees, because faces take most of the time) until `next_position` is null; `devices:pull-employees` still reads a whole device. These three pages are the only place JSX uses raw `fetch`, through `postJson()` in `resources/js/utils/http.js`. Nothing goes through the queue: nothing dispatches the jobs in `app/Jobs/Hikvision/` any more (the `queue*` helpers that did were removed), they stay only for rows left in an old `jobs` table (`RemoveHikvisionUsersJob` and `RemoveHikvisionFacesJob` may still sit in an old `jobs` table, so they skip a card that belongs to an employee again, or an employee who has a face again).

Deleting an employee in the panel (single or bulk) removes them from every linked terminal in the same request, and clearing a face on edit removes only the face the same way (`device_removals.kind`: `user` / `face`; `EmployeeService::updateAndReport()`) (`DeviceRemovalService`, spec `2026-12-02-delete-from-devices-design.md`). `record()` writes one `device_removals` row per linked device in the delete transaction, `process()` then works for at most 20 s, and `devices:process-removals` (every minute, no queue worker) retries the rest. Offline devices are skipped, not called. A connection failure is retried in 1 minute; a rejection after 1, 5, 15, 60 minutes, and from the 10th one daily plus one Telegram message without a name. On a rejection `HikvisionUserService::userExists()` is asked first: a person already missing counts as removed. A wrong terminal password (401) is not a rejection: that device waits 15 minutes. A row is never run while its JSHSHIR belongs to an employee again, and pushing the employee to the device cancels it. `pushToDevice()` and the removal take the same per device and JSHSHIR lock (`DeviceRemovalService::lock()`), and a push that finds the employee deleted meanwhile records a removal instead of a link; keep both when touching either path. Xodim tortish skips people with a pending row on that device or removed from it in the last hour (`blocksPull()`), and faces with a pending face row (`blocksFacePull()`), otherwise they would come back. The face delete endpoint (`FDDelete`) was never confirmed on real hardware, so a face counts as removed only if `faceExists()` does not still find it. The device page lists pending people; a scoped user sees only their own department's. The integration and legacy APIs keep their stricter rule (the employee stays if a terminal fails).

Events arrive through **three independent channels**, all converging on `ReportService`:

1. Webhook `POST /api/webhooks/hikvision/events/{secret?}` → `WebhookController` (secret via header, query, or path; device IP can be trusted instead, read through `App\Http\ClientIp`)
2. `devices:stream-events` — persistent alertStream connection
3. `devices:pull-events` — scheduled polling fallback. It resumes each device from `devices.events_pulled_until`, which only moves after a complete pull, not from the newest stored event: when a terminal comes back after an outage, a live channel may store a fresh event first, and starting from that event would skip everything recorded during the outage

Every night at 01:00 `devices:reconcile-events` (`EventReconciliationService`) re-reads yesterday from each terminal, plus any of the 3 days before it that was not `ok`. It imports whatever is missing and stores per device × day, in `event_reconciliations`, the passes of our employees on the terminal vs the reports in the system. Numbers that are not in `employees.card` are counted as strangers, shown as a count only, because terminals are shared with other systems. The results appear under Event tortish → Solishtirish, where any row can be rechecked, and a new problem is sent once to Telegram via `notifyDevice()`. It only reads from terminals.

Duplicates are expected and de-duplicated inside `ReportService::createFromAccessEvent()` by `(occurred_at, device_id, employee)`. `createFromWebhookPayload()` takes a per-event cache lock so channels arriving at the same moment cannot both insert; this needs a cache store shared between processes (`database` in production, not `array`). The stream and pull channels always record the device's panel IP and pass the `Device` explicitly, because a terminal behind NAT reports its internal IP and several terminals can share one public IP; the webhook still resolves the device by IP alone.

The raw `access_controller_events` rows serve only event-level de-duplication, the live pull and `erp:push-attendance`; reports, attendance and reconciliation read `reports`. `model:prune` (`AccessControllerEvent` is `MassPrunable`) deletes them nightly at 00:30 once older than `HIKVISION_EVENTS_RETENTION_DAYS` (45, never below `AccessControllerEvent::MIN_RETENTION_DAYS`, which is `ErpAttendancePushService::MAX_AGE_DAYS`: pruning earlier loses passes the ERP would still take, and a re-pulled day would be sent again under new ids; the reconciliation window and the first-pull look-back are shorter). The full `payload` and the webhook `Picture` are not stored. A pull counts an event as imported only when it created a new report (`wasRecentlyCreated`), so re-pulling a pruned day reports duplicates, not imports. Deploy note: [docs/hikvision-integration.md](docs/hikvision-integration.md) → "Xom eventlar".

Event times go through `ReportService::localEventTime()`, which converts the device's offset to `hikvision.event_timezone` (`HIKVISION_EVENT_TIMEZONE`, default `Asia/Tashkent`), so a terminal left on its factory UTC+8 zone still records Tashkent time. Entry vs exit comes from the terminal's attendance button (`attendanceStatus`: checkIn/breakIn/overtimeIn → entry, checkOut/breakOut/overtimeOut → exit) and falls back to the device type only when no button was pressed. A device of type `Device::TYPE_BOTH` ("Kirish va chiqish", one terminal for both directions) with no button alternates per employee and work day across all devices — entry, exit, entry… — starting each work day with an entry, shifting night shifts by 12 hours like the attendance grid, and repeating the previous type for a re-scan within 2 minutes (`ReportService::alternatingType()`).

## Reports

`AccessControllerEvent` (raw device event) → `ReportService` → `Report` (normalized entry/exit row). Read-side lives in `ReportQueryService` + `App\Services\Reports\AttendanceCalculator`, driven by the `AttendanceReportType` enum (Entry, Exit, Late, LeftEarly, Present, Absent, WorkTime, Individual). Each type declares its own column set, whether it `requiresSchedule()`, and whether it `requiresBoundedDates()`.

`AttendanceCalculator` handles night shifts by shifting the moment back 12 hours (`shiftMoment()`) so an overnight shift attributes to the correct work date — keep that in mind when touching late/early/worked-seconds math. A schedule's `late_grace_minutes` (0–120, default 0) is only a threshold: `isLate()` decides late vs on time for the Late report, the Davomat grid and the Telegram digest, but a late arrival's duration is still counted from `enter_time` (09:00 + 15 grace, arrived 09:20 → 20 minutes late). `Note` records (`NoteType`: CameLate / LeftEarly / Absent) act as excuses and are joined in to suppress or annotate rows.

The **Davomat** page (`/admin/attendance`, permission `'Davomat'`) is a separate employee × work-day grid built by `App\Services\Attendance\AttendanceGridService` over `AttendancePeriod` (week / 2 weeks / month). Its rules differ from the Reports page on purpose: work days are Monday–Friday only, 1 hour of lunch is subtracted from worked and planned time, any `Note` on a day makes it "Sababli", and days outside an employee's `valid_from_dt`..`valid_to_dt` are not counted. Notes added from this page ("Ariza berish") go through `POST /admin/attendance/notes` and need the `'Izohlar'` permission too. The page builds cells only for the 50 rows on screen. `stats` and `department_counts` are summed from per-employee totals that `AttendanceGridService::page()` caches for 60 s per user scope and period type, so a page click, search or filter change does not rebuild the grid. The period range and an employees/schedules/notes fingerprint are stored inside the cached value, not the key: the `database` store never deletes orphaned keys. A new note or employee edit therefore counts immediately; new punches reach the stats within a minute. The Excel export still builds the whole grid. Spec: `docs/superpowers/specs/2026-10-23-attendance-grid-design.md`.

## Telegram bot

Webhook `POST /api/telegram/webhook` → `TelegramAuthHandler`. Users link a private chat with their panel email and password; the password message is deleted, and 5 wrong passwords lock the chat and the email for 15 minutes. Groups never ask for credentials: a linked user writes `/ulash` in the group (`telegram_groups`, matched by `from.id`), and the group then gets device offline/online alerts for that user's devices.

Every recipient sees only what they could see in the panel. `TelegramNotifier::notifyDevice()` reaches super-admins and users who own or are linked to the device, `notifyEmployee()` reaches super-admins and users of the employee's department, and the daily digest and bot buttons run inside `TelegramNotifier::asUser()` so the global scopes apply as for a logged-in user. The digest skips late/absent on Saturday and Sunday, like the Davomat page.

## Frontend

- **There is no Ziggy.** `resources/js/routes.js` is a hand-maintained map of route names → URL builders and throws on unknown names. Every new named route used from JSX must be added there.
- Nav/permission gating: `getVisibleNavGroups(can)` in `resources/js/config/adminNav.js`.
- Theme: `AdminThemeProvider` syncs `html[data-admin-theme]` with Ant Design tokens; CSS variables live in `resources/css/app.css` and `tailwind.config.js`. Both sides must stay in sync.
- Layout with Tailwind, interactive widgets with Ant Design. Icons come only from `@ant-design/icons` — no Feather/Lucide, no additional UI libraries.
- Navigate with Inertia `Link` / `router` / `useForm`; never raw `<a>` or `fetch` for internal routes.
- Reuse the shared components (`PageHeader`, `TableShell`, `FormCard`, `FormField`, `ShowPage`, `Pagination`, `FlashMessages`, `FaceCaptureField`) instead of re-writing CRUD markup.
- Small reference lists (categories, departments, schedules, permissions) have no Form/Show pages: create and edit happen in a right-side drawer on the index (`FormDrawer` + `useFormDrawer`, `onCreate`/`onEdit` on `PageHeader`/`TableShell`/`ResourceActions`). Their controllers use `Concerns\OpensFormDrawer`; the old `create`/`edit`/`show` routes redirect to the index with `?create=1` / `?edit={id}` so existing links still open the drawer. Groups use the same drawer on their tree index but keep a real Show page; `?create=1` also takes `parent_id` / `department_id` to prefill it.
- Phones: start every form and filter grid with `grid-cols-1` (without it a long `Select` value pushes the page sideways), and give table columns holding names `col-name` (other long text `col-text`). Controls shown only on hover need a touch alternative. Check 320, 375, 768 and 1440 px with long names: only tables may scroll sideways.
- Never edit generated files under `public/build`.

Design rules are specified in [DESIGN.md](DESIGN.md) and [PRODUCT.md](PRODUCT.md), enforced by `.cursor/rules/impeccable-frontend.mdc` and the `.impeccable/` detector.

## Testing

`tests/TestCase.php` deliberately **refuses to run against anything but SQLite** — it deletes `bootstrap/cache/config.php`, forces `sqlite/:memory:`, and throws if `RefreshDatabase` is about to hit a database named like production. Don't weaken this; if a test fails to boot, fix the config, not the guard.

Helpers: `Tests\Concerns\InteractsWithPermissions` (`createUserWithPermissions()` grants everything + `super-admin` so global scopes are bypassed; `createDepartmentUserWithPermissions($departmentId)` for scope tests) and `Tests\Concerns\CreatesTelegramAdmin`.

## Plans and specs

Feature work in this repo is written up first in `docs/superpowers/specs/` (design) and `docs/superpowers/plans/` (implementation), named `YYYY-MM-DD-<feature>.md`. Check there before implementing something that looks like it was already designed.
