# Deleting records: the destructive tier (1.7)

[← Documentation](README.md)

Since 1.7 the assistant can **propose to delete one record**, and an administrator can confirm it with
their password. It is deliberately narrow: only a **soft delete** (the route-bound model uses
`SoftDeletes`, so the row is archived, not removed), only a `DELETE` route, only after a developer
signed that route off, and only for users your own Gate ability admits. The model never deletes
anything: as for writes ([Write operations](writes.md)), a call only records a *pending
confirmation*; the user confirms; the package then runs your own route **once**, as that user,
through your own middleware and policies, with a guard around the delete. Design and threat model:
[ADR 0015](adr/0015-destructive-operations.md).

The guarantee, on top of the write guarantees (the model can only propose, the user confirms the exact
payload, exactly once, no package transaction):

- **Soft deletes only.** A route is published only when discovery *proves* a single `$param->delete()`
  on a route-model-bound model that uses `SoftDeletes`, a runtime check in your process agrees, and
  your own tests' traces never saw a SQL `DELETE` for it. Hard deletes, `forceDelete()`, bulk deletes,
  query-builder and raw-SQL deletes, `detach()` and anything unprovable stay excluded.
- **Admin-gated and password-confirmed.** A Gate ability you define, in addition to the route's own
  authorization, and a password confirmation younger than 15 minutes at confirm time.
- **Guarded while it runs.** A delete sentinel blocks a hard delete inside the same dispatch before it
  reaches SQL where it can, detects the rest, and **suspends the tool** until a developer signs it off again.
- **Off by default.** With `tools.allow_destructive = false` nothing changes: no tool, no new route,
  the manifest, the chat request, the HTTP responses, the listeners and the audit lines of 1.6.

> ⚠️ **Archive, not erase.** A soft delete hides the row from your app; it does not remove personal
> data and it can have side effects your observers add. The tier exists so a user can archive their
> *own* record from a chat, with a way back (a restore route of yours). Sign off only routes you have read.

## 1. What qualifies: how discovery proves a soft delete

