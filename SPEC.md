# MedAsset - MVP Specification

## 1. Product objective

MedAsset is a web application for managing medical equipment in small
and medium-sized private hospitals.

It centralises equipment information, fault reports and corrective
maintenance records. It enables healthcare professionals to report
malfunctions, clinical engineering managers to coordinate maintenance,
and technicians to record their interventions.

The MVP supports the workflow from fault reporting to approval for
return to service, while keeping equipment availability visible.

Assignment 3 adds an integration with PharmaFlow, another hospital
application that manages medicines and medication orders. The two
applications keep separate code and databases and exchange data through
REST APIs (section 11).

## 2. Target users

### Healthcare Professional

Nurses and clinicians who need to identify equipment, check its
availability and report malfunctions from the point of care.

### Clinical Engineering Manager

Managers who coordinate corrective maintenance, assign technicians
to work orders and approve equipment return to service.

### Maintenance Technician

Technicians who carry out assigned corrective interventions and
record the actions performed on each work order.

## 3. Scope

### In scope

- Centralised equipment inventory with department, location and
  availability.
- Fault reporting with mandatory equipment identification and fault
  description, a report ID and a submission timestamp.
- Work order management, including technician assignment,
  intervention tracking and maintenance history.
- Return-to-service approval by authorised managers.
- Dashboard with equipment availability counts and corrective
  maintenance indicators.
- Shared department codes and equipment types (sections 6.2 and 6.6).
- Integration with PharmaFlow through REST APIs (section 11).

### Out of scope

- Preventive maintenance scheduling.
- Predictive maintenance.
- Spare parts and procurement management.
- Priority scoring and cost tracking.
- Integration with hospital information systems other than PharmaFlow.
- Reassignment of work orders to a different technician.
- Draft saving of corrective actions.
- Comments or additional reports attached to a work order.

## 4. User stories and acceptance criteria

### US1 — Report a fault

**Priority:** Must have
**Role:** Healthcare Professional

As a healthcare professional, I want to report a fault on a specific
piece of equipment, so that clinical engineering is aware of the
malfunction.

**Acceptance criteria**

- AC1.1 — The system requires equipment identification and a fault
  description.
- AC1.2 — On submission, the system generates a report ID and
  timestamp.
- AC1.3 — The report is visible to Clinical Engineering Managers.
- AC1.4 — A new fault report is accepted only when the equipment
  is "Available". Repeated or simultaneous submissions create
  at most one report and one linked pending work order.
  A rejected submission displays a clear explanation.
- AC1.5 — Only Healthcare Professionals can submit fault reports.

### US2 — Assign a work order

**Priority:** Must have
**Role:** Clinical Engineering Manager

As a manager, I want to assign a work order to a technician, so that
corrective maintenance can start.

**Acceptance criteria**

- AC2.1 — Only authorised managers can assign technicians, and only
  to work orders in the "Open" state.
- AC2.2 — The work order appears on the assigned technician's
  task list.
- AC2.3 — The system records the assigned technician and
  assignment timestamp.

### US3 — Record corrective actions

**Priority:** Must have
**Role:** Maintenance Technician

As a technician, I want to record the corrective actions performed,
so that the intervention is traceable.

**Acceptance criteria**

- AC3.1 — Corrective actions are a mandatory field to complete
  the work order. They are submitted together with the completion
  request, and a rejected completion preserves the entered text.
- AC3.2 — Each intervention record identifies the responsible
  technician and completion date.
- AC3.3 — Completed work orders remain linked to the original
  fault report.

### US4 — Approve return to service

**Priority:** Must have
**Role:** Clinical Engineering Manager

As a manager, I want to approve the return to service of a piece
of equipment, so that only verified items are marked as "Available".

**Acceptance criteria**

- AC4.1 — Only authorised managers can approve return to service.
  Any Clinical Engineering Manager can approve, regardless of who
  assigned the work order.
- AC4.2 — Approval requires a completed work order with
  intervention details.
- AC4.3 — After approval, the work order no longer counts as
  pending. Because an equipment item has at most one pending work
  order, its derived availability changes from "Unavailable" to
  "Available". Availability is not stored as a separate value.

