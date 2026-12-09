# Report format

[← Documentation](README.md)

`ai:discover` produces three views of the same result:

| View | File | Audience |
| --- | --- | --- |
| JSON | `discovery.json` | Tools, CI gates, later phases of the package |
| Markdown | `discovery.md` | Humans reviewing operations |
| CLI table | (console) | Quick overview |

All three list operations **exceptions first**: conflicts, then writes/destructive before reads,
then lowest completeness.

## JSON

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
| `package_version` | string | Installed package version, e.g. `v1.0.0` or `dev-main`. |
| `schema_version` | string | Report format version (`1.0`). The major part changes only on a breaking change to this format; new fields bump the minor part. |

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

See [Evidence model](concepts/evidence-model.md) for what each strength means.

#### `completeness`

`boxes` (`entry`, `params`, `authz`, `ownership`, `risk`, `tests` → bool), `filled`, `total`,
`score` (filled / total), `missing[]`.

#### `eligibility`

`read_ok`, `write_ok` (bool) and `read_reasons[]`, `write_reasons[]` explaining the decision.
Eligibility is **advisory** — this release exposes nothing.

### `skipped_routes[]`

`{route, reason}` — e.g. closure routes, or routes whose controller is outside the scan paths.

## Markdown

One section per operation with kind, completeness, eligibility reasons, entry points with
middleware, a parameter table, every evidence item with its citation
(`↳ app/Http/Controllers/OrderController.php::show() L26`) and grouping notes. A summary table
and the skipped routes frame the report. Example: [`examples/legacyshop-discovery.md`](../examples/legacyshop-discovery.md).

## Using the JSON in CI

Fail a pipeline when new conflicts appear:

```bash
php artisan ai:discover --format=json --output=build/discovery
test "$(php -r 'echo json_decode(file_get_contents("build/discovery/discovery.json"))->stats->with_conflict;')" -eq 0
```

Next: [Business operations](concepts/business-operations.md)
