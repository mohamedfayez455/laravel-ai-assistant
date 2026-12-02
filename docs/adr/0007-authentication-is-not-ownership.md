# 7. Authentication ≠ ownership; Policy existence ≠ enforcement

Date: 2026-11-30 · Status: Accepted

## Context

The most dangerous mistake this tool could make is to claim a security property
that is not actually enforced, leading a later phase to expose an operation that
leaks another user's data (IDOR).

## Decision

The engine treats these as strictly distinct:

- **Authentication** (e.g. `auth` middleware) is recorded only as authentication.
  It is **never** counted as ownership evidence.
- **Authorization** is recorded only when an actual enforcement call is found on
  the path: `authorize()` / `Gate::*` / `can()` or a `can:` middleware. The mere
  existence of a Policy class is **not** evidence it is applied.
- **Ownership** requires a concrete owner-scoping signal: a query constrained by
  the authenticated user (`where('user_id', auth()->id())`, `whereBelongsTo`,
  access via the authenticated user's relationship). Operating on
  `auth()->user()` directly is at most a *weak* ownership signal.
- When a route is authenticated but has no ownership scoping and no authorization
  call, the engine emits an explicit `Unknown`/gap: **"Possible IDOR — must be
  verified before any exposure."**

## Consequences

The engine is conservative: it under-claims rather than over-claims protection.
This is intentional — safety must not depend on inference. Legacy apps surface
honest gaps instead of false green lights.
