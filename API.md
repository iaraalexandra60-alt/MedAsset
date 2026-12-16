# MedAsset - API for the PharmaFlow Integration

**Status (branch `assignment-3`, not deployed):** the decisions in
section 1 are agreed with PharmaFlow. The API infrastructure and the
technical endpoint `GET /api/v1/status` are **implemented** (section 2).
`GET /api/v1/equipment` is **implemented with a PROVISIONAL contract**
(section 4): it is MedAsset's proposal and **has not been agreed with
PharmaFlow**; it may change. MedAsset's client for PharmaFlow's
`GET /api/v1/equipment-demand` is **implemented with a PROVISIONAL
contract** (section 5) and tested **only against a simulated
PharmaFlow**; it has never called the real PharmaFlow API. See SPEC.md
section 11 and DECISIONS.md D021 to D026.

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
| 400 | `invalid_parameter` | `GET /api/v1/equipment`: missing, unknown, repeated or malformed query parameter (provisional) |
| 400 | `unknown_equipment_type` | `GET /api/v1/equipment`: well-formed type that does not exist (provisional) |
| 404 | `not_found` | Unknown path |
| 404 | `unknown_department` | `GET /api/v1/equipment`: well-formed department code that does not exist (provisional) |
| 405 | `method_not_allowed` | Method not allowed for the path (with an `Allow` header) |
| 500 | `internal_error` | Unexpected failure (details only in the private log, without request data) |
| 503 | `service_unavailable` | No usable key configured |

Implemented endpoints:

| Method and path | Response | Notes |
|---|---|---|
| `GET /api/v1/status` | `200 {"status": "ok", "api_version": "v1"}` | Technical endpoint of MedAsset to check the key, HTTPS and the URL. No database access. Not part of the agreed contracts |
| `GET /api/v1/equipment` | See section 4 | **Provisional contract**, not agreed |

## 3. Planned endpoints

| Provider | Method and path | Purpose | Priority | Contract |
|---|---|---|---|---|
| MedAsset | `GET /api/v1/equipment` | Equipment of a department, with availability; used for infusion pumps | Must have | Implemented locally with a provisional contract (section 4); not agreed, not deployed |
| PharmaFlow | `GET /api/v1/equipment-demand` | Open medication orders that need an infusion pump, per department | Must have | MedAsset client implemented locally with a provisional contract (section 5); not agreed, tested only with a simulated PharmaFlow |
| MedAsset | `POST /api/v1/fault-reports` | Report a fault from PharmaFlow | Should have, postponed | Not drafted |

## 4. PROVISIONAL contract: `GET /api/v1/equipment` (MedAsset)

> **Provisional - not agreed with PharmaFlow.** Implemented on the
> `assignment-3` branch so it can be tested and discussed; not deployed.
> Field names, status codes and parameters may change once agreed. The
> format lives only in `src/api/equipment.php`
> (`read_equipment_query()` and `equipment_response_body()`); the
> business rules stay in `department_equipment()` (`src/equipment.php`).

**Request**

```
GET {base URL}/equipment?department=<code>[&type=<type>]
X-API-Key: <key>
```

| Parameter | Required | Rule |
|---|---|---|
| `department` | yes | Department code: 2 to 10 capital letters (`ICU`, `CARD`, `ED`, `RAD`, `ONC`) |
| `type` | no | Equipment type identifier (lowercase letters and `_`), for example `infusion_pump`. Without it, every item of the department is returned |

Any other parameter, an empty value or a repeated parameter
(`department[]=...`) is rejected with `invalid_parameter`.

**Successful response (200)**

- `department`: code and name.
- `type`: the requested type, or `null` without a type filter.
- `counts`: `total`, `available`, `unavailable` (integers).
- `equipment`: list ordered by code; each item has `code`, `name`,
  `type`, `department` (code), `location` and `available` (boolean).
- `available` is `true` when the item has no pending work order (SPEC.md
  section 5.7): open, assigned, in progress, or completed and awaiting
  approval all count as not available. It is the same rule as the
  MedAsset screens.
