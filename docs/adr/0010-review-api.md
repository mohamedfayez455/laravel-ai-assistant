# 10. Review API: developer overrides, versioned tool manifests, review audit

Date: 2026-12-10 · Status: Accepted (P2, ships as 1.2.0)

## Context

Since 1.1, `ai:publish-tools` compiles a discovery report into an HMAC-signed tool manifest
(ADR 0009). Developers can only narrow that set through config (`tools.exclude`, `tools.include`
with `auto_enable_reads = false`, `tools.descriptions`). Roadmap phase P2
(ARCHITECTURE-DESIGN-v2 §G.1, §E, §J.3) is:

> Review API + precedence/override/versioning/audit. Acceptance: developer overrides persist,
> survive re-discovery, and are audited.

The following constraints shape every decision below:

- **Precedence (§G.1):** Developer-defined > Developer-modified > Discovered > LLM draft.
  Discovered data is an immutable baseline. An override is a separate layer that supersedes only
  the fields it sets. Re-discovery merges with overrides and never clobbers them.
- **Under-claim (ADR 0005, 0007):** nothing may make an operation look safer than its evidence.
  A developer statement is an *assertion*, not evidence (§G.2), and is always labelled as one.
- **Writes stay impossible until P5.** No P2 mechanism can publish `write`, `destructive` or
  `unknown` operations, or any non-`GET` operation.
- **Signature integrity:** the runtime trusts only the signed manifest. Overrides must not open
  a path that bypasses the hard publication gates of ADR 0009 §1.
- **Filesystem only, database-agnostic (ADR 0006).** No runtime static analysis (ADR 0009).
- PHP 8.0 syntax and Laravel 8–13 (ADR 0008). Octane-safe: no new static mutable state.
- **Stable 1.x contract (docs/releasing.md):** `ai:discover`, its options and exit codes, the
  config keys, report `schema_version` "1.0", and the 1.1 manifest format (`schema_version: 1`).
  Every change below is additive.

## Decision

### 1. Two artefacts: a reviewable overrides file (input) and a signed compiled manifest (output)

| Artefact | Who writes | Where | Signed | In VCS | Read at runtime |
| --- | --- | --- | --- | --- | --- |
| `overrides.json` | developers (by hand or `ai:review`) | `review.overrides_path`, default `base_path('ai-assistant/overrides.json')` | **no** | **yes** | **no** |
| `manifest.json` | `ai:publish-tools` / `ai:review rollback` | `tools.manifest_path` (unchanged) | HMAC (app.key) | no | yes |
| `history/vNNNNNN-<hash12>.json` | publish / rollback | `review.history_path`, default `<dirname(manifest)>/history` | HMAC (full manifest copy) | no | no |
| `history/journal.jsonl` | every review action and publish | same directory | no (append-only log) | no | no |

**Why the overrides file is not signed.** It is source code. It is committed, reviewed in pull
requests, and shared across environments that have different `APP_KEY`s. Signing it would block
hand edits and code review and would tie it to one environment. The trust model matches routes
and controllers: anyone who can change the file can already change the code. The file cannot
widen the hard gates, because those gates are re-applied every time the file is compiled (§5).
The runtime never reads the file. It reads only the compiled manifest, whose signature now also
covers the override provenance of every tool.

**Why JSON and not PHP.** JSON is parsed as data and never included or executed, the same
principle as the discovery adapters. It also produces stable diffs (the writer sorts keys and
pretty-prints) and can be validated against a strict schema.

**Fail closed.** If `overrides.json` is malformed, contains an unknown key, has a wrong type, or
breaks a field rule, `ai:publish-tools` aborts (exit 1) and the current manifest is left
byte-identical. Ignoring the file instead would silently drop `enabled: false` overrides and
over-expose tools. A missing file is the same as an empty override set.

### 2. Data formats

**`overrides.json`** (`schema_version: 1`):

```json
{
  "schema_version": 1,
  "overrides": {
    "order.show": {
      "enabled": true,
      "name": "get_my_order",
      "description": "Show one of the caller's orders by its id.",
      "parameters": { "order": { "description": "Numeric order id, e.g. 1042." } },
      "fingerprint": {
        "method": "GET", "uri": "orders/{order}", "route_name": "orders.show",
        "action": "App\\Http\\Controllers\\OrderController@show", "auth_guards": ["web"],
        "path_params": [ { "name": "order", "optional": false, "type": "integer", "pattern": "^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$" } ],
        "query_params": [ { "name": "include", "type": "string", "required": false } ]
      },
      "reviewed_by": "jane", "reviewed_at": "2026-12-10T10:00:00Z", "note": "Clearer wording."
    },
    "report.sales": {
      "force_enable": {
        "reason": "Rows are tenant-scoped by App\\Scopes\\TenantScope, registered in a package the analyzer does not scan.",
        "evidence_digest": "sha256:5b1e…"
      },
      "fingerprint": { "…": "…" },
      "reviewed_by": "jane", "reviewed_at": "2026-12-10T10:05:00Z"
    },
    "admin.user.index": { "enabled": false, "reviewed_by": "omar", "reviewed_at": "2026-12-10T09:00:00Z" }
  }
}
```

