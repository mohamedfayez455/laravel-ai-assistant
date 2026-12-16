# Releasing & versioning

[← Documentation](README.md)

## Version policy

The package follows [Semantic Versioning](https://semver.org/). Versions come from **git tags**
— there is no `version` field in `composer.json`; Packagist reads the tags. The installed
version is reported at runtime (`meta.package_version`) from Composer's metadata, so there is
no hand-maintained constant to forget.

Since `1.0.0` the **discovery contract is stable**: the `ai:discover` command, its
options and exit codes, and the JSON report format (`meta.schema_version`). Breaking any of
them requires a major version.

Since `1.2.0` the stable contract also covers the **review API**: the `overrides.json` format
(`schema_version: 1`; new optional keys are additive, anything else needs a major), the
`ai:review` command (actions, options, exit codes `0`/`1`), the `ai:publish-tools` options
(including `--strict`) with their exit codes, the tool manifest format (`schema_version: 1`;
1.1 manifests keep verifying) and the `AiAssistant::review()` / `ReviewManager` methods.

Since `1.3.0` the report additions for dynamic corroboration (`meta.schema_version` `1.1`,
`evidence[].source`, `operations[].dynamic`, `meta.dynamic`, `stats.dynamic_*`), the
`ai:discover --traces` / `--no-traces` options, the `ai:traces` command and the `dynamic.*`
config keys are additive and part of the stable contract. The **trace file format is internal**:
it is versioned by its own `schema_version` and may change in a minor release (old files are then
rejected with "re-record with this package version"). See [Dynamic corroboration](dynamic.md).

Since `1.4.0` the stable contract also covers the **knowledge base**: the `ai:knowledge` command
(actions, options, exit codes `0`/`1`), the `knowledge.*` config keys and their meaning, the front
matter keys and audience tokens, the `tenants/<key>/` layout, `Contracts\Runtime\TenantResolver`,
the public methods of `KnowledgeManager` reached through `AiAssistant::knowledge()` (`search`,
`index`, `status`, `clear`, `availableFor`), the built-in `search_knowledge` tool name, and
`ChatResult::$sources` with the HTTP `sources` key (present only when non-empty; additive).
Two parts are **not** stable: the **index file format** and `catalog.json` are internal, versioned
by `schema_version`, and may change in a minor release (old partitions then report `stale`: run
`ai:knowledge index`); `Contracts\Knowledge\EmbeddingProvider` and `Contracts\Vector\VectorStore`
(with `Testing\InMemoryVectorStore` and `Testing\FakeEmbeddingProvider`) are **experimental** and may
change in any release. `searchAsOperator()` and `searchFor()` are package-internal. Tightening what
is indexed (the ingest rules) is a security fix, not a breaking change. See [Knowledge base](knowledge.md).

Since `1.5.0` the stable contract also covers **write operations**: the confirmation HTTP API (the
three routes and their names, `X-Requested-With`, the public confirmation shape, the status codes
and `status` strings, `performed`, `replayed`), the PHP API (`AiAssistant::confirmations()` with
`propose`, `find`, `pending`, `confirm`, `cancel`, `ConfirmationOutcome` and
`Confirmation\Exceptions\ConfirmationRefused`), the config keys `tools.allow_writes`,
`tools.write_report_max_age_hours` and `confirmations.*` (including `i_understand_csrf_risk`), the
additive manifest fields for writes (`kind`, `confirm`, `binding.body_params`,
`review.write_signoff`; `schema_version` stays `1`), the additive `write_signoff` key of
`overrides.json`, `ai:review enable --reason` for writes and `--status=write`,
`ChatResult::$pendingConfirmations` with the HTTP `pending_confirmations` key (present only when
non-empty; additive), and the `Audit\Events\Write*` events with their payload-free
`ConfirmationView`. **Not stable:** the **confirmation record format** in the cache (`v: 1`,
encrypted, may change in a minor release; pending confirmations then report `not_found`), the
audit log line fields beyond those documented, and the `@internal` `ExecutionGateway::executeWrite()`,
`HttpDispatchStrategy::executeWrite()` and `ClaimedWrite`. Making a write check stricter is a
security fix, not a breaking change. See [Write operations](writes.md).

Since `1.6.0` the stable contract also covers **guardrails**: the config keys `guardrails.*`, `budgets.*`
and `tools.ranking.*` with their meaning and the env names `AI_ASSISTANT_GUARDRAILS`,
`AI_ASSISTANT_GUARDRAIL_STORE`, `AI_ASSISTANT_GUARDRAILS_ON_STORE_FAILURE`, `AI_ASSISTANT_BUDGET_USER_DAILY`,
`AI_ASSISTANT_BUDGET_TENANT_DAILY`, `AI_ASSISTANT_BUDGET_GLOBAL_DAILY` and `AI_ASSISTANT_TOOL_CALLS_PER_MINUTE`
(including the raw-env parsing rules: only an explicit `0` switches a limit off); the `ai:usage` command (actions
`status`/`reset`, options, `--json`, exit codes `0`/`1`); `AiAssistant::usage()` with `UsageManager`, `UsageReport`
and `ScopeUsage::toArray()`; `ChatResult::$guardrail` with the HTTP `guardrail` key (present only when a guardrail
stopped the chat; additive); the stop reasons `budget_exceeded`, `rate_limited`, `loop_detected`,
`guardrails_unavailable` and `tenant_unresolved`; the tool error statuses `budget_exceeded`, `repeated_call`,
`tool_failing` and `tool_rate_limited`; the chat endpoint's HTTP **429** (with `Retry-After` and
`{message, status, scope, retry_after}`) and **503** (`{message, status}`) answers; and the `UsageRecorded`,
`GuardrailTripped` and `UsageReset` events with their documented fields and log lines. **Not stable:** the
**cache key layout and counter format** (a minor release may change them; counters then restart for the day), the
input-estimate formula, the exact ranking scores (the ranking *rules* are stable; tuning scores is not a breaking
change), and the `ai_assistant.guardrails:` operator log wording. Making a guardrail stricter is a security fix, not
a breaking change. See [Guardrails](guardrails.md).

