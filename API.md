# MedAsset - API for the PharmaFlow Integration

**Status (branch `assignment-3`, not deployed):** the decisions in
section 1 are agreed with PharmaFlow. The API infrastructure and the
technical endpoint `GET /api/v1/status` are **implemented** (section 2).
`GET /api/v1/equipment` is **implemented** and its contract (section 4)
was **accepted by PharmaFlow without changes** on 2026-12-17; it is not
deployed yet. MedAsset's client for PharmaFlow's
`GET /api/v1/equipment-demand` follows the **agreed contract** (section
5, confirmed by PharmaFlow on 2026-12-17). It is tested **only against
a simulated PharmaFlow**: MedAsset has not called the real PharmaFlow
API yet. See SPEC.md section 11 and DECISIONS.md D021 to D027.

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
PharmaFlow's API is published there (according to PharmaFlow,
2026-12-17); MedAsset has not called it yet (D027).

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
| 400 | `invalid_parameter` | `GET /api/v1/equipment`: missing, unknown, repeated or malformed query parameter |
| 400 | `unknown_equipment_type` | `GET /api/v1/equipment`: well-formed type that does not exist |
| 404 | `not_found` | Unknown path |
| 404 | `unknown_department` | `GET /api/v1/equipment`: well-formed department code that does not exist |
| 405 | `method_not_allowed` | Method not allowed for the path (with an `Allow` header) |
| 500 | `internal_error` | Unexpected failure (details only in the private log, without request data) |
| 503 | `service_unavailable` | No usable key configured |

Implemented endpoints:

| Method and path | Response | Notes |
|---|---|---|
| `GET /api/v1/status` | `200 {"status": "ok", "api_version": "v1"}` | Technical endpoint of MedAsset to check the key, HTTPS and the URL. No database access. Not part of the agreed contracts |
| `GET /api/v1/equipment` | See section 4 | Agreed contract (2026-12-17) |

## 3. Planned endpoints

| Provider | Method and path | Purpose | Priority | Contract |
|---|---|---|---|---|
| MedAsset | `GET /api/v1/equipment` | Equipment of a department, with availability; used for infusion pumps | Must have | Agreed (section 4); implemented locally, not deployed |
| PharmaFlow | `GET /api/v1/equipment-demand` | Open medication orders that need an infusion pump, per department | Must have | Agreed (section 5); MedAsset client implemented locally, tested only with a simulated PharmaFlow |
| MedAsset | `POST /api/v1/fault-reports` | Report a fault from PharmaFlow | Should have, postponed | Not drafted |

## 4. Agreed contract: `GET /api/v1/equipment` (MedAsset)

> **Agreed:** proposed by MedAsset (D025) and accepted by PharmaFlow
> without changes on 2026-12-17. Implemented on the `assignment-3`
> branch; not deployed yet. The format lives only in
> `src/api/equipment.php` (`read_equipment_query()` and
> `equipment_response_body()`); the business rules stay in
> `department_equipment()` (`src/equipment.php`).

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

## 5. Agreed contract: `GET /api/v1/equipment-demand` (PharmaFlow)

> **Agreed with PharmaFlow on 2026-12-17 (D027).** PharmaFlow provides
> this endpoint; MedAsset only calls it. MedAsset has tested it only
> against a **simulated** PharmaFlow (`tests/Support/fake_pharmaflow.php`);
> the real API has not been called yet. The format lives only in
> `src/integration/equipment_demand.php` (`equipment_demand_query()` and
> `read_equipment_demand_body()`); the dashboard rules do not read
> PharmaFlow JSON.

**Meaning.** For each department, the number of **open medication
orders that need an infusion pump**, and how many of them are urgent.
Open means the PharmaFlow states **Submitted**, **In preparation** and
**Partially sent** (`counted_statuses` in the answer). The number of open
orders is **not** the number of pumps needed at the same time: one pump
can serve several orders one after another, and MedAsset does not
estimate simultaneous needs.

**Request** (all departments in one request)

```
GET {PharmaFlow base URL}/equipment-demand?type=infusion_pump
X-API-Key: <key given by PharmaFlow to MedAsset>
Accept: application/json
```

| Parameter | Rule |
|---|---|
| `type` | Required. MedAsset sends `infusion_pump`. Missing: `400` |
| `department` | Optional, one department code (unknown code: `404`). MedAsset does not send it: without it, PharmaFlow returns every department with relevant orders |