Field rules (validated by `OverrideSet`; any violation aborts the publish):

| Field | Rule |
| --- | --- |
| key (slug) | non-empty string. Wildcards are not allowed (bulk removal stays `tools.exclude`) |
| `enabled` | `true` / `false` / absent. `true` = include under `auto_enable_reads = false` |
| `name` | `^[a-zA-Z0-9_-]{1,64}$`, unique case-insensitively among all developer names |
| `description` | 1–1024 chars, no control characters except `\n` |
| `parameters.<p>.description` | 1–300 chars, no control characters. `<p>` must exist in the pinned fingerprint |
| `force_enable` | object with `reason` (≥ 20 chars after trim) and `evidence_digest`. Requires `fingerprint`. Cannot be combined with `enabled: false` |
| `fingerprint` | required for every field except a plain `enabled: false`. An override without one is `unpinned`, which is treated as `stale` |
| `reviewed_by`, `reviewed_at`, `note` | optional strings (`note` ≤ 500). Written by `ai:review`, kept for `git blame` and audit |

**Operation fingerprint** (`OperationFingerprint`). It is computed from what would actually be
published: the live route chosen by the binder (ADR 0009 rule 3/4), plus the `SchemaBuilder`
output with descriptions and `maxLength` removed. Components: `method`, `uri`, `route_name`,
`action` (`Class@method`), `auth_guards`, `path_params[{name, optional, type, pattern}]` and
`query_params[{name, type, required}]`. The full components are stored, not only a hash, so a
stale override can show a field-level diff. Two fingerprints are compared on canonical JSON
(keys sorted recursively, lists sorted by `name`).

**Evidence digest** (`EvidenceDigest`). Only `force_enable` pins it. The digest is
`sha256` over canonical JSON of `{kind, has_conflict, read_reasons[], evidence[]}`, where
`evidence[]` is the sorted list of `{category, strength, statement}` for the categories
`authentication`, `authorization`, `ownership` and `read_write`. Citations and line numbers are
excluded, so line churn does not change the digest. A changed analyzer wording after a package
upgrade does change it, and that forces re-review of forced reads. This is intended.

**Manifest additions** (still `schema_version: 1`, all additive):

```json
{
  "schema_version": 1, "generated_at": "…", "package_version": "v1.2.0", "report": {…},
  "hash_algo": "hmac-sha256", "manifest_hash": "…",
  "version": 12, "parent_version": 11, "rolled_back_from": null,
  "overrides": { "path": "ai-assistant/overrides.json", "sha256": "…" },
  "review_findings": [ { "slug": "order.show", "status": "stale", "detail": "action changed: …@show → …@view" } ],
  "tools": [ { "name": "report_sales", "slug": "report.sales", "description": "…", "input_schema": {…},
               "binding": {…},
               "review": { "source": "developer_modified", "fields": ["force_enable"], "forced": true,
                           "force_reason": "Rows are tenant-scoped by …", "evidence_digest": "sha256:5b1e…" } } ],
  "skipped": [ { "slug": "admin.user.index", "reason": "disabled by review override" } ]
}
```

- The per-tool `review` block lives inside `tools[]`, so the existing HMAC covers it. A tamperer
  cannot remove `forced: true` to make a tool look evidence-backed. `ToolDefinition::toArray()`
  emits `review` only when it is non-null. A tool with no override therefore serialises exactly
  as in 1.1, so **1.1 manifests keep verifying and loading unchanged**.
- `version`, `parent_version`, `rolled_back_from`, `overrides` and `review_findings` are top
  level and **unsigned**. They are informational only and no decision reads them. A version is
  identified by its signed `manifest_hash`. The number is a display ordinal.
- Downgrade note (CHANGELOG): a 1.1 package that reads a 1.2 manifest containing `review`
  blocks fails closed with `ManifestInvalid`. The fix is to republish with 1.1.

### 3. File layout

```
<base>/ai-assistant/overrides.json                         # VCS; review.overrides_path
storage/ai-assistant/tools/manifest.json                   # unchanged; runtime reads only this
storage/ai-assistant/tools/history/v000012-3f9a1c2b4d5e.json   # immutable, signed copies
storage/ai-assistant/tools/history/journal.jsonl           # append-only review/publish journal
storage/ai-assistant/review.lock                           # flock for read-modify-write + version allocation
```

Publish order, all under `review.lock`:

1. Compile.
2. If the result equals the current manifest (same `manifest_hash` and `skipped`), stop:
   "unchanged (v12)". A journal line is still written (see open question 2).
