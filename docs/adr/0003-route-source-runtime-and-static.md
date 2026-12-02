# 3. Route catalog: runtime table primary, bounded static parser secondary

Date: 2026-11-30 · Status: Accepted

## Context

Routes are the most reliable "anchor" in any Laravel app regardless of code
style. They can be read two ways: from the live route table (the command runs
inside a booted app) or by parsing route files with php-parser.

## Decision

Provide a `RouteProvider` contract with two implementations:

- `RuntimeRouteProvider` (**default**) — reads the live route table. Most
  accurate; captures groups, resource routes, and routes registered anywhere.
  Reading the table is read-only reflection, **not** execution of operations.
- `StaticRouteProvider` — a **bounded** php-parser parse of route files for when
  booting the app is undesirable. Handles verbs, `resource`/`apiResource`, and
  nested groups with prefix/middleware/controller; exotic forms are unsupported
  and documented.

The core consumes a normalized `RouteDefinition[]`, independent of source.

## Consequences

One engine, two sources. Tests cover both (static for fast unit tests, runtime
via Testbench). The static parser is intentionally limited, not a general PHP
interpreter.