- A known department with no matching equipment is a normal `200` with
  zero counts and an empty list.

Example (development data, 2026-12-16), `GET .../equipment?department=ICU&type=infusion_pump`:

```json
{
  "department": {"code": "ICU", "name": "Intensive Care Unit"},
  "type": "infusion_pump",
  "counts": {"total": 2, "available": 2, "unavailable": 0},
  "equipment": [
    {"code": "EQ-0001", "name": "Infusion Pump", "type": "infusion_pump", "department": "ICU", "location": "ICU Room 3", "available": true},
    {"code": "EQ-0007", "name": "Infusion Pump", "type": "infusion_pump", "department": "ICU", "location": "ICU Room 2", "available": true}
  ]
}
```

Example without a type, `GET .../equipment?department=ED`:

```json
{
  "department": {"code": "ED", "name": "Emergency Department"},
  "type": null,
  "counts": {"total": 2, "available": 1, "unavailable": 1},
  "equipment": [
    {"code": "EQ-0003", "name": "Defibrillator", "type": "defibrillator", "department": "ED", "location": "Resuscitation Bay 1", "available": false},
    {"code": "EQ-0009", "name": "Infusion Pump", "type": "infusion_pump", "department": "ED", "location": "Resuscitation Bay 2", "available": true}
  ]
}
```

Known department without infusion pumps, `GET .../equipment?department=RAD&type=infusion_pump`:

```json
{
  "department": {"code": "RAD", "name": "Radiology"},
  "type": "infusion_pump",
  "counts": {"total": 0, "available": 0, "unavailable": 0},
  "equipment": []
}
```

**Errors** (agreed error format)

| Case | HTTP | Body |
|---|---|---|
| Missing or invalid key | 401 | `{"error": {"code": "unauthorized", "message": "A valid X-API-Key header is required."}}` |
| Missing, unknown or malformed parameter | 400 | `{"error": {"code": "invalid_parameter", "message": "A query parameter is missing, unknown or invalid."}}` |
| Unknown type (`type=scanner`) | 400 | `{"error": {"code": "unknown_equipment_type", "message": "The equipment type does not exist."}}` |
| Unknown department (`department=NEU`) | 404 | `{"error": {"code": "unknown_department", "message": "The department does not exist."}}` |
| Method other than GET | 405 | `method_not_allowed`, with `Allow: GET` |

Points to confirm with PharmaFlow: the field names (`available` or a
status text), whether the department must be required, whether an
unknown department should be `404` or `400`, and whether PharmaFlow needs
the counts, the list or both.

## 5. PROVISIONAL contract: `GET /api/v1/equipment-demand` (PharmaFlow)

> **Provisional - not agreed with PharmaFlow.** This is the request that
> MedAsset sends and the response it accepts. PharmaFlow has not
> confirmed it, and MedAsset has only tested it against a **simulated**
> PharmaFlow (`tests/Support/fake_pharmaflow.php`). The format lives only
> in `src/integration/equipment_demand.php` (`equipment_demand_query()`
> and `read_equipment_demand_body()`); the dashboard rules do not read
> PharmaFlow JSON.

**Meaning.** For each department, the number of **open medication
orders that need an infusion pump**. Open means the PharmaFlow states
agreed with PharmaFlow: **Submitted**, **In preparation** and
**Partially sent** (the exact identifiers used inside PharmaFlow do not
matter to MedAsset, which only receives the count).

**Request** (all departments in one request)

```
GET {PharmaFlow base URL}/equipment-demand?type=infusion_pump&departments=CARD,ED,ICU,ONC,RAD
X-API-Key: <key given by PharmaFlow to MedAsset>
Accept: application/json
```

| Parameter | Rule |
|---|---|
| `type` | Equipment type identifier; MedAsset sends `infusion_pump` |
| `departments` | Department codes separated by commas (every MedAsset department) |

**Successful response (200, `Content-Type: application/json`)**