3. Allocate N = max + 1 and write the history file with `fopen(…, 'x')`.
4. Atomically rename the manifest into place.
5. Append to the journal.
6. Emit audit log lines and events.

If step 4 fails, delete the history file. If the journal append fails, abort before step 4: a
publish that cannot be journalled does not happen. Retention: `review.history_keep` (default
100, `0` = unlimited) prunes the oldest files and never the current version. A 1.1 manifest
found on the first 1.2 publish is not versioned. The first 1.2 publish becomes v1.

### 4. Precedence and merge algorithm

Layers, highest first (`SourcePrecedence`). Each field is taken from the highest layer that
sets it:

1. **Developer-defined.** Reserved: no source in 1.2 (tools created from scratch are deferred).
2. **Developer-modified.** A *fresh* override in `overrides.json`, then `tools.descriptions[slug]`
   from config (descriptions only). When both set a description, the file wins and a finding
   `config_description_shadowed` is reported.
3. **Discovered.** The report plus the live route (ADR 0009 §1).
4. **LLM draft.** Reserved (none yet).

Hard gates sit outside the layers. No layer can change them.

Per operation `op` in the report, with `ov = overrides[op.slug] ?? null`:

```
 1. kind != read                         → skip "kind=<k>"           (ov → finding ineffective_kind)
 2. slug matches tools.exclude           → skip "excluded by tools.exclude"   (beats everything)
 3. bound = binder.bind(op)              (GET, non-closure, non-package, live route matches, schema buildable)
    if ov: status = fresh | stale | unpinned   (fingerprint(bound) vs ov.fingerprint;
           force_enable also compares EvidenceDigest(op) vs ov.force_enable.evidence_digest;
           bound == null ⇒ stale "route not bindable: <reason>")
 4. ov.enabled === false                 → skip "disabled by review override"  (applied even if stale)
 5. if bound == null                     → skip <binder reason>      (as 1.1)
 6. evidence:
      op.read_ok && !op.has_conflict      → basis = discovered
      ov fresh && ov.force_enable && ForceGate passes → basis = forced
      else → skip ("not read_ok" | "conflicted" | "override needs review: <detail>" | "force refused: <gate>")
 7. policy: auto_enable_reads || include matches || (ov fresh && ov.enabled === true) || basis == forced
      else → skip "not in tools.include (auto_enable_reads=false)"
 8. tool = baseline(bound); if ov fresh → apply name, description, parameter descriptions; attach review block
    if ov stale/unpinned → publish the baseline only (no name/description/param edits) + finding "stale"
naming: fresh developer names are reserved first. Two equal developer names → abort (exit 1).
        ToolNamer::assign(autoSlugs, reserved) gives the rest names, with suffixes that avoid reserved names.
after the loop: overrides whose slug is absent from the report → finding "orphaned" (never deleted automatically)
```

**ForceGate** (every check must pass and none is configurable):

- `kind === read`.
- `has_conflict === false`. Conflicted reads cannot be forced in 1.2.
- `read_ok === false`. If the op is already `read_ok`, the finding `redundant_force` is
  reported and the force is ignored (harmless).
- The op is bound per step 3.
- The override is fresh on **both** its fingerprint and its evidence digest.
- `reason` is present.
- The manifest is keyed (`app.key` set). A plain-sha256 manifest never contains forced tools.
- `tools.allow_forced_reads === true`.

**Stale rules, stated exactly.** Any difference in any fingerprint component marks the whole
override `stale` (status `needs_review`). While an override is stale:

- **Only `enabled: false` still applies.** This is the fail-safe direction.
- Every widening or descriptive field is **suspended, not dropped**: `enabled: true`,
  `force_enable`, `name`, `description` and parameter descriptions. They stay in the file and
  in the findings, and apply again after `ai:review accept`.

| Change after re-discovery | Result |
| --- | --- |
| Path param renamed (`{order}` → `{id}`) | `stale`: "path param removed: order; added: id". No rename is guessed, so the description for `order` stays suspended. `accept` drops parameter descriptions for params that no longer exist, after listing them |
| Query param removed, added, or its type/required changed | `stale` with a field diff |
| `where()` constraint, method, URI, action, route name or auth guard changed | `stale` with a field diff |
| Live route gone, but the slug is still in the report | baseline skip "stale report (route not found)". Override `stale` ("route not bindable") |
| Slug absent from the report (operation removed or renamed by slug disambiguation) | `orphaned`. Nothing is published for it. If another op has an identical fingerprint, the finding suggests `ai:review move <old> --to=<new>` (no automatic re-attachment) |
| Op became `write`, `destructive` or `unknown` | gate 1 skips it, finding `ineffective_kind`. A forced read never survives this |
| Op became `read_ok` while forced | `redundant_force` finding. The tool is published on discovered evidence |
| Evidence digest changed, fingerprint unchanged | `stale` (forced reads only). Name and description overrides on ops that are not forced are unaffected |
| Op gained a conflict | gate 6 refuses force, finding `force refused: conflicted` |

