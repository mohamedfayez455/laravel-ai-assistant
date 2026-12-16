# AI Assistant — Business Operation Discovery Report

> Deterministic static analysis. No code was executed or modified. No LLM was used.

- **Generated:** 2026-12-10T10:00:00+00:00 · **Package:** 1.3.0 · **Schema:** 1.2
- **Base path:** `/path/to/app`
- **Routes seen:** 5 · **Operations:** 4

## Summary

| Metric | Value |
| --- | --- |
| Operations | 4 |
| By kind | write: 2, destructive: 1, read: 1 |
| With conflict | 1 |
| Read-eligible | 0 |
| Write-eligible (advisory) | 0 |
| Needs review | 4 |
| Avg completeness | 0.59 |
| Skipped routes | 1 |

## Operations (exceptions first)

### `legacy_order.export` — Legacy Order Export  (⚠️ CONFLICT)

- **Kind:** Write
- **Completeness:** 0.5 (3/6; missing: params, ownership, tests)
- **Read eligible:** no — Not classified as a read operation (kind: write). No strong ownership scoping evidence — cannot confirm it only returns the caller's own data. Has an unresolved conflict.
- **Write eligible:** no — No strong ownership scoping evidence. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found. Has an unresolved conflict.

**Entry points:**
- `GET legacy/orders/export` — middleware: auth

**Evidence:**
- [Verified fact] _Entry Point_: Route GET legacy/orders/export handled by Fixtures\LegacyShop\Http\Controllers\LegacyOrderController@export
    - ↳ app/Http/Controllers/LegacyOrderController.php::export() L33-38
- [Unknown] _Parameter_: No input parameters detected (no route segments, FormRequest or primitive signature params).
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\LegacyShop\Http\Controllers\LegacyOrderController@export()
- [Verified fact] _Side Effect_: Writes data: AuditLog::create().
    - ↳ app/Http/Controllers/LegacyOrderController.php::export() L35
- [Weak inference] _Ownership_: No object identifier in the request (no route parameter or id input) — operates on the caller's context or public data; ownership not proven.
    - ↳ app/Http/Controllers/LegacyOrderController.php::export() L33
- [Verified fact] _Read Write_: Classified as Write (verbs: GET; writes detected).
    - ↳ route::Fixtures\LegacyShop\Http\Controllers\LegacyOrderController@export()
- [Conflict] _Read Write_: GET route performs data writes — verb and behaviour disagree. Treat with caution.
    - ↳ route::Fixtures\LegacyShop\Http\Controllers\LegacyOrderController@export()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references LegacyOrderController.

---

### `legacy_order.delete` — Legacy Order Delete

- **Kind:** Destructive
- **Completeness:** 0.5 (3/6; missing: authz, ownership, tests)
- **Read eligible:** no — Not classified as a read operation (kind: destructive). No strong ownership scoping evidence — cannot confirm it only returns the caller's own data.
- **Write eligible:** no — No strong ownership scoping evidence. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `DELETE legacy/orders/{id}`

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| id | — | yes | route | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route DELETE legacy/orders/{id} handled by Fixtures\LegacyShop\Http\Controllers\LegacyOrderController@destroy
    - ↳ app/Http/Controllers/LegacyOrderController.php::destroy() L41-46
- [Verified fact] _Parameter_: Parameters: id.
    - ↳ app/Http/Controllers/LegacyOrderController.php::destroy() L41
- [Unknown] _Authentication_: No authentication middleware detected on any entry point.
- [Verified fact] _Side Effect_: Writes data: Order::destroy().
    - ↳ app/Http/Controllers/LegacyOrderController.php::destroy() L43
- [Unknown] _Ownership_: No ownership scoping detected in the analyzed path.
- [Verified fact] _Read Write_: Classified as Destructive (verbs: DELETE; writes detected).
    - ↳ route::Fixtures\LegacyShop\Http\Controllers\LegacyOrderController@destroy()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references LegacyOrderController.

---

### `legacy_order.update` — Legacy Order Update

- **Kind:** Write
- **Completeness:** 0.67 (4/6; missing: ownership, tests)
- **Read eligible:** no — Not classified as a read operation (kind: write). No strong ownership scoping evidence — cannot confirm it only returns the caller's own data.
- **Write eligible:** no — No strong ownership scoping evidence. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `POST legacy/orders/{id}` — middleware: auth

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| id | — | yes | route | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route POST legacy/orders/{id} handled by Fixtures\LegacyShop\Http\Controllers\LegacyOrderController@update
    - ↳ app/Http/Controllers/LegacyOrderController.php::update() L23-30
- [Verified fact] _Parameter_: Parameters: id.
    - ↳ app/Http/Controllers/LegacyOrderController.php::update() L23
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\LegacyShop\Http\Controllers\LegacyOrderController@update()
- [Verified fact] _Side Effect_: Writes data: ->save().
    - ↳ app/Http/Controllers/LegacyOrderController.php::update() L27
- [Unknown] _Ownership_: Authenticated, but no ownership scoping or authorization check found on this path. Possible IDOR — must be verified before any exposure.
- [Verified fact] _Read Write_: Classified as Write (verbs: POST; writes detected).
    - ↳ route::Fixtures\LegacyShop\Http\Controllers\LegacyOrderController@update()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references LegacyOrderController.

---

### `legacy_order.get` — Legacy Order Get

- **Kind:** Read
- **Completeness:** 0.67 (4/6; missing: ownership, tests)
- **Read eligible:** no — No strong ownership scoping evidence — cannot confirm it only returns the caller's own data.
- **Write eligible:** no — Not a write/destructive operation. No strong ownership scoping evidence. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `GET legacy/orders/{id}` — middleware: auth

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| id | — | yes | route | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route GET legacy/orders/{id} handled by Fixtures\LegacyShop\Http\Controllers\LegacyOrderController@show
    - ↳ app/Http/Controllers/LegacyOrderController.php::show() L17-20
- [Verified fact] _Parameter_: Parameters: id.
    - ↳ app/Http/Controllers/LegacyOrderController.php::show() L17
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\LegacyShop\Http\Controllers\LegacyOrderController@show()
- [Unknown] _Ownership_: Authenticated, but no ownership scoping or authorization check found on this path. Possible IDOR — must be verified before any exposure.
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\LegacyShop\Http\Controllers\LegacyOrderController@show()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references LegacyOrderController.

---

## Skipped routes (not analyzable)

| Route | Reason |
| --- | --- |
| `GET legacy/health` | Closure route — no controller to analyze. |