### US5 — Check equipment status

**Priority:** Must have
**Role:** Healthcare Professional

As a healthcare professional, I want to check the current status
of a piece of equipment, so that I know whether it is ready for use.

**Acceptance criteria**

- AC5.1 — The inventory shows each item's status with a clear
  text label and colour.
- AC5.2 — Equipment details show the recorded department
  and location.
- AC5.3 — Status reflects the latest approval or fault report
  action.

## 5. Work order lifecycle

### 5.1. Work order states

| State | Meaning |
|---|---|
| Open | The work order has been created and is awaiting technician assignment. |
| Assigned | A manager has assigned a technician, who has yet to start the intervention. |
| In progress | The assigned technician has started the intervention. |
| Completed | The technician has recorded the corrective actions and completed the intervention. |

### 5.2. Creation

Submitting a valid fault report creates a linked work order in the
"Open" state.

The equipment becomes "Unavailable". The confirmation displays
the fault report ID, work order ID and submission timestamp.

### 5.3. Assignment

Only an authorised Clinical Engineering Manager can assign an
open work order to a Maintenance Technician.

Assignment changes the work order state from "Open" to "Assigned".
The system records the assigned technician and assignment timestamp.

The work order appears on that technician's task list.

Assignment is permitted only from "Open" to "Assigned".
Reassignment is outside the MVP scope: once assigned, a work order
cannot be assigned to another technician or returned to "Open".

### 5.4. Starting the intervention

Only the assigned technician can start the intervention.

The technician selects "Start intervention" to change the work
order state from "Assigned" to "In progress".

The system records the intervention start timestamp.
The equipment remains "Unavailable".

### 5.5. Completing the intervention

Only the assigned technician can complete an intervention
that is "In progress".

While the work order is "In progress", the assigned technician
enters the corrective actions in the completion form. The
corrective actions and the completion are saved together when the
technician selects "Complete work order". There is no draft saving.

Corrective actions are mandatory. If validation fails, the work
order remains "In progress", nothing is saved and the form
preserves the entered text.

On successful completion, the system records the corrective
actions and completion timestamp and changes the work order state
to "Completed".

The equipment remains "Unavailable" while awaiting
return-to-service approval.

### 5.6. Return-to-service approval

Only an authorised Clinical Engineering Manager can approve
return to service. Any Clinical Engineering Manager can approve
a completed work order, regardless of who assigned it.

Approval requires a completed work order with corrective
actions recorded.

The system records the approving manager and approval timestamp.
Approval is recorded separately from the work order state,
which remains "Completed".

The interface shows whether a completed work order is
"Awaiting approval" or "Return to service approved".

### 5.7. Equipment availability and pending work orders

Each piece of equipment can have at most one pending work order.

A work order is pending while it is "Open", "Assigned" or
"In progress", or when it is "Completed" and awaiting approval.

A new fault report can be submitted only when the equipment
is "Available".

While a work order is pending, the equipment remains "Unavailable".
The "Report fault" action is disabled, and the equipment details
show the message "Equipment already reported — maintenance pending".

The server must also enforce this rule when processing a submission.
Repeated or simultaneous submissions must create at most one
fault report and one linked work order for the equipment.

Additional problems discovered by the assigned technician during
the intervention are described in the corrective actions record of
the same work order. The MVP does not provide comments or additional
reports for a work order.

After an authorised manager approves return to service, the
equipment becomes "Available" and can receive a new fault report.

Previous reports, work orders, intervention details and approvals
remain available in the equipment's maintenance history.

### 5.8. Permitted transitions

| Action | From | To | Performed by |
|---|---|---|---|
| Submit fault report | — (equipment "Available") | Open | Healthcare Professional |
| Assign technician | Open | Assigned | Any Clinical Engineering Manager |
| Start intervention | Assigned | In progress | Assigned technician only |
| Complete work order | In progress | Completed (awaiting approval) | Assigned technician only |
| Approve return to service | Completed (awaiting approval) | Completed (approved) | Any Clinical Engineering Manager |

