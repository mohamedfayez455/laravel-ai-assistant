# Review API: overrides, versions, rollback (1.2)

[← Documentation](README.md)

Since 1.2 you can review what discovery found and what is published: rename and re-describe
tools, switch tools on and off, deliberately expose a read that discovery could not prove, and
keep a signed, versioned, audited history of every published manifest. Design record:
[ADR 0010](adr/0010-review-api.md).

The rule is unchanged: *the model chooses the intent; your Laravel app decides permission and
execution.* Nothing in this page can publish a non-`GET` route, a closure route, a
package-internal route or an operation with a discovery conflict, and nothing but the write
sign-off of [section 6a](#6a-write-sign-off-15) (1.5) can publish a write.

## 1. The two artefacts

| Artefact | Who writes it | Signed | In VCS | Read at runtime |
| --- | --- | --- | --- | --- |
| `ai-assistant/overrides.json` (input) | you, or `ai:review` | no | **yes** | no |
| `storage/ai-assistant/tools/manifest.json` (output) | `ai:publish-tools`, `ai:review rollback` | HMAC (`APP_KEY`) | your call | **yes** |
| `…/tools/history/vNNNNNN-<hash12>.json` | publish / rollback | HMAC (full copy) | no | no |
| `…/tools/history/journal.jsonl` | every review action and publish | no | no | no |
| `storage/ai-assistant/review.lock` | the package | no | no | no |

`overrides.json` is source code: commit it and review it in pull requests. It is not signed
because it is shared between environments with different `APP_KEY`s. The runtime never reads
it; it reads only the compiled, signed manifest. The hard publication gates are re-applied every
time the file is compiled, so editing it can never widen them.

`ai:publish-tools` **never writes** `overrides.json`. Re-discovery and republishing cannot
clobber your edits; only `ai:review` and `AiAssistant::review()` change the file.

## 2. `overrides.json`

A complete sample (enable, rename, description, a parameter description, a forced read with its reason) is [`examples/overrides.json`](../examples/overrides.json); the manifest it produces is [`examples/gatewayshop-tools.json`](../examples/gatewayshop-tools.json) (see [`examples/`](../examples/README.md)).

```json
{
  "schema_version": 1,
  "overrides": {
    "order.show": {
      "enabled": true,
      "name": "get_my_order",
      "description": "Show one of the caller's orders by its id.",
      "parameters": { "order": { "description": "Numeric order id, e.g. 1042." } },
      "fingerprint": { "…": "written by ai:review; do not hand-edit" },
      "reviewed_by": "jane", "reviewed_at": "2026-12-10T10:00:00Z", "note": "Clearer wording."
    },
    "report.sales": {
      "force_enable": {
        "reason": "Rows are tenant-scoped by App\\Scopes\\TenantScope, registered in a package the analyzer does not scan.",
        "evidence_digest": "sha256:<64 hex>"
      },
      "fingerprint": { "…": "…" }
    },
    "admin.user.index": { "enabled": false }
  }
}
```

| Field | Rule |
| --- | --- |
| key | The operation slug. Non-empty, no wildcards (bulk removal stays `tools.exclude`). |
| `enabled` | `true` publishes under `auto_enable_reads = false`; `false` never publishes. |
| `name` | `^[a-zA-Z0-9_-]{1,64}$`. Unique among the *applied* overrides (two applied equal names abort the publish; a stale or orphaned override sharing a name is only a finding). |
| `description` | 1–1024 characters, no control characters except `\n`. |
| `parameters.<p>.description` | 1–300 characters. `<p>` must exist in the pinned fingerprint. |
| `force_enable` | `reason` (≥ 20 characters) and `evidence_digest`. Needs a fingerprint; cannot be combined with `enabled: false`. |
| `fingerprint` | What the override was reviewed against (see [Findings](#4-findings-stale-unpinned-orphaned)). Required for everything except a plain `enabled: false`. |
| `reviewed_by`, `reviewed_at`, `note` | Optional strings (`note` ≤ 500). |

**The file fails closed.** Malformed JSON, an unknown key, a wrong type or a broken field rule
makes `ai:publish-tools` exit `1` and leaves the existing manifest byte-identical. Ignoring the
file instead could silently drop `enabled: false` overrides. A missing file is an empty set.

## 3. Precedence

Each field comes from the highest layer that sets it:

1. *Developer-defined* — reserved, no source in 1.2.
2. *Developer-modified* — a **fresh** override in `overrides.json`, then `tools.descriptions`
   (descriptions only). If both set a description the file wins and a
   `config_description_shadowed` finding is reported.
3. *Discovered* — the report plus the live route.
4. *LLM draft* — reserved.

Hard gates sit outside the layers: kind `read`, `tools.exclude` (beats everything, including
`enabled: true` and force), `GET`, controller route, no conflict, live route verified. A
developer statement is an *assertion*, never evidence; tools that took anything from an override
carry a signed `review` block, and forced tools are labelled as such everywhere.

## 4. Findings: stale, unpinned, orphaned

`ai:publish-tools` prints findings, stores them in the manifest's `review_findings`, and
`ai:review list` shows them. They do not fail the publish (exit `0`) unless you pass `--strict`.

| Finding | Meaning | Fix |
| --- | --- | --- |
| `stale` | The route or input schema no longer matches the pinned fingerprint (URI, method, action, route name, `where()`, auth guard, path/query params, input schema, authorization middleware), or a forced read's evidence digest changed. | Look at `ai:review show <slug>`, then `ai:review accept <slug>`, or `reset`. |
| `unpinned` | An override with edits but no fingerprint (hand-written). Treated as stale. | `ai:review accept <slug>`. |
| `orphaned` | The slug is no longer in the report. Nothing is published for it; it is never deleted automatically. The finding suggests `move` when another operation has the identical fingerprint. | `ai:review move <old> --to=<new>` then `accept`, or `prune --orphaned`, or `reset`. |
| `ineffective_kind` | The operation became a write/destructive/unknown. The override has no effect. | `reset`. |
| `redundant_force` | The operation became `read_ok`; the force is ignored. | `unforce`. |
| `force_refused` | A gate refused the force (conflict, no key, forced reads off). | Fix the cause or `unforce`. |
| `name_collision`, `config_description_shadowed` | Informational. | Rename / remove one. |

**While an override is stale, only `enabled: false` still applies.** Name, description,
parameter descriptions, `enabled: true` and `force_enable` are *suspended, not dropped*: they stay
in the file and apply again after `accept`. The baseline tool is published (or, for an enable-only
or forced tool, nothing is). `accept` also drops, after listing them, descriptions of parameters
that no longer exist. Edits (`enable`, `edit`, `force`) refuse to re-pin a stale override, so a
change cannot silently un-stale suspended fields: run `accept` first.

## 5. `ai:review`

```bash
php artisan ai:review <action> [target] [options]
```

Edits never republish; they print "run `php artisan ai:publish-tools`".

| Action | Effect (✱ = writes `overrides.json` under lock and pins the current fingerprint) |
| --- | --- |
| `list` | Exception-first: stale/unpinned/orphaned, then forced, then candidates (reads that are not `read_ok`, no conflict), then overridden. `--all` lists everything. |
| `show <slug>` | Eligibility reasons, evidence, published definition, override, pinned-vs-current diff. A force reason is labelled "developer assertion — not verified by discovery". |
| `enable <slug>` ✱ | `enabled: true`. Refuses a non-`read_ok` read and points to `force`. On a **write** it is the [write sign-off](#6a-write-sign-off-15) and needs `--reason`. |
| `disable <slug>` | `enabled: false` (drops a `force_enable`). |
| `edit <slug>` ✱ | `--name`, `--description`, `--param=name=text`, `--unset=name\|description\|param:<p>`. |
| `force <slug> --reason=…` ✱ | See [Forced reads](#6-forced-reads). Shows the evidence and asks to confirm. |
| `unforce <slug>` / `reset <slug>` | Remove the force / the whole override. |
| `accept <slug>` ✱ | Shows the diff, confirms, re-pins the fingerprint (and the digest of a forced read). |
| `move <old> --to=<new>` | Re-keys an orphaned override. Stays stale until `accept`. |
| `prune --orphaned` | Removes orphaned overrides. |
| `diff` | Between versions: `--from=N --to=M` (default: previous → current), or `--pending` (current manifest vs what a publish would produce now). |
| `history [slug]` | Versions with date, hash, tool count, actor and action; or the journal entries touching one slug. |
| `rollback <N>` | Verified restore as a new version. See [Versions](#7-versions-diff-history-rollback). |

| Option | Description |
| --- | --- |
| `--report=` | Discovery report (default `<storage.reports_path>/discovery.json`). |
| `--all`, `--status=*` | List everything / filter: `published`, `skipped`, `forced`, `overridden`, `stale`, `orphaned`, `candidate`, `write`. |
| `--name=`, `--description=`, `--param=*`, `--unset=*` | For `edit`. |
| `--reason=`, `--note=` | Reason (required for `force`, and to sign off a write with `enable`); free-text note stored with the override. |
| `--by=` | Actor label. Default: `AI_ASSISTANT_ACTOR`, else the OS user. Recorded as unverified. |
| `--to=`, `--from=`, `--pending` | For `move` and `diff`. |
| `--orphaned`, `--allow-drops` | For `prune` and `rollback`. |
| `--yes` | Skip confirmation (`force`, `accept`, `rollback`, `prune`). Without it, a non-interactive run answers "no". |
| `--json` | Machine-readable output for `list`, `show`, `diff`, `history`. |

**Exit codes:** `0` success; `1` refused, invalid or failed (unknown action, missing argument,
unknown slug, bad `overrides.json`, aborted confirmation, a gate refusing the action).

## 6. Forced reads

Some reads are safe but discovery cannot prove it (for example, rows scoped by a global scope in
a package the analyzer does not scan). A **forced read** publishes such an operation on your
written assertion.

**Opt-in.** Forced reads are off by default: set `AI_ASSISTANT_ALLOW_FORCED_READS=true`
(`tools.allow_forced_reads`). While it is off, `ai:review force` refuses, a force already in
`overrides.json` is refused at publish time, and the setting is also a **runtime kill switch**:
forced tools already in the manifest are hidden from the tool list and refused by the gateway
(`unknown_tool`) without republishing.

A force applies only when **every** gate passes (none is configurable):

- the operation is kind `read`, never a write, destructive or unknown operation, and never a
  non-`GET`, closure or package-internal route;
- no discovery conflict (conflicted reads cannot be forced in 1.2), including a conflict raised
  by [runtime corroboration](dynamic.md) (1.3);
- no `cross_owner_unchecked` runtime flag (1.3): when a test observed a non-owner receiving a
  2xx on a read without any authorization check on the model, `ai:review force` and `accept`
  refuse, a forced override is refused at publish time, and a rollback refuses the forced tool
  (`force refused: runtime observation shows a non-owner receiving 2xx without an authorization check (tests/…:41)`);
- it is *not* already `read_ok` (otherwise `redundant_force`, ignored);
- it binds to a live `GET` controller route;
- the override is fresh on both its fingerprint and its **evidence digest** (a digest of the
  kind, conflict flag, read reasons and the authentication/authorization/ownership/read-write
  statements; citations and line numbers excluded, so a changed analyzer wording after an
  upgrade asks for re-review);
- a `reason` of at least 20 characters;
- the manifest is signed (`APP_KEY` set; an unsigned manifest never contains, and the runtime
  ignores, forced tools);
- `tools.allow_forced_reads` is on;
- `tools.exclude` does not match (exclude always wins).

Runtime evidence only narrows this: corroborations never make a forced read stale (the evidence
digest skips dynamic items), but a runtime contradiction changes the digest, so the force goes
stale and is refused. See [Dynamic corroboration](dynamic.md#8-interaction-with-review-and-forced-reads).

The worst outcome is a `GET` read the user could already call over HTTP, still enforced by your
middleware and policies. Forced tools carry a signed `review.forced: true` (a tamperer cannot
remove it), appear as `forced` in `ai:review`, diffs and the `tool_executed` audit record.

## 6a. Write sign-off (1.5)

A `kind = write` operation is published only with a developer sign-off, in addition to the
discovery gates and the runtime switch. The full picture is in [Write operations](writes.md#1-the-three-locks);
this is the review side.

```bash
AI_ASSISTANT_ALLOW_WRITES=true
php artisan ai:review list --status=write
php artisan ai:review enable order.update --reason="Owner-only update; OrderPolicy@update is checked in the controller (OPS-91)."
```

`overrides.json` gets an additive key (the file stays `schema_version: 1`; reads and every existing
override are unchanged). A real file: [`examples/writes/overrides.json`](../examples/writes/overrides.json).

```json
"order.update": {
  "write_signoff": { "reason": "Owner-only update; …", "evidence_digest": "sha256:…" },
  "fingerprint": { "method": "PATCH", "uri": "orders/{order}", "body_params": [ { "name": "note", "type": "string", "required": false } ], "…": "…" },
  "reviewed_by": "jane", "reviewed_at": "2026-12-15T10:00:00Z"
}
```

| Rule | |
| --- | --- |
| `write_signoff.reason` | 20–500 characters, no control characters. A developer assertion: it is never verified. |
| `write_signoff.evidence_digest` | Digest of the write evidence at sign-off time (authorization, ownership, classification, runtime flags; **not** the tests). |
| needs | A `fingerprint`; the fingerprint gains `body_params`, only for writes. |
| cannot combine with | `force_enable`, `enabled: false`. |
| replaces | The **tests box** of the discovery write rule, and nothing else. |

A changed route or a changed evidence digest makes the sign-off **stale**: it is suspended (the
write is not published, finding `stale`) until `ai:review accept`. With `tools.allow_writes` off a
sign-off is skipped with a `write_refused` finding and no write is published; `--strict` fails on
`stale` and `write_refused`. `ai:review rollback` keeps a historical write only if the current
overrides hold a fresh sign-off with the same digest, writes are on and the route still matches;
otherwise it is dropped (and the rollback needs `--allow-drops`). `ai:review move` does not carry a
sign-off.

## 6b. Destructive sign-off (1.7)

A `kind = destructive` operation is published only as a provable soft delete, with a `destructive_signoff` written by
`ai:review enable <slug> --destructive --reason="…"` (it also needs `tools.allow_destructive`). It works like the write sign-off
(an additive key, pinned fingerprint and evidence digest, stale until `ai:review accept`, not carried by `move`), plus the typed
slug, the `suspended` state after a runtime violation, and a digest that covers the `soft_delete` proof. See
[Deleting records](destructive.md#3-enabling-it) and a real file: [`examples/destructive/overrides.json`](../examples/destructive/overrides.json).

## 7. Versions, diff, history, rollback

Each `ai:publish-tools` whose result differs from the current manifest writes a new version
`vNNNNNN-<hash12>.json` (a full signed copy), then atomically replaces `manifest.json`, all
under `review.lock`. An identical publish creates no version, prints `unchanged (vN)` and only
adds a journal line. The first 1.2 publish becomes v1. `review.history_keep` (default 100,
`0` = unlimited) prunes the oldest files, never the current version. `history/` is per
environment and is **not** shared between servers.

`ai:review rollback <N>` restores version N as a **new** version `N+1` with `rolled_back_from: N`.
A signature only proves a manifest was once published, so every restored tool is re-verified
against the **current** state:

- the operation is still in the report, kind `read`, no conflict, `read_ok` (or a forced read
  whose signed evidence digest equals the current one);
- the live route still matches the full signed binding (method, URI, route name, action, guards,
  path and query parameters) and the input schema;
- `tools.exclude`, a current `enabled: false` override and the include / `auto_enable_reads`
  policy still allow it;
- a forced tool is kept only if `overrides.json` still holds a **fresh** `force_enable` for it.

Tools that fail are dropped. Without `--allow-drops` the rollback aborts and lists them. A
missing report, an edited history file or a manifest signed with another `APP_KEY` refuses the
rollback. The next normal publish applies your current overrides again; permanent fixes belong
in `overrides.json`. Replaying an older signed manifest by copying files into `storage/` is a
residual risk that already existed in 1.1 (it needs write access to storage).

## 8. `ai:publish-tools` in 1.2

It compiles the report plus the overrides, prints findings and a diff against the current
manifest (also with `--dry-run`), and writes a version.

| Option | 1.2 behaviour |
| --- | --- |
| `--check` | Exit `1` if the result differs from the manifest on disk, including pending override changes. |
| `--strict` | Exit `1` when a stale, unpinned, orphaned or ineffective override exists (for CI). The manifest is still written unless combined with `--dry-run`/`--check`. |
| `--output=` | A path that is **not** the live manifest is an **export**: not versioned, no history file, but an `export` line is journalled. The live manifest is recognised by resolved directory + file name, so `./`, `../`, relative and symlinked spellings of it are versioned normally. |

Exit codes are unchanged (`0` / `1`).

## 9. PHP API

```php
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Review\ReviewActor;

$review = AiAssistant::review();                    // a fresh ReviewManager per call
$by = ReviewActor::fromUser($request->user());      // verified; also ::cli($label), ::system($label)

$review->items(['stale']);                          // list<ReviewItem>
$review->item('order.show');
$review->enable('order.show', $by);
$review->edit('order.show', ['description' => 'Show one of my orders.', 'parameters' => ['order' => 'Order id']], $by);
$review->forceEnable('report.sales', 'Rows are tenant scoped by …', $by);
$review->accept('order.show', $by);
$review->publish($by, dryRun: false);               // PublishResult: manifest, version, findings, diff
$review->diff(); $review->pendingDiff(); $review->versions(); $review->history('order.show');
$review->rollback(3, $by, allowDrops: false);
```

Also `disable`, `revokeForce`, `reset`, `move`, `pruneOrphaned`, `withReport($path)`. Refusals throw
`Review\Exceptions\ReviewRefused` (the message is safe to show); a bad file throws
`InvalidOverrides`. The mutating methods **write files in your application base path**: they are
meant for development and CI. A host that wires them to its own UI must gate them itself.

## 10. Audit

Every review action and publish is appended to `history/journal.jsonl` (`LOCK_EX`) **before** it
changes anything. Unlike logs and events the journal is not best-effort: an action that cannot
be journalled does not happen. If the manifest write then fails, a `tools_publish_failed` line
compensates. The journal never contains tool arguments or response data.

| Record | Log line / event | Fields |
| --- | --- | --- |
| Review action | `ai_assistant.review_action`, `Audit\Events\ReviewActionRecorded` | `action`, `slug`, `actor`, `actor_source` (`cli`/`host`/`system`), `actor_verified`, `changes` (`field: [old, new]`, strings ≤ 200), `reason`, `note`, `at` |
| Publish / rollback | `ai_assistant.tools_published`, `Audit\Events\ToolsPublished` | `action`, `version`, `parent_version`, `rolled_back_from`, `manifest_hash`, `actor`, `tools`, `added`, `removed`, `changed`, `forced`, `findings`, `overrides_sha256` |
| Tool call | `ai_assistant.tool_executed`, `ToolExecuted` | now also `forced` (bool) |

Log lines follow `audit.enabled` / `audit.channel`; events are always dispatched; logger and
listener failures are swallowed. CLI actors are self-declared (`actor_verified: false`); for
overrides the durable record of *who* is the VCS history of `overrides.json`.

## 11. Manifest fields and compatibility

The manifest stays `schema_version: 1`. 1.2 adds, per tool, a signed `review` block (only when
an override contributed) and, at the top level, **unsigned, informational** `version`,
`parent_version`, `rolled_back_from`, `overrides` (`path` relative to `base_path`, or just the
file name, plus `sha256`) and `review_findings`. A manifest signed by 1.1 still loads and
verifies, and a tool without an override serialises and hashes exactly as in 1.1. Downgrading is
not supported: a 1.1 package reading a 1.2 manifest that contains `review` blocks fails closed
with `ManifestInvalid`; republish with 1.1.

## 12. Which files to commit

- **Commit** `ai-assistant/overrides.json` (reviewed like code).
- The **manifest** is generated and signed with an environment's `APP_KEY`: build it in each
  environment (`ai:publish-tools` in your deploy) rather than committing it.
- **History and the journal** are per environment; keep them in `storage/` (the package adds a
  `.gitignore` there). Back them up if you need the audit trail.

## Limitations

- No HTTP review UI or API yet: review happens from the CLI or the PHP API.
- The fingerprint's authorization-middleware coverage is **name based** (`can:*`, role,
  permission, ability, `verified`, `signed`, …); a custom authorization middleware with another
  name is not detected.
- Developer-defined tools from scratch, schema edits beyond descriptions, forcing conflicted
  reads are not available. Writes are available only through the sign-off above.
- Anti-replay of older signed manifests is not provided; history is not synced between servers.

Next: [Configuration](configuration.md)