```json
{
  "type": "infusion_pump",
  "departments": [
    {"department": "ICU", "open_orders": 3},
    {"department": "CARD", "open_orders": 0},
    {"department": "ED", "open_orders": 1}
  ]
}
```

- `type`: required, equal to the requested type.
- `departments`: required list; each entry has `department` (code) and
  `open_orders` (integer, zero or more). A department appears at most
  once.
- A department that PharmaFlow knows and that has no open order is
  returned with `"open_orders": 0`.
- A department that PharmaFlow does not know (or cannot count) is
  **left out**. MedAsset shows it as "Not reported by PharmaFlow", never
  as zero.
- Extra fields are ignored, so PharmaFlow can add fields (for example a
  timestamp) without breaking MedAsset.

**What MedAsset rejects** (the dashboard then shows that the data is not
available; details in section 5.1):

| Case | Result in MedAsset |
|---|---|
| No answer within 3 seconds (whole request) | `timeout` |
| Connection or TLS failure, certificate not valid | `unreachable` |
| `401` or `403` | `unauthorized` (key not accepted) |
| Any other status than `200`, including redirects (`3xx`), which are not followed | `error_status` |
| Content type not JSON, body larger than 64 KiB, invalid JSON, not a JSON object, `type` different from the request, `departments` missing or not a list, `department` not a code, `open_orders` missing, negative, decimal, text, `null` or boolean, a department listed twice | `invalid_response` |

The whole response is rejected when one entry is invalid: MedAsset does
not show partial numbers it cannot trust.

Example of the interpretation on the dashboard (simulated answer, codes
`ICU` 3, `CARD` 0, `ED` 2, `RAD` 1, `NEU` 4, and no `ONC`):

| Department | Operational infusion pumps (MedAsset) | Open medication orders (PharmaFlow) | Status |
|---|---|---|---|
| Cardiology | 1 of 1 | 0 | — |
| Emergency Department | 0 of 1 | 2 | No operational pump (warning) |
| Intensive Care Unit | 1 of 2 | 3 | — |
| Oncology | 0 of 0 | Not reported by PharmaFlow | — |
| Radiology | 0 of 0 | 1 | No operational pump (warning) |

`NEU` is not a MedAsset department: it is listed below the table as a
code MedAsset does not know, not added to the table.

### 5.1. MedAsset client (implemented, D026)

| Topic | Behaviour |
|---|---|
| Code | `src/integration/pharmaflow.php` (transport) and `src/integration/equipment_demand.php` (contract) |
| Transport | PHP streams (`fopen` with a stream context), no new dependency (D024) |
| Configuration | `'pharmaflow' => ['base_url' => ..., 'api_key' => ...]` in the private configuration only. A missing, placeholder or short key, or an invalid URL, means "not configured": no request is made |
| HTTPS | Required; `verify_peer` and `verify_peer_name` on, self-signed certificates refused. Plain HTTP is accepted only for `127.0.0.1` or `localhost` outside production (local test server); the dashboard then says that the numbers are not real PharmaFlow data |
| Key | Sent only in `X-API-Key`; never in the URL, the page, the log or error messages. It must be printable ASCII without spaces (no header injection) |
| Timeout | 3 seconds for the whole request (connection, headers and body) |
| Redirects | Not followed (`follow_location` 0 and `max_redirects` 1), so the key is never sent to another address |
| Logging | One line per failure in the private log: `MedAsset integration failure: service=pharmaflow operation=equipment-demand reason=<reason>`. No URL, key or response content. A missing configuration is not logged |
| When it runs | Only when a manager opens the dashboard, after the permission check; one request per page load; no cache |

## 6. Questions to agree with PharmaFlow

1. Confirm or change the provisional contract of `GET /api/v1/equipment`
   (section 4).
2. Confirm or change the provisional contract of
   `GET /api/v1/equipment-demand` (section 5): parameter names, a comma
   list for `departments`, field names, `0` for a known department with
   no open order and leaving out unknown departments, and the three open
   states (Submitted, In preparation, Partially sent).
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