Approval does not change the work order state. It records the
approving manager and approval timestamp.

Any other transition is rejected without modifying stored data.

## 6. Entities and relationships

### 6.1. User

Represents a person who uses the application.

Required information includes a unique user ID, name, login
username and role.

The supported roles are:
- Healthcare Professional.
- Clinical Engineering Manager.
- Maintenance Technician.

The system associates reports, assignments, interventions and
approvals with the users responsible for those actions.

### 6.2. Equipment

Represents an individual medical device.

Required information includes a unique equipment ID, a unique
equipment code, name, type, department and location.

The department is one of the departments in section 6.6. The screens
show the department name.

The type is one of: `infusion_pump`, `patient_monitor`,
`defibrillator`, `ventilator`, `ultrasound_scanner`, `ecg_machine`.
The integration with PharmaFlow uses `infusion_pump` (section 11).

Equipment availability is determined by its work orders:
- "Unavailable" when a pending work order exists.
- "Available" when no pending work order exists.

A completed work order awaiting approval counts as pending,
as defined in section 5.7.

### 6.3. Fault Report

Represents a malfunction reported for a specific piece of equipment.

Required information includes a unique report ID, the equipment,
the reporting user, the fault description and submission timestamp.

Each fault report belongs to exactly one piece of equipment
and generates exactly one work order.

### 6.4. Work Order

Represents the corrective maintenance work associated with
a fault report.

Required information includes:
- A unique work order ID.
- The original fault report.
- The current state.
- The assigned technician, assigning manager and assignment timestamp.
- The intervention start timestamp.
- The corrective actions, including any additional problems found
  during the intervention, and the completion timestamp.
- The approving manager and approval timestamp.

Assignment, start, completion and approval information is recorded
as the work order progresses through its lifecycle.

### 6.5. Relationships

- One equipment item can have multiple fault reports over time.
  Each report refers to exactly one equipment item.
- One user can submit multiple fault reports.
  Each report identifies one reporting user.
- Each fault report has exactly one work order.
  Each work order refers to exactly one fault report.
- One technician can be assigned multiple work orders.
  Each work order has at most one assigned technician, and the
  assignment cannot be changed in the MVP.
- One manager can assign multiple work orders.
  Each assignment records the responsible manager.
- One manager can approve multiple completed work orders.
  Each approved work order records one approving manager.

Equipment details provide access to the history of linked reports,
work orders, interventions and approvals.

### 6.6. Department

Represents a hospital department. Each department has a short code
shared with PharmaFlow and a name shown in the interface.

| Code | Name |
|---|---|
| ICU | Intensive Care Unit |
| CARD | Cardiology |
| ED | Emergency Department |
| RAD | Radiology |
| ONC | Oncology |

Each equipment item belongs to exactly one department. A department
can have many equipment items, or none. Users are not linked to a
department.

## 7. Screens and user interactions

### 7.1. Shared interface

The interface uses English, consistent with the Assignment 1 mockups.

The application displays the signed-in user's name and role.
Navigation provides access to the screens permitted for that role.

Equipment and work order states use clear text labels and
consistent colours.

### 7.2. Equipment Inventory and Equipment Detail

All three roles can consult the equipment inventory and details.

The inventory displays:
- Equipment code.
- Equipment name.
- Department.
- Location.
- Current availability.

Selecting an equipment item opens its details and maintenance history.

The history shows linked fault reports and work orders, including
corrective actions, responsible technicians, completion dates and
return-to-service approvals.

Healthcare Professionals can select "Report fault" when the equipment
is "Available".

For unavailable equipment, the reporting restriction and explanation
defined in section 5.7 apply.

### 7.3. Fault Reporting

Healthcare Professionals can report a fault from the equipment details.

The form displays:
- The selected equipment's code and name.
- Its department and location.
- A mandatory fault description.
- A "Submit report" button.

The server validates the equipment, its current availability and
the fault description before accepting the submission.

If validation fails, the form displays a clear explanation and
preserves the entered description.

