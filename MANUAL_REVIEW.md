# MedAsset - Manual Interface Review

Manual checks required by SPEC.md section 10.2. For each check, record
the observed result, any correction needed, and who checked it and when.
A check is "Done" only when the observed result has been recorded and
meets the expected result; "Partial" when only part of it was observed.

All observations below were made and reported by the developer in a
browser on `medasset_dev`; the agent did not perform manual checks.

## Status (2026-11-21)

32 checks: 21 Done, 8 Partial, 3 Not done.

- Done: S1, S2, S3, E1, E2, R1, R3, R4, R5, W1, W2, W3, W5, W7, A1–A6, D1.
- Partial: G1, G2, G4, N1 (general checks covered only some screens);
  E3, E4, R2, W4 (part of the expected result not confirmed).
- Not done: G3 (contrast measurement), W6 (second approval),
  M1 (mockups not in the project).
- R5 found a problem on 2026-11-19, corrected and retested manually on
  2026-11-21 (see Corrections).
- FEUP hosting: the PostgreSQL access details have been received from the
  course staff; the connection has not been tested yet. Nothing has been
  published or transferred to the FEUP server.

Application: `http://127.0.0.1:8000/` (development, `medasset_dev`).
Accounts: `config/local.demo-accounts.txt` (private, not in Git).
Layout: provisional; the Assignment 1 mockups are not in the project.

## How to check

- **Desktop:** browser window about 1280 px wide.
- **Phone:** browser developer tools, responsive mode at 375 × 667 px.
- **Keyboard:** mouse not used; `Tab` / `Shift+Tab` to move, `Enter` to
  activate links and buttons, `Space` for buttons, arrow keys in the
  technician list.
- **Focus:** every focused element shows a visible yellow outline.
- **Contrast:** browser developer tools contrast checker (or similar);
  normal text needs at least 4.5:1.

"Automated evidence" shows what the automated tests already prove
(HTML content and HTTP responses). It never replaces observing the page.

## Checks

### General

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| G1 | Open every screen below at desktop and phone width | Content readable; no horizontal scrolling; tables become stacked cards on the phone | None (layout) | 2026-11-21, phone simulation at 375 px: screenshots of sign-in, inventory, equipment details and history, fault report and confirmation, work order list and parts of the work order details, completed approval, dashboard and access denied. Not a complete review of every screen at both sizes. | Partial |
| G2 | Move through every screen with `Tab` only | Logical order (header, navigation, content, forms); focus always visible | None | 2026-11-21: keyboard and visible focus confirmed on sign-in, assignment, sign-out and dashboard navigation; not on every screen. | Partial |
| G3 | Check text and status badge contrast (Available, Unavailable, Awaiting approval, Return to service approved, messages) | At least 4.5:1; status always shown as text and colour | None (colours); text labels checked by HTTP tests | | Not done |
| G4 | Zoom the browser to 200% | Content still usable without overlapping | None | 2026-11-21: inventory, one work order's details and the dashboard usable at 200%; other screens not checked. | Partial |

### Sign-in and sign-out

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| S1 | Open `/`, fill in the form with the keyboard, press `Enter` | Signed in; inventory shown; header shows name and role | `AuthenticationHttpTest` | 2026-11-21: sign-in with `Tab`, `Shift+Tab` and `Enter`; visible focus on the fields and the button. | Done (developer, reported) |
| S2 | Sign in with a wrong password | "Invalid username or password."; username kept, password empty | `AuthenticationHttpTest` | 2026-11-21: "Invalid username or password."; username kept; password cleared. | Done (developer, reported) |
| S3 | Press "Sign out" with the keyboard | Back to the sign-in page; the browser back button does not show protected pages after a reload | `AuthenticationHttpTest` | 2026-11-21: sign-out with the keyboard works; after signing out, the back button showed the sign-in page. | Done (developer, reported) |