Findings are printed by `ai:publish-tools`, stored in `review_findings`, and listed by
`ai:review list`. `ai:publish-tools` still exits 0 when findings exist (1.1 contract). The new
`--strict` option makes stale, unpinned, orphaned or ineffective overrides exit 1, for CI.

The publish step **never writes `overrides.json`**. Re-discovery and republishing therefore can
never clobber developer edits. Only explicit `ai:review` and `ReviewManager` actions change the
file.

### 5. Security model

| Threat | Control |
| --- | --- |
| Edit `manifest.json` to add a tool, or strip `forced` / `force_reason` | HMAC over `tools[]` including `review` → `ManifestInvalid` (as in 1.1) |
| Edit `overrides.json` to smuggle in a write, POST, closure, conflicted or package route | Hard gates (§4 steps 1–6, ForceGate) are re-applied at compile time. The worst outcome is a forced `GET` read the user could already call over HTTP, which the host stack still enforces |
| Malformed overrides used to drop disables | Fail closed: the publish aborts and the old manifest stays |
| Edit a history file, then roll back to it | History files are full signed manifests, verified with the current key. The rollback re-verification below runs too |
| Roll back to a version that is now unsafe | `RollbackVerifier` checks every tool against the **current** report and live router: op exists, `kind=read`, no conflict, `read_ok` **or** (`review.forced` and the current evidence digest equals the signed `evidence_digest` and `allow_forced_reads`), and the live route matches `binding` (GET, uri, action, path params). Failing tools are dropped. Without `--allow-drops` the rollback aborts and lists them. A missing report means the rollback is refused |
| Replay an older legitimately signed manifest by copying it over `manifest.json` | **Residual risk** (also true in 1.1). It needs write access to storage. It exposes only reads that were once legitimately published, and those are still host-enforced. Documented; an anti-replay counter is deferred |
| Prompt injection via developer descriptions | Descriptions are trusted developer input, but they are length-capped and free of control characters. Injection cannot widen the tool set (ADR 0009 §3) |
| Over-claiming | Forced tools carry a signed `forced: true` that appears in `ai:review list/show`, in the `tool_executed` audit record (new field `forced`) and in diffs. `ai:review show` labels the reason "developer assertion — not verified by discovery" (§G.2) |
| Emergency off without republishing | `tools.exclude` (as in 1.1), plus `tools.allow_forced_reads = false`, which `ToolRegistry` also applies at load time using the signed `review.forced` |
| Unverified actor identity on the CLI | The actor is `--by`, else `AI_ASSISTANT_ACTOR`, else the OS user, recorded with `actor_verified: false`. PHP API callers pass a `ReviewActor` (`fromUser()` → `actor_verified: true`, `source: host`). For overrides, the durable record of *who* is the VCS history of the file |

### 6. Developer surface

**Artisan** (one command; actions are an argument, which matches the shape of `ai:discover`):

```
ai:review {action : list|show|enable|disable|edit|force|unforce|accept|reset|move|diff|history|rollback|prune}
          {target? : operation slug, or version number for diff/rollback}
          {--report= : discovery report (default <storage.reports_path>/discovery.json)}
          {--all : list every operation, not only items needing attention}
          {--status=* : list filter: published|skipped|forced|overridden|stale|orphaned|candidate}
          {--name=} {--description=} {--param=* : name=description}
          {--unset=* : name|description|param:<p>}
          {--reason= : required for force}   {--note=}   {--by= : actor label}
          {--to= : move target slug / diff target version}   {--from= : diff source version}
          {--pending : diff the current manifest against what a publish would produce now}
          {--orphaned : with prune}   {--allow-drops : with rollback}
          {--yes : skip confirmation (force, accept, rollback, prune)}   {--json}
```

