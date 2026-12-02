# 6. Filesystem-only storage in the MVP; core stays database-agnostic

Date: 2026-11-30 · Status: Accepted

## Context

The target architecture is database-agnostic and must never couple the core to
MongoDB or any specific database. The discovery MVP does not need a database at
all.

## Decision

The MVP persists nothing to a database. Reports and the incremental analysis
cache live on the **filesystem** at configurable paths. No MongoDB- or
SQL-specific code exists in the core. The cached `DiscoveryResult` graph is plain
(no AST retained in domain objects), so it serializes safely.

Pluggable package-data storage drivers and vector storage remain part of the
target architecture and are **not** implemented here.

## Consequences

The package installs and runs in any Laravel app irrespective of its database.
When later phases need persistence, it will be introduced behind repository
contracts, not baked into the core.
