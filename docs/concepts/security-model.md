# Security model

[← Documentation](../README.md)

The most dangerous mistake this tool could make is to report that an operation is protected
when it is not — a later phase might then expose it to an AI assistant and leak another user's
data (IDOR). The engine is therefore deliberately conservative: it under-claims.

## Three different things

| Concept | Question | Counted from |
| --- | --- | --- |
| **Authentication** | Is the caller logged in? | `auth`, `auth:*`, `auth.basic` middleware — on the route, or declared by the controller (see below). Not when the guard list includes a guest-like guard |
| **Authorization** | Is the caller allowed to do this? | `$this->authorize()` on the controller; `can()`/`cannot()` on the authenticated user; `Gate::authorize/allows/denies/check/inspect` on the real `Gate` facade; permission checks (`hasPermissionTo`); `can:` middleware; `authorizeResource()`; a FormRequest `authorize()` that performs one of these checks |
| **Ownership** | Is the data scoped to the caller? | `where('user_id', auth()->id())` (equality form, unconditional, no `orWhere`, and only when that query's result is what the action returns or writes — a scoped `count()`/`exists()` check followed by an unscoped `find($id)` does not count); `whereBelongsTo(auth()->user())`; data reached *through* the authenticated user (`auth()->user()->orders()`, `$request->user()->invoices()`); a FormRequest `authorize()` that compares the caller with the route model's owner (`$this->user()->id === $this->route('order')->user_id`) |

### Ownership enforced outside the action

Ownership is also credited when Laravel enforces it before or around the action — but only when
**every** route-bound model on **every** entry point is covered, and the guard is on every path:

- **Policies.** When the action invokes a policy ability on the route-bound model instance
  (`$this->authorize('update', $order)`, `Gate::authorize`, a `can()` guard, `can:update,order`
  middleware, or `authorizeResource()` for `show`/`edit`/`update`/`destroy`), the policy is
  opened — found through `$policies`, `Gate::policy()`, `#[UsePolicy]` or Laravel's naming
  convention. The ability counts only if every path that allows requires the caller to be the
  owner (`$user->id === $order->user_id`, `$order->user()->is($user)`, `$user->owns($order)`…).
  A policy `before()` that allows everyone produces a conflict; one that lets admins bypass adds
  a note.
- **Global scopes.** Owner or tenant scopes on the model — `addGlobalScope()` in `booted()`, a
  Scope class (`#[ScopedBy]`), or a trait's `bootX()` — whose `where` compares an identity column
  with the authenticated user. `withoutGlobalScope(s)`, `orWhere`, or a scope that only applies
  conditionally on a guest route earn nothing.
- **Custom route binding.** A model's `resolveRouteBinding()` or `Route::bind()` that resolves the
  model through an ownership query.

What still does **not** count: nested bindings (`users/{user}/orders/{order}`, even with
`scopeBindings()` — the parent comes from the URL), `authorize('update', Order::class)`, a policy
comparing with request input, a policy ability that returns `true` or only checks a role, and
`Gate::define()` closures.

### Controller-declared middleware

Middleware attached by the controller counts exactly like route middleware, for the actions it
applies to:

- `$this->middleware('auth')` / `$this->middleware('can:update,order')` in the constructor,
  honouring `->only()` / `->except()`. Middleware added conditionally (inside an `if`) is not
  claimed.
- `$this->authorizeResource(Order::class, 'order')` — authorization for the resource actions
  Laravel maps to policy abilities (`index`→`viewAny`, `show`→`view`, `store`→`create`,
  `update`→`update`, `destroy`→`delete`, …). Other actions get nothing.
- Laravel 11+ `HasMiddleware::middleware()` returning strings or `new Middleware(...)` with
  `only`/`except`.
- Middleware declared in an indexed base controller's constructor, when the child calls
  `parent::__construct()`.

They are never substituted for each other.

## What deliberately does **not** count

| Pattern | Why it is not credited |
| --- | --- |
| `auth` middleware alone | Authentication says nothing about whose data is returned |
| A Policy class existing | It is only authorization if it is actually invoked on the path |
| `where('user_id', '!=', auth()->id())` | The negated form is the opposite of ownership |
| `$user->orders()` where `$user = User::find($id)` | `$user` is not the caller — a classic IDOR |
| `auth()->user()->delete()`, `->hasRole()`, `->notify()` | Calls on the user object that are not data scoping |
| `$this->cache->can('x')`, `GateKeeper::check()` | Wrong receiver / not the `Gate` facade |
| FormRequest `authorize()` that just `return true;` | Explicitly allows everyone — reported as "no authorization" |
| A role check alone (`->hasRole('admin')`) in `authorize()` | Reported as a weak note: a role says who the caller is, not that this data is theirs |
| Comparing the caller with a request **input** (`$this->input('user_id')`) | Input is client-controlled — only route models count |
| `$collection->push()`, `Cache::forget()`, `Storage::delete()`, `$request->merge()` | Not a database write |
| A test file that merely mentions a route or class name | Only a real request/route/action call is strong test evidence |

These traps are covered by the `TrickyShop` test fixture.

## The IDOR flag

When a route is authenticated but the analyzed path has **no** ownership scoping and **no**
authorization call, the operation gets:

> [Unknown] Ownership: Authenticated, but no ownership scoping or authorization check found on
> this path. Possible IDOR — must be verified before any exposure.

It is not read-eligible until a human confirms otherwise.

The flag is narrowed when the shape of the route tells us more — none of these grant ownership:

| Situation | Ownership note instead of "Possible IDOR" |
| --- | --- |
| No object identifier in the request (no route parameter, no `*_id`/`id` input read) | Operates on the caller's context or public data; ownership not proven |
| Staff guard or role middleware on every entry point (`auth:admin`, `role:admin`, `is_admin`) | Role-gated staff route; data is not scoped per caller |
| Entry points disagree on authentication | Not consistently authenticated (see the conflict) |

A guard list that includes a guest-like guard (`auth:guest,customer`) or optional-auth middleware
is **not** authentication: it gets a weak note, and the route is treated as unauthenticated.

## Identity parameters

If a FormRequest accepts `user_id`, `tenant_id`, `company_id`, … as input, the parameter is
marked `is_identity: true` and a weak ownership note is added: identity must come from the
server-side auth context, never from input. A weak note never makes an operation eligible.

## What the engine never does

- Execute a route, controller, service or query.
- Call an LLM or any network service.
- Write to your source code or database.

Next: [How it works](../how-it-works.md)
