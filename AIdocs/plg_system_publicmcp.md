# Package and system plugin: publicmcp

### History
- 2026-12-01: Protocol core is dual-era: MCP 2026-07-28 (stateless, `server/discover`) next to legacy `initialize` (issue #000)
- 2026-12-01: Protocol/ added: JSON-RPC and MCP core without Joomla (issue #000)
- 2026-12-01: install script no longer auto-enables the plugin (issue #000)
- 2026-12-01: page created with the scaffold: installable package with an empty system plugin (issue #000)

Last updated: 2026-12-01
Verified against: 3613056
Covers:
- package.xml
- package_script.php
- package.sh
- Src/language/
- Src/plugins/system/publicmcp/publicmcp.xml
- Src/plugins/system/publicmcp/composer.json
- Src/plugins/system/publicmcp/composer.lock
- Src/plugins/system/publicmcp/services/
- Src/plugins/system/publicmcp/src/

## Scaffold

- `package.xml` has no `<updateservers>` yet; the final name and license are decided at publication.
- `package_script.php` checks PHP 8.1.0 and Joomla 5.3.3; it does not enable the plugin (the admin enables it after configuring).
- `Extension\PublicMcp` subscribes to `onAfterInitialise` and does nothing yet.
- `league/html-to-markdown` is bundled in `vendor/` for later use.

## Protocol core (`src/Protocol/`)

- No Joomla classes; unit-tested in `tests/unit/McpServerTest.php` (legacy) and `McpServerModernTest.php` (2026-07-28).
- `McpServer::handle(string $body): ?string` returns `null` for notifications only. A batch (JSON array) is answered per element; an empty array or an invalid element gives `-32600`; broken JSON gives `-32700` with `id: null`.
- `initialize` echoes the client's protocol version when it is a legacy one (`2025-11-25`, `2025-06-18`, `2025-03-26`), otherwise `2025-11-25`; `SUPPORTED_VERSIONS` also lists `2026-07-28` (`MODERN_VERSIONS`).
- Era per message (`eraOf()`): modern when `params._meta["io.modelcontextprotocol/protocolVersion"]` exists, else legacy. Modern serves `server/discover`, `tools/list`, `tools/call` with `resultType: complete` (no `initialize`: `-32601`; unsupported version `-32022` with `data.supported/requested`; batch element `-32600`). `handleMessage()`, `eraOf()` and `modernVersionOf()` take the `\stdClass` that `JsonRpc::parse` yields (no array form); header validation belongs to the transport.
- A present `id` that is not int/string gives `-32600`; duplicate tool names throw `InvalidArgumentException`. Capabilities: `tools` with `listChanged: false`.
- A tool throws `ToolException` for a user-facing error (result with `isError: true`, no JSON-RPC error). Any other `Throwable` gives `-32603` without the exception text.
