# AIdocs — plg_system_publicmcp

Verified documentation for AI assistants. Read this index first, then the page for the code you are about to change. `CLAUDE.md` in the repo root holds the working rules.

## Pages

| Page | Covers |
|---|---|
| [plg_system_publicmcp](plg_system_publicmcp.md) | The package (`package.xml`, `package_script.php`, `package.sh`, package language) and the system plugin (protocol, HTTP, content, tools, cache). |

## Keeping the pages true

- Every content page (all except this `_index.md`) starts with `History`, `Last updated`, `Verified against` (the commit whose code you read) and `Covers:` (the paths it documents; a path ending in `/` covers the whole folder).
- When you change a file a page covers, update that page in the same change.
- `bash bin/preflight.sh` checks the rules (check 14 and check 7, at most 200 lines per page).

## Not documented here

`vendor/`, the `language/` folders, `bin/` (shared HKweb tooling), `tests/`, `.github/` and the Dutch workflow docs in `docs/`.