| Action | Effect (✱ = writes `overrides.json` under lock and pins the current fingerprint) |
| --- | --- |
| `list` | Exception-first (§E.2). Order: stale/unpinned/orphaned → forced → `candidate` (kind=read, not read_ok, no conflict) → overridden. `--all` adds everything. Columns: slug, kind, read_ok, tool name, published, override status, forced |
| `show <slug>` | Eligibility reasons, evidence summary, published definition, override, and the pinned-vs-current fingerprint diff |
| `enable` ✱ / `disable` ✱ | `enabled: true/false`. `enable` on a non-read_ok op refuses and points to `force` |
| `edit <slug>` ✱ | Applies `--name`, `--description`, `--param`, `--unset` with §2 validation |
| `force <slug> --reason=` ✱ | Shows read_reasons and the authz/ownership evidence, then asks for confirmation. Pins the fingerprint and evidence digest. Refuses up front when ForceGate cannot pass |
| `unforce` ✱ / `reset <slug>` ✱ | Removes `force_enable` / the whole override |
| `accept <slug>` ✱ | Shows the diff, confirms, and re-pins the fingerprint (and the digest if forced). Lists and drops parameter descriptions for params that no longer exist |
| `move <old> --to=<new>` ✱ | Re-keys an orphaned override. The override is stale until `accept` |
| `prune --orphaned` ✱ | Removes orphaned overrides |
| `diff [--from=N] [--to=M] \| --pending` | `ManifestDiff` per slug: added, removed, renamed, description, schema (properties, required, type, pattern, description), binding, forced, plus skipped changes |
| `history [slug]` | Versions (number, date, hash12, tools, actor, action), or the journal entries for one slug |
| `rollback <N>` | Verified restore as a **new** version N+1 with `rolled_back_from: N` (see §5). The next normal publish applies the current overrides again. A rollback is an operational lever; permanent fixes go in `overrides.json` |

Exit codes: 0 success, 1 refused, invalid or failed. Edits do not republish. They print "run
`php artisan ai:publish-tools`".

`ai:publish-tools` gets two additive changes. It merges the overrides, versions the output and
prints findings plus a diff against the current manifest, also under `--dry-run`. It gains
`--strict`. Existing options and exit codes keep their meaning, and `--check` now also covers
pending override changes.

**PHP API.** The facade gets `AiAssistant::review(): ReviewManager`. It is bound non-shared and
holds only collaborators, never request state.

```php
final class ReviewManager {
    /** @return list<ReviewItem> */ public function items(array $statuses = [], bool $all = false): array;
    public function item(string $slug): ReviewItem;
    public function enable(string $slug, ReviewActor $by, ?string $note = null): Override;
    public function disable(string $slug, ReviewActor $by, ?string $note = null): Override;
    /** @param array{name?: ?string, description?: ?string, parameters?: array<string, ?string>} $changes  null = unset */
    public function edit(string $slug, array $changes, ReviewActor $by, ?string $note = null): Override;
    public function forceEnable(string $slug, string $reason, ReviewActor $by): Override;
    public function revokeForce(string $slug, ReviewActor $by): Override;
    public function accept(string $slug, ReviewActor $by): Override;
    public function reset(string $slug, ReviewActor $by): void;
    public function move(string $from, string $to, ReviewActor $by): Override;
    public function publish(ReviewActor $by, bool $dryRun = false, ?string $reportPath = null): PublishResult;
    /** @return list<ManifestVersion> */ public function versions(): array;
    public function diff(?int $from = null, ?int $to = null): ManifestDiff;   // null,null = previous → current
    public function pendingDiff(): ManifestDiff;
    public function rollback(int $version, ReviewActor $by, bool $allowDrops = false): PublishResult;
    /** @return list<array<string, mixed>> */ public function history(?string $slug = null, int $limit = 50): array;
}
// ReviewActor::cli(?string $label), ReviewActor::fromUser(Authenticatable $u, ?string $guard = null), ReviewActor::system(string $label)
// Refusals throw Review\Exceptions\ReviewRefused (message is safe to show); a bad file throws InvalidOverrides.
```

The mutating methods write a file in the application base path. The docs state that they are
meant for development and CI. A host that wires them to its own UI must gate them itself.

**HTTP review UI/API: deferred to a later minor.** Reasons:

- At runtime in production, the overrides file is part of a deploy checkout that may be
  read-only or overwritten on the next deploy. Runtime edits would diverge from VCS.
- Compiling needs the discovery report and the live router on that server.
- A safe endpoint needs its own gate, CSRF and actor model, which is an extra attack surface for
  little gain while the PHP API exists.

When it is added, the plan is: `review.http.enabled = false` by default, its own Gate ability
`ai-assistant.review`, read-only actions (`list`/`show`/`diff`/`history`) first, and mutations
only together with a non-VCS override store.

### 7. Audit

`AuditLogger` gains two methods with the same pattern as 1.1. Each logs to
`Log::channel(audit.channel)` when `audit.enabled` is true, always dispatches an event, and
swallows logger or listener failures.

- `reviewAction()`: `ai_assistant.review_action {action, slug, actor, actor_source,
  actor_verified, changes: {field: [old, new]} (strings ≤ 200 chars), reason, note, at}`.
  Event: `Audit\Events\ReviewActionRecorded`.
- `toolsPublished()`: `ai_assistant.tools_published {action: publish|rollback, version,
  parent_version, rolled_back_from, manifest_hash, actor, tools, added, removed, changed,
  forced: [slugs], findings: {status: count}, overrides_sha256}`. Event: `Audit\Events\ToolsPublished`.

