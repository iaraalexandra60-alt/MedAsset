# MedAsset - Manual Interface Review

Manual checks required by SPEC.md section 10.2. For each check, record
the observed result, any correction needed, and who checked it and when.
A check is "Done" only when the observed result has been recorded and
meets the expected result; "Partial" when only part of it was observed.

All observations below were made and reported by the developer in a
browser on `medasset_dev`; the agent did not perform manual checks.

## Status (Assignment 2: 2026-11-21; Assignment 3: 2026-12-21)

Assignment 2: 32 checks, 32 Done (all reported by the developer).
Assignment 3: D3–D5, P1–P5, X1, U1 and U2 Done (developer, manual); P6
Done (confirmed by the PharmaFlow developer; confirmation received on
2026-12-23); D2 and D6 checked by automated tests only (not checked
manually); U3–U6 automated checks by the agent. With P6, the end-to-end
test of the integration is complete.

- Done: G1–G4, S1–S3, N1, E1–E4, R1–R5, W1–W7, D1, A1–A6, M1.
- G1, G2, G4, N1, E3, E4, R2 and W4 were Partial earlier on 2026-11-21 and
  were completed by the developer later that day; W6, G3 and M1 were
  checked then.
- M1: the developer reviewed and accepted the differences from the
  Assignment 1 mockups (see "Accepted differences from the mockups") and
  keeps the current interface (decision D016).
- This checklist covers the manual interface review only. It does not
  cover the FEUP hosting checks, which are tracked in DEPLOYMENT.md.
- R5 found a problem on 2026-11-19, corrected and retested manually on
  2026-11-21 (see Corrections).
Application: `http://127.0.0.1:8000/` (development, `medasset_dev`).
Accounts: `config/local.demo-accounts.txt` (private, not in Git).
Mockups: Assignment 1 PDF, pages 7–10, kept by the developer outside the
repository.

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
| G1 | Open every screen below at desktop and phone width | Content readable; no horizontal scrolling; tables become stacked cards on the phone | None (layout) | 2026-11-21: first a partial pass (phone simulation at 375 px on several screens); later the developer confirmed the presentation of every screen of this checklist at desktop size and at 375 px. | Done (developer, reported) |
| G2 | Move through every screen with `Tab` only | Logical order (header, navigation, content, forms); focus always visible | None | 2026-11-21: first confirmed on sign-in, assignment, sign-out and dashboard navigation; later the developer confirmed keyboard navigation with visible focus on every screen of this checklist. | Done (developer, reported) |
| G3 | Check text and status badge contrast (Available, Unavailable, Awaiting approval, Return to service approved, messages) | At least 4.5:1; status always shown as text and colour | None (colours); text labels checked by HTTP tests | 2026-11-21, measured: Available 6.77:1; Unavailable 7.43:1; Return to service approved 6.77:1; normal text 14.75:1; blue link 6.66:1; blue button text 6.66:1; error message 7.43:1. The remaining elements were confirmed above 4.5:1 without recording exact values. | Done (developer, reported) |
| G4 | Zoom the browser to 200% | Content still usable without overlapping | None | 2026-11-21: first inventory, one work order's details and the dashboard; later the developer confirmed every screen of this checklist usable at 200%. | Done (developer, reported) |

### Sign-in and sign-out

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| S1 | Open `/`, fill in the form with the keyboard, press `Enter` | Signed in; inventory shown; header shows name and role | `AuthenticationHttpTest` | 2026-11-21: sign-in with `Tab`, `Shift+Tab` and `Enter`; visible focus on the fields and the button. | Done (developer, reported) |
| S2 | Sign in with a wrong password | "Invalid username or password."; username kept, password empty | `AuthenticationHttpTest` | 2026-11-21: "Invalid username or password."; username kept; password cleared. | Done (developer, reported) |
| S3 | Press "Sign out" with the keyboard | Back to the sign-in page; the browser back button does not show protected pages after a reload | `AuthenticationHttpTest` | 2026-11-21: sign-out with the keyboard works; after signing out, the back button showed the sign-in page. | Done (developer, reported) |

### Navigation per role

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| N1 | Sign in as each role and look at the header | Healthcare Professional: Equipment Inventory. Manager: Dashboard, Equipment Inventory, Work Orders. Technician: Equipment Inventory, My Work Orders | `InventoryHttpTest`, `DashboardHttpTest`, `WorkOrderManagerHttpTest` | 2026-11-21: navigation confirmed for the three roles. | Done (developer, reported) |

