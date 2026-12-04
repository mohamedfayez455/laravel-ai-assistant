# Releasing & versioning

[← Documentation](README.md)

## Version policy

The package follows [Semantic Versioning](https://semver.org/). Versions come from **git tags**
— there is no `version` field in `composer.json`; Packagist reads the tags. The installed
version is reported at runtime (`meta.package_version`) from Composer's metadata, so there is
no hand-maintained constant to forget.

While the package is an MVP it stays on `0.x`:

| Change | Bump | Example |
| --- | --- | --- |
| Bug fix, no behaviour change for users | patch | `0.2.0 → 0.2.1` |
| New feature, new option, new analyzer, wider compatibility | minor | `0.2.1 → 0.3.0` |
| Breaking change to the command or the report format | minor while `0.x` (called out under **Changed**), major after `1.0` | `0.3.0 → 0.4.0` |
| API declared stable | `1.0.0` | — |

`1.0.0` is reserved for when the discovery contract (command + JSON format) is declared stable.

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
