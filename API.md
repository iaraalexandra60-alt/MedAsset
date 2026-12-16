# MedAsset - API for the PharmaFlow Integration

**Status (branch `assignment-3`, not deployed):** the decisions in
section 1 are agreed with PharmaFlow. The API infrastructure and the
technical endpoint `GET /api/v1/status` are **implemented** (section 2).
The business endpoint contracts in sections 4 and 5 are **drafts, not
agreed yet**, and those endpoints are **not implemented**. See SPEC.md
section 11 and DECISIONS.md D021, D022 and D023.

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

Base URLs. MedAsset's URL was confirmed on the server on 2026-12-15
(URL rewriting works, D024); the API is not published there yet.
PharmaFlow's base URL answers over HTTPS (404 for now).

| Application | Base URL |
|---|---|
| MedAsset | `https://gnomo.fe.up.pt/~<medasset-user>/medasset/api/v1` |
| PharmaFlow | `https://gnomo.fe.up.pt/~<pharmaflow-user>/pharmaflow/public/api/v1` |

`<medasset-user>` and `<pharmaflow-user>` are the FEUP usernames of the
two developers; the real base URL of PharmaFlow will be kept in the
private configuration of MedAsset.

## 2. Implemented infrastructure (D023)

| Topic | Behaviour |
|---|---|
| Entry point | `public/api.php`, separate from the web interface. No session, no cookies, no HTML |
| URLs | `.../medasset/api.php/v1/<resource>` (PATH_INFO, no server configuration needed). `.../medasset/api/v1/<resource>` once URL rewriting is installed on the server (`deploy/api.htaccess.example`, only after the server checks) |
| Authentication | `X-API-Key` header only (not the query string or cookies), compared with `hash_equals()` against every configured key |
| Keys | Private configuration: `'api' => ['keys' => ['pharmaflow' => '...']]`. Keys shorter than 32 characters or starting with `replace-with` are ignored. Production keys are not configured yet |
| HTTPS | Required in production; local environments use HTTP on `127.0.0.1` |
| Responses | `Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store`, `X-Content-Type-Options: nosniff` |
| Order of checks | HTTPS (production), configured key, valid key, path, method, handler. Authentication comes before routing |

Implemented error codes (agreed format):

| HTTP | `code` | When |
|---|---|---|
| 401 | `unauthorized` | Missing or invalid `X-API-Key` |
| 403 | `https_required` | HTTP request in production |
| 404 | `not_found` | Unknown path |
| 405 | `method_not_allowed` | Method not allowed for the path (with an `Allow` header) |
| 500 | `internal_error` | Unexpected failure (details only in the private log, without request data) |
| 503 | `service_unavailable` | No usable key configured |

Implemented endpoint:

| Method and path | Response | Notes |
|---|---|---|
| `GET /api/v1/status` | `200 {"status": "ok", "api_version": "v1"}` | Technical endpoint of MedAsset to check the key, HTTPS and the URL. No database access. Not part of the agreed contracts |

## 3. Planned endpoints

| Provider | Method and path | Purpose | Priority | Contract |
|---|---|---|---|---|
| MedAsset | `GET /api/v1/equipment` | Equipment of a department, with availability; used for infusion pumps | Must have | Draft (section 4). Internal query implemented (`department_equipment()`); endpoint not exposed |
| PharmaFlow | `GET /api/v1/equipment-demand` | Pending medication orders that need an infusion pump, per department | Must have | Draft (section 5) |
| MedAsset | `POST /api/v1/fault-reports` | Report a fault from PharmaFlow | Should have, postponed | Not drafted |

## 4. Draft: `GET /api/v1/equipment` (MedAsset)

Not agreed. The internal query already provides, for a department code
and an optional type: each item's code, name, location, department
(code and name), type and availability, the total, available and
unavailable counts, and a distinction between an unknown department and
a known department without matching equipment. Proposal for discussion:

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

Proposed errors (not implemented): `400` for a missing or invalid
parameter or an unknown type, `404` (or `400`) for an unknown department.
A known department without matching equipment is a normal `200` with an
empty list. Every error uses the agreed error format.

## 5. Draft: `GET /api/v1/equipment-demand` (PharmaFlow)

Not agreed. MedAsset needs, for each department, the number of pending
medication orders that need an infusion pump. Open points: the
parameters (one department or all), the response format and what
"pending" means in PharmaFlow.

## 6. Questions to agree with PharmaFlow

1. Exact request and response of `GET /api/v1/equipment` (parameters,
   fields, names of the availability fields, counts).
2. Exact request and response of `GET /api/v1/equipment-demand`.
3. List of error codes and their HTTP status codes. MedAsset currently
   uses `401 unauthorized` for a missing or invalid key; status code of
   an unknown department (`404` or `400`).
4. Date format (proposal: ISO 8601 in UTC).
5. How the keys are exchanged and changed, and test keys.
6. Whether both servers support the planned URLs (URL rewriting).
7. For the postponed `POST /api/v1/fault-reports`: fields and how the
   reporting nurse is identified in MedAsset.
8. Whether PharmaFlow also wants a technical status endpoint like
   `GET /api/v1/status` for connection checks.