### Inventory and equipment details

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| E1 | Open the inventory | Code, name, department, location and availability for every item | `InventoryHttpTest` | 2026-11-21: inventory readable. | Done (developer, reported) |
| E2 | Open the details of an item with history | Data, availability, history newest first; completed work orders show "Completed" plus "Awaiting approval" or "Return to service approved" | `EquipmentDetailHttpTest` | 2026-11-21: details readable; history with work order #3 Open and #2 Completed and approved, preserved. #3 was later completed and approved too. | Done (developer, reported) |
| E3 | Open an item without history | "No fault reports have been recorded for this equipment." | `EquipmentDetailHttpTest` | 2026-11-21: on EQ-0002, before creating a fault, the message "No fault reports have been recorded for this equipment." was confirmed. | Done (developer, reported) |
| E4 | Open `index.php?page=equipment&id=999999` | "Not found" page with a link to the inventory | `EquipmentDetailHttpTest` | 2026-11-21: suitable "not found" response, no technical error; its link opens the inventory. | Done (developer, reported) |

### Fault reporting (Healthcare Professional)

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| R1 | Report a fault on an available item | Confirmation with report ID, work order ID, equipment and Lisbon time; item becomes Unavailable | `FaultReportHttpTest` | 2026-11-19: report #2 and work order #2 for EQ-0001. 2026-11-21: report #3 and work order #3 for EQ-0001, after #2 had been approved; the earlier history was preserved. | Done (developer, reported) |
| R2 | Submit only spaces | "Enter a description of the fault."; text kept in the field | `FaultReportHttpTest` | 2026-11-21: only spaces rejected with "Enter a description of the fault."; the spaces stayed in the field. | Done (developer, reported) |
| R3 | Reload the confirmation page | No second report is created | `FaultReportHttpTest` | 2026-11-21: reloading the confirmation kept the same ids, without resubmission. | Done (developer, reported) |
| R4 | Open the details of an unavailable item | "Equipment already reported — maintenance pending"; no "Report fault" button | `EquipmentDetailHttpTest` | 2026-11-21: EQ-0001 Unavailable, with the pending maintenance explanation and no "Report fault" button. | Done (developer, reported) |
| R5 | Open the form in two tabs, submit in the first, then in the second | Second tab: the form stays visible with the typed text, one explanation ("Equipment already reported — maintenance pending … Your description was not saved."), "Submit report" disabled; no new report | `FaultReportHttpTest` | 2026-11-19: problem found (see Corrections). 2026-11-21, retest on EQ-0005: both forms opened before the first submission; the second was rejected with one message, the text kept in the field and a grey button that did not react to clicks; only one report in the history, with the first tab's text. | Done (developer, reported) |

### Work orders (manager and technician)

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| W1 | Manager: assign an open work order with the keyboard (select a technician, press "Assign technician") | One-time confirmation "The work order was assigned."; no assignment form afterwards | `WorkOrderManagerHttpTest` | 2026-11-19: #2 assigned to Carlos Pinto. 2026-11-21: #3 assigned to Carlos Pinto with the keyboard, visible focus, successful. | Done (developer, reported) |
| W2 | Manager: submit the assignment without choosing a technician | Browser asks for the required field, or "Select a valid maintenance technician." | `WorkOrderManagerHttpTest` (server message) | 2026-11-21: without a technician selected, the browser asked for the field to be filled in. | Done (developer, reported) |
| W3 | Technician: start, then complete with corrective actions | "In progress", then "Completed" with "Awaiting approval"; equipment still Unavailable | `WorkOrderTechnicianHttpTest` | 2026-11-19: #2. 2026-11-21: #3 became "In progress"; with valid text, "Completed" / "Awaiting approval" and the equipment Unavailable. | Done (developer, reported) |
| W4 | Technician: complete with only spaces | "Enter the corrective actions performed."; text kept | `WorkOrderTechnicianHttpTest` | 2026-11-21: only spaces rejected with "Enter the corrective actions performed."; the spaces stayed in the field and the work order stayed "In progress". | Done (developer, reported) |
| W5 | Another manager: approve | "Return to service approved" with the approver and time; equipment Available | `WorkOrderManagerHttpTest` | 2026-11-19: #2 approved by Marta Lopes; EQ-0001 Available. 2026-11-21: #3 approved by Marta Lopes; equipment Available. | Done (developer, reported) |
| W6 | Two managers open the same completed order; both press "Approve" | The second sees "Return to service has already been approved."; the first approval is kept | `WorkOrderManagerHttpTest` | 2026-11-21, work order #4: the second approval showed "Return to service has already been approved." and the first approval (Rui Matos and its time) was kept. Stored data (read-only check by the agent): #4 on EQ-0002, completed, approved once by Rui Matos at 18:31:01 UTC. | Done (developer, reported) |
| W7 | Technician with no assigned work orders opens "My Work Orders" | "There are no work orders to show." | `WorkOrderTechnicianHttpTest` | 2026-11-21: "There are no work orders to show." for `demo.technician2`. | Done (developer, reported) |