### Navigation per role

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| N1 | Sign in as each role and look at the header | Healthcare Professional: Equipment Inventory. Manager: Dashboard, Equipment Inventory, Work Orders. Technician: Equipment Inventory, My Work Orders | `InventoryHttpTest`, `DashboardHttpTest`, `WorkOrderManagerHttpTest` | 2026-11-21: several links and their absence per role checked; no complete check of every header. | Partial |

### Inventory and equipment details

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| E1 | Open the inventory | Code, name, department, location and availability for every item | `InventoryHttpTest` | 2026-11-21: inventory readable. | Done (developer, reported) |
| E2 | Open the details of an item with history | Data, availability, history newest first; completed work orders show "Completed" plus "Awaiting approval" or "Return to service approved" | `EquipmentDetailHttpTest` | 2026-11-21: details readable; history with work order #3 Open and #2 Completed and approved, preserved. #3 was later completed and approved too. | Done (developer, reported) |
| E3 | Open an item without history | "No fault reports have been recorded for this equipment." | `EquipmentDetailHttpTest` | 2026-11-21: empty history presentation seen on EQ-0002, before creating a fault; the exact message was not transcribed. | Partial |
| E4 | Open `index.php?page=equipment&id=999999` | "Not found" page with a link to the inventory | `EquipmentDetailHttpTest` | 2026-11-21: suitable response, no technical error; the link back to the inventory was not explicitly confirmed. | Partial |

### Fault reporting (Healthcare Professional)

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| R1 | Report a fault on an available item | Confirmation with report ID, work order ID, equipment and Lisbon time; item becomes Unavailable | `FaultReportHttpTest` | 2026-11-19: report #2 and work order #2 for EQ-0001. 2026-11-21: report #3 and work order #3 for EQ-0001, after #2 had been approved; the earlier history was preserved. | Done (developer, reported) |
| R2 | Submit only spaces | "Enter a description of the fault."; text kept in the field | `FaultReportHttpTest` | 2026-11-21: only spaces rejected with "Enter a description of the fault."; preservation of the spaces in the field not confirmed. | Partial |
| R3 | Reload the confirmation page | No second report is created | `FaultReportHttpTest` | 2026-11-21: reloading the confirmation kept the same ids, without resubmission. | Done (developer, reported) |
| R4 | Open the details of an unavailable item | "Equipment already reported — maintenance pending"; no "Report fault" button | `EquipmentDetailHttpTest` | 2026-11-21: EQ-0001 Unavailable, with the pending maintenance explanation and no "Report fault" button. | Done (developer, reported) |
| R5 | Open the form in two tabs, submit in the first, then in the second | Second tab: the form stays visible with the typed text, one explanation ("Equipment already reported — maintenance pending … Your description was not saved."), "Submit report" disabled; no new report | `FaultReportHttpTest` | 2026-11-19: problem found (see Corrections). 2026-11-21, retest on EQ-0005: both forms opened before the first submission; the second was rejected with one message, the text kept in the field and a grey button that did not react to clicks; only one report in the history, with the first tab's text. | Done (developer, reported) |

### Work orders (manager and technician)

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| W1 | Manager: assign an open work order with the keyboard (select a technician, press "Assign technician") | One-time confirmation "The work order was assigned."; no assignment form afterwards | `WorkOrderManagerHttpTest` | 2026-11-19: #2 assigned to Carlos Pinto. 2026-11-21: #3 assigned to Carlos Pinto with the keyboard, visible focus, successful. | Done (developer, reported) |
| W2 | Manager: submit the assignment without choosing a technician | Browser asks for the required field, or "Select a valid maintenance technician." | `WorkOrderManagerHttpTest` (server message) | 2026-11-21: without a technician selected, the browser asked for the field to be filled in. | Done (developer, reported) |
| W3 | Technician: start, then complete with corrective actions | "In progress", then "Completed" with "Awaiting approval"; equipment still Unavailable | `WorkOrderTechnicianHttpTest` | 2026-11-19: #2. 2026-11-21: #3 became "In progress"; with valid text, "Completed" / "Awaiting approval" and the equipment Unavailable. | Done (developer, reported) |
| W4 | Technician: complete with only spaces | "Enter the corrective actions performed."; text kept | `WorkOrderTechnicianHttpTest` | 2026-11-21: only spaces rejected with "Enter the corrective actions performed."; the state was kept; preservation of the spaces in the field not confirmed. | Partial |
| W5 | Another manager: approve | "Return to service approved" with the approver and time; equipment Available | `WorkOrderManagerHttpTest` | 2026-11-19: #2 approved by Marta Lopes; EQ-0001 Available. 2026-11-21: #3 approved by Marta Lopes; equipment Available. | Done (developer, reported) |
| W6 | Two managers open the same completed order; both press "Approve" | The second sees "Return to service has already been approved."; the first approval is kept | `WorkOrderManagerHttpTest` | | Not done |
| W7 | Technician with no assigned work orders opens "My Work Orders" | "There are no work orders to show." | `WorkOrderTechnicianHttpTest` | 2026-11-21: "There are no work orders to show." for `demo.technician2`. | Done (developer, reported) |

