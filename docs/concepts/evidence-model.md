# Evidence model

[← Documentation](../README.md)

Every statement the engine makes about an operation is an **evidence item** with a category,
a strength and citations. The engine prefers to say "unknown" over guessing.

## Strengths

Strengths are categorical and derived from what the analyzers actually observed — they are
**not** confidence percentages.

| Strength | Meaning | Example |
| --- | --- | --- |
| `verified_fact` | Present deterministically in the code | Route `GET orders/{order}` handled by `OrderController@show`; `authorize('view')` on line 26 |
| `strong_inference` | Independent deterministic signals agree | Query constrained by `where('user_id', auth()->id())` |
| `weak_inference` | A single soft signal | Method operates on `auth()->user()` but no owner-scoping query |
| `unknown` | Nothing found — stated, not guessed | "No ownership scoping detected" |
| `conflict` | Sources disagree | `GET` route that writes; merged routes with different auth |

## Citations

Every evidence item other than `unknown` must carry at least one citation — this is enforced
in code, not by convention:

```
app/Http/Controllers/OrderController.php::show() L26
```

In-code evidence (ownership, authorization, writes, delegation) points to the exact file and
line. Route- and middleware-level evidence points to the route table.

## Completeness

A concrete 6-box checklist. Each box is ticked only by evidence:

| Box | Ticked when |
| --- | --- |
| `entry` | An entry point was resolved |
| `params` | At least one parameter was found (an operation with no inputs at all leaves this box unticked) |
| `authz` | Strong/verified authentication or authorization evidence exists |
| `ownership` | **Strong/verified** ownership scoping exists (weak signals do not count) |
| `risk` | The kind is not `unknown` |
| `tests` | An existing test references the operation |

`score` = ticked boxes ÷ 6.

## Eligibility

Whether the operation *would* be a safe candidate for a future AI tool. Advisory only — this
release exposes nothing.

**Read-eligible** requires all of:

- kind is `read`
- strong/verified ownership evidence **and no** unknown/conflict ownership evidence
- no conflicts

**Write-eligible** requires all of:

- kind is `write` or `destructive`
- strong/verified ownership evidence and no unknown/conflict ownership evidence
- strong/verified **in-code** authorization and no unknown/conflict authorization evidence
- **strong** test evidence: a test that calls the route, its URI or its action (a bare class
  reference is not enough)
- no conflicts

The "no unknown/conflict" clauses matter when operations are merged: a safe handler cannot hide
an unsafe one in the same operation.

Each failed condition is listed in `read_reasons` / `write_reasons`.

Next: [Security model](security-model.md)
