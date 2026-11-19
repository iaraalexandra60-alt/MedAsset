# MedAsset - Manual Interface Review

Manual checks required by SPEC.md section 10.2. For each check, record
the observed result, any correction needed, and who checked it and when.
A check is "Done" only when the observed result has been recorded.

## Status (2026-11-19)

- Done, as reported by the developer: R1, W1, W3, W5 (main workflow)
  and D1 (dashboard values).
- Not done: every other check, including keyboard use, focus and the
  phone-sized layout. No new manual check was performed after this
  checklist was created.
- Next session: start with the sign-in screen using only the keyboard,
  with focus visibility (S1–S3 together with G2 for that screen), then
  the phone-sized layout (G1).
- FEUP hosting checks remain pending: the PostgreSQL access details will
  be requested from the course staff. Nothing has been published or
  transferred to the FEUP server.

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
| G1 | Open every screen below at desktop and phone width | Content readable; no horizontal scrolling; tables become stacked cards on the phone | None (layout) | | Not done |
| G2 | Move through every screen with `Tab` only | Logical order (header, navigation, content, forms); focus always visible | None | | Not done |
| G3 | Check text and status badge contrast (Available, Unavailable, Awaiting approval, Return to service approved, messages) | At least 4.5:1; status always shown as text and colour | None (colours); text labels checked by HTTP tests | | Not done |
| G4 | Zoom the browser to 200% | Content still usable without overlapping | None | | Not done |

### Sign-in and sign-out

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| S1 | Open `/`, fill in the form with the keyboard, press `Enter` | Signed in; inventory shown; header shows name and role | `AuthenticationHttpTest` | | Not done |
| S2 | Sign in with a wrong password | "Invalid username or password."; username kept, password empty | `AuthenticationHttpTest` | | Not done |
| S3 | Press "Sign out" with the keyboard | Back to the sign-in page; the browser back button does not show protected pages after a reload | `AuthenticationHttpTest` | | Not done |

### Navigation per role

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| N1 | Sign in as each role and look at the header | Healthcare Professional: Equipment Inventory. Manager: Dashboard, Equipment Inventory, Work Orders. Technician: Equipment Inventory, My Work Orders | `InventoryHttpTest`, `DashboardHttpTest`, `WorkOrderManagerHttpTest` | | Not done |

### Inventory and equipment details

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| E1 | Open the inventory | Code, name, department, location and availability for every item | `InventoryHttpTest` | | Not done |
| E2 | Open the details of an item with history | Data, availability, history newest first; completed work orders show "Completed" plus "Awaiting approval" or "Return to service approved" | `EquipmentDetailHttpTest` | | Not done |
| E3 | Open an item without history | "No fault reports have been recorded for this equipment." | `EquipmentDetailHttpTest` | | Not done |
| E4 | Open `index.php?page=equipment&id=999999` | "Not found" page with a link to the inventory | `EquipmentDetailHttpTest` | | Not done |

### Fault reporting (Healthcare Professional)

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| R1 | Report a fault on an available item | Confirmation with report ID, work order ID, equipment and Lisbon time; item becomes Unavailable | `FaultReportHttpTest` | Developer, 2026-11-19: report #2 and work order #2 for EQ-0001 | Done (developer, reported) |
| R2 | Submit only spaces | "Enter a description of the fault."; text kept in the field | `FaultReportHttpTest` | | Not done |
| R3 | Reload the confirmation page | No second report is created | `FaultReportHttpTest` | | Not done |
| R4 | Open the details of an unavailable item | "Equipment already reported — maintenance pending"; no "Report fault" button | `EquipmentDetailHttpTest` | | Not done |
| R5 | Open the form in two tabs, submit in the first, then in the second | Second tab shows the pending explanation and the typed text; no new report | `FaultReportHttpTest` | | Not done |

### Work orders (manager and technician)

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| W1 | Manager: assign an open work order with the keyboard (select a technician, press "Assign technician") | One-time confirmation "The work order was assigned."; no assignment form afterwards | `WorkOrderManagerHttpTest` | Developer, 2026-11-19: assigned to Carlos Pinto | Done (developer, reported) |
| W2 | Manager: submit the assignment without choosing a technician | Browser asks for the required field, or "Select a valid maintenance technician." | `WorkOrderManagerHttpTest` (server message) | | Not done |
| W3 | Technician: start, then complete with corrective actions | "In progress", then "Completed" with "Awaiting approval"; equipment still Unavailable | `WorkOrderTechnicianHttpTest` | Developer, 2026-11-19 | Done (developer, reported) |
| W4 | Technician: complete with only spaces | "Enter the corrective actions performed."; text kept | `WorkOrderTechnicianHttpTest` | | Not done |
| W5 | Another manager: approve | "Return to service approved" with the approver and time; equipment Available | `WorkOrderManagerHttpTest` | Developer, 2026-11-19: approved by Marta Lopes; EQ-0001 Available | Done (developer, reported) |
| W6 | Two managers open the same completed order; both press "Approve" | The second sees "Return to service has already been approved."; the first approval is kept | `WorkOrderManagerHttpTest` | | Not done |
| W7 | Technician with no assigned work orders opens "My Work Orders" | "There are no work orders to show." | `WorkOrderTechnicianHttpTest` | | Not done |

### Dashboard (manager)

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| D1 | Open the dashboard | Counts, indicators in hours and minutes or "—", completeness as a percentage, five most recent reports | `DashboardTest`, `DashboardHttpTest` | Developer, 2026-11-19: Available 5, Unavailable 1, Open 1, Ongoing 0, MTTA 0 h 03 min, downtime 0 h 06 min, 100%, reports #2, #1 | Done (developer, reported) |

### Access refusals (type the address directly)

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| A1 | Signed out: open `index.php?page=inventory` | Redirected to the sign-in page | `AuthenticationHttpTest` | | Not done |
| A2 | Healthcare Professional: open `index.php?page=work-orders` and `index.php?page=dashboard` | "Access denied" page | `WorkOrderManagerHttpTest`, `DashboardHttpTest` | | Not done |
| A3 | Manager or technician: open `index.php?page=report&id=<available item id>` | "Access denied" page | `FaultReportHttpTest` | | Not done |
| A4 | Technician 2: open a work order assigned to technician 1 | "Access denied" page | `WorkOrderTechnicianHttpTest` | | Not done |
| A5 | Technician: open `index.php?page=dashboard` | "Access denied" page | `DashboardHttpTest` | | Not done |
| A6 | Open `index.php?page=logout` in the address bar (GET) | "Method not allowed"; still signed in | `AuthenticationHttpTest` | | Not done |

### Mockup comparison

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| M1 | Compare each screen with the Assignment 1 mockups | Differences recorded with the reason for accepting or correcting them | None | | Not done (mockups not in the project) |

## Corrections

Record here any problem found, the screen, and the correction made.

| Check ID | Problem | Correction | Retested |
|---|---|---|---|
| | | | |
