# Security model

[← Documentation](../README.md)

The most dangerous mistake this tool could make is to report that an operation is protected
when it is not — a later phase might then expose it to an AI assistant and leak another user's
data (IDOR). The engine is therefore deliberately conservative: it under-claims.

## Three different things

| Concept | Question | Counted from |
| --- | --- | --- |
| **Authentication** | Is the caller logged in? | `auth`, `auth:*`, `auth.basic` middleware |
| **Authorization** | Is the caller allowed to do this? | `$this->authorize()` on the controller; `can()`/`cannot()` on the authenticated user; `Gate::authorize/allows/denies/check` on the real `Gate` facade; `can:` middleware |
| **Ownership** | Is the data scoped to the caller? | `where('user_id', auth()->id())` (equality form); `whereBelongsTo(auth()->user())`; data reached *through* the authenticated user (`auth()->user()->orders()`, `$request->user()->invoices()`) |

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
| `$collection->push()` | Not a database write |

These traps are covered by the `TrickyShop` test fixture.

## The IDOR flag

When a route is authenticated but the analyzed path has **no** ownership scoping and **no**
authorization call, the operation gets:

> [Unknown] Ownership: Authenticated, but no ownership scoping or authorization check found on
> this path. Possible IDOR — must be verified before any exposure.

It is not read-eligible until a human confirms otherwise.

## Identity parameters

If a FormRequest accepts `user_id`, `tenant_id`, `company_id`, … as input, the parameter is
marked `is_identity: true` and a weak ownership note is added: identity must come from the
server-side auth context, never from input. A weak note never makes an operation eligible.

## What the engine never does

- Execute a route, controller, service or query.
- Call an LLM or any network service.
- Write to your source code or database.

Next: [How it works](../how-it-works.md)