After a successful submission, the confirmation displays:
- Fault report ID.
- Work order ID.
- Equipment identification.
- Submission timestamp.

The user can return to the equipment details and see the updated
"Unavailable" status.

### 7.4. Work Orders

Clinical Engineering Managers can view all work orders.
Maintenance Technicians can view their assigned work orders.

The list displays:
- Work order ID.
- Equipment code and name.
- Current work order state.
- Assigned technician, when applicable.
- Whether a completed order is awaiting approval or approved.

Selecting an order opens its details, including the original
fault report, intervention information and recorded timestamps.

#### Manager actions

- Assign an "Open" work order to a technician.
- Review the corrective actions of a completed intervention.
- Approve return to service for a completed order awaiting approval.

#### Technician actions

- Select "Start intervention" on an assigned order.
- While the order is "In progress", enter the corrective actions
  and select "Complete work order". Both are saved together.

After completion, the interface shows that the equipment is
unavailable and awaiting approval.

After approval, it displays the approving manager and approval
timestamp, and the equipment becomes "Available".

### 7.5. Dashboard

The dashboard is available to Clinical Engineering Managers.

All counts and indicators are calculated from stored data.
For the MVP, calculations use all stored records.

#### Equipment availability counts

- Available equipment — number of equipment items with no pending
  work order.
- Unavailable equipment — number of equipment items with a pending
  work order, including completed orders awaiting approval.

#### Work order counts

- Open work orders — number of orders whose state is "Open".
- Ongoing work orders — number of orders whose state is "In progress".

Orders in the "Assigned" and "Completed" states remain accessible
through the Work Orders screen.

#### Recent fault reports

Show the five most recent reports, ordered by submission timestamp,
with the report ID, equipment code and name, and department.

#### Maintenance indicators

- Mean Time to Assignment (MTTA) — average elapsed time between
  fault report submission and technician assignment.
  Include only orders that have been assigned.

- Mean downtime — average elapsed time between fault report
  submission and return-to-service approval.
  Include only orders whose return to service has been approved.

- Record completeness rate — percentage of completed work orders
  that have a linked fault report, an assigned technician,
  non-empty corrective actions and a completion timestamp.

Display durations in hours and minutes, and completeness as
a percentage.

When an indicator has no eligible records, display "—".
When a count has no matching records, display 0.

#### Infusion pump demand (Assignment 3)

The last section of the dashboard combines MedAsset and PharmaFlow
data; see section 11.4.

## 8. Authentication and access control

### 8.1. Sign-in and sign-out

Users sign in with a username and password.

The MVP uses preconfigured demonstration accounts for the three
supported roles. Account registration and password recovery are
outside the MVP scope.

DEVELOPMENT.md documents how to configure the demonstration accounts
locally. Real passwords are kept out of version control. Any
example uses fictional placeholder values.

The system obtains the user's identity and role from the stored
account and maintains them during the authenticated session.

Invalid credentials display a clear error message.
Users can sign out and return to the sign-in screen.

### 8.2. Permission enforcement

Application screens and operations require authentication.

The server enforces the role permissions and work order ownership
rules defined in sections 5 and 7 on every relevant request.

Only users with the Maintenance Technician role can be selected
as assigned technicians.

An unauthorised request is rejected without modifying stored data.

All three roles can read equipment maintenance history through
Equipment Detail. Work order management and technician task lists
follow the access restrictions defined in section 7.4.

### 8.3. Permission matrix

HP = Healthcare Professional, CEM = Clinical Engineering Manager,
MT = Maintenance Technician.

| Operation | HP | CEM | MT |
|---|---|---|---|
| Sign in and sign out | Yes | Yes | Yes |
| View equipment inventory | Yes | Yes | Yes |
| View equipment details and maintenance history | Yes | Yes | Yes |
| Submit a fault report (equipment "Available") | Yes | No | No |
| View all work orders and their details | No | Yes | No |
| View own task list and assigned work order details | No | No | Assigned only |
| Assign a technician to an "Open" work order | No | Yes | No |
| Start an intervention ("Assigned" order) | No | No | Assigned only |
| Complete a work order with corrective actions ("In progress" order) | No | No | Assigned only |
| Approve return to service (completed order awaiting approval) | No | Any CEM | No |
| View the dashboard | No | Yes | No |

