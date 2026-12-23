# MedAsset - Elements for the Assignment 3 delivery

Prepared on 2026-12-21 for the published version (branch
`assignment-3`, migration 002). The Assignment 2 version of this file is
in the Git history (commit `ad7fa3f`).

## 1. Application and API

- Application: `https://gnomo.fe.up.pt/~up202400750/medasset/`
- API base URL: `https://gnomo.fe.up.pt/~up202400750/medasset/api/v1` (API.md; every request needs an
  API key, so it is meant for PharmaFlow, not for a browser)

Access requires the FEUP network or the FEUP VPN: `gnomo.fe.up.pt` has
no public DNS record (DEPLOYMENT.md, step 10).

Demonstration accounts (fictional people). Their passwords are not in
this repository; they are given in the delivery report.

| Username | Name | Role |
|---|---|---|
| `demo.nurse` | Ana Ferreira | Healthcare Professional |
| `demo.manager1` | Rui Matos | Clinical Engineering Manager |
| `demo.manager2` | Marta Lopes | Clinical Engineering Manager |
| `demo.technician1` | Carlos Pinto | Maintenance Technician |
| `demo.technician2` | Sofia Reis | Maintenance Technician |

## 2. What Assignment 3 adds

| Element | Decisions |
|---|---|
| Departments and equipment types (migration 001); five infusion pumps EQ-0007 to EQ-0011 | D022 |
| REST API for PharmaFlow with one API key per client and permissions per client: `GET /api/v1/status`, `GET /api/v1/equipment`, `POST /api/v1/fault-reports` | D021, D023 to D025, D028 to D030 |
| MedAsset as a client of PharmaFlow's `GET /api/v1/equipment-demand`: dashboard section "Infusion pump demand" | D026, D027 |
| External fault reports (migration 002): technical account per API client (cannot sign in), idempotency key, same equipment locking and pending rule as the web form | D028 to D030 |
| Publication with a verified backup and a restore rehearsal before each migration | DEPLOYMENT.md |

## 3. Database structure

PostgreSQL 17, schema `medasset` (D019), defined in
`database/schema.sql` (migrations in `database/migrations/`).
Availability is not stored: an item is Unavailable while one of its work
orders is not approved (SPEC.md section 5.7).

| Table | Content |
|---|---|
| `schema_migrations` | Applied migrations (`001_departments_and_equipment_types`, `002_external_fault_reports`) |
| `departments` | Department codes shared with PharmaFlow (`ICU`, `CARD`, `ED`, `RAD`, `ONC`) |
| `users` | Accounts with one role; only bcrypt hashes; role `external_system` for the technical account of an API client |
| `equipment` | Inventory with department and equipment type |
| `fault_reports` | Reports, from the web form or from PharmaFlow |
| `work_orders` | One work order per report; states and approval |
| `external_fault_reports` | For a report from PharmaFlow: client, idempotency key, request hash, PharmaFlow user (username, role, department) |

## 4. Integration features and how to see them

