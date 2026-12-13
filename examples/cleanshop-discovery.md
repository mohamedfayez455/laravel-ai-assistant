# AI Assistant — Business Operation Discovery Report

> Deterministic static analysis. No code was executed or modified. No LLM was used.

- **Generated:** 2026-12-10T10:00:00+00:00 · **Package:** 1.3.0 · **Schema:** 1.1
- **Base path:** `/path/to/app`
- **Routes seen:** 6 · **Operations:** 5

## Summary

| Metric | Value |
| --- | --- |
| Operations | 5 |
| By kind | write: 2, read: 3 |
| With conflict | 0 |
| Read-eligible | 2 |
| Write-eligible (advisory) | 0 |
| Needs review | 3 |
| Avg completeness | 0.73 |
| Skipped routes | 0 |

## Operations (exceptions first)

### `order.cancel` — Order Cancel

- **Kind:** Write
- **Completeness:** 0.83 (5/6; missing: ownership)
- **Read eligible:** no — Not classified as a read operation (kind: write). No strong ownership scoping evidence — cannot confirm it only returns the caller's own data.
- **Write eligible:** no — No strong ownership scoping evidence.

**Entry points:**
- `POST api/orders/{order}/cancel` — middleware: auth:sanctum

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| order | — | yes | route | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route POST api/orders/{order}/cancel handled by Fixtures\CleanShop\Http\Controllers\OrderController@cancel
    - ↳ app/Http/Controllers/OrderController.php::cancel() L36-43
- [Verified fact] _Parameter_: Parameters: order.
    - ↳ app/Http/Controllers/OrderController.php::cancel() L36
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth:sanctum). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\CleanShop\Http\Controllers\OrderController@cancel()
- [Verified fact] _Authorization_: Authorization enforced in code: authorize('cancel').
    - ↳ app/Http/Controllers/OrderController.php::cancel() L38
- [Verified fact] _Relation_: Delegates to OrderService::cancel().
    - ↳ app/Http/Controllers/OrderController.php::cancel() L40
- [Verified fact] _Side Effect_: Writes data: ->update().
    - ↳ app/Services/OrderService.php::cancel() L19
- [Unknown] _Ownership_: No ownership scoping detected in the analyzed path.
- [Verified fact] _Read Write_: Classified as Write (verbs: POST; writes detected).
    - ↳ route::Fixtures\CleanShop\Http\Controllers\OrderController@cancel()
- [Strong inference] _Test_: Exercised by test(s) in 1 file(s): tests/OrderFlowTest.php (route name / URI+verb / controller action hit). (Coverage signal, not rule proof.)
    - ↳ tests/OrderFlowTest.php::test_user_can_cancel_their_own_order() L22
    - ↳ tests/OrderFlowTest.php::test_user_cannot_cancel_another_users_order() L29

**Grouping notes:**
- Related to order.create (same service class OrderService, different method) — kept separate: no shared service method.

---

### `order.create` — Order Create

- **Kind:** Write
- **Completeness:** 0.83 (5/6; missing: ownership)
- **Read eligible:** no — Not classified as a read operation (kind: write). No strong ownership scoping evidence — cannot confirm it only returns the caller's own data.
- **Write eligible:** no — No strong ownership scoping evidence. No strong in-code authorization (authorize()/Gate/can) on the path.

**Entry points:**
- `POST api/orders` — middleware: auth:sanctum

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| product_id | integer | yes | form_request | no |
| quantity | integer | yes | form_request | no |
| note | string | no | form_request | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route POST api/orders handled by Fixtures\CleanShop\Http\Controllers\OrderController@store
    - ↳ app/Http/Controllers/OrderController.php::store() L30-33
- [Verified fact] _Parameter_: Parameters: product_id, quantity, note.
    - ↳ app/Http/Controllers/OrderController.php::store() L30
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth:sanctum). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\CleanShop\Http\Controllers\OrderController@store()
- [Verified fact] _Relation_: Delegates to OrderService::place().
    - ↳ app/Http/Controllers/OrderController.php::store() L32
- [Verified fact] _Side Effect_: Writes data: ->create().
    - ↳ app/Services/OrderService.php::place() L14
- [Weak inference] _Ownership_: Operates on the authenticated user (auth()->user()/$request->user()); no explicit owner-scoping query observed.
    - ↳ app/Http/Controllers/OrderController.php::store() L30
- [Weak inference] _Authorization_: FormRequest StoreOrderRequest::authorize() always returns true — no authorization.
    - ↳ app/Http/Requests/StoreOrderRequest.php::authorize() L11-14
- [Verified fact] _Read Write_: Classified as Write (verbs: POST; writes detected).
    - ↳ route::Fixtures\CleanShop\Http\Controllers\OrderController@store()