### Dashboard (manager)

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| D1 | Open the dashboard | Counts, indicators in hours and minutes or "—", completeness as a percentage, five most recent reports | `DashboardTest`, `DashboardHttpTest` | 2026-11-19: Available 5, Unavailable 1, Open 1, Ongoing 0, MTTA 0 h 03 min, downtime 0 h 06 min, 100%, reports #2, #1. 2026-11-21, after approving #3: Available 5, Unavailable 1, Open 1, Ongoing 0, MTTA 4 min, downtime 7 min, 100%; the averages were not compared with the stored timestamps in this session. | Done (developer, reported) |

### Infusion pump demand (Assignment 3)

Added on 2026-12-16 (D026), updated for the agreed contract on
2026-12-17 (D027). **Manual checks with simulated data:** the developer
used the simulated PharmaFlow and its scenarios described in DEVELOPMENT.md
("PharmaFlow client and dashboard demand section locally"), with the
development data and a demonstration manager. The numbers are not real
PharmaFlow data, and no real PharmaFlow request was made.

D3 to D5 were checked in the browser on 2026-12-17, before the texts of
the section were shortened (same day, title "Infusion pump demand"
instead of "Medication-related equipment demand"; figures, warnings and
states unchanged, covered by `DashboardDemandHttpTest`). The phone-sized
screen was not reported then; the dashboard on a phone was checked later
in production (P5).

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| D2 | Manager, no `'pharmaflow'` section in `config/local.php` | Last section says "The connection to PharmaFlow is not configured."; pump counts shown; other sections unchanged | `DashboardHttpTest` | Not checked manually | Automated only (`DashboardHttpTest`) |
| D3 | Manager, simulated scenario `example` | ICU 2 open, 1 urgent; Oncology 1; Cardiology and Emergency Department 0; Radiology "Not reported by PharmaFlow"; no medication names; sources and the simulated-data notice | `DashboardDemandHttpTest` | 2026-12-17: ICU 2 open orders and 1 urgent, Oncology 1, CARD and ED zero, RAD "Not reported by PharmaFlow". | Done (developer, manual, simulated data) |
| D4 | Manager, simulated scenario `warning` | Radiology 0 operational pumps, 2 open, 1 urgent, red "No operational pump" status and the yellow warning "Radiology: 2 open orders (1 urgent)" | `DashboardDemandHttpTest` | 2026-12-17: Radiology 0 operational pumps, 2 open orders, 1 urgent; yellow warning and red "No operational pump" shown. | Done (developer, manual, simulated data) |
| D5 | Manager, simulated scenario `unavailable` (HTTP 503) | Error message with the reason; MedAsset pump counts kept; "Not available" for the PharmaFlow figures; the rest of the dashboard works | `DashboardDemandHttpTest` | 2026-12-17: error message shown, local counts kept, external data "Not available". | Done (developer, manual, simulated data) |
| D6 | Manager, scenarios `slow` and `invalid`, stopped simulated server, wrong key | An information message with the reason; "Not available" in every row; the page waits at most about 3 seconds | `DashboardDemandHttpTest`, `PharmaFlowClientTest` | Not checked manually | Automated only (`DashboardDemandHttpTest`, `PharmaFlowClientTest`) |

