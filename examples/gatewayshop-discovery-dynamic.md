# AI Assistant — Business Operation Discovery Report

> Deterministic static analysis, plus runtime traces recorded by the host's own tests (marked `[runtime]`; they never make an operation eligible). This tool executed and modified nothing. No LLM was used.

- **Generated:** 2026-12-10T10:00:00+00:00 · **Package:** 1.3.0 · **Schema:** 1.1
- **Base path:** `/path/to/app`
- **Routes seen:** 17 · **Operations:** 16
- **Runtime traces:** 1 of 1 file(s) accepted · 8 observation(s): 8 matched, 0 stale, 0 unmatched · sha256 `4e52034806ad73e81714ec7e4e39cace1a561893b89fc29442181b3cfd5f69e7`

## Summary

| Metric | Value |
| --- | --- |
| Operations | 16 |
| By kind | read: 14, destructive: 1, write: 1 |
| With conflict | 2 |
| Read-eligible | 9 |
| Write-eligible (advisory) | 0 |
| Needs review | 7 |
| Avg completeness | 0.78 |
| Skipped routes | 1 |

## Operations (exceptions first)

### `order.summary` — Order Summary  (⚠️ CONFLICT)

- **Kind:** Read
- **Completeness:** 1 (6/6)
- **Read eligible:** no — No strong ownership scoping evidence — cannot confirm it only returns the caller's own data. Has an unresolved conflict.
- **Write eligible:** no — Not a write/destructive operation. No strong ownership scoping evidence. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found. Has an unresolved conflict.

**Entry points:**
- `GET orders/{order}/summary` — middleware: web, auth

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| order | — | yes | route | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route GET orders/{order}/summary handled by Fixtures\GatewayShop\Http\Controllers\OrderController@summary
    - ↳ app/Http/Controllers/OrderController.php::summary() L50-57
- [Verified fact] _Parameter_: Parameters: order.
    - ↳ app/Http/Controllers/OrderController.php::summary() L50
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@summary()
- [Strong inference] _Ownership_: Ownership via configured owner-check helper Fixtures\GatewayShop\Support\OwnerCheck::owns() (config: discovery.ownership_checks): `!\Fixtures\GatewayShop\Support\OwnerCheck::owns($order, auth()->user())` denies non-owners before `$order` is used.
    - ↳ app/Http/Controllers/OrderController.php::summary() L52
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@summary()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.
- [Strong inference] `[runtime]` _Test_: Observed at runtime: 2 request(s) from 2 test(s) reached this route (200×2).
    - ↳ tests/Feature/OrderTest.php::test_owner_can_open_order_summary() L70
    - ↳ tests/Feature/OrderTest.php::test_stranger_can_open_order_summary() L80
- [Strong inference] `[runtime]` _Read Write_: Runtime: no database writes in 2 successful request(s).
    - ↳ tests/Feature/OrderTest.php::test_owner_can_open_order_summary() L70
    - ↳ tests/Feature/OrderTest.php::test_stranger_can_open_order_summary() L80
- [Conflict] `[runtime]` _Ownership_: Runtime: a non-owner received a successful response for Order 'order' without any authorization check on it — contradicts the static ownership evidence.
    - ↳ tests/Feature/OrderTest.php::test_stranger_can_open_order_summary() L80

