# 8. Support PHP 8.0+ and Laravel 8+

Date: 2026-12-04 · Status: Accepted

## Context

The package must be installable in the existing project portfolio, which spans
PHP 8.0 → 8.5 and Laravel 8 → 13. v0.1.0 required PHP 8.1 and Laravel 10, and
used PHP 8.1-only syntax (native enums, `readonly` properties, `new` in
initializers, `0o` octal literals) plus Laravel 9.21+ console components.
Laravel 8/9 apps also commonly pin `nikic/php-parser` ^4 through `psy/psysh`.

## Decision

- **Language level PHP 8.0.** Native enums (`EvidenceStrength`, `OperationKind`,
  `EvidenceCategory`) became final classes of string constants with the same
  names (`EvidenceCategory::Authorization` still reads the same), plus static
  `label()` / `isWrite()` / `rank()` / `isValid()` helpers. `readonly` was
  removed (immutability by convention). `new` in parameter defaults became
  nullable parameters resolved in the constructor.
- **Lost type safety is partly restored at runtime:** the `Evidence`
  constructor rejects unknown categories/strengths.
- **php-parser ^4.15|^5.0.** `FileParser` picks `createForHostVersion()` (v5) or
  `create(PREFER_PHP7)` (v4).
- **Laravel 8+ APIs only:** classic `info/warn/error/line` console output instead
  of `$this->components`; no `Str::headline` / `Stringable::toString`.
- **Tests run on PHPUnit 9 → 12:** data providers carry both the annotation and
  the attribute; the feature test uses `Artisan::call()`/`Artisan::output()`;
  `phpunit.xml` avoids version-specific elements.
- Pint's `octal_notation` is disabled so formatting on newer PHP cannot
  reintroduce 8.1-only syntax.

## Consequences

- One codebase serves the whole portfolio; CI runs a PHP × Laravel matrix
  (8.0–8.5 × 8–13).
- We give up native enum/readonly guarantees. When PHP 8.0 support is dropped
  (it is EOL), revert to native enums in a major version.
- Compatibility is claimed only for combinations that pass CI.
