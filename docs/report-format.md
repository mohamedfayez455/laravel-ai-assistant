# Report format

[← Documentation](README.md)

`ai:discover` produces three views of the same result:

| View | File | Audience |
| --- | --- | --- |
| JSON | `discovery.json` | Tools, CI gates, later phases of the package |
| Markdown | `discovery.md` | Humans reviewing operations |
| CLI table | (console) | Quick overview |

Since 1.3 the Markdown report tags runtime evidence with `[runtime]` and adds a runtime section
per operation; the CLI prints one dynamic summary line plus any runtime contradictions and flags.

All three list operations **exceptions first**: conflicts, then writes/destructive before reads,
then lowest completeness.

## JSON

Real reports: [`cleanshop-discovery.json`](../examples/cleanshop-discovery.json) (static) and [`gatewayshop-discovery-dynamic.json`](../examples/gatewayshop-discovery-dynamic.json) (with `source: "dynamic"` evidence, `operations[].dynamic`, `meta.dynamic`). See [`examples/`](../examples/README.md).

```json
{
  "meta": { ... },
  "stats": { ... },
  "operations": [ { ... } ],
  "skipped_routes": [ { ... } ]
}
```

### `meta`

| Field | Type | Description |
| --- | --- | --- |
| `generated_at` | string (ISO 8601) | When the analysis ran. |
| `base_path` | string | Analyzed application root. |
| `total_routes` | int | Routes seen in the route source. |
| `analyzed_operations` | int | Operations produced. |
| `analyzer_count` | int | Analyzers in the pipeline. |
| `llm_used` | bool | Always `false` in this release. |
| `package_version` | string | Installed package version, e.g. `1.3.0` or `dev-main`. |
| `schema_version` | string | Report format version (`1.2`). The major part changes only on a breaking change to this format; new fields bump the minor part. |
| `dynamic` | object | Only when runtime traces were found (1.3). See [`meta.dynamic`](#metadynamic). |

#### `meta.dynamic`

Present only when at least one `trace-*.jsonl` file was found (accepted or rejected). Additive
since schema `1.1`; see [Dynamic corroboration](dynamic.md).

| Field | Type | Description |
| --- | --- | --- |
| `trace_path` | string | Directory the traces were read from. |
| `files` / `accepted_files` | int | Trace files found / accepted. |
| `rejected_files[]` | array | `{file, reason}` for every rejected file (wrong version, refused recording, caps, symlink, ...). |
| `trace_files[]` | array | `{file, sha256}` for every accepted file: the provenance of the runtime evidence. |
| `records` / `observations` | int | Request records read / observations kept after deduplication and caps. |
| `matched` / `stale` / `unmatched` | int | Observations matched to an operation and current / ignored because the code changed / matching no operation. |
| `route_source_middleware_checked` | bool | `false` when the middleware list could not be compared (`--source=static`). |
| `traces_sha256` | string | sha256 over the sorted `(name, sha256)` list of accepted files. |

### `stats`

| Field | Type | Description |
| --- | --- | --- |
| `operations` | int | Number of operations. |
| `skipped_routes` | int | Routes that could not be analyzed. |
| `by_kind` | object | Count per kind: `read`, `write`, `destructive`, `unknown`. |
| `with_conflict` | int | Operations with at least one `conflict` evidence item. |
| `read_eligible` | int | Operations that would qualify as a safe read tool. |
| `write_eligible` | int | Operations that would qualify as a write tool (advisory). |
| `needs_review` | int | `operations − read_eligible`. |
| `avg_completeness` | float | Mean completeness score (0–1). |
| `dynamic_observed` | int | Operations with current runtime observations (status `observed`, `corroborated` or `contradicted`). Only when `meta.dynamic` is present. |
| `dynamic_corroborated` | int | Operations with status `corroborated`. Only when `meta.dynamic` is present. |
| `dynamic_contradicted` | int | Operations with status `contradicted`. Only when `meta.dynamic` is present. |

### `operations[]`

| Field | Type | Description |
| --- | --- | --- |
| `slug` | string | Unique, stable id, e.g. `order.cancel`, `admin.home.list`. See [Business operations](concepts/business-operations.md#slugs). |
| `title` | string | Human title derived from the slug. |
| `description` | string | Deterministic one-liner (not written by an LLM; advisory only). |
| `kind` | string | `read`, `write`, `destructive` or `unknown`. |
| `entry_points[]` | array | The routes that reach this operation (see below). |
| `parameters[]` | array | Inputs (see below). |
| `evidence[]` | array | Cited statements (see below). |
| `completeness` | object | 6-box checklist (see below). |
| `eligibility` | object | Read/write candidacy with reasons (see below). |
| `grouping_notes[]` | string[] | Why routes were merged, kept separate, or why a slug was qualified. |
| `has_conflict` | bool | Shortcut: any `conflict` evidence present. |
| `dynamic` | object | Runtime summary (1.3). Only when `meta.dynamic` is present (see below). |
| `soft_delete` | object | The soft-delete proof (1.7, schema `1.2`). **Only** on `kind = destructive` operations (see below). |

#### `operations[].soft_delete`

Since 1.7 (`meta.schema_version` `1.2`, an additive change) every `kind = destructive` operation has this block; other kinds
never do. It is the evidence behind [Deleting records](destructive.md#1-what-qualifies-how-discovery-proves-a-soft-delete) and never
changes `eligibility`, `completeness` or `has_conflict` (except a runtime contradiction, below).

```json
"soft_delete": {
  "verdict": "soft",
  "model": "Fixtures\\GatewayShop\\Models\\Address",
  "param": "address", "placeholder": "address",
  "trait_chain": ["Fixtures\\GatewayShop\\Models\\Address", "Fixtures\\GatewayShop\\Models\\Concerns\\Archivable", "Illuminate\\Database\\Eloquent\\SoftDeletes"],
  "unverified": [], "cascades": [], "binding_notes": [], "reasons": [],
  "site": { "file": "app/Http/Controllers/ShopDestructiveController.php", "line": 31 },
  "contradicted_by": []
}
```

| Field | Description |
| --- | --- |
| `verdict` | `soft`, `hard`, `bulk`, `unknown` or `contradicted`. Only `soft` can be published. |
| `model`, `param`, `placeholder` | The proven model class, the action's PHP parameter, and the route placeholder that binds it (they differ for `$userAddress` / `{user_address}`). `null` when the proof stopped before them. |
| `trait_chain` | The path from the model to `Illuminate\Database\Eloquent\SoftDeletes` (parents, custom traits). |
| `unverified` | Parents or traits outside the indexed code that the walk could not read (the verdict can still be `soft`; the runtime probe settles it). |
| `cascades` | Deletes found in `deleting`/`deleted` hooks that are proven soft (notes shown at sign-off). |
| `binding_notes` | Custom `resolveRouteBinding()`, `{p:field}` bindings, several bound parameters. |
| `reasons` | Why the verdict is not `soft` (exact texts in [Deleting records](destructive.md#1-what-qualifies-how-discovery-proves-a-soft-delete)). |
| `site` | `file` (relative) and `line` of the delete call, when there is one. |
| `contradicted_by` | `test/file.php:line` citations of runtime traces that observed a SQL `DELETE` for the route; non-empty turns a `soft` verdict into `contradicted` and adds a runtime conflict. |

A 1.6 reader ignores the block; a 1.6 report has none, and the destructive gate refuses it until you run `ai:discover` again.

#### `entry_points[]`

`type` (`route`), `http_methods[]`, `uri`, `name`, `controller_class`, `controller_method`,
`is_closure`, `middleware[]`.

#### `parameters[]`

| Field | Description |
| --- | --- |
| `name` | Parameter name. |
| `type` | Inferred type (`integer`, `string`, …) or `null`. |
| `required` | From validation rules, route segment optionality, or signature defaults. |
| `source` | `route`, `form_request` or `signature`. |
| `is_identity` | `true` for caller-identity fields (`user_id`, `tenant_id`, …) — these must be injected server-side, never trusted from input. |
| `citations[]` | Where the parameter was found. |

#### `evidence[]`

| Field | Description |
| --- | --- |
| `category` | `entry_point`, `parameter`, `authentication`, `authorization`, `ownership`, `read_write`, `side_effect`, `relation`, `test`, `grouping`. |
| `strength` | `verified_fact`, `strong_inference`, `weak_inference`, `unknown`, `conflict`. |
| `statement` | What was found, in plain language. |
| `citations[]` | `{file, class, method, line_start, line_end}`. Every non-`unknown` item has at least one. |
| `source` | Only `"dynamic"`, only on evidence observed at runtime (1.3); it cites the test that made the request. Absent on static evidence, which serializes exactly as in 1.2. Dynamic evidence never satisfies an eligibility gate. |

See [Evidence model](concepts/evidence-model.md) for what each strength means.

#### `completeness`

`boxes` (`entry`, `params`, `authz`, `ownership`, `risk`, `tests` → bool), `filled`, `total`,
`score` (filled / total), `missing[]`.

#### `eligibility`

`read_ok`, `write_ok` (bool) and `read_reasons[]`, `write_reasons[]` explaining the decision.
Eligibility is **advisory** — this release exposes nothing.

#### `dynamic`

| Field | Description |
| --- | --- |
| `status` | `contradicted` (a runtime contradiction), `corroborated` (rules K2-K4), `observed` (exercised only) or `not_observed`. |
| `observations`, `stale_observations`, `clean_observations` | Current, ignored-as-stale, and clean (no altered middleware) observation counts. |
| `tests[]` | `Class::method` of the tests that reached the route (at most 20). |
| `statuses` | HTTP status code => count (`none` when the request did not complete normally). |
| `actors` | `{authenticated, guest}` counts. |
| `gates[]` | `{ability, policy, allowed, denied}`. |
| `queries` | `{select, insert, update, delete, other, tables[]}` (counts and table names only). |
| `side_effects` | `{events[], jobs[], mail[], notifications[]}` class names. |
| `fakes[]` | Framework fakes that were active (`MailFake`, `EventFake`, ...). |
| `flags[]` | `cross_owner_unchecked` when a non-owner received a 2xx without an authorization check and there was no static ownership claim to contradict. Refuses forced reads. |
| `flag_sources` | Flag => `tests/file.php:line` of the observation that raised it. Only when a flag is set. |
| `corroborated_by[]`, `contradicted_by[]` | Rule ids (`K1`-`K6`, `C1`, `C2`). |

The rules are described in [Dynamic corroboration](dynamic.md#5-rules).

### `skipped_routes[]`

`{route, reason}` — e.g. closure routes, or routes whose controller is outside the scan paths.

## Markdown

One section per operation with kind, completeness, eligibility reasons, entry points with
middleware, a parameter table, every evidence item with its citation
(`↳ app/Http/Controllers/OrderController.php::show() L26`) and grouping notes. A summary table
and the skipped routes frame the report. Examples: [`examples/legacyshop-discovery.md`](../examples/legacyshop-discovery.md) (messy app, conflicts first) and, with `[runtime]` evidence and contradictions, [`examples/gatewayshop-discovery-dynamic.md`](../examples/gatewayshop-discovery-dynamic.md).

## Using the JSON in CI

Fail a pipeline when new conflicts appear:

```bash
php artisan ai:discover --format=json --output=build/discovery
test "$(php -r 'echo json_decode(file_get_contents("build/discovery/discovery.json"))->stats->with_conflict;')" -eq 0
```

Next: [Business operations](concepts/business-operations.md)