- [Strong inference] _Test_: Exercised by test(s) in 1 file(s): tests/OrderFlowTest.php (route name / URI+verb / controller action hit). (Coverage signal, not rule proof.)
    - ↳ tests/OrderFlowTest.php::test_user_can_place_an_order() L15

**Grouping notes:**
- Related to order.cancel (same service class OrderService, different method) — kept separate: no shared service method.

---

### `profile.get` — Profile Get

- **Kind:** Read
- **Completeness:** 0.5 (3/6; missing: params, ownership, tests)
- **Read eligible:** no — No strong ownership scoping evidence — cannot confirm it only returns the caller's own data.
- **Write eligible:** no — Not a write/destructive operation. No strong ownership scoping evidence. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `GET api/profile` — middleware: auth:sanctum

**Evidence:**
- [Verified fact] _Entry Point_: Route GET api/profile handled by Fixtures\CleanShop\Http\Controllers\ProfileController@show
    - ↳ app/Http/Controllers/ProfileController.php::show() L10-13
- [Unknown] _Parameter_: No input parameters detected (no route segments, FormRequest or primitive signature params).
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth:sanctum). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\CleanShop\Http\Controllers\ProfileController@show()
- [Weak inference] _Ownership_: Operates on the authenticated user (auth()->user()/$request->user()); no explicit owner-scoping query observed.
    - ↳ app/Http/Controllers/ProfileController.php::show() L10
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\CleanShop\Http\Controllers\ProfileController@show()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references ProfileController.

---

### `order.list` — Order List  (✅ read-eligible)

- **Kind:** Read
- **Completeness:** 0.67 (4/6; missing: params, tests)
- **Read eligible:** yes — Read, strongly ownership-scoped, no conflicts.
- **Write eligible:** no — Not a write/destructive operation. No strong in-code authorization (authorize()/Gate/can) on the path. No test coverage reference found.

**Entry points:**
- `GET api/orders` — middleware: auth:sanctum
- `GET orders` — middleware: auth

**Evidence:**
- [Verified fact] _Entry Point_: 2 routes share handler Fixtures\CleanShop\Http\Controllers\OrderController@index: GET api/orders, GET orders
    - ↳ app/Http/Controllers/OrderController.php::index() L16-19
- [Unknown] _Parameter_: No input parameters detected (no route segments, FormRequest or primitive signature params).
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth:sanctum). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\CleanShop\Http\Controllers\OrderController@index()
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\CleanShop\Http\Controllers\OrderController@index()
- [Strong inference] _Ownership_: Data access is scoped to the authenticated user (1 site(s): app/Http/Controllers/OrderController.php::index() L18).
    - ↳ app/Http/Controllers/OrderController.php::index() L18
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\CleanShop\Http\Controllers\OrderController@index()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.

**Grouping notes:**
- Merged 2 routes: identical controller handler Fixtures\CleanShop\Http\Controllers\OrderController@index (verified fact).

---

### `order.get` — Order Get  (✅ read-eligible)

- **Kind:** Read
- **Completeness:** 0.83 (5/6; missing: tests)
- **Read eligible:** yes — Read, strongly ownership-scoped, no conflicts.
- **Write eligible:** no — Not a write/destructive operation. No test coverage reference found.

**Entry points:**
- `GET api/orders/{order}` — middleware: auth:sanctum

**Parameters:**

| Name | Type | Required | Source | Identity |
| --- | --- | --- | --- | --- |
| order | — | yes | route | no |

**Evidence:**
- [Verified fact] _Entry Point_: Route GET api/orders/{order} handled by Fixtures\CleanShop\Http\Controllers\OrderController@show
    - ↳ app/Http/Controllers/OrderController.php::show() L22-27
- [Verified fact] _Parameter_: Parameters: order.
    - ↳ app/Http/Controllers/OrderController.php::show() L22
- [Verified fact] _Authentication_: Route requires authentication (middleware: auth:sanctum). Authentication only — not proof of ownership.
    - ↳ route::Fixtures\CleanShop\Http\Controllers\OrderController@show()
- [Verified fact] _Authorization_: Authorization enforced in code: authorize('view').
    - ↳ app/Http/Controllers/OrderController.php::show() L24
- [Strong inference] _Ownership_: Data access is scoped to the authenticated user (1 site(s): app/Http/Controllers/OrderController.php::show() L26).
    - ↳ app/Http/Controllers/OrderController.php::show() L26
- [Verified fact] _Read Write_: Classified as Read (verbs: GET; no writes detected).
    - ↳ route::Fixtures\CleanShop\Http\Controllers\OrderController@show()
- [Unknown] _Test_: No test calls this operation's route, URI or controller action and none references OrderController.

---

