# Package and system plugin: publicmcp

### History
- 2026-12-01: invalid collections block saving (`onExtensionBeforeSave`), blank rows are skipped, `collections()` memoised and logs the reason (issue #000)
- 2026-12-01: collections in the settings: `Config/` (Collection, EventMapping, CollectionConfig), subform `collections` in the manifest (issue #000)
- 2026-12-01: `/mcp` guarded by `Endpoint` (failures -> JSON-RPC -32603, HTTP 500); rate limiter fails open, IPv6 per /64; version from manifest; site origin from Uri::root() (issue #000)
- 2026-12-01: HTTP transport and `/mcp` route with per-IP rate limit; plugin params added (issue #000)
- 2026-12-01: Protocol core is dual-era: MCP 2026-07-28 (stateless, `server/discover`) next to legacy `initialize` (issue #000)
- 2026-12-01: Protocol/ added: JSON-RPC and MCP core without Joomla (issue #000)
- 2026-12-01: install script no longer auto-enables the plugin (issue #000)
- 2026-12-01: page created with the scaffold: installable package with an empty system plugin (issue #000)

Last updated: 2026-12-01
Verified against: 9c6fdc8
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
- `Extension\PublicMcp` subscribes to `onAfterInitialise` and serves `/mcp` (see HTTP below).
- `league/html-to-markdown` is bundled in `vendor/` for later use.

## Protocol core (`src/Protocol/`)

- No Joomla classes; unit-tested in `tests/unit/McpServerTest.php` (legacy) and `McpServerModernTest.php` (2026-07-28).
- `McpServer::handle(string $body): ?string` returns `null` for notifications only. A batch (JSON array) is answered per element; an empty array or an invalid element gives `-32600`; broken JSON gives `-32700` with `id: null`.
- `initialize` echoes the client's protocol version when it is a legacy one (`2025-11-25`, `2025-06-18`, `2025-03-26`), otherwise `2025-11-25`; `SUPPORTED_VERSIONS` also lists `2026-07-28` (`MODERN_VERSIONS`).
- Era per message (`eraOf()`): modern when `params._meta["io.modelcontextprotocol/protocolVersion"]` exists, else legacy. Modern serves `server/discover`, `tools/list`, `tools/call` with `resultType: complete` (no `initialize`: `-32601`; unsupported version `-32022` with `data.supported/requested`; batch element `-32600`). `handleMessage()`, `eraOf()` and `modernVersionOf()` take the `\stdClass` that `JsonRpc::parse` yields (no array form); header validation belongs to the transport.
- A present `id` that is not int/string gives `-32600`; duplicate tool names throw `InvalidArgumentException`. Capabilities: `tools` with `listChanged: false`.
- A tool throws `ToolException` for a user-facing error (result with `isError: true`, no JSON-RPC error). Any other `Throwable` gives `-32603` without the exception text.

## HTTP (`src/Http/`)

- `Transport` and `RateLimiter` are Joomla-free (`tests/unit/TransportTest.php`, `RateLimiterTest.php`); only `Extension\PublicMcp` touches Joomla.
- `PublicMcp::isMcpPath()` matches exactly `{base}/mcp` (also `{base}/index.php/mcp`, trailing slash allowed). `onAfterInitialise` runs on the site client only, counts every request to the path, then answers and closes the app (`Set-Cookie` of the Joomla session is removed).
- Order in `Transport::handle`: Origin (foreign/`null` -> 403; absent, site origin or `allowed_origins` pass), OPTIONS -> 204 `Allow: POST, OPTIONS`, other non-POST -> 405 `Allow: POST`, body over 64 KiB -> 413, then era. Legacy and batches go through `McpServer::handle()` (200 for JSON-RPC errors, 202 for notifications). Modern: version (-32022, 400), then `MCP-Protocol-Version`, `Mcp-Method`, `Mcp-Name` for `tools/call` (`=?base64?..?=` decoded) (-32020, 400); dispatch via `handleMessage()`; -32601 -> 404, -32600 -> 400. `Mcp-Session-Id`/`Last-Event-ID` are ignored; no session id is ever sent.
- Rate limit: fixed one-minute window per IP in Joomla cache group `plg_system_publicmcp_rate` (caching forced on); over the limit -> 429, `Retry-After: 60`, error `-32000`. IP from param `client_ip_header` (valid IP only) else `REMOTE_ADDR`. Params: `server_name`, `server_description`, `max_results` (20), `cache_minutes` (5), `rate_limit_per_minute` (60), `client_ip_header`, `allowed_origins`.
- Until the tools exist the server lists none.
- `Endpoint` wraps limiter + serve in try/catch(\Throwable): any failure answers 500 with JSON-RPC `-32603` (no exception text). `RateLimiter` fails open when its storage throws and counts IPv6 per /64 (IPv4-mapped as IPv4). Site origin comes from `Uri::root()`, server version from `publicmcp.xml`.

## Collections (`src/Config/`)

- Joomla-free, unit-tested in `tests/unit/CollectionConfigTest.php`. `CollectionConfig::fromParams()` takes the `collections` param (Joomla keys the subform rows `collections0`, `collections1`, ...; rows may be arrays or stdClass) and returns `array<name, Collection>`.
- Throws `InvalidArgumentException` for a duplicate name, a name outside `^[a-z][a-z0-9_]{0,31}$`, a type other than `articles`/`events`, or an `events` collection without valid `start_source` (`created`, `publish_up`, or `field` plus `start_field`, stored as `field:<name>`). `articles` ignore the event settings (`event` is null).
- Category and tag ids become unique positive ints; `exposed_fields` and `location_fields` are comma lists (trimmed, empties dropped); empty optional event fields become null. Title falls back to the name.
- Manifest: subform `collections` (inline `<form>`), event fields use `showon="type:events"`. `PublicMcp::collections()` returns the parsed set (memoised per request), or `[]` on an invalid config (never throws; logs a warning in category `plg_system_publicmcp`); no tool uses it yet.
- A row whose values are all empty (ignoring the defaulted `type`, `include_subcategories`, `start_source`), i.e. a just added row, is skipped. Any other invalid row fails the whole config (all or nothing). `onExtensionBeforeSave` (context `com_plugins.plugin`, this plugin only) runs `CollectionConfig::fromRaw()` on the submitted params and, on `InvalidArgumentException`, sets the table error and adds result `false`: the save is blocked and the admin sees the reason.