| Feature | Priority | Where |
|---|---|---|
| PharmaFlow warns the nurse when no infusion pump is available (uses `GET /api/v1/equipment`) | Must have | PharmaFlow, new medication order |
| MedAsset shows, per department, the open medication orders that need an infusion pump | Must have | MedAsset, `demo.manager1`, Dashboard, "Infusion pump demand" |
| PharmaFlow shows the equipment of a department (uses `GET /api/v1/equipment`) | Should have | PharmaFlow, Ward equipment |
| A fault reported in PharmaFlow creates a fault report and a work order in MedAsset | Should have | MedAsset, `demo.manager1`, Work Orders (for example, work order #11, "Via PharmaFlow") |

## 5. Dependency on PharmaFlow during the assessment

**Features that work on their own** (MedAsset only): sign-in, inventory
and equipment details, fault reports from the web form, the maintenance
workflow (assignment, intervention, completion, return-to-service
approval), the dashboard counts and indicators, the infusion pump counts
of the "Infusion pump demand" section (they come from MedAsset), and the
API that MedAsset provides (`GET /api/v1/equipment`,
`POST /api/v1/fault-reports`), which answers whether or not PharmaFlow is
online.

**Features that depend on PharmaFlow:**

| Feature | What depends on PharmaFlow |
|---|---|
| Open and urgent medication orders in the dashboard section "Infusion pump demand" | MedAsset calls PharmaFlow's `GET /api/v1/equipment-demand` when a manager opens the dashboard |
| Availability warning for the nurse; equipment panel of the ward | Both are PharmaFlow screens; they call MedAsset's API |
| Fault report from PharmaFlow ("Report fault") | Started in PharmaFlow; the work order is then handled in MedAsset like any other |

**When PharmaFlow is unavailable** (no answer within 3 seconds, an error,
an unreadable answer, or a rejected key), MedAsset keeps working: the
dashboard shows "PharmaFlow: Not available" with the reason, "Not
available" in place of the PharmaFlow figures, and keeps the MedAsset
pump counts and the rest of the page (SPEC.md section 11.4; tested in
`DashboardDemandHttpTest` and `PharmaFlowClientTest`). No fault report
can come from PharmaFlow while it is down; reports from MedAsset's own
form are not affected.

**Access to PharmaFlow:** the PharmaFlow developer confirmed that the
`assignment-3` branch of PharmaFlow is the default branch of its
repository and that the academic report links directly to it. PharmaFlow's
demonstration accounts are not part of this repository and were not
checked by us.

## 6. Verification

- Automated: 632 PHPUnit tests and 3384 assertions on PHP 8.5.12 and
  PHP 8.3.36; 69 checks of the deployment scripts with fictional data
  (DEVELOPMENT.md, "Current results").
- Manual: MANUAL_REVIEW.md (Assignment 2 checks; Assignment 3 checks with
  simulated data and in production, P1 to P6).
- End-to-end test of the integration, complete: a fault reported in
  PharmaFlow on EQ-0001 created work order #11 in MedAsset; EQ-0001 was
  unavailable during the maintenance; the intervention and the manager's
  approval were completed in MedAsset; the PharmaFlow developer then
  confirmed that EQ-0001 is available again in PharmaFlow (Ward equipment
  panel: both ICU pumps available, "2 infusion pumps available in ICU").
  Confirmation received on 2026-12-23; the last check was made by the
  PharmaFlow developer, not by us (MANUAL_REVIEW.md, P6).
- Publication: DEPLOYMENT.md, execution record (backups, restore
  rehearsals, migrations, official verification PASSED on 2026-12-21).

## 7. Screens to capture for Assignment 3

Capture with the VPN on the published URL. The Assignment 2 screens are
listed in the Git history of this file.

| # | Screen | Account | How to reach it |
|---|---|---|---|
| 1 | Dashboard with "Infusion pump demand" (real PharmaFlow data) | `demo.manager1` | "Dashboard" |
| 2 | Work order created by a PharmaFlow report ("Via PharmaFlow") | `demo.manager1` | "Work Orders", work order #11 |
| 3 | Equipment history with the PharmaFlow report | any | Details of EQ-0001 |
| 4 | Dashboard on a phone | `demo.manager1` | Narrow window or phone |

## 8. Known limitations

- The application is reachable only from the FEUP network or VPN.
- The PharmaFlow figures and the features started in PharmaFlow need
  PharmaFlow to be online (section 5).
- The demonstration activity must not be reset before the assessment is
  over: the reset deletes the real integration evidence, including work
  order #11 (DEPLOYMENT.md, "Demonstration activity reset").
- The demonstration passwords are kept as they are (DECISIONS.md D031).
- PharmaFlow does not report Radiology (`RAD`): the dashboard shows
  "Not reported by PharmaFlow".