Through the API (D028, published on 2026-12-21), fault reports come
only from an authenticated client with the `report_faults` permission
(PharmaFlow), on behalf of a user of that client; the technical account
of the client ("External system") has no permission in this matrix and
cannot sign in.

"Assigned only" means the technician recorded on that work order.
Operations not listed as permitted are rejected by the server
without modifying stored data.

## 9. Validation, consistency and usability

### 9.1. Input validation

The server validates all submitted data.

- Equipment and user references must identify existing records.
- Fault descriptions and corrective actions must contain
  meaningful text. Empty or whitespace-only values are rejected.
- Actions must respect the current work order state and the
  permitted transitions defined in section 5.
- The equipment's availability is checked when a fault report
  is submitted.
- The system generates identifiers and event timestamps.

Validation errors explain what must be corrected and preserve
the user's entered text where appropriate.

### 9.2. Data consistency

Fault report creation and linked work order creation form
one operation. Either both records are saved or neither is saved.

The restriction of one pending work order per equipment must
hold when submissions occur simultaneously. Every operation that
creates a work order, and the return-to-service approval, follows
the equipment locking procedure defined in ARCHITECTURE.md.

Repeated assignment, start, completion or approval requests
must preserve the recorded outcome and timestamps.

Reports, assignments, interventions and approvals persist
after page reloads and sign-out.

If an operation fails, the interface displays an error instead
of a success confirmation. Previously saved data remains consistent.

### 9.3. Usability and accessibility

The interface follows the Assignment 1 mockups as its initial
design reference.

The comparison described in section 10.2 was made by the developer on
2026-11-21 against the Assignment 1 PDF (pages 7–10, kept outside the
repository). The accepted differences are recorded in MANUAL_REVIEW.md
(decision D016).

- Navigation, terminology and state labels are consistent.
- Form fields have visible labels.
- Status is communicated through text and colour.
- Text has sufficient contrast against its background.
- Interactive elements can be reached and used with the keyboard,
  with a visible focus indicator.
- Main screens remain readable and usable at a phone-sized width.
- Empty lists and successful operations provide clear feedback.

## 10. Verification plan

