# CLAUDE.md

> **Document length monitoring:** check at the start of every session the number of lines with
> `wc -l $(git rev-parse --show-toplevel)/CLAUDE.md`. Report to the user when this is **longer than 200 lines**.

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

Public MCP is a Joomla package (`pkg_publicmcp`) with one system plugin, `plg_system_publicmcp`: a public, read-only MCP endpoint for Joomla content (agenda/events, news, any article collection). Public repo, reusable on any site; first user: oeteldonk.org.

Binding rules: read-only (no write tool, no auth, no sessions); only what an anonymous guest sees (published, accessible, site language); only fields a collection explicitly releases.

**Requirements:** Joomla 5.3.3+ (Joomla 6 ready), PHP 8.1+.

Language convention: PHP docblocks in English; commit messages and the workflow docs in `docs/` in Dutch; `README.md` and this file in English.

## Repository Layout

```
Src/
├── plugins/system/publicmcp/        # the plugin (manifest publicmcp.xml in the folder)
│   ├── services/provider.php
│   ├── src/Extension/PublicMcp.php  # event wiring
│   ├── language/{en-GB,nl-NL}/
│   └── composer.json + vendor/      # bundled league/html-to-markdown (committed)
└── language/{en-GB,nl-NL}/pkg_publicmcp.sys.ini
package.xml  package_script.php  package.sh  .deployignore  cliff.toml  scripts.conf
bin/  docs/  AIdocs/  tests/{unit,stubs}/  .githooks/  .github/
```

Never edit `packages/` (build output). `package.xml` has no `<updateservers>` yet: the final name and license are decided at publication.

## AIdocs

`AIdocs/` holds verified documentation for AI assistants. Read `AIdocs/_index.md` first. When you change files a page covers, update that page in the same PR. `bash bin/preflight.sh` checks structure and the 200-line limit.

## Commands

```bash
bash package.sh [version]          # build packages/{version}/pkg_publicmcp-{version}.zip
bash bin/preflight.sh              # lint, manifests, versions, secrets, AIdocs, strict_types (read-only)
bash bin/deploy-ddev.sh [-n] [-y]  # rsync the plugin (DEV_LINKS) into the local Joomla site
for f in tests/unit/*.php; do php "$f" || echo "FAIL $f"; done   # plain-PHP unit tests, no PHPUnit
bash tests/integration/run.sh      # DB integration tests in ddev (PUBLICMCP_JOOMLA_DIR, see AIdocs)
```

`bin/` is byte-identical in every HKweb Joomla repo (reference: `hkweb_adventcalendar`). Everything that differs per repo is a variable in `scripts.conf`; change a script in one repo and copy it to the others, never fork it.

Each unit test is a standalone script that includes `tests/bootstrap.php` (autoloader, `check()`, `finish()`) and exits non-zero on failure. `tests/stubs/joomla.php` gives the plugin class minimal Joomla parent classes so it loads without Joomla.

Updating the bundled library: `cd Src/plugins/system/publicmcp && composer update --no-dev && rm -rf vendor/bin vendor/*/*/{.github,bin,CONDUCT.md,phpcs.xml.dist,phpstan.neon.dist,psalm.xml}`, run the tests, commit `vendor/` and `composer.lock`.

## Branch Strategy

- `main` — production; only receives tagged releases
- `develop` — integration branch
- Feature branches: `feature/{issue}-{short-description}`
- Full workflow: `docs/Ontwikkelworkflow.md`

## Committing

Commit messages in Dutch, conventional and with an issue number: `feat(agenda): #12 omschrijving` (`#000` when there is no issue). No `Co-Authored-By` line. Activate the hook once per clone: `git config core.hooksPath .githooks`.

## Versioning

Calendar versioning `YY.WW.PATCH` (e.g. `26.49.0`), no leading zeros. The single source of truth is `<version>` in `package.xml`; `package.sh {version}` stamps it into the plugin manifest and replaces `__DEPLOY_VERSION__`.

## Code Standards

- PSR-12 with Joomla's tabs; `declare(strict_types=1);` in every class file
- DocBlocks with `@since`; new code gets `@since __DEPLOY_VERSION__`
- PHP 8.1 compatible (no newer syntax)