### Integration in production (Assignment 3)

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| P1 | Production (gnomo, VPN), manager, dashboard after the publication | Real PharmaFlow numbers, no simulated-data notice, "Not reported by PharmaFlow" for Radiology | `publish_a3.ps1 -Step publish` verification (dashboard section read as the demonstration manager) | 2026-12-17: Cardiology and Emergency Department 0 open orders; ICU 2 open orders, 1 urgent; Oncology 1 open order; Radiology "Not reported by PharmaFlow"; no simulated-data notice. | Done (developer, manual, real data) |
| P2 | Production: a PharmaFlow user reports a fault on EQ-0001 with PharmaFlow's "Report fault" | A fault report and an "Open" work order in MedAsset; EQ-0001 Unavailable | `ExternalFaultReportHttpTest` (local) | 2026-12-21: work order #11 created for EQ-0001. | Done (developer, manual, real data) |
| P3 | Production, work order #11: the manager assigns, the technician starts and completes with corrective actions, a manager approves return to service | Assigned, In progress, Completed (awaiting approval), then approved; EQ-0001 Available after the approval | `MaintenanceWorkflowHttpTest`, `ExternalFaultReportHttpTest` (local) | 2026-12-21: full workflow completed. | Done (developer, manual, real data) |
| P4 | Production, manager dashboard during P2 and P3 | Operational infusion pumps 6 of 6, then 5 of 6 while EQ-0001 has the pending work order, 6 of 6 after the approval | `DashboardDemandHttpTest`, `DemandSummaryTest` (local) | 2026-12-21: 6/6, then 5/6, then 6/6. | Done (developer, manual, real data) |
| P5 | Production, manager dashboard on a phone | Readable without horizontal scrolling; demand table as stacked cards | None (layout) | 2026-12-21: checked successfully. | Done (developer, manual, real data) |
| P6 | PharmaFlow, after P3 | EQ-0001 shown as available again in PharmaFlow | None (PharmaFlow side) | Confirmation received on 2026-12-23 from the PharmaFlow developer: EQ-0001 is available again in PharmaFlow; the Ward equipment panel shows both ICU infusion pumps available and "2 infusion pumps available in ICU". Checked by the PharmaFlow developer, not by us; the exact time of the check was not given. | Done (confirmed by the PharmaFlow developer) |

### External fault reporting (Assignment 3, local)

