# MedAsset — Coding Agent Instructions

## 1. Project context

MedAsset is an academic MVP for the Information Systems Architecture
course at FEUP.

The developer is learning and must understand the implementation
and explain its decisions to the professors.

Use Portuguese from Portugal for explanations to the developer.
Use English for the application interface, code identifiers and
project documentation.

## 2. Project references

Before starting a task, read:
- SPEC.md for scope, requirements and acceptance criteria.
- ARCHITECTURE.md for the technical structure.
- DECISIONS.md for recorded decisions.
- README.md, when available, for verified setup and test commands.

Inspect the relevant existing code before changing it.

Follow the agreed requirements and architecture.
If documents conflict or an essential requirement is unclear,
identify the issue and request a focused clarification.

## 3. Working approach

Work on the current requested task in small, reviewable steps.

For each implementation task:
1. Identify the relevant requirement or acceptance criterion.
2. Briefly explain the implementation plan and affected files.
3. Implement the smallest complete change that satisfies the task.
4. Add or update the relevant tests.
5. Run the appropriate checks.
6. Explain the result and any remaining limitations.

When the task is planning, explanation or review, stay within
that scope.

Explain unfamiliar concepts in simple language when they first
become relevant.

## 4. Implementation rules

Follow the PHP, PostgreSQL and layered structure defined in
ARCHITECTURE.md.

Keep functions focused, names meaningful and responsibilities clear.
Reuse shared authentication, validation and database connection code.

Keep SQL out of presentation templates.
Enforce permissions and validation on the server.

Use the security and configuration requirements in ARCHITECTURE.md.
Never expose credentials in source control, logs or explanations.

Keep dependencies minimal and justify any addition.
Implement the scope defined in SPEC.md.

## 5. Critical workflow rules

Preserve these decisions throughout the implementation:
- Only Healthcare Professionals submit fault reports in the web
  interface. Through the API, only an authenticated client with the
  `report_faults` permission does (D028); its technical account never
  signs in.
- The manager assigns a work order, only from "Open" to "Assigned".
- Reassignment is outside the MVP.
- Only the assigned technician starts the intervention.
- Completion requires corrective actions. They are saved together
  with the completion, with no draft saving.
- Additional problems are described in the corrective actions.
- Completion and return-to-service approval are separate events.
- Only a manager approves return to service. Any manager can approve,
  regardless of who assigned the work order.
- An equipment item can have at most one pending work order.
- A completed work order awaiting approval still counts as pending.
- Equipment availability is derived from pending work orders.
- Every work order creation path and the approval follow the
  equipment locking procedure in ARCHITECTURE.md.

Follow SPEC.md for the complete rules, the permission matrix and
the permitted transitions.

## 6. Verification

Associate implemented requirements with their automated tests.

Test successful operations and relevant failure cases, including
permissions, invalid transitions and duplicate submissions.

Use a separate database with fictional data for database tests.
Use PHPUnit, as defined in ARCHITECTURE.md, for unit and
integration tests. Cover simultaneous submissions with a
concurrency test that uses independent database connections.

Report the commands actually executed and their results.
Never claim that a test passed without running it.

If a check cannot run, explain the blocker and identify what remains
unverified.

Record manual interface checks separately from automated tests.

When reporting the environment or a resource, distinguish what was
confirmed absent by a query from what has not been verified.

## 7. Documentation and progress

Keep documentation consistent with the implemented behavior.

Record significant decisions and their reasons in DECISIONS.md.
Document verified setup and test commands in README.md.

At the end of each task, explain:
- What changed and which files were affected.
- Why the solution was chosen.
- How it was verified.
- Any remaining issue.
- The next small step.

Development and verification happen locally.
Deployment to FEUP is a separate task requested by the developer.