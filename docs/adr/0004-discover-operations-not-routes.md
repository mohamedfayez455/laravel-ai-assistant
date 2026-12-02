# 4. Discover operations, not routes; merge only on concrete evidence

Date: 2026-11-30 · Status: Accepted

## Context

The number of AI tools must not equal the number of routes. Several routes can
realize one business operation (e.g. a web and an API route to the same action,
or two controllers delegating to the same service method).

## Decision

The unit of discovery is a `BusinessOperation`. Clustering uses only concrete
evidence:

- **Primary merge (verified fact):** routes sharing the exact controller handler
  (`Class@method`) are one operation with multiple entry points.
- **Secondary merge (strong inference):** operations proven to delegate to the
  **same service method** are merged (detected by one-hop call analysis).
- **Never** merge on name similarity. Operations on the same service *class* but
  a different method are flagged *related* and kept **separate**, with a reason.

## Consequences

Fewer, more meaningful operations. Every merge and non-merge is explained in the
operation's `grouping_notes`. Conservative by default: when unsure, keep separate.