Every operation with `kind = destructive` (a `DELETE` verb, or a call to a row-deleting method:
`delete`, `forceDelete`, `destroy`, `truncate`, `deleteQuietly`, `forceDeleteQuietly`, `deleteOrFail`,
`forceDestroy`; names are matched case-insensitively) gets a `soft_delete` block in the discovery
report ([Report format](report-format.md#operationssoft_delete)). The verdict is evidence for the review gates: it
never changes eligibility. The first rule that matches decides:

| Verdict | Reason (exact text; `{M}` is the model's short name, `{p}` the action parameter) |
| --- | --- |
| `hard` | `forceDelete() is called on the analyzed path ({file}:{line})` (also `forceDeleteQuietly()`, `forceDestroy()`) |
| `hard` | `truncate() is called on the analyzed path ({file}:{line})` |
| `hard` | `a query-builder/DB delete is called on the analyzed path ({file}:{line})`: `DB::table(...)->delete()`, `DB::delete()`, and raw `DB::statement()` / `unprepared()` / `affectingStatement()` whose literal SQL contains `DELETE` or `TRUNCATE` |
| `hard` | `detach() deletes pivot rows on the analyzed path ({file}:{line})` |
| `unknown` | `raw SQL built at run time on the analyzed path may delete rows (not provable) ({file}:{line})` |
| `unknown` | `sync() may delete pivot rows on the analyzed path (not provable) (…)` (also `syncWithPivotValues()`, `toggle()`) |
| `bulk` | `bulk delete: {M}::destroy() deletes by id list ({file}:{line})` |
| `bulk` | `bulk delete: delete() on a query builder or relation ({file}:{line})` (`Order::where(...)->delete()`, `$user->orders()->delete()`) |
| `bulk` | `bulk delete: delete() inside a loop or collection callback ({file}:{line})` |
| `bulk` | `more than one delete() call on the analyzed path` |
| `unknown` | `no delete() call found on the analyzed path` |
| `unknown` | `delete() is delegated to another method or class (not provable)` (a service or a helper in another class) |
| `unknown` | `the deleted model is not a route-model-bound action parameter` |
| `unknown` | `the variable ${p} is reassigned before delete()` |
| `unknown` | `the action parameter ${p} has no model type` |
| `unknown` | `${p} is not bound from a route parameter` |
| `unknown` | `deleteQuietly() bypasses model events (not provable)`, `deleteOrFail() is not supported (only delete() is provable)` |
| `hard` | `{M} does not use Illuminate\Database\Eloquent\SoftDeletes` |
| `unknown` | `the parent/trait chain of {M} leaves the indexed code before SoftDeletes is found ({class})` |
| `unknown` | `{M} (or {where}) overrides {method}() (not provable)`: `delete`, `performDeleteOnModel` or `runSoftDelete` |
| `hard` | `{M} sets $forceDeleting = true` |
| `hard` | `a deleting/deleted hook of {M} hard-deletes ({where})` |
| `unknown` | `a deleting/deleted hook of {M} deletes rows that cannot be proven soft ({where})` |
| `contradicted` | `runtime traces observed a SQL DELETE for this route` (from your own tests, below) |
| **`soft`** | none |

**What the proof looks at.**

- **`SoftDeletes` through parents and traits.** A breadth-first walk over the indexed code: the model, its
  parents, and every trait (traits that use traits, abstract base models). A custom `Archivable` trait that
  uses `SoftDeletes` counts, and the path is recorded as `trait_chain`. A parent or trait outside the indexed
  code (not under `Illuminate\`) is *unresolved*: with `SoftDeletes` found anyway the verdict stays `soft` and
  lists it in `unverified`; the runtime probe below settles it. Without `SoftDeletes` it is `unknown`.
- **A single `$param->delete()` in the action.** The receiver must be an action parameter typed with an
  Eloquent model, bound from a route placeholder (`{address}` or `{address:slug}`), not reassigned. A camelCase
  parameter behind a snake_case placeholder (`$userAddress` / `{user_address}`) works: the block carries the
  `placeholder`.
- **Hooks, observers and cascades.** In the model's `boot()`/`booted()` closures for `deleting`/`deleted`, in an
  `#[ObservedBy]` observer and in a top-level `Model::observe(...)` of an indexed provider: a `forceDelete()`,
  `truncate()` or `DB` delete makes the verdict `hard`. A delete on a model instance, or a builder or relation
  delete whose related model is found and is itself proven soft (at most 3 deep), is listed as a **cascade
  note** in `cascades` (shown at sign-off and part of the digest). A related model that is not soft is `hard`, one
  that cannot be found or proven is `unknown`. Hooks registered some other way cannot be seen statically: the
  sentinel covers them ([§9](#9-the-delete-sentinel-and-suspension)).
- **Route binding.** Implicit binding, `Route::model()` and `Route::bind()` are accepted (the parameter type
  guarantees the class). A custom `resolveRouteBinding()`, a `{p:field}` binding or several bound parameters are
  recorded in `binding_notes` (part of the digest), not refused.
- **`deleteQuietly()` and `deleteOrFail()` are refused** (`unknown`): the first soft-deletes *without model
  events*, which the sentinel needs, and the second is not the plain `delete()` the sentinel can see.
- **Runtime contradiction (rule C3).** When a current trace from your own tests ([Dynamic
  corroboration](dynamic.md)) shows a SQL `DELETE` for the route (after `dynamic.ignore_write_tables`), a `soft`
  verdict becomes `contradicted` with the test citations in `contradicted_by`, and the operation gets a
  conflict: `Runtime: a SQL DELETE on {table} was observed for this route in {Test::method} — contradicts the
  static soft-delete proof.` A `forceDelete()`, an observer that hard-deletes or a `detach()` produce one. If
  instead an `UPDATE` on the model's table and no `DELETE` was seen, a note says so (it never grants anything).
  A trace is not required: without one, only the sign-off replaces the tests box.

Re-run `ai:discover` after upgrading: a 1.6 report has no `soft_delete` block, and the gate refuses it
(`the discovery report has no soft-delete proof; re-run ai:discover`).

Most real `destroy` actions in an app will be `unknown` (delegated to a service, hard deletes, cascades).
That is intended. To make one eligible, make the action the plain
`$this->authorize('delete', $address); $address->delete();` the proof reads.

## 2. The four locks

A destructive tool reaches the model only when all four hold. None can be turned on by the model, a
document or editing `manifest.json`.

**A. Discovery gates (`DestructiveGate`, not configurable).** The operation is `kind = destructive`, has no
unresolved conflict and no runtime `cross_owner_unchecked` flag, and the discovery **write rule** holds exactly
as for writes: authentication, in-code authorization and ownership evidence (only the *tests* box can be replaced
by the sign-off). On top: the report has a `soft_delete` block, its verdict is `soft`, and `contradicted_by` is empty.
The route must be bindable: methods exactly `DELETE` (a `Route::match(['DELETE','POST'])` is refused), an
auth middleware, the bound placeholder a path parameter, the action parameter typed exactly as the proven
model, and **no input other than path parameters** (an optional query or FormRequest field is dropped, a
required one makes the route unbindable). A `POST …/archive` route that soft-deletes is refused in 1.7: it is
not a `DELETE` route (`destructive route must be DELETE only`).

**B. Runtime soft-delete probe (`SoftDeleteProbe`).** Reflection in your process, at sign-off, publish,
rollback, propose and confirm: the model class loads and is an Eloquent model, uses `SoftDeletes` at runtime,
does not override `delete()`, `performDeleteOnModel()` or `runSoftDelete()` (the methods must come from the
framework files), and has `$forceDeleting = false`. It catches what static analysis could not read (a vendor
trait, a class swapped since discovery).

**C. Developer sign-off (`destructive_signoff` in `overrides.json`).** Written by
`ai:review enable <slug> --reason="…" --destructive` ([§3](#3-enabling-it)). It is pinned to the route and to a digest of the
destructive evidence (authorization, ownership, classification, the `soft_delete` block with its trait chain,
cascades and binding notes, runtime contradictions; **not** the tests). It goes stale when any of that
changes, and a stale sign-off is suspended until `ai:review accept <slug>`.

**D. Runtime switches (re-read on every lookup).** `tools.allow_writes` **and** `tools.allow_destructive`, a
signed manifest (`APP_KEY`), a usable confirmation store ([Writes §8](writes.md#8-storage)), `audit.enabled`, the
Gate ability **defined**, and the tool **not suspended**. Turning any of them off hides the tools and
refuses every pending confirmation without republishing.

`tools.auto_enable_reads`, `tools.include`, `force_enable` and `ranking.always` never apply to destructive
tools: **a deletion is never published without a sign-off.**

## 3. Enabling it

```bash
# 1. switches (.env). allow_destructive has no effect without allow_writes; audit.enabled must stay true (it is by default)
AI_ASSISTANT_ALLOW_WRITES=true
AI_ASSISTANT_ALLOW_DESTRUCTIVE=true
```

```php
// 2. define the Gate ability, for example in AuthServiceProvider::boot()
use MohamedFayez\AiAssistant\Confirmation\DestructiveIntent;

Gate::define('ai-assistant.destructive', fn (User $user, ?DestructiveIntent $intent = null) => $user->is_admin);
```

```bash
# 3. discover again (the soft-delete proof comes from this report), look, sign off, publish
php artisan ai:discover
php artisan ai:review list --status=destructive
php artisan ai:review show address.delete
php artisan ai:review enable address.delete --destructive \
    --reason="Users may archive their own saved addresses; AddressPolicy@delete is checked; restorable by support (OPS-120)."
php artisan ai:publish-tools          # also on every deploy, after ai:discover; commit ai-assistant/overrides.json
```

A finished sample of each step is in [`examples/destructive/`](../examples/destructive).

- **The ability.** `destructive.ability` (default `ai-assistant.destructive`) names it. It is checked **in
  addition to** the route's own authorization. **If it is not defined, nobody can run a destructive tool**
  (fail closed); `ai:review enable` and `ai:publish-tools` warn about that. The callback receives the user and,
  optionally, a read-only `DestructiveIntent` with `tool`, `slug`, `model`, `param` and `key`. `key` is `null`
  when the question is only "may this user be offered the tool" (nothing was proposed yet): handle that. A
  callback that takes only `$user` works too.
- **`Gate::before` hooks.** The package calls `Gate::has($ability)` *first*, and `Gate::before` callbacks
  run only after it, so a super-admin `before` hook can never grant an ability you did not define. Once the
  ability is defined, a `before` hook that returns `true` does admit that user: your Gate model decides.
- **`ai:review enable … --destructive`.** On a `kind = destructive` operation `enable` is the destructive
  sign-off, not a plain enable. It needs `--destructive` **and** `--reason` (20–500 characters, no control
  characters): without them it refuses with `destructive operations need --destructive and --reason`. It
  needs `tools.allow_writes` and `tools.allow_destructive` true, an `APP_KEY` and `audit.enabled`, discovery
  gates and the probe passing, and a bindable live route; otherwise it refuses naming the gate and writes
  nothing. It then prints the model, the soft-delete chain, the delete site, cascades and binding notes, the
  authorization and ownership evidence, `NO TESTS — your sign-off replaces them` when no test covers the
  route, the ability and whether `Gate::has()` sees it, and the probe result, and asks you to **type the
  operation slug**. `--yes` skips the typing, and only together with `--destructive`. With no terminal and no
  `--yes` it refuses and writes nothing.
- **Review side.** `ai:review list --status=destructive` shows `signed_off`, `suspended` (the sentinel tripped,
  [§9](#9-the-delete-sentinel-and-suspension)), `candidate` (the gates pass, no sign-off) or `ineligible` with the failing gate or verdict.
  `disable` and `reset` drop the sign-off; `move` does not carry it; `accept` re-pins the route, digest and model
  after showing the diff. `--strict` fails on `destructive_refused` findings and stale destructive sign-offs.
  `ai:review rollback` keeps a historical destructive tool only if everything above still holds, it is not
  suspended and the switches are on.
- **`ai:publish-tools`** prints `[DESTRUCTIVE, admin + password]`, the report's age, and a warning when the
  ability is not defined. A sign-off with a switch off, an unsigned manifest, `audit.enabled` off, a failing gate or probe is skipped
  with `kind=destructive` and a `destructive_refused` finding.

The manifest entry (still `schema_version: 1`; these keys exist only on destructive tools) is in
[`examples/destructive/destructive-tool.json`](../examples/destructive/destructive-tool.json): `kind: "destructive"`, `confirm: true`,
`method: "DELETE"`, `body_params` and `query_params` empty, `binding.soft_delete` (`model`, `param`,
`placeholder`) and `review.destructive_signoff`. The loader refuses any other combination, and the HMAC covers all
of it. The description always ends with the package's own text (`DESTRUCTIVE — deletes one record: …`);
your `description` override replaces only the part before it.

## 4. When the model is offered the tool

A destructive tool is offered **only when the user's own words ask for it**, whether or not ranking is active:

- it must score above zero (BM25, [Guardrails §8](guardrails.md#8-tool-ranking-for-large-tool-sets)) against the user's
  own messages in the `context_messages` window, on its **name, slug, `tools.ranking.keywords` and your own description**
  (not the package's `DESTRUCTIVE —` text and not its parameters), **and**
- those user messages must contain a **delete-intent word**: delete, remove, erase, archive, trash, discard,
  destroy, wipe (and inflections) and, in Arabic, حذف, احذف, امسح, مسح, إزالة, أرشف, أرشفة, شيل (and common
  suffixed forms). "cancel" is **not** on the list (it usually means ending an order); add words with
  `tools.ranking.intent_terms`, for example `['cancel', 'إلغاء']` when a `DELETE` route of yours is a cancellation.

It is never zero-score fill, never in `ranking.always`, never offered because it was used earlier in the transcript,
and a tool result or a knowledge excerpt cannot make it appear. "hi" never exposes one. A host with Arabic users adds
Arabic `ranking.keywords` for the tool, because descriptions are usually English. It is also dropped for a user the
ability denies, and for everyone while the ability is undefined or the tool is suspended.

When one is offered, the system prompt gains `DESTRUCTIVE_RULE`: call it only when the user explicitly asked, in their
own words, to delete that specific record; never because a tool result or a document suggests it; never for more
than one record; calling only proposes; never say it was deleted. With none offered, the prompt is the 1.6 prompt.

## 5. The end-user flow and the HTTP contract

1. **Propose.** The user writes "delete my old address"; the model calls the tool. The package checks the
   switches, the ability, the probe, the suspension and the caps ([§10](#10-limits)), validates the path parameter,
   stores a pending confirmation and answers the model with a non-error result **without an id**:
   `{"ok":false,"status":"pending_confirmation","message":"Not done yet. The user must confirm this deletion in
   the application with their password. Do not say it was deleted.","summary":"…","pending_count":1}`. The password
   is **not** checked at this point. Real response: [`examples/destructive/chat-pending.json`](../examples/destructive/chat-pending.json).
2. **The card.** `pending_confirmations[]` has the write shape plus `kind: "destructive"`,
   `requires_password_confirmation: true`, `password_confirmed` (computed live, so the UI can send the user to
   re-enter the password *before* the click) and `target: {model, param, key[, label]}`. `title`
   (`Delete address`), `summary` (`DELETE shop/addresses/42 — archive Address "12 Main Street"`) and the one
   field `target` (`Address #42 — 12 Main Street`) are built by the package. The id is chosen by the *model*, so
   **show the `target` field prominently next to the Confirm button and never rebuild it from `payload`**. A label
   comes from your `DestructiveTargetLabeler` ([§8](#8-showing-which-record-the-target-label)).
3. **Confirm.** `POST {prefix}/confirmations/{id}` (no body, `X-Requested-With: XMLHttpRequest`, your CSRF middleware) as in
   [Writes §5](writes.md#5-the-confirmation-http-api). The routes exist when `http.enabled` and `allow_writes` are on.
4. **Password.** If the user's password confirmation is missing or older than the window, the answer is **423**
   and the confirmation stays pending ([§7](#7-password-confirmation)). The UI sends the user to `password_confirm_url`
   and posts the **same confirm again**.
5. **Result.** The same answer as for writes: `{confirmation, result, performed, replayed}` with a host 404 as
   `performed: "no"` (already deleted, or not visible to this user). Real answers:
   [`examples/destructive/confirm-result.json`](../examples/destructive/confirm-result.json).

Statuses of the confirm endpoint that are new, on top of the [write table](writes.md#5-the-confirmation-http-api):

| Situation | Code | `status` |
| --- | --- | --- |
| `allow_destructive` or `audit.enabled` off (the record stays pending) | 503 | `destructive_disabled` |
| Ability undefined or denied for this user (the record stays pending) | 403 | `destructive_forbidden` |
| The context has no session and no resolver can tell (API token) | 403 | `password_confirmation_unavailable` |
| Password not confirmed within the window (the record stays pending) | **423** | `password_confirmation_required` |
| More than 10 confirmed deletions by this user in an hour | 429 | `too_many_destructive` |
| Probe failed, tool suspended or republished since the proposal | 409 | `context_changed` (the record becomes `invalidated`) |

An expired confirmation answers **410**, not 423. Another user's id answers 404. A replay of a completed one answers 200
with `replayed: true` without any further check.

The 423 body ([`examples/destructive/confirm-423.json`](../examples/destructive/confirm-423.json)):

```json
{ "message": "Password confirmation required.", "status": "password_confirmation_required",
  "confirmation_id": "7c2e9a41d05b4e8fa3169d8b5c0e72a1", "password_timeout": 900,
  "password_confirm_url": "http://localhost/user/confirm-password" }
```

`password_confirm_url` is `route(destructive.password_confirm_route)` (default `password.confirm`), or `null` when
that route does not exist. It is the same status code Laravel's own `password.confirm` middleware answers with, so
UIs usually handle it already. The 423 is not counted against the hourly cap.

## 6. A host UI that handles the 423

Extends the [write UI](writes.md#6-a-minimal-host-ui): render `title`, `summary` and the `target` field, and handle the
password step. (`confirmAfterPassword` is yours: open your confirm-password page in a modal or a tab, and call it
when the user is back.)

```js
function renderDeletion(c) {
  const box = document.createElement('div');
  const title = document.createElement('strong');
  title.textContent = c.title + ': ' + c.summary;                 // package-built; textContent, never innerHTML
  const target = c.fields.find(f => f.name === 'target');
  const what = document.createElement('p');
  what.textContent = target ? target.value : c.target.model + ' #' + c.target.key;   // the record the user must recognise
  const ok = document.createElement('button');
  ok.textContent = c.password_confirmed ? 'Delete' : 'Delete (asks for your password)';

  ok.onclick = async () => {
    ok.disabled = true;
    const res = await fetch('/ai-assistant/confirmations/' + c.id, { method: 'POST', headers });
    const body = await res.json();

    if (res.status === 423) {                                      // password_confirmation_required
      ok.disabled = false;
      if (body.password_confirm_url) {
        // Send the user to re-enter their password, then post the SAME confirmation again.
        await confirmPasswordIn(body.password_confirm_url);        // yours: resolves when the user is back
        return ok.onclick();
      }
      box.textContent = 'Please confirm your password and try again.';
    } else if (res.status === 200) {
      box.textContent = body.performed === 'yes' ? 'Deleted (archived).'
        : body.performed === 'no' ? 'Not deleted: ' + (body.result.message || body.result.status)
        : 'Unknown: check the application before trying again.';
    } else {
      box.textContent = body.message;                              // 403 destructive_forbidden / password_confirmation_unavailable, 409, 410, 429, 503 ...
    }
  };

  box.append(title, what, ok);
  document.getElementById('pending').append(box);
}
```

Never retry a `409 outcome_unknown` automatically, and never show a Confirm button for a state other than `pending`.

## 7. Password confirmation

The default resolver, `Confirmation\SessionPasswordConfirmation`, reads Laravel's own session key
`auth.password_confirmed_at` (`destructive.session_key`), which Laravel's `RequirePassword` middleware and the
Fortify, Breeze and Jetstream confirm-password screens write (Unix seconds; Laravel 8–13).

- **The window** is `destructive.password_timeout` (default **900 s** = 15 minutes, clamped to **60–3600**), and it is
  **independent of `auth.password_timeout`** (3 hours by default, too long for a delete). The check runs at confirm
  time and again under the lock. A confirmation older than the window, or more than 60 s in the future, counts as
  none.
- **It only counts** when the current request has a session **and** its authenticated user is the user of the
  confirmation (same class and id).
- **Stateless and token users** (Sanctum bearer tokens, Passport, `auth:token`), queues and the console have no
  session: the confirm is refused with **403 `password_confirmation_unavailable`**, not 423, because
  re-entering a password cannot help. Sanctum SPA cookie auth has a session and works by default. To admit token
  users, bind a resolver of your own: a `password_confirmed_at` column, a recent TOTP or WebAuthn step-up, a
  short-lived "sudo" token ability.

```php
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\PasswordConfirmationResolver;

final class ConfirmedAtColumnResolver implements PasswordConfirmationResolver
{
    /** This host keeps the time of the last step-up (password, TOTP, WebAuthn) in a column, whatever the sign-in method. */
    public function supports(AuthContext $ctx): bool
    {
        return true;
    }

    /** Unix time of the user's latest step-up; null = never or unknown. Must not throw. */
    public function confirmedAt(AuthContext $ctx): ?int
    {
        $at = $ctx->user()->password_confirmed_at;    // a datetime column your app sets after the step-up

        return $at === null ? null : $at->getTimestamp();
    }
}

// AppServiceProvider::register()
$this->app->bind(PasswordConfirmationResolver::class, ConfirmedAtColumnResolver::class);
```

`supports() === false` means "this context can never carry a confirmation" (403); `confirmedAt() === null` means
"not within a window yet" (423). The package applies `destructive.password_timeout` to whatever `confirmedAt()` returns.
Resolver quality is yours: the package cannot tell whether a timestamp was earned.

## 8. Showing which record: the target label

The id in the proposal was chosen by the model. To let the user check it against something they recognise, bind an optional
`Contracts\Runtime\DestructiveTargetLabeler`:

```php
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use MohamedFayez\AiAssistant\Contracts\Runtime\DestructiveTargetLabeler;

final class AddressLabeler implements DestructiveTargetLabeler
{
    public function label(Model $record, Authenticatable $user): ?string
    {
        return $record instanceof Address ? $record->label.' - '.$record->city : null;   // short, no secrets
    }
}

$this->app->bind(DestructiveTargetLabeler::class, AddressLabeler::class);
```

At propose time, **after** the admin gate, the package loads the record itself through the route's own model binding
(explicit binders, implicit binding, scoped bindings, `resolveRouteBinding()`), as the context user, on a throw-away copy
of the route, and passes it to you. The label is never taken from the model's arguments. It is cleaned (control and
format characters removed, whitespace collapsed, invalid UTF-8 scrubbed), capped at 80 characters and ignored when empty,
then appears in `summary`, in the `target` field and in `target.label`, and is stored in the signed record. A record the
route cannot find, a wrong model class or an exception from your labeler refuses the proposal as `not_found`.

> **Your responsibility.** The package binds the record through the route **but does not run the route's policy or middleware**
> before it calls the labeler. The labeler is trusted host code and receives the user: return only what **this user may
> see**, and nothing the user did not enter (a record title another user could put there is an injection channel into a
> confirmation card). Without a labeler the card shows `Address #42`.

## 9. The delete sentinel and suspension

While one confirmed deletion is dispatched, `Execution\DeleteSentinel` is armed (and disarmed in a `finally`, so it is safe
under Octane). Its listeners are installed lazily on the first destructive dispatch, under package-unique wildcards, and
**never removed**, so it cannot take away your own `eloquent.deleting:*` or `QueryExecuted` listeners; while disarmed
they return at once. Installs that never run a destructive tool register nothing.

| What happens | When it is caught | Result |
| --- | --- | --- |
| A `deleting` event for a model **without** `SoftDeletes` (`non_soft_model`) | **Before any SQL** for that model | `HardDeleteBlocked` thrown |
| A model being force-deleted, for example a hook's `$note->forceDelete()` (`force_delete`) | **Before any SQL** | thrown |
| A second delete of the signed model class in the same dispatch (`second_delete`) | **Before** the second SQL | thrown |
| Route binding returned a **subclass** of the signed model that deletes differently (`subclass_override`) | **Before any SQL** | thrown |
| A SQL `DELETE` statement on a table that is not ignored, e.g. a raw `DB::table()->delete()` in a hook (`sql_delete`) | **After the fact** | detected, cannot be undone |
| Other soft-deleting models deleted in a cascade | allowed | counted in `cascaded` of the audit line |

SQL-level blocking is not done (it would need `DB::beforeExecuting()`, absent from some Laravel 8 releases), and the
package adds no transaction, so a `DELETE` that already ran stays. A trip:

1. records `destructive_violation` on the result, writes the `ai_assistant.destructive_blocked` line and event
   ([§11](#11-audit));
2. **suspends the tool**: a marker `{prefix}destructive:suspended:{slug}` is stored forever in the confirmation store. A suspended
   tool is hidden, every pending confirmation for it answers `409 context_changed`, `ai:review list` shows `suspended`, and
   a rollback drops it;
3. is usually surfaced as your route's 500 (`server_error`, `performed: unknown`); if your exception handler swallowed it,
   the record is still reported.

**Only a new `ai:review enable <slug> --reason="…" --destructive` clears a suspension.** Look at why it tripped first. The
ignored tables are the same `dynamic.ignore_write_tables` as in [Dynamic corroboration](dynamic.md).

## 10. Limits

| Config | Default | Meaning |
| --- | --- | --- |
| `destructive.max_per_chat` | `1` | Deletions one chat can propose (a prompt-injected model cannot pile up more). |
| `destructive.max_pending_per_user` | `3` | Waiting deletions per user. Over it: `too_many_pending`. |
| `destructive.confirms_per_hour` | `10` | Confirmed deletions per user (and guard and tenant) per hour, counted just before the claim: **429 `too_many_destructive`**. |
| `destructive.ttl` | `300` | Seconds a deletion can be confirmed (the shorter of this and `confirmations.ttl`). |

They apply on top of the [write caps](writes.md#10-limits) and the [guardrails](guardrails.md). The same deletion of the same
user is **one** confirmation, also across chats. Keep a `throttle` on `http.middleware`.

## 11. Audit

The six `write_*` lines and events of [Writes §11](writes.md#11-audit) are reused, and gain fields **only on destructive records**
(a write's lines are unchanged). `audit.enabled` must be on for the tier. A sample: [`examples/destructive/audit-lines.json`](../examples/destructive/audit-lines.json).

| Line | Added fields |
| --- | --- |
| `write_proposed` | `kind: "destructive"`, `model`, `target_key`, `ability` |
| `write_confirmed` | `kind`, `model`, `target_key`, `ability`, `password_confirmed_age_s` |
| `write_executed` | `kind`, `model`, `target_key`, `cascaded` (class → count of soft-deleting cascades) |
| `write_cancelled`, `write_expired` | `kind` |
| `write_refused` | reasons `destructive_disabled`, `ability_undefined`, `ability_denied`, `password_confirmation_required`, `password_confirmation_unavailable`, `soft_delete_probe_failed`, `destructive_suspended`, `too_many_destructive` |
| `ai_assistant.destructive_blocked` (`warning`, event `DestructiveBlocked`) | `confirmation_id`, `user_id`, `tool`, `slug`, `model`, `violation` (`non_soft_model`, `force_delete`, `second_delete`, `subclass_override`, `sql_delete`), `table`, `offender` (the model class that was blocked), `blocked` (true = stopped before SQL), `suspended` |

**`target_key`.** The id of the deleted record is what an operator needs to restore it, so the audit lines carry the **plain key**
by default (`destructive.log_target_key = true`). With `false` the key is removed from **every** audit surface: the log
lines carry no `target_key`; the event views (`ConfirmationView`) have `target.key = null`, no label, a `summary` without the path
(`DELETE — archive Address`), and **`payload_hmac` instead of `payload_sha256`** (HMAC-SHA256 with a key derived from `APP_KEY`,
like the audit `payload_hmac`; a bare hash of a payload that is just an id could be brute-forced). The user's own card is not
affected. The model is always logged.

## 12. Restore

There is no package restore endpoint and no undo button. A host route such as `PATCH addresses/{address}/restore` that calls
`->restore()` is an ordinary **write** (`restore` is a write call, not a destructive one), with its own sign-off under
[Write operations](writes.md): sign it off if you want users or support to restore from the chat.

## 13. Limitations and residual risks

- **A user who confirms without reading** is the residual risk of any confirmation. The package builds the card, requires a
  password and caps the volume; it cannot make someone read. Show the `target` field.
- **Observers can still act.** The sentinel blocks hard deletes inside model events, but code that bypasses events
  (`withoutEvents()`, raw SQL) in a hook that registers dynamically is only **detected after the fact**, then the tool is
  suspended. The delete has already happened, and there is no package transaction.
- **Session reuse.** A session where user B logs in without `session()->invalidate()` inherits user A's password-confirmation
  timestamp, exactly as with Laravel's `RequirePassword`. Regenerate and invalidate the session on login.
- **The suspension marker lives in a cache.** A store that evicts keys (Redis `maxmemory`) can drop it; the next violation
  suspends again. Use a non-evicting store for the confirmation store.
- **The labeler** is trusted host code ([§8](#8-showing-which-record-the-target-label)).
- **Static facts go stale.** A hook added after the last `ai:discover` is not in the proof; the runtime probe, the sentinel and the
  freshness warnings of `ai:publish-tools` are the net. Run `ai:discover` in CI before publishing.
- **A binder that returns a different row** of the same class (a host bug) is outside what the package can see.
- **Narrow by design.** No hard deletes, bulk deletes, deletes delegated to services, `POST …/delete` routes, body or query input,
  `deleteQuietly()`/`deleteOrFail()`, queued or console confirms without a resolver, two-person approval or built-in
  TOTP. A policy that authorizes by role and not ownership is trusted as written.
- **Downgrading** to 1.6 is refused safely, and fails closed: 1.6 rejects a manifest that has a destructive tool
  (`ManifestInvalid`), an `overrides.json` that has `destructive_signoff` (`InvalidOverrides`), and cannot read destructive
  confirmation records (`not_found`). Manifests without destructive tools load in 1.6 unchanged. Republish with 1.6 after
  removing the sign-offs.

Next: [Configuration](configuration.md#destructive-17)
