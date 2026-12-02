# 5. Categorical cited evidence; advisory eligibility; expose nothing

Date: 2026-11-30 · Status: Accepted

## Context

The developer must be able to trust (or challenge) every extracted statement,
and must not be flooded. Invented confidence percentages are misleading.

## Decision

- Evidence strength is **categorical**: `Verified fact`, `Strong inference`,
  `Weak inference`, `Unknown`, `Conflict` — derived from how many deterministic
  signals agreed, never a made-up number.
- Every non-`Unknown` evidence item carries at least one **source citation**
  (file, class, method, line range when available).
- **Completeness** is a concrete 6-box checklist (entry, params, authz,
  ownership, risk, tests); each box is true only when evidence-backed.
- **Eligibility** (read/write) is **advisory only** — the MVP exposes nothing.
  Write eligibility is deliberately strict (ownership + explicit authorization +
  tests + no conflict).
- The engine says `Unknown` rather than guess, and surfaces conflicts instead of
  hiding them.

## Consequences

Review can be exception-first (conflicts, gaps, writes) rather than reviewing
every route. Eligibility never changes runtime behavior in the MVP.
