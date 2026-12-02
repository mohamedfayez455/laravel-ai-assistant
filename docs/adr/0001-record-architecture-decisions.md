# 1. Record architecture decisions

Date: 2026-11-30 · Status: Accepted

## Context

The MVP is built incrementally against a larger target architecture (see
`ARCHITECTURE-DESIGN-v2.md`). Small technical decisions are made during
implementation without per-decision sign-off, so they need a lightweight,
durable record.

## Decision

Record each significant, not-obvious decision as a short ADR in `docs/adr/`.
ADRs are immutable once accepted; a later ADR supersedes an earlier one.

## Consequences

The reasoning behind choices is reviewable later without re-reading the whole
codebase. ADRs are intentionally terse.