### Dashboard (manager)

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| D1 | Open the dashboard | Counts, indicators in hours and minutes or "—", completeness as a percentage, five most recent reports | `DashboardTest`, `DashboardHttpTest` | 2026-11-19: Available 5, Unavailable 1, Open 1, Ongoing 0, MTTA 0 h 03 min, downtime 0 h 06 min, 100%, reports #2, #1. 2026-11-21, after approving #3: Available 5, Unavailable 1, Open 1, Ongoing 0, MTTA 4 min, downtime 7 min, 100%; the averages were not compared with the stored timestamps in this session. | Done (developer, reported) |

### Access refusals (type the address directly)

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| A1 | Signed out: open `index.php?page=inventory` | Redirected to the sign-in page | `AuthenticationHttpTest` | 2026-11-21: without a session, the inventory leads to the sign-in page. | Done (developer, reported) |
| A2 | Healthcare Professional: open `index.php?page=work-orders` and `index.php?page=dashboard` | "Access denied" page | `WorkOrderManagerHttpTest`, `DashboardHttpTest` | 2026-11-21: the healthcare professional cannot open the work orders or the dashboard. | Done (developer, reported) |
| A3 | Manager or technician: open `index.php?page=report&id=<available item id>` | "Access denied" page | `FaultReportHttpTest` | 2026-11-21: manager and technician cannot open the fault report form. | Done (developer, reported) |
| A4 | Technician 2: open a work order assigned to technician 1 | "Access denied" page | `WorkOrderTechnicianHttpTest` | 2026-11-21: the other technician neither sees nor opens the work order. | Done (developer, reported) |
| A5 | Technician: open `index.php?page=dashboard` | "Access denied" page | `DashboardHttpTest` | 2026-11-21: the technician cannot open the dashboard. | Done (developer, reported) |
| A6 | Open `index.php?page=logout` in the address bar (GET) | "Method not allowed"; still signed in | `AuthenticationHttpTest` | 2026-11-21: "Method not allowed"; the session was kept. | Done (developer, reported) |

### Mockup comparison

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| M1 | Compare each screen with the Assignment 1 mockups | Differences recorded with the reason for accepting or correcting them | None | | Not done (mockups not in the project) |

## Corrections

Record here any problem found, the screen, and the correction made.

| Check ID | Problem | Correction | Retested |
|---|---|---|---|
| R5 | Found by the developer on 2026-11-19: after typing "The monitor emits an intermittent beep." in the second tab and pressing "Submit report", the pending explanation appeared but the form and the typed text were no longer visible (the page showed the text only as a static paragraph and the explanation twice). | `views/report_form.php` and `src/web/handlers.php`: a submission rejected because the equipment is unavailable keeps the form with the entered text, shows one explanation and disables "Submit report"; `public/assets/app.css` styles disabled buttons. The server-side check in `submit_fault_report()` is unchanged. New HTTP tests in `FaultReportHttpTest`; with the previous view they fail. | Automated: yes (PHP 8.5.12 and 8.3.36). Manual: yes, passed — developer, 2026-11-21, on EQ-0005. |
