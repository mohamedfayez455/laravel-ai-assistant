# 2. Deterministic static analysis first; no LLM in the MVP

Date: 2026-11-30 · Status: Accepted

## Context

The engine must understand a Laravel codebase. Options: static analysis (AST),
dynamic runtime tracing, and LLM-based code understanding. LLM analysis is
expensive (tokens), non-deterministic, and cannot be trusted as a source of
truth for security-relevant facts.

## Decision

The MVP is **fully deterministic** and uses only static analysis via
`nikic/php-parser`. No LLM is called at any point (`config('ai-assistant.llm')`
is disabled and documented as a future extension point only). Dynamic analysis
and optional LLM *drafting* are deferred to later phases.

## Consequences

- Results are reproducible and free to run; safe to run in CI.
- Facts come from the code itself, with citations.
- Some semantics (true business intent, implicit rules) are not recoverable
  statically — these are reported as `Unknown` rather than guessed.
