# Knowledge base (1.4)

[← Documentation](README.md)

Since 1.4 the assistant can answer questions that live in **documents** ("what is the refund
policy?", "how do I add a team member?"), not only in the user's own data. You write Markdown or
text files, `ai:knowledge index` turns them into signed keyword indexes, and the chat gets one
extra read-only tool, `search_knowledge`, that returns short cited excerpts. Design and threat
model: [ADR 0012](adr/0012-knowledge-base.md).

What it is, and is not:

- **Keyword search (BM25)** over host-written `.md`, `.markdown` and `.txt` files, in **English and
  Arabic** (Arabic diacritics, tatweel, alef/ya/ta-marbuta variants and the definite article are
  normalised). Pure PHP, no embeddings, no database, no new Composer package; it needs
  `ext-mbstring`.
- It misses paraphrases ("cancel" vs "terminate"). Use `tags` as a manual synonym aid.
- **Off by default**, and **nothing is sent anywhere new**. Excerpts reach Anthropic only through the
  existing, redacted chat path, and only when `ANTHROPIC_API_KEY` is set *and*
  `knowledge.enabled` is true ([Running reads & chat](execution.md)). Indexing and the
  `ai:knowledge` command never contact any service.

> ⚠️ **Everything in your knowledge folders may be sent to Anthropic in excerpts** once knowledge
> is enabled and an API key is set, to any user who can retrieve it. Personal data in documents is
> not detected. Credential-shaped text is refused at index time (see
> [safety at ingest](#5-safety-at-ingest)), but do not put anything in these folders that the
> audience should not see.

## 1. Quick start

```bash
# 1. put documents in docs/knowledge (the default source)
mkdir -p docs/knowledge && $EDITOR docs/knowledge/refunds.md

# 2. enable it
echo 'AI_ASSISTANT_KNOWLEDGE=1' >> .env

# 3. index (also run it on every deploy, like ai:publish-tools)
php artisan ai:knowledge index

# 4. look at it
php artisan ai:knowledge status
php artisan ai:knowledge search "refund timelines" --user=1
```

Then use the chat as before ([Running reads & chat](execution.md#3-chat)): when the index exists for
the user's tenant, the model gets the `search_knowledge` tool and cites excerpts as `[K1]`.
A docs-only assistant still needs a valid published manifest (it can be empty: `tools.exclude =
['*']`, then `ai:publish-tools`).

Indexing works while `knowledge.enabled` is false, so an index can be prepared before the switch.
A sample (three documents, one Arabic, one tenant-scoped) is in
[`examples/knowledge/`](../examples/knowledge), with real search and chat output in
[`examples/knowledge-search.json`](../examples/knowledge-search.json).

## 2. Documents and front matter

Only files under `knowledge.paths` with an extension in `knowledge.extensions` (`md`, `markdown`,
`txt` are the only accepted values) are indexed. Discovery output and tool descriptions are **not**
indexed.

```markdown
---
title: Refund policy
audience: users
tags: [billing, "money back"]
---
# Refund policy

## Timelines
Refunds are issued within 14 days of the request.
```

Front matter is optional, at the start of the file (a BOM and blank lines before the first `---` are
tolerated), between `---` and the next `---` (or `...`), at most 64 lines / 8 KiB. It is a
**restricted YAML subset**: `key: value`, `key: [a, "b c"]`, `key:` followed by `  - item` lines,
`#` comments and quoted or bare scalars. Anchors, multi-line scalars, nested maps and type tags make
the document `invalid_front_matter` (skipped).

| Key | Meaning | Default |
| --- | --- | --- |
| `title` | Citation title (≤ 200 characters) | first `# ` heading, else the file name |
| `audience` | One token or a list; OR semantics: `public`, `users`, `guard:<name>`, `ability:<name>` ([section 4](#4-audiences-and-gate-abilities)) | `knowledge.default_audience` (`['users']`) |
| `tenant` | Tenant key ([section 3](#3-tenants)) | from the path |
| `tags` | Up to 20 words or phrases, indexed as extra words of every chunk | none |
| `status` | `published` or `draft` (a draft is skipped) | `published` |

Other keys are ignored, so you can keep your own metadata, with two **fail-closed** exceptions,
because ignoring them would give the document the default audience and drop its tenant narrowing:

- a key that equals `title`, `audience`, `tenant`, `status` or `tags` case-insensitively but is not
  spelled exactly so (`Audience:`, `TENANT:`) skips the document (`invalid_front_matter`);
- a `key: value` block that ends in `---`, contains one of those keys and is not recognised as
  front matter (for example it follows an HTML comment) skips the document instead of becoming
  body text. Ordinary prose followed by `---` is not affected.

An unknown audience token skips the document (`unknown_audience`); it is never widened to a default.

Documents are split into chunks by Markdown headings (not inside fenced code; setext headings are not
recognised), each carrying its heading path (`Title › Section`). Sections longer than
`knowledge.chunk_chars` (1500) are split on paragraphs, then sentences. A `.txt` file is one section.

## 3. Tenants

The model never chooses a tenant. A user's tenant comes from a `TenantResolver` that **you** control,
and every search opens exactly two files: the shared partition and that tenant's partition.

```
docs/knowledge/                   <- a configured source
├── getting-started.md            -> shared partition (everyone)
├── billing/refunds.md            -> shared partition
└── tenants/                      <- reserved name, always tenant-scoped
    ├── acme/pricing.md           -> partition of tenant "acme"
    └── globex/pricing.md         -> partition of tenant "globex"
```

| Location | Front matter `tenant` | Result |
| --- | --- | --- |
| outside `tenants/` | none | shared |
| outside `tenants/` | `acme` | tenant `acme` (narrowing is allowed) |
| `tenants/acme/…` | none or `acme` | tenant `acme` |
| `tenants/acme/…` | `globex` | skipped: `tenant_conflict` |
| `tenants/<invalid key>/…` | any | skipped: `invalid_tenant` |
| `Tenants/…`, `TENANTS/…` at the source root | any | skipped: `invalid_tenant` |

The directory name `tenants` is **reserved, not configurable**, and matched case-insensitively so a
mis-cased `Tenants/acme/x.md` can never silently become a shared document. The tenant directory is
not part of a citation (`source` is relative to the partition root).

A tenant key matches `^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$`, contains no `..` and is **case-sensitive**.
Write integer ids as strings (`42`). **The string your resolver returns must be exactly the folder
name under `tenants/` (or the front matter `tenant:`).**

### The `TenantResolver` contract

```php
namespace MohamedFayez\AiAssistant\Contracts\Runtime;

interface TenantResolver
{
    public function resolve(AuthContext $ctx): ?string;   // a tenant key, or null for "no tenant"
}
```

It is trusted host code: derive the key from the authenticated user or the request, never from
model or client input. The default (`DefaultTenantResolver`) returns `$ctx->tenantId()` as a string,
which is `null` for the live request context, so an unconfigured app is **single-tenant**: only the
shared partition is searched. Bind your own in a service provider; the host binding wins.

Tenant column (`users.company_id`):

```php
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;

$this->app->bind(TenantResolver::class, fn () => new class implements TenantResolver {
    public function resolve(AuthContext $ctx): ?string
    {
        $id = $ctx->user()->company_id ?? null;

        return $id === null ? null : (string) $id;     // folder: docs/knowledge/tenants/42/
    }
});
```

DB-per-tenant or domain tenancy (for example `stancl/tenancy`, where the middleware has already
identified the tenant of the request):

```php
$this->app->bind(TenantResolver::class, fn () => new class implements TenantResolver {
    public function resolve(AuthContext $ctx): ?string
    {
        return tenant() ? (string) tenant()->getTenantKey() : null;
    }
});
```

Outcomes:

| Resolver result | Search |
| --- | --- |
| a valid key `K` | partition `K` plus the shared partition (unless `knowledge.include_shared` is false) |
| `null` | shared partition only |
| `null` with `knowledge.require_tenant = true` | refused: `tenant_unresolved` |
| an invalid key, or an exception | refused: `tenant_unresolved` (fail closed) |

When the tenant is unresolved the tool is not even advertised in chat. Set `require_tenant` for
multi-tenant apps so a user with no tenant never falls back to shared-only answers silently.

Isolation is structural: there is no all-tenant index and no tenant filter over mixed data. The
partition file name is a hash of the key, and the signed header must name the same key (a copied or
renamed file is refused as tampered). A stale or tampered tenant file makes the search fail; it
never degrades to shared-only answers.

## 4. Audiences and Gate abilities

`audience` decides who inside a partition may retrieve a document (OR of tokens):

| Token | Visible when |
| --- | --- |
| `public` (aliases `guest`, `all`) | always |
| `users` (aliases `user`, `authenticated`) | the context has a user (always true in chat) |
| `guard:<name>` | the context's guard equals `<name>`. A context with **no guard name never matches**: there is no fallback to the default guard (the live request context carries its guard) |
| `ability:<name>` | `Gate::forUser($user)->allows('<name>')`, no arguments |

Express roles as abilities: `Gate::define('staff', fn ($u) => $u->is_admin)` and
`audience: ability:staff`. Gate `before` callbacks (super-admin rules, permission packages) apply as
everywhere else in the host. An undefined ability is denied; an exception in a Gate callback is
treated as denied. Each ability is evaluated at most once per search, and a partition may reference
at most 32 distinct abilities (`too_many_abilities`). Gate callbacks should be read-only; they run
only for the current user.

Documents a user cannot see have **no influence** on what that user gets back, not even through
ranking statistics (see [search behaviour](#7-search-behaviour)).

## 5. Safety at ingest

`ai:knowledge index` is conservative. A document that fails any rule is **skipped with a reason**
(listed in the command output and `status`); no skip is fatal (`--strict` makes one exit 1).

| Rule | Skip reason |
| --- | --- |
| Symlinks (file or directory) are never followed | `symlink` |
| Hidden files and directories (leading `.`) | `hidden` |
| Depth over 10; real path outside the source | `too_deep`, `outside_source` |
| Larger than `knowledge.max_file_bytes` (checked before reading) | `too_large` |
| NUL bytes; not valid UTF-8 | `binary`, `not_utf8` |
| Front matter problems; unknown audience; tenant mismatch or bad key | `invalid_front_matter`, `unknown_audience`, `tenant_conflict`, `invalid_tenant` |
| `status: draft`; nothing left after sanitising | `draft`, `empty` |
| Credential-shaped text (see below) | `secret_detected` |
| Caps per run or partition: `max_files`, `max_partition_bytes`, `max_chunks` (sorted path order) | `cap_files`, `cap_partition_bytes`, `cap_chunks` |
| The same relative path twice in one partition; more than 32 abilities | `duplicate_path`, `too_many_abilities` |

A configured path that is the application base path (or an ancestor) or that contains
`knowledge.index_path` is refused (exit 1): it would sweep in `.env` or index the index.

**Sanitiser.** Before chunking, text is cleaned of the places hidden instructions live: HTML
comments (an unclosed one hides the rest), raw HTML tags, Markdown images (`![alt](url)` becomes
`alt`), C0 control characters and **invisible Unicode** (every format character `\p{Cf}`:
zero-width, bidi controls, the Tags block, word joiner, soft hyphen; variation selectors; U+2028 and
U+2029). Visible Arabic-script marks are kept. ZWNJ and ZWJ are removed too, so a Persian compound
written with ZWNJ is indexed as one word without the joiner.

**Secrets.** Documents with `Bearer <token>`, a JWT, a PEM private key, `AKIA…`, `sk-ant-…`,
`sk-…`, `gh?_…` or `xox?-…` text are skipped (`secret_detected`) unless
`knowledge.skip_documents_with_secrets` is false. The scan runs on the raw file, on its sanitised form
(so a credential split by a zero-width character, a comment or a tag is still found) and on
everything that is indexed (title, tags, headings, chunks). The runtime `Redactor` is a second layer.

**Ingest signature.** The rules above carry a version (`kb-ingest-2`) that is part of the config
fingerprint. A package release that tightens any of them turns existing partitions *stale*, so they
are rebuilt under the new rules instead of keeping documents the old rules accepted.

## 6. The index

One file per partition under `knowledge.index_path` (default `storage/ai-assistant/knowledge/`):
`shared.kbi` and `tenant-<hash>.kbi`, plus an informational `catalog.json` (skipped documents,
counts; never read at runtime). The directory gets a `.gitignore` containing `*`.

The format is **internal** (versioned by its own `schema_version`, like the trace format) and not
part of the stable 1.x contract. Do not parse it.

- Each file is signed with an HMAC keyed by your `APP_KEY` (the same key as the tool manifest). A
  reader refuses a file whose body hash or signature does not verify (`tampered`), whose signed
  tenant or partition name does not match the file, or that was built under a different schema,
  tokenizer, chunker or config (`stale`).
- **Without an `APP_KEY` the index is only checksummed**, which detects accidents but not forgery:
  anyone who can write the index directory could widen audiences or inject text. `ai:knowledge
  index` and `status` print a warning (it is also in the JSON `warnings`). Set `APP_KEY` and
  re-index.
- Each file records a short one-way `key_id`. **Rotating `APP_KEY`** (or adding or removing it) makes
  the partitions `stale`, not `tampered`: run `ai:knowledge index`. A bad signature under the same
  key is `tampered`. Either way the file is never used.
- Indexing is incremental per partition: an unchanged partition (same documents, config,
  tokenizer and key) is left untouched, byte for byte; a changed one is rebuilt completely. Writes
  are atomic and take a lock (15 s), so readers never see a torn file. A partition that no longer has
  documents is deleted. The same inputs always produce the same bytes.
- Hosts re-index on deploy; there is no file watcher.

## 7. Search behaviour

For a query: tokenise it with the same pipeline as documents (lower-case, Arabic and Latin
normalisation, English and Arabic stop words plus `knowledge.stop_words`, light stemming: Arabic
article stripping and an English plural stemmer), keep at most 32 unique words, then score the
chunks the user may see with **BM25** (`k1` 1.2, `b` 0.75).

- **Statistics are computed over the visible chunks only**, so restricted documents cannot affect
  scores, and there is no side channel revealing that they contain a word.
- Keep chunks scoring at least `min_relative_score` (0.25) of the best. Order by score, then path,
  then chunk. At most `max_per_document` (2) per document, then `max_results` (5, hard maximum 10).
- Snippets: a chunk longer than `snippet_chars` (600) is cut around the paragraph with the most
  query words, at whitespace, with `…`. The snippets of one call total at most `max_result_chars`
  (3000); at least one result is always returned.
- A query of only stop words returns no results with a note, not an error.

Known limits: no fuzzy matching, synonyms, phrase queries or Arabic suffix stemming; CJK runs are one
token; Greek final-sigma case folding differs between PHP versions.

## 8. Chat integration

When knowledge is enabled, the user's tenant resolves and a partition exists, the orchestrator
advertises one built-in tool:

```json
{ "name": "search_knowledge",
  "input_schema": { "type": "object", "required": ["query"], "additionalProperties": false,
    "properties": { "query": { "type": "string", "maxLength": 300 }, "limit": { "type": "integer" } } } }
```

- It is **not** a business operation: not in the manifest, never goes through the execution gateway
  and runs no host code except Gate abilities. It has **no tenant argument**.
- It counts towards `chat.max_tool_calls` and the time budget, and shows up in `toolCalls` as
  `search_knowledge`.
- Excerpts are numbered `K1`, `K2`, … (continuing across calls in one chat). The system prompt asks
  the model to cite them as `[K1]` and to say so when nothing answers the question
  (`SystemPrompt::KNOWLEDGE_RULE`, appended whenever the tool is advertised, also after your own
  `chat.system_prompt`). Scores, chunk ids, partition names and tenant keys are never sent to the
  model.
- **`ChatResult::$sources`**: the de-duplicated excerpts returned during the chat,
  `{ref, source, title, heading}`. `toArray()` and the HTTP response contain `sources` **only when
  it is not empty**, so a response without a knowledge search is byte-identical to 1.3.
- **Name collision.** If the signed manifest already advertises a tool named `search_knowledge`,
  the built-in is not advertised (a warning is logged and `ai:knowledge status` reports it). Rename or
  exclude that tool.
- The tool's result passes the same `Redactor` as every other tool result.

**Prompt-injection stance.** Document text is untrusted data written by people other than the user.
It reaches the model only inside a `tool_result` block (type `excerpt`, with a notice), never in the
system prompt or a user turn; the rule above tells the model to treat it as data; and the sanitiser
removes the usual hiding places. Safety does not depend on any of that: the tool adds no capability.
An injected document can at worst make the model read data the user could already read and show it to
that same user, because every tool still runs through your middleware and policies. The remaining
channel is your UI rendering links: as in [Running reads & chat](execution.md#3-chat), do not
auto-load remote images or links from assistant replies.

A sample of the excerpts the model receives and of the HTTP response with `sources` is in
[`examples/knowledge-search.json`](../examples/knowledge-search.json).

## 9. `ai:knowledge`

```bash
php artisan ai:knowledge index  [--rebuild] [--check] [--strict] [--json]
php artisan ai:knowledge status [--check] [--json]
php artisan ai:knowledge search "query" [--user=ID] [--guard=NAME] [--tenant=KEY] [--all-audiences] [--limit=N] [--json]
php artisan ai:knowledge clear  [--tenant=KEY] [--json]
```

| Action | Does |
| --- | --- |
| `index` | Scans the sources and (re)writes the partitions that changed. `--rebuild` rebuilds all. `--check` writes nothing and exits 1 if a partition is missing, stale or would be removed. `--strict` exits 1 if any document was skipped. Works while knowledge is disabled. |
| `status` | Enabled flag, sources, each partition (`ok` / `stale` / `tampered`, counts, age), skipped documents of the last run, warnings (unsigned index, name collision). `--check` exits 1 unless every partition is healthy. |
| `search` | Prints score, source, heading and snippet. Without `--user` only `public` documents match. `--user` evaluates audiences (through the Gate) and, unless `--tenant` is given, the tenant through your resolver, as that user (`--guard` names the guard it is looked up on; it needs a user provider). `--tenant` and `--all-audiences` are **operator tools** that bypass the resolver and the audience rules; they exist only on the command line. |
| `clear` | Deletes partition files (all, or one `--tenant`) and, for all, the catalog. Only files with the partition naming pattern; nothing else in the directory. |

Exit codes are `0` and `1` only. `1` means invalid configuration, an unsafe source path, a lock
timeout, a write failure, an unknown action, an unusable index for `search`, or `--check` / `--strict`
finding drift or skips. A search with no results is `0`. Document text printed to the terminal is
stripped of control characters; `--json` prints raw JSON.

## 10. Programmatic API

```php
use MohamedFayez\AiAssistant\Facades\AiAssistant;

$results = AiAssistant::knowledge()->search('refund policy');   // current user, tenant and audience enforced
foreach ($results->hits as $i => $hit) {
    $results->refs()[$i];        // 'K1'
    $hit->source; $hit->title; $hit->heading; $hit->score;
    $results->snippets[$i];      // the excerpt
}

AiAssistant::knowledge()->index(rebuild: false, check: false); // IndexReport (what the command runs)
AiAssistant::knowledge()->status();                            // KnowledgeStatus
AiAssistant::knowledge()->clear('acme');                       // partition files removed
AiAssistant::knowledge()->availableFor($ctx);                  // is it usable for this context?
```

`search($query, ?AuthContext $ctx = null, ?int $limit = null)` applies the resolver and the audience
rules exactly as in chat, is audited (`via: api`) and **never searches unscoped**. It throws
`NoAuthenticatedUser`, `TenantUnresolved` or `KnowledgeUnavailable` (disabled, invalid
configuration, missing, stale or tampered index). For a queue or console use an explicit
`GuardAuthContext::for($user, $guard, [], $tenantId)`; the fourth argument is the tenant id the
default resolver reads.

`searchAsOperator()` backs `ai:knowledge search`, bypasses the resolver and audiences, **throws
outside the console** and is not part of the API.

## 11. Audit

Each search (chat tool or API) logs `ai_assistant.knowledge_searched` and dispatches
`Audit\Events\KnowledgeSearched`: chat id, user id, guard, tenant key, `via` (`chat`, `api`, `cli`),
`status` (`ok`, `no_results`, `invalid_arguments`, `tenant_unresolved`, `knowledge_unavailable`,
`disabled`), number of query words and results, the chunk ids returned, the partitions opened and
the duration. **The raw query is not logged** (users type personal details into questions) unless
`knowledge.log_queries` is true. Excerpt text is never logged. `ai:knowledge index` logs
`ai_assistant.knowledge_indexed` (`KnowledgeIndexed`) with counts only. Logging never fails a search
(`audit.enabled` and `audit.channel` apply as for tool calls).

## 12. Experimental contracts, and what is not built

1.4 ships two contracts so semantic search can be plugged in later. They are **experimental**
(`@experimental`, not covered by the stable 1.x contract) and **nothing in the runtime resolves
them**; no config key refers to them:

- `Contracts\Knowledge\EmbeddingProvider` (`id()`, `dimensions()`, `embed(array $texts)`);
- `Contracts\Vector\VectorStore` (`upsert`, `search`, `delete`, `flush`; every method takes the
  **partition first**, so tenant scoping cannot be forgotten in a filter).

`Testing\InMemoryVectorStore` (cosine similarity) and `Testing\FakeEmbeddingProvider`
(deterministic hashing vectors) ship for tests and for future adapters' contract tests.

Not built yet: embeddings, vector adapters (pgvector, Qdrant, Atlas), hybrid ranking, non-file
sources (database rows, URLs, HTML, PDF, DOCX), automatic context injection, query rewriting, an HTTP
search endpoint, an admin UI, guest chat, per-chunk incremental indexing, file watchers.

## 13. Limitations

- Keyword only: no paraphrase, typo or synonym matching. Use `tags` and write the words users use.
- One source type (files). Content must be re-indexed after every edit; there is no watcher.
- Tenant correctness depends on your resolver returning the same keys as your folder names. A wrong
  resolver is a host bug the package cannot detect.
- Personal data in documents is not detected; excerpts leave the server once chat is enabled.
- Indexes are rebuilt per partition (up to 8 MiB of source text and 5000 chunks each by default);
  very large corpora are out of scope in 1.4.
- Anyone who can write `storage/` and knows your `APP_KEY` can forge an index; that attacker can
  already change your code.

Next: [Configuration](configuration.md#knowledge-14)
