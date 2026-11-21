# MedAsset - Elements for the Delivery PDF

Prepared on 2026-11-21 from the deployed commit `ad7fa3f`.
Replace `<user>` with the developer's FEUP username in the PDF only.

## 1. Application URL

`https://gnomo.fe.up.pt/~<user>/medasset/`

Access requires the FEUP VPN or the FEUP network: `gnomo.fe.up.pt` has
no public DNS record (DEPLOYMENT.md, step 10). State this in the PDF,
together with how the professors should open it.

Demonstration accounts (passwords are given separately, never in this
repository; they are in the private file on the server):

| Username | Name | Role |
|---|---|---|
| `demo.nurse` | Ana Ferreira | Healthcare Professional |
| `demo.manager1` | Rui Matos | Clinical Engineering Manager |
| `demo.manager2` | Marta Lopes | Clinical Engineering Manager |
| `demo.technician1` | Carlos Pinto | Maintenance Technician |
| `demo.technician2` | Sofia Reis | Maintenance Technician |

## 2. Database structure

PostgreSQL 17, schema `medasset` (D019), defined in `database/schema.sql`
(D012). Equipment availability is not stored: an item is Unavailable
while one of its work orders has `approved_at IS NULL`.

**users**

| Column | Type | Constraints |
|---|---|---|
| id | bigint identity | Primary key |
| username | varchar(50) | Not null, unique, not blank |
| full_name | varchar(100) | Not null, not blank |
| role | varchar(40) | Not null; `healthcare_professional`, `clinical_engineering_manager` or `maintenance_technician` |
| password_hash | varchar(255) | Not null (bcrypt hash, never the password) |

**equipment**

| Column | Type | Constraints |
|---|---|---|
| id | bigint identity | Primary key |
| code | varchar(30) | Not null, unique, not blank |
| name | varchar(100) | Not null, not blank |
| department | varchar(100) | Not null, not blank |
| location | varchar(100) | Not null, not blank |

**fault_reports**

| Column | Type | Constraints |
|---|---|---|
| id | bigint identity | Primary key |
| equipment_id | bigint | Not null, foreign key to equipment |
| reported_by_user_id | bigint | Not null, foreign key to users |
| description | text | Not null, not blank |
| submitted_at | timestamptz | Not null, default `now()` (UTC) |

Index: `(equipment_id, submitted_at)`.

**work_orders**

| Column | Type | Constraints |
|---|---|---|
| id | bigint identity | Primary key |
| fault_report_id | bigint | Not null, unique (one work order per report), foreign key to fault_reports |
| state | varchar(20) | Not null, default `open`; `open`, `assigned`, `in_progress`, `completed` |
| assigned_technician_id | bigint | Foreign key to users |
| assigned_by_manager_id | bigint | Foreign key to users |
| assigned_at | timestamptz | |
| started_at | timestamptz | |
| corrective_actions | text | Not blank when present |
| completed_at | timestamptz | |
| approved_by_manager_id | bigint | Foreign key to users |
| approved_at | timestamptz | |

Table checks: assignment fields recorded together; required and
forbidden fields per state; approval only on completed orders, with
manager and time together; timestamps in chronological order.
Index: `(assigned_technician_id)`.

Relationships: equipment 1 - N fault_reports; users 1 - N fault_reports
(reporter); fault_reports 1 - 0..1 work_orders; users 1 - N work_orders
(technician, assigning manager, approving manager).

## 3. Screens to capture

Capture with the VPN on the deployed URL, at desktop width (and one
phone-width example). Suggested order follows the main workflow.

| # | Screen | Account | How to reach it |
|---|---|---|---|
| 1 | Sign-in page | - | Open the URL |
| 2 | Sign-in error | - | Wrong password |
| 3 | Equipment inventory (with Available and Unavailable items) | `demo.nurse` | After sign-in |
| 4 | Equipment details with history | any | An item with approved work orders (EQ-0001) |
| 5 | Fault report form | `demo.nurse` | "Report fault" on an available item |
| 6 | Fault report validation message | `demo.nurse` | Submit only spaces |
| 7 | Fault report confirmation | `demo.nurse` | Submit a description |
| 8 | Equipment with pending maintenance (no "Report fault") | `demo.nurse` | Details of the reported item |
| 9 | Work orders list | `demo.manager1` | "Work Orders" |
| 10 | Work order with the assignment form | `demo.manager1` | Open an "Open" work order |
| 11 | Assignment confirmation | `demo.manager1` | "Assign technician" |
| 12 | My Work Orders | `demo.technician1` | "My Work Orders" |
| 13 | Work order in progress with the completion form | `demo.technician1` | "Start intervention" |
| 14 | Completed, awaiting approval | `demo.technician1` | Complete with corrective actions |
| 15 | Return-to-service approval | `demo.manager2` | "Approve return to service" |
| 16 | Dashboard | `demo.manager1` | "Dashboard" |
| 17 | Access denied | `demo.technician1` | `index.php?page=dashboard` |
| 18 | Phone-width example | any | Inventory in a narrow window |
