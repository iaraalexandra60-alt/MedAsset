# MedAsset - API for the PharmaFlow Integration

**Status:** the decisions in section 1 are agreed with PharmaFlow. The
endpoint contracts in sections 3 and 4 are **drafts, not agreed yet**,
and **no endpoint is implemented yet** (branch `assignment-3`). See
SPEC.md section 11 and DECISIONS.md D021 and D022.

## 1. Agreed decisions

| Topic | Decision |
|---|---|
| Style | REST over HTTPS, with JSON request and response bodies |
| Versioning | Paths start with `/api/v1` |
| Authentication | Header `X-API-Key` on every request. One key per direction (the key PharmaFlow sends to MedAsset is different from the key MedAsset sends to PharmaFlow) |
| Credentials | Only in the private configuration files on each server. Never in Git, logs, documentation or messages |
| Timeout | Each application waits at most 3 seconds for the other |
| Failures | Unavailability, invalid responses and errors are handled; the calling page keeps working and shows that the information is not available |
| Error format | `{"error": {"code": "...", "message": "..."}}` |
| Department codes | `ICU`, `CARD`, `ED`, `RAD`, `ONC` (table below) |
| Equipment type | `infusion_pump` identifies infusion pumps |

| Code | Department |
|---|---|
| ICU | Intensive Care Unit |
| CARD | Cardiology |
| ED | Emergency Department |
| RAD | Radiology |
| ONC | Oncology |

Planned base URLs (to be confirmed on the server):

| Application | Base URL |
|---|---|
| MedAsset | `https://gnomo.fe.up.pt/~<medasset-user>/medasset/api/v1` |
| PharmaFlow | `https://gnomo.fe.up.pt/~<pharmaflow-user>/pharmaflow/public/api/v1` |

`<medasset-user>` and `<pharmaflow-user>` are the FEUP usernames of the
two developers; the real base URL of PharmaFlow will be kept in the
private configuration of MedAsset.

## 2. Planned endpoints

| Provider | Method and path | Purpose | Priority | Contract |
|---|---|---|---|---|
| MedAsset | `GET /api/v1/equipment` | Equipment of a department, with availability; used for infusion pumps | Must have | Draft (section 3) |
| PharmaFlow | `GET /api/v1/equipment-demand` | Pending medication orders that need an infusion pump, per department | Must have | Draft (section 4) |
| MedAsset | `POST /api/v1/fault-reports` | Report a fault from PharmaFlow | Should have, postponed | Not drafted |

## 3. Draft: `GET /api/v1/equipment` (MedAsset)

Not agreed. Proposal for discussion:

- Query parameters: `department` (department code) and `type`
  (equipment type, for example `infusion_pump`). Whether `department`
  is required is still open.
- `available` is `true` when the item has no pending work order
  (SPEC.md section 5.7), the same rule as the MedAsset screens.

```json
{
  "department": {"code": "ICU", "name": "Intensive Care Unit"},
  "type": "infusion_pump",
  "equipment": [
    {"code": "EQ-0001", "name": "Infusion Pump", "type": "infusion_pump",
     "department": "ICU", "location": "ICU Room 3", "available": true}
  ],
  "available_count": 1
}
```

Proposed errors: `401` without a valid key, `400`/`422` for an unknown
department or type, `405` for another method, `500` for an internal
error. Every error uses the agreed error format.

## 4. Draft: `GET /api/v1/equipment-demand` (PharmaFlow)

Not agreed. MedAsset needs, for each department, the number of pending
medication orders that need an infusion pump. Open points: the
parameters (one department or all), the response format and what
"pending" means in PharmaFlow.

## 5. Questions to agree with PharmaFlow

1. Exact request and response of `GET /api/v1/equipment` (parameters,
   fields, names of the availability fields, counts).
2. Exact request and response of `GET /api/v1/equipment-demand`.
3. List of error codes and their HTTP status codes; `401` or `403` for
   an invalid key.
4. Date format (proposal: ISO 8601 in UTC).
5. How the keys are exchanged and changed, and test keys.
6. Whether both servers support the planned URLs (URL rewriting).
7. For the postponed `POST /api/v1/fault-reports`: fields and how the
   reporting nurse is identified in MedAsset.