The same records are appended to `history/journal.jsonl` (`ReviewJournal`, `LOCK_EX`). The
journal is the per-environment, queryable history behind `ai:review history`. Journal writes are
**not** best-effort. A review action or publish that cannot be journalled fails before it changes
anything. Logs and events stay best-effort, as in 1.1. `tool_executed` gains the additive field
`forced` (bool).

### 8. Config (additive)

```php
'tools' => [ /* 1.1 keys unchanged */
    'allow_forced_reads' => false,  // false: forced reads are never published and are hidden at load time
],
'review' => [
    'overrides_path' => base_path('ai-assistant/overrides.json'),
    'history_path'   => null,       // null = <dirname(tools.manifest_path)>/history
    'history_keep'   => 100,        // 0 = unlimited
    'lock_path'      => null,       // null = storage_path('ai-assistant/review.lock')
],
```

### 9. New and changed classes (`MohamedFayez\AiAssistant\…`)

New:

| Class | Responsibility |
| --- | --- |
| `Contracts/Review/OverrideRepository` | Load and save an `OverrideSet` (filesystem implementation only; the seam that ADR 0006 asks for) |
| `Contracts/Review/VersionRepository` | Record, list, load and prune manifest versions |
| `Review/Override` | Immutable override for one slug, with field accessors and `withX()` copies |
| `Review/OverrideSet` | Strict, fail-closed parser and validator of `overrides.json`, plus canonical serialisation |
| `Review/FileOverrideRepository` | Atomic, lock-guarded read-modify-write of the overrides file |
| `Review/OperationFingerprint` | Builds fingerprint components from a bound live route plus schema. Compares two fingerprints and returns the field diff |
| `Review/EvidenceDigest` | Digest of kind, conflict, read_reasons and the authn/authz/ownership/read_write evidence statements |
| `Review/OverrideMerger` | Steps 3–8 of §4 for one operation: status, suspension, ForceGate. Returns a decision plus findings |
| `Review/SourcePrecedence` | Resolves name, description and parameter description across the layers |
| `Review/ReviewFinding` | Value object: slug, status (`stale`, `unpinned`, `orphaned`, `ineffective_kind`, `redundant_force`, `force_refused`, `config_description_shadowed`), detail |
| `Review/FileVersionRepository` | `history/` files: exclusive-create numbering, verified load, retention |
| `Review/ManifestVersion` | Value object: number, hash, generated_at, parent, rolled_back_from, path |
| `Review/ManifestDiff` | Structural per-slug diff of two manifests, with `toArray()` and `toLines()` |
| `Review/RollbackVerifier` | Re-checks a historical manifest against the current report, live router, key and config |
| `Review/ReviewJournal` | Append-only JSONL journal: write under `LOCK_EX`, filtered read |
| `Review/ReviewActor` | Who acted: id, label, source (`cli`/`host`/`system`), verified |
| `Review/ReviewItem` | Read model for list and show (op summary, tool, override, status, fingerprint diff) |
| `Review/ReviewManager` | The PHP API. Orchestrates repositories, publisher, journal and audit under one lock |
| `Review/PublishResult` | Manifest, version (or null when unchanged), findings, diff, written flag |
| `Review/Exceptions/{InvalidOverrides, ReviewRefused}` | Fail-closed parse error, and a refused action with a safe message |
| `Support/FileLock` | Instance-based `flock` helper (no static state) |
| `Tools/OperationBinder` | Extracted from `ManifestPublisher`: entry-point choice, live-route verification, schema build, auth guards (behaviour unchanged) |
| `Console/ReviewCommand` | `ai:review` |
| `Audit/Events/{ReviewActionRecorded, ToolsPublished}` | Events for hosts that persist review audit |

Changed:

| Class | Change |
| --- | --- |
| `Tools/ManifestPublisher` | `publish(..., ?OverrideSet $overrides = null)`. Delegates binding to `OperationBinder` and merging to `OverrideMerger`. Returns findings next to the manifest (with `null` it behaves exactly as in 1.1) |
| `Tools/ToolDefinition` | Optional signed `review` array, emitted only when non-null. Adds `isForced()` |
| `Tools/ToolManifest` | Optional unsigned `version`, `parent_version`, `rolled_back_from`, `overrides`, `review_findings`. Hash scope and `schema_version` unchanged |
| `Tools/ToolNamer` | `assign(array $slugs, array $reserved = [])` |
| `Tools/ToolRegistry` | Hides forced tools when `allow_forced_reads` is false |
| `Console/PublishToolsCommand` | Thin wrapper over `ReviewManager::publish()`. Adds `--strict`. Prints findings and the diff |
| `Audit/AuditLogger` | `reviewAction()` and `toolsPublished()` |
| `Execution/ExecutionGateway` | `forced` field in the `tool_executed` record |
| `Assistant`, `Facades/AiAssistant` | `review(): ReviewManager` |
| `AiAssistantServiceProvider` | Non-shared bindings, `ReviewCommand` registration, config merge |
| `config/ai-assistant.php` | Keys from §8 |