**Runtime `[runtime]` (traces from the host's tests):** contradicted — 2 current observation(s), 0 stale, 2 clean
- Tests: `Tests\Feature\OrderTest::test_owner_can_open_order_summary`, `Tests\Feature\OrderTest::test_stranger_can_open_order_summary`
- Statuses: 200×2 · actors: 2 authenticated, 0 guest
- Corroborated by: K1, K4 · contradicted by: C2

---

### `order.track` — Order Track  (⚠️ CONFLICT)

- **Kind:** Read
- **Completeness:** 1 (6/6)
- **Read eligible:** no — Has an unresolved conflict.
- **Write eligible:** no — Not a write/destructive operation. No test coverage reference found. Has an unresolved conflict.

**Entry points:**
- `GET orders/{order}/track` — middleware: web, auth

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| order | — | yes | route | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route GET orders/{order}/track handled by Fixtures\GatewayShop\Http\Controllers\OrderController@track
    - ↳ app/Http/Controllers/OrderController.php::track() L60-67
- [Verified fact] _Parameter_: Parameters: order.
    - ↳ app/Http/Controllers/OrderController.php::track() L60
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@track()
- [Verified fact] _Authorization_: Authorization enforced in code: authorize('view').
    - ↳ app/Http/Controllers/OrderController.php::track() L62
- [Strong inference] _Ownership_: Route-bound Order $order is authorized by policy OrderPolicy::view() ($this->authorize('view', $order)), which allows only when the caller owns it: $user->id === $order->user_id.
    - ↳ app/Policies/OrderPolicy.php::view() L12-15
    - ↳ app/Http/Controllers/OrderController.php::track() L62
- [Strong inference] _Authorization_: Policy OrderPolicy::view() enforces authorization on route-bound Order $order ($this->authorize('view', $order)): $user->id === $order->user_id.
    - ↳ app/Policies/OrderPolicy.php::view() L12-15
    - ↳ app/Http/Controllers/OrderController.php::track() L62
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@track()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.
- [Strong inference] `[runtime]` _Test_: Observed at runtime: 1 request(s) from 1 test(s) reached this route (200×1).
    - ↳ tests/Feature/OrderTest.php::test_owner_can_track_order() L90
- [Strong inference] `[runtime]` _Authorization_: Runtime: ability 'view' evaluated on Order (allowed 1, denied 0).
    - ↳ tests/Feature/OrderTest.php::test_owner_can_track_order() L90
- [Conflict] `[runtime]` _Read Write_: Runtime: this operation is classified as a read, but a successful request wrote to orders (update) inside the action.
    - ↳ tests/Feature/OrderTest.php::test_owner_can_track_order() L90

**Runtime `[runtime]` (traces from the host's tests):** contradicted — 1 current observation(s), 0 stale, 1 clean
- Tests: `Tests\Feature\OrderTest::test_owner_can_track_order`
- Statuses: 200×1 · actors: 1 authenticated, 0 guest
- Authorization checks: `Fixtures\GatewayShop\Policies\OrderPolicy::view` (allowed 1, denied 0)
- Corroborated by: K1, K3 · contradicted by: C1

---

### `order.delete` — Order Delete

- **Kind:** Destructive
- **Completeness:** 0.83 (5/6; missing: tests)
- **Read eligible:** no — Not classified as a read operation (kind: destructive).
- **Write eligible:** no — No test coverage reference found.

**Entry points:**
- `DELETE orders/{order}` — middleware: web, auth

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| order | — | yes | route | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route DELETE orders/{order} handled by Fixtures\GatewayShop\Http\Controllers\OrderController@destroy
    - ↳ app/Http/Controllers/OrderController.php::destroy() L83-90
- [Verified fact] _Parameter_: Parameters: order.
    - ↳ app/Http/Controllers/OrderController.php::destroy() L83
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@destroy()
- [Verified fact] _Authorization_: Authorization enforced in code: authorize('view').
    - ↳ app/Http/Controllers/OrderController.php::destroy() L85
- [Verified fact] _Side Effect_: Writes data: ->delete().
    - ↳ app/Http/Controllers/OrderController.php::destroy() L87
- [Strong inference] _Ownership_: Route-bound Order $order is authorized by policy OrderPolicy::view() ($this->authorize('view', $order)), which allows only when the caller owns it: $user->id === $order->user_id.
    - ↳ app/Policies/OrderPolicy.php::view() L12-15
    - ↳ app/Http/Controllers/OrderController.php::destroy() L85
- [Strong inference] _Authorization_: Policy OrderPolicy::view() enforces authorization on route-bound Order $order ($this->authorize('view', $order)): $user->id === $order->user_id.
    - ↳ app/Policies/OrderPolicy.php::view() L12-15
    - ↳ app/Http/Controllers/OrderController.php::destroy() L85
- [Verified fact] _Read Write_: Classified as Destructive (verbs: DELETE; writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@destroy()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.

**Runtime `[runtime]` (traces from the host's tests):** not\_observed — 0 current observation(s), 0 stale, 0 clean

---

### `order.create` — Order Create

- **Kind:** Write
- **Completeness:** 1 (6/6)
- **Read eligible:** no — Not classified as a read operation (kind: write).
- **Write eligible:** no — No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `POST orders` — middleware: web, auth

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| total | numeric | yes | form_request | no |
| note | string | no | form_request | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route POST orders handled by Fixtures\GatewayShop\Http\Controllers\OrderController@store
    - ↳ app/Http/Controllers/OrderController.php::store() L70-80
- [Verified fact] _Parameter_: Parameters: total, note.
    - ↳ app/Http/Controllers/OrderController.php::store() L70
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@store()
- [Verified fact] _Side Effect_: Writes data: ->create().
    - ↳ app/Http/Controllers/OrderController.php::store() L72
- [Strong inference] _Ownership_: Data access is scoped to the authenticated user (1 site(s): app/Http/Controllers/OrderController.php::store() L72).
    - ↳ app/Http/Controllers/OrderController.php::store() L72
- [Weak inference] _Authorization_: FormRequest StoreOrderRequest::authorize() always returns true — no authorization.
    - ↳ app/Http/Requests/StoreOrderRequest.php::authorize() L11-14
- [Verified fact] _Read Write_: Classified as Write (verbs: POST; writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@store()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.
- [Strong inference] `[runtime]` _Test_: Observed at runtime: 1 request(s) from 1 test(s) reached this route (201×1).
    - ↳ tests/Feature/OrderTest.php::test_owner_can_create_order() L100
- [Strong inference] `[runtime]` _Side Effect_: Observed at runtime: events \[OrderPlaced\], jobs \[NotifyWarehouse\], mail \[OrderReceipt\], notifications \[NullChannel\].
    - ↳ tests/Feature/OrderTest.php::test_owner_can_create_order() L100

**Runtime `[runtime]` (traces from the host's tests):** observed — 1 current observation(s), 0 stale, 1 clean
- Tests: `Tests\Feature\OrderTest::test_owner_can_create_order`
- Statuses: 201×1 · actors: 1 authenticated, 0 guest
- Corroborated by: K1, K5 · contradicted by: -

---

### `order.count` — Order Count

- **Kind:** Read
- **Completeness:** 0.67 (4/6; missing: params, ownership)
- **Read eligible:** no — No strong ownership scoping evidence — cannot confirm it only returns the caller's own data.
- **Write eligible:** no — Not a write/destructive operation. No strong ownership scoping evidence. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `GET orders/count` — middleware: web, auth, Fixtures\GatewayShop\Http\Middleware\TouchLastSeen

**Evidence:**
- [Verified fact] _Entry Point_: Route GET orders/count handled by Fixtures\GatewayShop\Http\Controllers\OrderController@count
    - ↳ app/Http/Controllers/OrderController.php::count() L93-96
- [Unknown] _Parameter_: No input parameters detected (no route segments, FormRequest or primitive signature params).
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@count()
- [Weak inference] _Ownership_: Operates on the authenticated user (auth()->user()/$request->user()); no explicit owner-scoping query observed.
    - ↳ app/Http/Controllers/OrderController.php::count() L93
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@count()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.
- [Strong inference] `[runtime]` _Test_: Observed at runtime: 1 request(s) from 1 test(s) reached this route (200×1).
    - ↳ tests/Feature/OrderTest.php::test_order_count() L60
- [Weak inference] `[runtime]` _Ownership_: Runtime: a SELECT on orders was bound to the caller's id.
    - ↳ tests/Feature/OrderTest.php::test_order_count() L60
- [Weak inference] `[runtime]` _Read Write_: Runtime: a write to users (update) happened outside the action (middleware, route binding or a listener) — noted, not a conflict.
    - ↳ tests/Feature/OrderTest.php::test_order_count() L60

**Runtime `[runtime]` (traces from the host's tests):** observed — 1 current observation(s), 0 stale, 1 clean
- Tests: `Tests\Feature\OrderTest::test_order_count`
- Statuses: 200×1 · actors: 1 authenticated, 0 guest
- Corroborated by: K1, K6 · contradicted by: -

---

### `order.everyone` — Order Everyone

- **Kind:** Read
- **Completeness:** 0.5 (3/6; missing: params, ownership, tests)
- **Read eligible:** no — No strong ownership scoping evidence — cannot confirm it only returns the caller's own data.
- **Write eligible:** no — Not a write/destructive operation. No strong ownership scoping evidence. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `GET everyone/orders` — middleware: web, auth

**Evidence:**
- [Verified fact] _Entry Point_: Route GET everyone/orders handled by Fixtures\GatewayShop\Http\Controllers\OrderController@everyone
    - ↳ app/Http/Controllers/OrderController.php::everyone() L99-102
- [Unknown] _Parameter_: No input parameters detected (no route segments, FormRequest or primitive signature params).
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@everyone()
- [Weak inference] _Ownership_: No object identifier in the request (no route parameter or id input) — operates on the caller's context or public data; ownership not proven.
    - ↳ app/Http/Controllers/OrderController.php::everyone() L99
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@everyone()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.

**Runtime `[runtime]` (traces from the host's tests):** not\_observed — 0 current observation(s), 0 stale, 0 clean

---

### `order.legacy` — Order Legacy

- **Kind:** Read
- **Completeness:** 0.5 (3/6; missing: params, ownership, tests)
- **Read eligible:** no — No strong ownership scoping evidence — cannot confirm it only returns the caller's own data.
- **Write eligible:** no — Not a write/destructive operation. No strong ownership scoping evidence. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `GET legacy/orders` — middleware: web, auth

**Evidence:**
- [Verified fact] _Entry Point_: Route GET legacy/orders handled by Fixtures\GatewayShop\Http\Controllers\OrderController@legacy
    - ↳ app/Http/Controllers/OrderController.php::legacy() L105-108
- [Unknown] _Parameter_: No input parameters detected (no route segments, FormRequest or primitive signature params).
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@legacy()
- [Weak inference] _Ownership_: No object identifier in the request (no route parameter or id input) — operates on the caller's context or public data; ownership not proven.
    - ↳ app/Http/Controllers/OrderController.php::legacy() L105
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@legacy()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.

**Runtime `[runtime]` (traces from the host's tests):** not\_observed — 0 current observation(s), 0 stale, 0 clean

---

### `admin_order.list` — Admin Order List  (✅ read-eligible)

- **Kind:** Read
- **Completeness:** 0.67 (4/6; missing: params, tests)
- **Read eligible:** yes — Read, strongly ownership-scoped, no conflicts.
- **Write eligible:** no — Not a write/destructive operation. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `GET admin/orders` — middleware: web, auth:admin

**Evidence:**
- [Verified fact] _Entry Point_: Route GET admin/orders handled by Fixtures\GatewayShop\Http\Controllers\AdminOrderController@index
    - ↳ app/Http/Controllers/AdminOrderController.php::index() L10-13
- [Unknown] _Parameter_: No input parameters detected (no route segments, FormRequest or primitive signature params).
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth:admin). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\AdminOrderController@index()
- [Strong inference] _Ownership_: Data access is scoped to the authenticated user (1 site(s): app/Http/Controllers/AdminOrderController.php::index() L12).
    - ↳ app/Http/Controllers/AdminOrderController.php::index() L12
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\AdminOrderController@index()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references AdminOrderController.

**Runtime `[runtime]` (traces from the host's tests):** not\_observed — 0 current observation(s), 0 stale, 0 clean

---

### `api_order.list` — Api Order List  (✅ read-eligible)

- **Kind:** Read
- **Completeness:** 0.67 (4/6; missing: params, tests)
- **Read eligible:** yes — Read, strongly ownership-scoped, no conflicts.
- **Write eligible:** no — Not a write/destructive operation. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `GET api/orders` — middleware: web, auth:token

**Evidence:**
- [Verified fact] _Entry Point_: Route GET api/orders handled by Fixtures\GatewayShop\Http\Controllers\ApiOrderController@index
    - ↳ app/Http/Controllers/ApiOrderController.php::index() L12-15
- [Unknown] _Parameter_: No input parameters detected (no route segments, FormRequest or primitive signature params).
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth:token). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\ApiOrderController@index()
- [Strong inference] _Ownership_: Data access is scoped to the authenticated user (1 site(s): app/Http/Controllers/ApiOrderController.php::index() L14).
    - ↳ app/Http/Controllers/ApiOrderController.php::index() L14
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\ApiOrderController@index()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references ApiOrderController.

**Runtime `[runtime]` (traces from the host's tests):** not\_observed — 0 current observation(s), 0 stale, 0 clean

---

### `order.export` — Order Export  (✅ read-eligible)

- **Kind:** Read
- **Completeness:** 0.67 (4/6; missing: params, tests)
- **Read eligible:** yes — Read, strongly ownership-scoped, no conflicts.
- **Write eligible:** no — Not a write/destructive operation. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `GET orders/export` — middleware: web, auth

**Evidence:**
- [Verified fact] _Entry Point_: Route GET orders/export handled by Fixtures\GatewayShop\Http\Controllers\OrderController@export
    - ↳ app/Http/Controllers/OrderController.php::export() L28-31
- [Unknown] _Parameter_: No input parameters detected (no route segments, FormRequest or primitive signature params).
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@export()
- [Strong inference] _Ownership_: Data access is scoped to the authenticated user (1 site(s): app/Http/Controllers/OrderController.php::export() L30).
    - ↳ app/Http/Controllers/OrderController.php::export() L30
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@export()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.

**Runtime `[runtime]` (traces from the host's tests):** not\_observed — 0 current observation(s), 0 stale, 0 clean

---

### `report.summary` — Report Summary  (✅ read-eligible)

- **Kind:** Read
- **Completeness:** 0.67 (4/6; missing: params, tests)
- **Read eligible:** yes — Read, strongly ownership-scoped, no conflicts.
- **Write eligible:** no — Not a write/destructive operation. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `GET reports/summary` — middleware: web, auth, throttle:2,1

**Evidence:**
- [Verified fact] _Entry Point_: Route GET reports/summary handled by Fixtures\GatewayShop\Http\Controllers\ReportController@summary
    - ↳ app/Http/Controllers/ReportController.php::summary() L10-13
- [Unknown] _Parameter_: No input parameters detected (no route segments, FormRequest or primitive signature params).
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\ReportController@summary()
- [Strong inference] _Ownership_: Data access is scoped to the authenticated user (1 site(s): app/Http/Controllers/ReportController.php::summary() L12).
    - ↳ app/Http/Controllers/ReportController.php::summary() L12
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\ReportController@summary()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references ReportController.

**Runtime `[runtime]` (traces from the host's tests):** not\_observed — 0 current observation(s), 0 stale, 0 clean

---

### `whoami` — Whoami  (✅ read-eligible)

- **Kind:** Read
- **Completeness:** 0.67 (4/6; missing: params, tests)
- **Read eligible:** yes — Read, strongly ownership-scoped, no conflicts.
- **Write eligible:** no — Not a write/destructive operation. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `GET whoami` — middleware: web, auth

**Evidence:**
- [Verified fact] _Entry Point_: Route GET whoami handled by Fixtures\GatewayShop\Http\Controllers\WhoamiController@__invoke
    - ↳ app/Http/Controllers/WhoamiController.php::__invoke() L12-18
- [Unknown] _Parameter_: No input parameters detected (no route segments, FormRequest or primitive signature params).
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\WhoamiController@__invoke()
- [Strong inference] _Ownership_: Data access is scoped to the authenticated user (1 site(s): app/Http/Controllers/WhoamiController.php::__invoke() L16).
    - ↳ app/Http/Controllers/WhoamiController.php::__invoke() L16
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\WhoamiController@__invoke()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references WhoamiController.

**Runtime `[runtime]` (traces from the host's tests):** not\_observed — 0 current observation(s), 0 stale, 0 clean

---

### `order.get` — Order Get  (✅ read-eligible)

- **Kind:** Read
- **Completeness:** 1 (6/6)
- **Read eligible:** yes — Read, strongly ownership-scoped, no conflicts.
- **Write eligible:** no — Not a write/destructive operation. No test coverage reference found.

**Entry points:**
- `GET orders/{order}` — middleware: web, auth

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| order | — | yes | route | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route GET orders/{order} handled by Fixtures\GatewayShop\Http\Controllers\OrderController@show
    - ↳ app/Http/Controllers/OrderController.php::show() L34-39
- [Verified fact] _Parameter_: Parameters: order.
    - ↳ app/Http/Controllers/OrderController.php::show() L34
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@show()
- [Verified fact] _Authorization_: Authorization enforced in code: authorize('view').
    - ↳ app/Http/Controllers/OrderController.php::show() L36
- [Strong inference] _Ownership_: Route-bound Order $order is authorized by policy OrderPolicy::view() ($this->authorize('view', $order)), which allows only when the caller owns it: $user->id === $order->user_id.
    - ↳ app/Policies/OrderPolicy.php::view() L12-15
    - ↳ app/Http/Controllers/OrderController.php::show() L36
- [Strong inference] _Authorization_: Policy OrderPolicy::view() enforces authorization on route-bound Order $order ($this->authorize('view', $order)): $user->id === $order->user_id.
    - ↳ app/Policies/OrderPolicy.php::view() L12-15
    - ↳ app/Http/Controllers/OrderController.php::show() L36
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@show()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.
- [Strong inference] `[runtime]` _Test_: Observed at runtime: 2 request(s) from 2 test(s) reached this route (200×1, 403×1).
    - ↳ tests/Feature/OrderTest.php::test_owner_can_view_own_order() L30
    - ↳ tests/Feature/OrderTest.php::test_stranger_cannot_view_order() L40
- [Strong inference] `[runtime]` _Ownership_: Runtime: a non-owner request was denied (403) \[by OrderPolicy::view\].
    - ↳ tests/Feature/OrderTest.php::test_stranger_cannot_view_order() L40
- [Strong inference] `[runtime]` _Authorization_: Runtime: ability 'view' evaluated on Order (allowed 1, denied 1).
    - ↳ tests/Feature/OrderTest.php::test_owner_can_view_own_order() L30
    - ↳ tests/Feature/OrderTest.php::test_stranger_cannot_view_order() L40
- [Strong inference] `[runtime]` _Read Write_: Runtime: no database writes in 1 successful request(s).
    - ↳ tests/Feature/OrderTest.php::test_owner_can_view_own_order() L30

**Runtime `[runtime]` (traces from the host's tests):** corroborated — 2 current observation(s), 0 stale, 2 clean
- Tests: `Tests\Feature\OrderTest::test_owner_can_view_own_order`, `Tests\Feature\OrderTest::test_stranger_cannot_view_order`
- Statuses: 200×1, 403×1 · actors: 2 authenticated, 0 guest
- Authorization checks: `Fixtures\GatewayShop\Policies\OrderPolicy::view` (allowed 1, denied 1)
- Corroborated by: K1, K2, K3, K4 · contradicted by: -

---

### `order.invoice` — Order Invoice  (✅ read-eligible)

- **Kind:** Read
- **Completeness:** 0.83 (5/6; missing: tests)
- **Read eligible:** yes — Read, strongly ownership-scoped, no conflicts.
- **Write eligible:** no — Not a write/destructive operation. No test coverage reference found.

**Entry points:**
- `GET orders/{order}/invoice` — middleware: web, auth

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| order | — | yes | route | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route GET orders/{order}/invoice handled by Fixtures\GatewayShop\Http\Controllers\OrderController@invoice
    - ↳ app/Http/Controllers/OrderController.php::invoice() L42-47
- [Verified fact] _Parameter_: Parameters: order.
    - ↳ app/Http/Controllers/OrderController.php::invoice() L42
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@invoice()
- [Verified fact] _Authorization_: Authorization enforced in code: authorize('view').
    - ↳ app/Http/Controllers/OrderController.php::invoice() L44
- [Strong inference] _Ownership_: Route-bound Order $order is authorized by policy OrderPolicy::view() ($this->authorize('view', $order)), which allows only when the caller owns it: $user->id === $order->user_id.
    - ↳ app/Policies/OrderPolicy.php::view() L12-15
    - ↳ app/Http/Controllers/OrderController.php::invoice() L44
- [Strong inference] _Authorization_: Policy OrderPolicy::view() enforces authorization on route-bound Order $order ($this->authorize('view', $order)): $user->id === $order->user_id.
    - ↳ app/Policies/OrderPolicy.php::view() L12-15
    - ↳ app/Http/Controllers/OrderController.php::invoice() L44
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@invoice()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.

**Runtime `[runtime]` (traces from the host's tests):** not\_observed — 0 current observation(s), 0 stale, 0 clean

---

### `order.list` — Order List  (✅ read-eligible)

- **Kind:** Read
- **Completeness:** 1 (6/6)
- **Read eligible:** yes — Read, strongly ownership-scoped, no conflicts.
- **Write eligible:** no — Not a write/destructive operation. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `GET orders` — middleware: web, auth

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| status | string | no | form_request | no |
| page | integer | no | form_request | no |
| user_id | integer | no | form_request | ⚠️ yes |
| filters | array | no | form_request | no |
| filters.* | string | no | form_request | no |
| since | date | no | form_request | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route GET orders handled by Fixtures\GatewayShop\Http\Controllers\OrderController@index
    - ↳ app/Http/Controllers/OrderController.php::index() L22-25
- [Weak inference] _Ownership_: Input accepts identity field 'user_id' via IndexOrdersRequest; it must be injected from the authenticated context, never trusted from input.
    - ↳ app/Http/Requests/IndexOrdersRequest.php::rules()
- [Verified fact] _Parameter_: Parameters: status, page, user_id, filters, filters.*, since.
    - ↳ app/Http/Controllers/OrderController.php::index() L22
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@index()
- [Strong inference] _Ownership_: Data access is scoped to the authenticated user (1 site(s): app/Http/Controllers/OrderController.php::index() L24).
    - ↳ app/Http/Controllers/OrderController.php::index() L24
- [Weak inference] _Authorization_: FormRequest IndexOrdersRequest::authorize() always returns true — no authorization.
    - ↳ app/Http/Requests/IndexOrdersRequest.php::authorize() L11-14
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\OrderController@index()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.
- [Strong inference] `[runtime]` _Test_: Observed at runtime: 1 request(s) from 1 test(s) reached this route (200×1).
    - ↳ tests/Feature/OrderTest.php::test_owner_can_list_orders() L50
- [Strong inference] `[runtime]` _Read Write_: Runtime: no database writes in 1 successful request(s).
    - ↳ tests/Feature/OrderTest.php::test_owner_can_list_orders() L50
- [Weak inference] `[runtime]` _Ownership_: Runtime: a SELECT on orders was bound to the caller's id.
    - ↳ tests/Feature/OrderTest.php::test_owner_can_list_orders() L50

**Runtime `[runtime]` (traces from the host's tests):** corroborated — 1 current observation(s), 0 stale, 1 clean
- Tests: `Tests\Feature\OrderTest::test_owner_can_list_orders`
- Statuses: 200×1 · actors: 1 authenticated, 0 guest
- Corroborated by: K1, K4, K6 · contradicted by: -

---

### `post.get` — Post Get  (✅ read-eligible)

- **Kind:** Read
- **Completeness:** 0.83 (5/6; missing: tests)
- **Read eligible:** yes — Read, strongly ownership-scoped, no conflicts.
- **Write eligible:** no — Not a write/destructive operation. No test coverage reference found.

**Entry points:**
- `GET posts/{post}` — middleware: web, auth

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| post | — | yes | route | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route GET posts/{post} handled by Fixtures\GatewayShop\Http\Controllers\PostController@show
    - ↳ app/Http/Controllers/PostController.php::show() L12-17
- [Verified fact] _Parameter_: Parameters: post.
    - ↳ app/Http/Controllers/PostController.php::show() L12
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\PostController@show()
- [Verified fact] _Authorization_: Authorization enforced in code: authorize('view').
    - ↳ app/Http/Controllers/PostController.php::show() L14
- [Strong inference] _Ownership_: Route-bound Post $post is authorized by policy PostPolicy::view() ($this->authorize('view', $post)), which allows only when the caller owns it: $user->id === $post->user_id.
    - ↳ app/Policies/PostPolicy.php::view() L12-15
    - ↳ app/Http/Controllers/PostController.php::show() L14
- [Strong inference] _Authorization_: Policy PostPolicy::view() enforces authorization on route-bound Post $post ($this->authorize('view', $post)): $user->id === $post->user_id.
    - ↳ app/Policies/PostPolicy.php::view() L12-15
    - ↳ app/Http/Controllers/PostController.php::show() L14
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\GatewayShop\Http\Controllers\PostController@show()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references PostController.

**Runtime `[runtime]` (traces from the host's tests):** not\_observed — 0 current observation(s), 0 stale, 0 clean

---

## Skipped routes (not analyzable)

| Route | Reason |
| --- | --- |
| `GET ping` | Closure route — no controller to analyze. |

