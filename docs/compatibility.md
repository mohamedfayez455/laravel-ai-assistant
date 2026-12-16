# Compatibility

[← Documentation](README.md)

| | Supported |
| --- | --- |
| PHP | 8.0, 8.1, 8.2, 8.3, 8.4, 8.5 |
| Laravel | 8, 9, 10, 11, 12, 13 |
| `nikic/php-parser` | ^4.15 or ^5.0 |
| PHP extensions | `tokenizer`, `json`, `mbstring`; `openssl` with `aes-256-gcm` for [write operations](writes.md#8-storage) and [deletions](destructive.md) (only when `tools.allow_writes` is on) |
| Cache store | a shared store that is not `null` (and, outside tests, not `array`) for the [guardrail](guardrails.md#5-the-counter-store) counters of chat; none is needed with `AI_ASSISTANT_GUARDRAILS=false` |
| Database | none — the package stores nothing in a database |

A combination is claimed only once its full test suite has passed.

## Verified locally

Full suite, real dependency resolution per combination (Testbench):

| PHP | Laravel | php-parser | PHPUnit | Result |
| --- | --- | --- | --- | --- |
| 8.2 | 8.83 | 5.10 | 9.6 | ✅ |
| 8.2 | 9.52 | 5.10 | 9.6 | ✅ |
| 8.2 | 9.52 | 4.19 | 9.6 | ✅ |
| 8.2 | 10.50 | 5.10 | 10.5 | ✅ |
| 8.2 | 11.57 | 5.10 | 11.5 | ✅ |
| 8.2 | 12.75 | 5.10 | 11.5 | ✅ |
| 8.5 | 12.75 | 5.10 | 12.5 | ✅ |
| 8.5 | 13.45 | 5.10 | 12.5 | ✅ |

Re-verified for 1.7.0 (all 1754 tests green):

| PHP | Laravel | php-parser | PHPUnit | Result |
| --- | --- | --- | --- | --- |
| 8.3 | 8.83 | 5.10 | 9.6 | ✅ |
| 8.3 | 9.52 | 4.19 | 9.6 | ✅ |
| 8.3 | 10.50 | 5.10 | 10.5 | ✅ |
| 8.3 | 11.57 | 5.10 | 12.5 | ✅ |
| 8.3 | 12.77 | 5.10 | 12.5 | ✅ |
| 8.3 | 13.46 | 5.10 | 12.5 | ✅ |

Earlier re-verification, for 1.6.1 (all 1547 tests green):

| PHP | Laravel | php-parser | PHPUnit | Result |
| --- | --- | --- | --- | --- |
| 8.3 | 8.83 | 5.10 | 9.6 | ✅ |
| 8.3 | 9.52 | 4.19 | 9.6 | ✅ |
| 8.3 | 10.50 | 5.10 | 10.5 | ✅ |
| 8.3 | 11.57 | 5.10 | 12.5 | ✅ |
| 8.3 | 12.77 | 5.10 | 12.5 | ✅ |
| 8.3 | 13.46 | 5.10 | 12.5 | ✅ |

Earlier re-verification, for 1.6.0 (all 1535 tests green):

| PHP | Laravel | php-parser | PHPUnit | Result |
| --- | --- | --- | --- | --- |
| 8.3 | 8.83 | 5.10 | 9.6 | ✅ |
| 8.3 | 9.52 | 4.19 | 9.6 | ✅ |
| 8.3 | 10.50 | 5.10 | 10.5 | ✅ |
| 8.3 | 11.57 | 5.10 | 12.5 | ✅ |
| 8.3 | 12.77 | 5.10 | 12.5 | ✅ |
| 8.3 | 13.46 | 5.10 | 12.5 | ✅ |

Earlier re-verification, for 1.5.0 (all 1391 tests green):

| PHP | Laravel | php-parser | PHPUnit | Result |
| --- | --- | --- | --- | --- |
| 8.3 | 8.83 | 5.10 | 9.6 | ✅ |
| 8.3 | 9.52 | 4.19 | 9.6 | ✅ |
| 8.3 | 10.50 | 5.10 | 10.5 | ✅ |
| 8.3 | 11.57 | 5.10 | 12.5 | ✅ |
| 8.3 | 12.77 | 5.10 | 12.5 | ✅ |
| 8.3 | 13.46 | 5.10 | 12.5 | ✅ |

Earlier re-verification, for 1.4.0 (all 1119 tests green):

| PHP | Laravel | php-parser | PHPUnit | Result |
| --- | --- | --- | --- | --- |
| 8.3 | 8.83 | 5.10 | 9.6 | ✅ |
| 8.3 | 9.52 | 4.19 | 9.6 | ✅ |
| 8.3 | 10.50 | 5.10 | 10.5 | ✅ |
| 8.3 | 11.57 | 5.10 | 12.5 | ✅ |
| 8.3 | 12.77 | 5.10 | 12.5 | ✅ |
| 8.3 | 13.46 | 5.10 | 12.5 | ✅ |

Earlier re-verification, for 1.3.0 (all 910 tests green):

| PHP | Laravel | php-parser | PHPUnit | Result |
| --- | --- | --- | --- | --- |
| 8.3 | 8.83 | 5.10 | 9.6 | ✅ |
| 8.3 | 9.52 | 5.10 | 9.6 | ✅ |
| 8.3 | 9.52 | 4.19 | 9.6 | ✅ |
| 8.3 | 10.50 | 5.10 | 10.5 | ✅ |
| 8.3 | 11.57 | 5.10 | 12.5 | ✅ |
| 8.3 | 12.77 | 5.10 | 12.5 | ✅ |
| 8.3 | 13.46 | 5.10 | 12.5 | ✅ |

Also run end-to-end against a real modular Laravel 11 application (540 routes → 518 operations,
~3 s).

## Verified on PHP 8.0 (1.7.1)

Run locally in the official `php:8.0-cli` Docker image, with packages resolved for PHP 8.0
(`composer config platform.php 8.0.30`), the same way the CI jobs do:

| PHP | Laravel | php-parser | PHPUnit | Result |
| --- | --- | --- | --- | --- |
| 8.0 | 8.83 | 5.10 | 9.6 | ✅ 1754 tests |
| 8.0 | 9.52 | 4.19 | 9.6 | ✅ 1754 tests |

Releases 1.3.0 to 1.7.0 failed these two CI jobs; use 1.7.1 or later on PHP 8.0.

## Verified in CI

The GitHub Actions workflow runs the suite on PHP 8.0–8.5 × Laravel 8–13 (17 jobs, plus a
php-parser v4 job). PHP 8.0, 8.1, 8.3 and 8.4 are covered there. See the repository's
**Actions** tab for the current status.

## How PHP 8.0 support is achieved

The code avoids PHP 8.1+ syntax (native enums, `readonly`, `new` in initializers, `0o` octals)
and Laravel 9+ APIs. Details and trade-offs: [ADR 0008](adr/0008-support-php-8-0-and-laravel-8.md).

## Composer 2.9+ and older Laravel releases

Composer 2.9 refuses to resolve package versions that have published security advisories —
currently every Laravel 8–11 release. This affects only **new** resolutions of those
frameworks; adding this package to a project that already has Laravel 8–11 locked works
normally. The package's own CI disables the block (`audit.block-insecure false`) in its
throwaway checkout to keep testing those versions.

Next: [Limitations](limitations.md)