**Manual check, local, with simulated data.** Temporary environment X1
(2026-12-19): a copy of commit `d242dbb`, a temporary PostgreSQL 17 with
fictional accounts and equipment only, the web server on
`127.0.0.1:8010`; the PharmaFlow report was simulated with a local HTTP
request and a fictional key. Not production, not the development
database. The environment was deleted afterwards. Request, answers and
error codes: `MedAsset_entrega\test-evidence\2026-12-19_x1-manual-check-setup\`.

| ID | Action | Expected result | Automated evidence | Observed | Status |
|---|---|---|---|---|---|
| X1 | Simulated PharmaFlow report (nurse.icu03, ICU, EQ-0007) through `POST /api/v1/fault-reports`; then, in the browser, the manager assigns, the technician starts and completes, the manager approves | 201; work order #1 listed; its page and the equipment history show "by nurse.icu03 (ICU) via PharmaFlow"; EQ-0007 Unavailable until the approval, then Available | `ExternalFaultReportHttpTest` | 2026-12-19: report received; work order #1 created; "nurse.icu03 (ICU) via PharmaFlow" shown; EQ-0007 unavailable; assigned, started and completed; still unavailable until approval; approved; EQ-0007 Available again; full maintenance history with the external nurse. | Done (developer, manual, local, simulated data) |

### UI of the integration (Assignment 3, local preview)

Local preview with fictional data and a simulated PharmaFlow
(`%LOCALAPPDATA%\medasset-ui-preview`, commit `c36eb70`, 2026-12-19;
deleted afterwards). Not production, not the development database.

**Observed in the browser (developer, manual, simulated data).**

| ID | Action | Expected result | Observed | Status |
|---|---|---|---|---|
| U1 | Manager, dashboard, "Infusion pump demand" with the simulated PharmaFlow | PharmaFlow state label, read time, three totals with scope and source, urgent orders highlighted, warnings as before | 2026-12-19: dashboard and indicators approved visually. | Done (developer, manual, local, simulated data) |
| U2 | Manager, PharmaFlow report in the equipment history; internal report | "by nurse.icu03 (PharmaFlow user, ICU)" with "Via PharmaFlow"; internal report as before | 2026-12-19: identification of the external report in the history and the unchanged internal reports approved visually. | Done (developer, manual, local, simulated data) |

**Checked automatically (agent, on the same preview, by HTTP; not
visual).** Evidence: `MedAsset_entrega\test-evidence\2026-12-19_ui-ux-integration\preview-automated-checks.txt`.

| ID | Check | Result |
|---|---|---|
| U3 | Work order #2: Submitted line | "by **nurse.icu03** (PharmaFlow user, ICU)" + "Via PharmaFlow", same markup as the EQ-0007 history; work order #1 (internal): "by Fictional Nurse" |
| U4 | Scenarios `unavailable`, `slow`, `invalid` | "PharmaFlow: Not available"; the existing error messages (answered with an error / did not answer within 3 seconds / response could not be read); open and urgent totals "Not available", MedAsset pumps still counted; simulated-data notice kept |
| U5 | Scenario `warning` | Existing warning "Radiology: 2 open orders (1 urgent)" and "No operational pump" kept; totals 5 and 1 |
| U6 | Small screens | CSS and markup inspection only: every demand table cell has a `data-label` (25 of 25), the table becomes stacked cards and the totals one column below 40rem. **Not checked in a browser on a phone-sized screen** by the agent; the developer checked the dashboard on a phone in production (P5) |

Automated tests: `DashboardDemandHttpTest`, `DashboardHttpTest`,
`DemandSummaryTest`, `ExternalFaultReportHttpTest` (DEVELOPMENT.md, results
of 2026-12-19).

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
| M1 | Compare each screen with the Assignment 1 mockups | Differences recorded with the reason for accepting or correcting them | None | 2026-11-21: Assignment 1 PDF pages 7–10 compared with the application's screenshots and checks; differences recorded below and accepted; the current interface is kept. | Done (developer, reported) |

### Accepted differences from the mockups

Reviewed and accepted by the developer on 2026-11-21 (decision D016).

| Difference from the mockups | Reason for accepting it |
|---|---|
| Top header instead of a sidebar; blue instead of teal | Simple presentation that adapts to desktop and phone sizes. |
| Dashboard reorganized | The counts, indicators and recent reports of SPEC.md section 7.5 are kept. |
| Equipment details and history on their own page | Gives the content the space it needs. |
| Fault report form and confirmation on successive pages; numeric IDs without the mockups' prefixes | Clear post/redirect/get flow; the IDs are the stored identifiers. |
| Maintenance actions separated by role and state | Intervention start, completion and approval are kept, each shown only to who may perform it. |
| Navigation limited to each role's permissions; no new fault report while maintenance is pending | Resolves ambiguities in the mockups according to SPEC.md sections 5.7 and 8.3. |
| Different fictional data | Requires no change. |

## Earlier records

### Main workflow in the browser, 2026-11-19 (developer; record moved from README.md)

On 2026-11-19 the developer ran the main workflow in a browser on
`medasset_dev`, signing out between accounts:

| Step | Account | Observed by the developer |
|---|---|---|
| 1 | `demo.nurse` | Created fault report #2 and work order #2 for EQ-0001. |
| 2 | `demo.manager1` | Assigned the work order to Carlos Pinto. |
| 3 | `demo.technician1` | Started and completed the intervention with corrective actions. |
| 4 | — | The work order showed "Completed" with "Awaiting approval". |
| 5 | `demo.manager2` (Marta Lopes) | Approved return to service. |
| 6 | — | EQ-0001 showed Available again; the history kept the report, assignment, start, corrective actions, completion and approval. |

The stored data matches this record (read-only check by the agent):
work order #2 assigned to Carlos Pinto by Rui Matos, started,
completed with corrective actions and approved by Marta Lopes.

The developer also checked the dashboard visually in the browser on
2026-11-19: Available 5, Unavailable 1, Open 1, Ongoing 0, MTTA
"0 h 03 min", mean downtime "0 h 06 min", record completeness "100%",
recent reports in the order #2, #1. These match the agent's read-only
check above. The first dashboard numbers reported by the agent (Available
4, Unavailable 2, Open 2) were read before the developer had completed
this workflow.

## Corrections

Record here any problem found, the screen, and the correction made.

| Check ID | Problem | Correction | Retested |
|---|---|---|---|
| R5 | Found by the developer on 2026-11-19: after typing "The monitor emits an intermittent beep." in the second tab and pressing "Submit report", the pending explanation appeared but the form and the typed text were no longer visible (the page showed the text only as a static paragraph and the explanation twice). | `views/report_form.php` and `src/web/handlers.php`: a submission rejected because the equipment is unavailable keeps the form with the entered text, shows one explanation and disables "Submit report"; `public/assets/app.css` styles disabled buttons. The server-side check in `submit_fault_report()` is unchanged. New HTTP tests in `FaultReportHttpTest`; with the previous view they fail. | Automated: yes (PHP 8.5.12 and 8.3.36). Manual: yes, passed — developer, 2026-11-21, on EQ-0005. |