The tests below were defined as the planned checks. They are
implemented and their results are recorded in DEVELOPMENT.md ("Current
results" and "Requirement coverage"); the manual checks of section 10.2
are recorded in MANUAL_REVIEW.md.

### 10.1. Automated tests

| Test ID | Coverage | Expected verification |
|---|---|---|
| T01 | US1, sections 5.2 and 9.2 | A valid report creates linked report and work order records, with IDs and a timestamp, and becomes visible to the manager. Invalid input creates neither record. |
| T02 | AC1.4, section 5.7, section 9.2 | Reporting is rejected while an order is pending, including while awaiting approval. Repeated submissions create at most one report and linked order. A concurrency test using independent database connections submits reports for the same equipment simultaneously and confirms that exactly one report and one linked order are created. |
| T03 | US2, section 5.3 | A manager assigns a technician to an "Open" order, the assignment is recorded, and the order appears in that technician's task list. Assigning an order that is not "Open" is rejected. |
| T04 | US3, sections 5.4 and 5.5 | The assigned technician starts and completes the intervention. Completion requires corrective actions, saves them together with the completion, and records the technician and completion time while preserving the report link. A rejected completion leaves the order "In progress" and saves nothing. |
| T05 | US4, section 5.6 | Approval requires a manager and a completed intervention with details. Completion alone keeps equipment unavailable. Approval makes it available. A manager who did not assign the order can approve it. |
| T06 | Sections 8 and 9 | Invalid credentials, operations not permitted by the matrix in section 8.3 (including fault reports by managers or technicians), actions by another technician, reassignment attempts and invalid state transitions are rejected without changing data. Repeated actions preserve timestamps and outcomes. |
| T07 | US5, section 7.5 | Inventory labels, department, location, availability, dashboard counts and indicators match stored data. Empty indicator datasets display "—". |
| T08 | Complete workflow | Separate user sessions complete the report, assignment, start, completion and approval sequence. Reloading preserves the results, and a later report retains the previous maintenance history. |

Use unit tests for calculations, integration tests for database
operations and permissions, and an automated end-to-end test for
the main user workflow with separate user sessions. The test tools
are defined in ARCHITECTURE.md.

During implementation, link each acceptance criterion to its
implementing module and covering test. Record the actual test
file and execution result.

### 10.2. Manual verification

Check every screen on a desktop-sized and phone-sized viewport.

Verify navigation, keyboard use, focus visibility, labels, contrast,
validation messages, empty states and success confirmations.

Compare the implemented screens with the Assignment 1 mockups.
Record relevant differences and the reasons for accepting them.
The result is recorded in MANUAL_REVIEW.md (check M1).

For each manual check, record the expected result, observed result
and any correction required.

## 11. Integration with PharmaFlow (Assignment 3)

### 11.1. Goal

PharmaFlow manages medicines and medication orders. Both applications
run on the FEUP server (gnomo). They keep separate code and databases
and exchange data through REST APIs over HTTPS, with JSON. API.md
describes the agreed decisions and the contracts still to be agreed.

### 11.2. Features

Status: all four features are published on gnomo (branch
`assignment-3`). The data prerequisites (section 11.3), the API
infrastructure with `GET /api/v1/status`, `GET /api/v1/equipment`, and
the dashboard section "Infusion pump demand" (section 11.4) with the
client for PharmaFlow's `GET /api/v1/equipment-demand` were published on
2026-12-17; `POST /api/v1/fault-reports` (section 11.5) on 2026-12-21,
with migration 002. All contracts are agreed with PharmaFlow (D027,
D030).

| Priority | Feature | Status |
|---|---|---|
| Must have | PharmaFlow asks MedAsset for the infusion pumps of a department and warns the nurse when none is available. MedAsset provides `GET /api/v1/equipment`. | Done: published 2026-12-17; PharmaFlow's Availability warning uses it with real data (confirmed by PharmaFlow on 2026-12-19) |
| Must have | MedAsset asks PharmaFlow (`GET /api/v1/equipment-demand`) and shows managers, per department, the number of open medication orders that need an infusion pump. | Done: published 2026-12-17; real call to PharmaFlow with the agreed key (HTTP 200) and production dashboard checked visually by the developer |
| Should have | PharmaFlow shows the equipment of a department, using `GET /api/v1/equipment`. | Done (PharmaFlow side): Equipment panel published with real MedAsset data, confirmed by PharmaFlow on 2026-12-19 |
| Should have | A fault reported in PharmaFlow creates a fault report and a work order in MedAsset (`POST /api/v1/fault-reports`). | Done: published 2026-12-21 (section 11.5, API.md section 7, D028 to D030); a real report from PharmaFlow created work order #11 for EQ-0001 and the maintenance workflow was completed in production (MANUAL_REVIEW.md, P2 to P4); EQ-0001 is shown as available again in PharmaFlow (P6, confirmed by the PharmaFlow developer (confirmation received on 2026-12-23; the check was made by the PharmaFlow developer, not by us)). End-to-end test complete |

Rules:
- An infusion pump is available when it has no pending work order
  (section 5.7). The integration does not change how availability or
  the maintenance workflow work.
- Managers see the demand of every department. Managers are not
  assigned to departments.
- If PharmaFlow does not answer, answers with an error or sends an
  invalid response, MedAsset shows that the information is not
  available and keeps working.

### 11.3. Data prerequisites (implemented)

- Departments with the shared codes (section 6.6).
- An equipment type for every equipment item (section 6.2).
- Demonstration data with eleven equipment items, six of them infusion
  pumps: two in ICU, one in CARD, one in ED and two in ONC.
- Existing databases are converted by a migration that keeps every
  record and identifier (DECISIONS.md D022).

The test and development databases use this structure since
2026-12-15. State at that date: the production database had not been
migrated yet. Current state: production uses this structure since
2026-12-17 (migration 001), with migration 002 applied on 2026-12-21
(DEPLOYMENT.md).

### 11.4. Infusion pump demand (implemented, agreed contract)

A section of the manager dashboard (section 7.5), titled
"Infusion pump demand". Only Clinical Engineering
Managers see it (same permission as the dashboard); PharmaFlow is called
only after that check.

For every MedAsset department, ordered by name, it shows:
- the department name;
- operational infusion pumps, from MedAsset: infusion pumps without a
  pending work order (section 5.7), shown as "N of total";
- open medication orders that need an infusion pump, from PharmaFlow:
  orders in the Submitted, In preparation or Partially sent state;
- urgent orders, from PharmaFlow: how many of those open orders are
  urgent (never more than the open orders). The list of medications
  sent by PharmaFlow is not shown;
- a status: "No operational pump" when the department has at least one
  open order and no operational infusion pump.

Departments with such a warning are also listed in a warning message
above the table. The section says which figures come from MedAsset and
which from PharmaFlow.

PharmaFlow lists only departments with at least one open order. The
order figures have three distinct cases:

| Case | Display |
|---|---|
| PharmaFlow sent numbers for the department | The numbers |
| PharmaFlow answered without a department that it uses (`ICU`, `CARD`, `ED`, `ONC`) | `0` open and `0` urgent orders |
| PharmaFlow answered without a department not confirmed in PharmaFlow (`RAD`) | "Not reported by PharmaFlow" (not zero, no warning) |
| PharmaFlow data could not be obtained | "Not available" in every row, and a message with the reason |

Department codes sent by PharmaFlow that MedAsset does not know are
listed below the table and are not added to it.

When PharmaFlow is not configured, unreachable, too slow (more than 3
seconds), rejects the key, answers with an error or sends an invalid
response, the section shows an information message and the MedAsset
pump counts; the rest of the dashboard is unchanged.

Limitations:
- The number of open orders is not the number of pumps needed at the
  same time; the section says so.
- No priorities, reservations or allocation of pumps; no change to user
  roles.
- Both figures are read when the page loads; they can change right
  after (no live update, no history).
- MedAsset cannot check how PharmaFlow counts orders; it relies on the
  agreed meaning of "open".
- When the configured PharmaFlow address is a local test server, the
  section says "Simulated PharmaFlow data, for testing only."
- Presentation (2026-12-19): a PharmaFlow state label from the request
  made for the page ("Connected", "Connected (simulated data)", "Not
  available", "Not configured"), the time the figures were read, and
  three totals with their scope and source: operational pumps (every
  department, MedAsset), reported open and urgent orders (only the
  departments PharmaFlow reported; "Not available" instead of a number
  when PharmaFlow data is missing). Urgent orders are highlighted.

### 11.5. External fault reporting (published on 2026-12-21, D028 to D030)

A fault reported in PharmaFlow creates a fault report and its "Open"
work order in MedAsset, as the web form does (same equipment locking,
same pending rule).

- Only an API client with the `report_faults` permission may report
  (today: PharmaFlow), identified by its API key. The user of the
  client (id, name, role) is recorded as declared by the client, for
  traceability; the declared role grants nothing. External users are not
  MedAsset users.
- The report is recorded as made by the client's technical account
  (role "External system"), which cannot sign in and has no permission
  in the web interface.
- The equipment must belong to the declared department.
- Each report carries an idempotency key. The same key with the same
  request returns the original result, even if the equipment or the work
  order changed since; the same key with another request is refused;
  simultaneous requests with the same key create at most one report.
- Implemented (D029) with the request agreed with PharmaFlow
  (API.md section 7, D030): `equipment_code`, `description`,
  `reported_by` (`username`, `role`, `department`). The work order and
  the equipment history show "<username> (PharmaFlow user,
  <department>)" with a "Via PharmaFlow" label. Published on gnomo on
  2026-12-21 with migration 002; the first real report created work
  order #11 for EQ-0001.
