# Getting started

[← Documentation](README.md)

## Requirements

- PHP **8.0 – 8.5** with `ext-tokenizer`, `ext-json` and `ext-mbstring`
- Laravel **8 – 13**

See [Compatibility](compatibility.md) for the exact tested matrix.

## Install

The package is a development tool — it analyzes code, it does not run in production requests —
so install it as a dev dependency:

```bash
composer require --dev mohamedfayez/laravel-ai-assistant
```

The service provider is auto-discovered. Optionally publish the config:

```bash
php artisan vendor:publish --tag=ai-assistant-config
```

## Run your first discovery

```bash
php artisan ai:discover
```

You will see a summary and a table, ordered **exceptions first** (conflicts and the least
understood operations at the top):

```
Analyzing: /var/www/app  (laravel-ai-assistant 1.4.0, routes: runtime)
  Indexed 1530 class(es) from app

  Operations: 518  (write=204 read=238 destructive=76)
  Conflicts: 3   Read-eligible: 0   Needs review: 518
  Avg completeness: 0.59   Skipped routes: 19

+---------------------------+-------+--------------+---------+----------+
| Operation                 | Kind  | Completeness | Read-ok | Conflict |
+---------------------------+-------+--------------+---------+----------+
| cart.get_cart_changes     | write | 0.5          | no      | yes      |
| admin.home.list           | read  | 0.5          | no      | yes      |
...
  JSON report: storage/ai-assistant/reports/discovery.json
  Markdown report: storage/ai-assistant/reports/discovery.md
```

## Read the result

Open `storage/ai-assistant/reports/discovery.md`. For each operation you get:

- **Entry points** — the routes that reach it (several routes can be one operation).
- **Parameters** — from route segments, FormRequest rules and method signatures.
- **Evidence** — each item tagged with a strength and a `file::method() L<line>` citation.
- **Completeness** — a 6-box checklist (entry, params, authz, ownership, risk, tests).
- **Eligibility** — whether it *would* be a safe read/write tool candidate, and why not.

Start with operations marked `⚠️ CONFLICT` or with an `Unknown` ownership item — those are the
decisions that need a human. Everything else is supporting evidence.

Sample reports: [`examples/cleanshop-discovery.md`](../examples/cleanshop-discovery.md) (clean) and [`examples/legacyshop-discovery.md`](../examples/legacyshop-discovery.md) (messy).

Next: [the command reference](command.md) · [what the evidence levels mean](concepts/evidence-model.md)

## Optional: add runtime evidence (1.3)

If your app has tests, let them tell the engine what the routes really do. Record traces while
the suite runs, then discover again:

```bash
AI_ASSISTANT_RECORD_TRACES=1 php artisan test
php artisan ai:discover
```

Tested operations gain `[runtime]` evidence, and a `GET` that wrote or a non-owner who got a 200
becomes a conflict. Traces never make an operation eligible. Skip this step and nothing changes
(`php artisan ai:traces status` shows what was recorded). See [Dynamic corroboration](dynamic.md);
a finished sample is [`examples/gatewayshop-discovery-dynamic.md`](../examples/gatewayshop-discovery-dynamic.md).

## Optional: answer from your documents (1.4)

If you want the chat to answer "how do I…?" questions from your own docs, write Markdown files in
`docs/knowledge`, then:

```bash
AI_ASSISTANT_KNOWLEDGE=1          # in .env; off by default
php artisan ai:knowledge index
php artisan ai:knowledge search "refund policy" --user=1
```

The chat then offers a `search_knowledge` tool and cites excerpts. Document excerpts are sent to
Anthropic like tool data once an API key is set, so read [Knowledge base](knowledge.md) first
(tenants, audiences, what is refused). Samples: [`examples/knowledge/`](../examples/knowledge).

## Optional: let the assistant propose changes (1.5)

If you want the chat to *propose* a change the user then confirms (never to make one on its own),
sign off the write operation you reviewed and publish it:

```bash
AI_ASSISTANT_ALLOW_WRITES=true                   # in .env; off by default
php artisan ai:review list --status=write
php artisan ai:review enable order.update --reason="Owner-only; OrderPolicy@update is checked."
php artisan ai:publish-tools
```

Your UI then shows each pending change and posts the user's confirmation to a package route, which
runs your own route once. Read [Write operations](writes.md) first (the three locks, the CSRF
requirement, storage). Samples: [`examples/writes/`](../examples/writes).

## Optional: let the assistant propose deleting a record (1.7)

A `DELETE` route that provably *soft-deletes* one record (`SoftDeletes` on the route-bound model, a plain
`$address->delete()`) can also be offered, after your explicit sign-off, a Gate ability you define and a fresh password
confirmation from the user. It is off by default; most `destroy` actions will not qualify, and `ai:review list
--status=destructive` says why:

```bash
AI_ASSISTANT_ALLOW_WRITES=true AI_ASSISTANT_ALLOW_DESTRUCTIVE=true       # in .env
php artisan ai:review enable address.delete --destructive --reason="Users may archive their own addresses (OPS-120)."
```

Read [Deleting records](destructive.md) first. Samples: [`examples/destructive/`](../examples/destructive).

## Guardrails come with the chat (1.6)

Once the chat runs, it runs under [guardrails](guardrails.md): a daily budget of **200 000 tokens per user**,
60 tool calls per user per minute and loop guards, all on by default. The counters live in your Laravel cache,
so use a real shared store (`redis`, `memcached`, `database`, `file` on one server); with the `null` or `array`
store chat answers HTTP 503 until you do, or set `AI_ASSISTANT_GUARDRAILS=false`. See what a user has used with
`php artisan ai:usage --user=ID`. Samples: [`examples/guardrails/`](../examples/guardrails).

## Beyond discovery

Publish the safe reads as tools and run them as the current user ([Running reads & chat](execution.md)),
review or rename what is published ([Review API](review.md)), and, once you trust it, let the user confirm
signed-off writes ([Write operations](writes.md)) and soft deletes ([Deleting records](destructive.md)), all under [guardrails](guardrails.md). Real output of every step is in
[`examples/`](../examples/README.md).

## Run it again

The second run on unchanged code is instant: results are cached by a fingerprint of your
files. Any code change invalidates the cache. Use `--fresh` to force a full re-analysis.