**Successful response (200, `Content-Type: application/json`)**,
example communicated by PharmaFlow:

```json
{
  "type": "infusion_pump",
  "counted_statuses": ["submitted", "in_preparation", "partially_sent"],
  "departments": [
    {
      "code": "ICU",
      "name": "ICU",
      "open_orders": 2,
      "urgent_orders": 1,
      "medications": [
        {"name": "Vancomycin 1 g vial", "quantity_pending": 6},
        {"name": "Sodium chloride 0.9% 500 ml bag", "quantity_pending": 20}
      ]
    },
    {
      "code": "ONC",
      "name": "Oncology",
      "open_orders": 1,
      "urgent_orders": 0,
      "medications": [
        {"name": "Ceftriaxone 1 g vial", "quantity_pending": 10}
      ]
    }
  ],
  "total_open_orders": 3,
  "generated_at": "2026-12-16T10:42:00+00:00"
}
```

What MedAsset reads and checks:

- `type`: equal to the requested type.
- `departments`: a list; each entry has `code` (a department code, at
  most once), `open_orders` (integer, zero or more) and `urgent_orders`
  (integer from zero to `open_orders`).
- `total_open_orders`: integer equal to the sum of `open_orders`.
- `name`, `medications`, `counted_statuses` and `generated_at` are not
  used (the medication list is not shown). Other extra fields are
  ignored. The order of departments and medications does not matter.

Departments missing from the answer. PharmaFlow lists only departments
with at least one relevant open order:

| Department | Missing from the answer means | Shown as |
|---|---|---|
| `ICU`, `CARD`, `ED`, `ONC` (confirmed in both applications) | Zero orders | `0` open, `0` urgent |
| `RAD` (not confirmed in PharmaFlow yet) | Unknown | "Not reported by PharmaFlow" (never zero, no warning) |

The list of confirmed codes is `PHARMAFLOW_DEPARTMENT_CODES` in
`src/integration/equipment_demand.php`. If PharmaFlow confirms `RAD`, it
is added there.

**Errors** (agreed error format `{"error": {"code": ..., "message": ...}}`)

| PharmaFlow answer | Result in MedAsset |
|---|---|
| `401` (key missing or invalid) or `403` | `unauthorized` (key not accepted) |
| `400` (type missing), `404` (unknown department), `5xx`, any other status than `200`, including redirects (`3xx`), which are not followed | `error_status` |
| No answer within 3 seconds (whole request) | `timeout` |
| Connection or TLS failure, certificate not valid | `unreachable` |
| Content type not JSON, body larger than 64 KiB, invalid JSON, not a JSON object, `type` different from the request, `departments` missing or not a list, `code` missing or not a code, `open_orders` or `urgent_orders` missing, negative, decimal, text, `null` or boolean, `urgent_orders` above `open_orders`, a department listed twice, `total_open_orders` missing or different from the sum | `invalid_response` |

MedAsset does not read the error body: the HTTP status is enough. The
whole response is rejected when one entry is invalid: MedAsset does not
show partial numbers it cannot trust.

Example of the interpretation on the dashboard (the example answer
above with `NEU` 4 added to show an unknown code; illustrative pump
numbers, where the two Oncology pumps have a pending work order):

| Department | Operational infusion pumps (MedAsset) | Open orders (PharmaFlow) | Urgent orders (PharmaFlow) | Status |
|---|---|---|---|---|
| Cardiology | 1 of 1 | 0 | 0 | — |
| Emergency Department | 1 of 1 | 0 | 0 | — |
| Intensive Care Unit | 2 of 2 | 2 | 1 | — |
| Oncology | 0 of 2 | 1 | 0 | No operational pump (warning) |
| Radiology | 0 of 0 | Not reported by PharmaFlow | — | — |

`NEU` is not a MedAsset department: it is listed below the table as a
code MedAsset does not know, not added to the table.

### 5.1. MedAsset client (implemented, D026, D027)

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

## 6. Open points with PharmaFlow

1. Whether PharmaFlow will use the `RAD` department code. Until then,
   MedAsset shows Radiology as "Not reported by PharmaFlow".
2. How the production keys are exchanged and changed (not generated
   yet).
3. A first real call between the two servers once MedAsset is deployed
   (MedAsset could not reach the FEUP server from the development
   computer on 2026-12-17).
4. For the postponed `POST /api/v1/fault-reports`: fields and how the
   reporting nurse is identified in MedAsset.