`ToolManifest::$memo` (1.1, immutable values keyed by path and mtime) is left as it is.
P2 adds no static properties.

## Test plan (trap tests first)

Fixture: GatewayShop plus `ReviewShop` operations. These cover a read that is not read_ok
(custom tenant scope), a conflicted read, a write, a POST-only read-looking route, a closure
`GET`, and two controllers whose short names collide (for slug renames).

**Smuggling and over-claiming**

- A hand-crafted fresh `force_enable` on a write, destructive, unknown, conflicted, POST-only,
  closure or package-internal op is never published. Each case gets the right `force refused`
  or skip reason.
- Force without `APP_KEY` is refused. Force with `allow_forced_reads = false` is refused at
  publish time, and an already published forced tool is hidden and not executable at runtime
  with no republish.
- `tools.exclude` beats `enabled: true` and `force_enable`, both at publish time and at runtime.
- Malformed JSON, an unknown key, a wrong type, a bad name, a 1025-character description,
  control characters, a short force reason, a duplicate developer name, or a `parameters` key
  missing from the fingerprint: each aborts with exit 1, and the manifest bytes stay unchanged.
- Tampering: deleting `review.forced` or changing `force_reason` in `manifest.json` raises
  `ManifestInvalid`. An edited history file is refused on rollback.

**Stale merge**

- For each change to URI, method, action, route name, `where`, auth guard, path param rename,
  query param add, remove or type change, the override becomes `stale` with the exact field diff.
  The name, description and parameter descriptions are not applied (the baseline is published).
  An enable-only tool under `auto_enable_reads = false` is not published. A forced tool is not
  published. `enabled: false` still applies. Exit 0 by default and 1 with `--strict`.
- An evidence digest change makes a forced read stale, while a description override on a
  `read_ok` op stays fresh.
- When the route is removed, the baseline skip and the stale finding appear. When the slug
  disappears, the override is `orphaned`, with a `move` suggestion when the fingerprint matches
  another op.
- `accept` re-pins and drops descriptions of params that no longer exist. `move` leaves the
  override stale until `accept`.
- Re-discovery and republishing never modify `overrides.json` (byte-compare).
- A developer name that collides with an auto name keeps the developer name and the auto name
  gets a suffix.

**Versioning and rollback**

- Each changed publish produces v+1 and a history file. An identical publish produces no new
  version.
- Two concurrent publishes get distinct numbers with no lost write. Retention never prunes the
  current version.
- A rollback to a version whose route action has since changed drops the tool, and without
  `--allow-drops` it aborts. A forced tool whose digest changed is dropped. An op that is now
  `kind=write` is dropped. A rollback after an `APP_KEY` rotation is refused. A successful
  rollback creates N+1 with `rolled_back_from`.
- `ManifestDiff` golden output covers add, remove, rename, description, schema, binding and
  forced changes.

**Compatibility**

- A golden 1.1 manifest loads and verifies under 1.2, and tools without overrides produce
  identical hashes.
- The `ai:discover` output and exit codes are unchanged (existing suite).
- `ai:publish-tools` without an overrides file produces the same tools and skipped list as 1.1.

**Audit**

- Every mutating action writes a journal line and dispatches `ReviewActionRecorded` with the
  actor and before/after values.
- An unwritable journal makes the action fail with no change made.
- A throwing log channel or listener does not fail the action.
- `tool_executed` contains `forced`.

**Octane and PHP**