Since `1.7.0` the stable contract also covers **deleting records**: the config keys `tools.allow_destructive`,
`destructive.*` and `tools.ranking.intent_terms` with their meaning and the env names `AI_ASSISTANT_ALLOW_DESTRUCTIVE`,
`AI_ASSISTANT_DESTRUCTIVE_ABILITY` and `AI_ASSISTANT_DESTRUCTIVE_PASSWORD_TIMEOUT`; the additive manifest fields of a
destructive tool (`kind: "destructive"`, `binding.soft_delete`, `review.destructive_signoff`; `schema_version` stays `1`);
the additive `destructive_signoff` key of `overrides.json`; `ai:review enable --destructive` and `--status=destructive` (and
the `suspended` state); the discovery report's `meta.schema_version` **`1.2`** with the `operations[].soft_delete` block;
the confirmation statuses `destructive_disabled`, `destructive_forbidden`, `password_confirmation_unavailable`,
`password_confirmation_required` (HTTP 423 with `confirmation_id`, `password_timeout`, `password_confirm_url`) and
`too_many_destructive`; the destructive keys of the public confirmation shape (`kind`, `requires_password_confirmation`,
`password_confirmed`, `target`) and the `target` field; `Contracts\Runtime\PasswordConfirmationResolver`,
`Contracts\Runtime\DestructiveTargetLabeler` and `Confirmation\DestructiveIntent`; and the `destructive_blocked` log line and
`Audit\Events\DestructiveBlocked` event. **Not stable:** the destructive **confirmation record format** (`v: 2`, encrypted;
pending confirmations then report `not_found`), the suspension cache key, the `DeleteSentinel` and `DestructiveTargetLoader`
internals, the exact delete-intent word list (the rule is stable) and the audit log fields beyond those documented. Making a
destructive check stricter (a verdict that was `soft` becoming `unknown`) is a security fix, not a breaking change. See
[Deleting records](destructive.md).

| Change | Bump | Example |
| --- | --- | --- |
| Bug fix, no behaviour change for users | patch | `1.0.0 → 1.0.1` |
| New feature, new option, new analyzer, new report field, wider compatibility | minor | `1.0.1 → 1.1.0` |
| Breaking change to the command, config keys or report format | major | `1.x → 2.0.0` |

Evidence becoming **stricter** (an operation no longer credited with ownership it never had) is a
security fix, not a breaking change — it ships in a patch or minor and is called out under
**Security** in the changelog.

## Every change ships with

- [ ] Code + tests (suite green, `composer lint` clean)
- [ ] `README.md` updated if the overview, install or quick start changed
- [ ] The relevant `docs/` pages updated (options, config, report fields, limitations,
      compatibility)
- [ ] A `CHANGELOG.md` entry under `[Unreleased]`
- [ ] An ADR in `docs/adr/` for any significant design decision

## Release checklist

1. Move `[Unreleased]` entries in `CHANGELOG.md` under a new `## [x.y.z] - YYYY-MM-DD` heading
   and update the comparison links at the bottom.
2. Update the test count / compatibility tables in `README.md` and
   [docs/compatibility.md](compatibility.md) if they changed.
3. Commit: `chore(release): vx.y.z`.
4. Tag and push:

   ```bash
   git tag vx.y.z && git push origin main vx.y.z
   ```

5. Packagist picks the tag up automatically (the repository hook is enabled). Check that the new
   version appears on the package page.
6. Check the GitHub Actions run for the tagged commit is green.

Next: [Roadmap](roadmap.md)