- A reflection test asserts that no class under `Review\` declares static properties.
- Resolving `ReviewManager` twice yields independent instances.
- CI lint on PHP 8.0 (no enums, `readonly`, first-class callables or `never`).

## Implementation steps (each step can be merged and tested on its own)

1. Config keys, `FileLock`, `ReviewActor`, `ReviewFinding` and the exceptions.
2. `OperationBinder` extraction (no behaviour change, suite green), and `ToolNamer` reserved names.
3. `OperationFingerprint`, `EvidenceDigest`, `Override`, `OverrideSet` and
   `FileOverrideRepository`, with unit tests and the fail-closed tests.
4. `OverrideMerger`, `SourcePrecedence`, the optional `ToolDefinition.review`, and
   `ManifestPublisher` with overrides, plus the stale and smuggling suites.
5. `FileVersionRepository`, `ManifestDiff`, `ReviewJournal`, the `AuditLogger` methods and events.
6. `ReviewManager` (publish and edit actions) and the `PublishToolsCommand` refactor with `--strict`.
7. `RollbackVerifier` and rollback, `ToolRegistry`/`ExecutionGateway` changes, and the facade.
8. `ReviewCommand`.
9. Docs and release: new `docs/review.md`, plus `execution.md`, `configuration.md`,
   `limitations.md` and `roadmap.md` (Review API marked done), README, CHANGELOG `1.2.0` (with
   the downgrade note), and the `v1.2.0` tag.

## Versioning

1.2.0 is a minor release and purely additive. `ai:discover` and the report are untouched. The
manifest stays `schema_version: 1` with optional fields, and 1.1 manifests remain valid. Config
and options are new keys only. With no overrides file, behaviour is identical to 1.1, except
that publishing now also writes a history file and a journal line.

## Explicitly deferred

- The HTTP review UI/API (§6).
- Developer-defined tools created from scratch, binding to a service, or replacing a
  discovered tool.
- Schema edits beyond descriptions: hiding or narrowing params, types and patterns.
- Rules, risk and permission metadata (§G.2).
- Forcing conflicted reads. All writes (P5).
- An LLM-draft layer (the slot is reserved).
- Database-backed override and version stores (contracts only).
- Multi-server history sync, anti-replay counters, two-person approval, per-tenant overrides.
- Automatic re-attachment of overrides after a slug rename (only suggested).

## Consequences

- Developers can tune what the model sees and deliberately expose reads that discovery could not
  prove. Every forced read is signed as forced, audited, re-reviewed when its route or evidence
  changes, and still enforced by the host stack at runtime.
- Re-discovery is safe by construction: the publish step never writes the overrides file, and
  stale overrides are suspended loudly instead of being applied or lost.
- Review data is split across stores. Override authorship lives in VCS. Publish and rollback
  history lives per environment in storage. The docs must say clearly that `history/` is not
  shared between servers.
- The fingerprint is strict, so small FormRequest edits also ask for re-review of overridden
  ops. This is the intended under-claim trade-off, and `ai:review list` keeps that work short.

## Open decisions (need the package owner)

1. **Location of the overrides file.** Recommended: `base_path('ai-assistant/overrides.json')`,
   committed to VCS and configurable. The alternatives are `resource_path()` or `config/`, or
   storage, which is not committed and would lose the code-review trail.
2. **Does an identical publish create a version?** Recommended: no. It reports "unchanged (vN)"
   and writes only a journal line, so the history does not fill up from deploy pipelines that
   publish on every deploy.
3. **Forcing conflicted reads.** Recommended: forbidden in 1.2 (resolve the conflict in code or
   with an adapter). Revisit with an explicit `acknowledge_conflicts` once there is a real case.

## Decisions taken (2026-12-10)

1. `overrides.json` lives at `base_path('ai-assistant/overrides.json')` (configurable) and is committed to VCS.
2. A publish whose compiled manifest is identical to the current one does not create a version; it reports "unchanged (vN)" and writes a journal line only.
3. Reads with a discovery conflict cannot be force-enabled in 1.2.

## Implementation notes (1.2.0)

Deviations from the text above, and why:

1. **Skip reasons without an override keep the 1.1 order** (kind, read_ok, conflict, exclude,
   policy, bind). The §4 order applies only to operations that have an override, so the output
   without overrides is identical to 1.1.
2. **Version keys are written into `manifest.json`** (unsigned `version`, `parent_version`,
   `rolled_back_from`). The signed content, hash and tools are unchanged. The parent version is
   taken from *verified* history, never from that unsigned key.
3. **The journal line is appended before the manifest rename** (not after), so an unjournalled
   publish never happens. If the write then fails the history file is deleted and a
   `tools_publish_failed` line is appended.
4. **`--output` other than the live manifest is an export**: not versioned, but journalled as
   `export`. Identity is decided by resolved directory + basename.
5. **Findings are stored in the manifest only when it is rewritten** (an unchanged publish writes
   nothing); `ai:review list` and the publish output always show them.
6. **Stale overrides cannot be re-pinned by other edits** (`enable`, `edit`, `force` refuse until
   `accept`); `disable` drops a `force_enable`. Plain `enabled: false` produces no stale finding.
7. **Name uniqueness is enforced among applied (fresh) overrides only**, at publish time; stale or
   orphaned collisions are `name_collision` findings.
8. **The fingerprint also carries `schema_hash` and authorization middleware names** (name-based
   heuristic); fingerprints without them parse but are stale.
9. **Rollback also applies `tools.exclude`, the include policy, current `enabled: false`
   overrides and requires a fresh `force_enable` for forced tools**, and compares the full
   binding and input schema.
10. **`tools.allow_forced_reads` defaults to `false`** (env `AI_ASSISTANT_ALLOW_FORCED_READS`):
    forced reads are opt-in, and an unsigned manifest never exposes them.
11. Additions: `ReviewManager::withReport()`, `pruneOrphaned()`, an optional `$manifestPath`
    argument on `publish()`; `ai:review prune` requires `--orphaned`.
