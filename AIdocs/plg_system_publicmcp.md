# Package and system plugin: publicmcp

### History
- 2026-12-01: the four tools (`src/Tools/`), `Cache/ResponseCache`, `Content/ContentSource` (+ `tagGroups()`, `fieldLabels()`), cache clearing on content/settings changes, log file `plg_system_publicmcp.php`, vendor autoloader loaded by the plugin (issue #000)
- 2026-12-01: TextRenderer fix round: HTML5 named entities decoded before the scheme check, relative = no colon before / ? #, private content dispatcher built once per request, listener/plugin exceptions contained and logged, image with unsafe src becomes its alt text (issue #000)
- 2026-12-01: `Content/TextRenderer` (article text to Markdown, event `onPublicMcpPrepareArticleText`, opt-in content plugins via `allowed_content_plugins`) and `PublicMcp::textRenderer()` (issue #000)
- 2026-12-01: unusable `field:` start: no `created` fallback in EventDates (null start), excluded in `upcoming()` (issue #000)
- 2026-12-01: `Content/EventDates` added: local dates, raw times and "when" line of an agenda item (issue #000)
- 2026-12-01: content query follows core field rules (field group published/accessible, `#__fields_categories` assignment), fails closed on a category outside the nested set, needs a start in `upcoming()`, clamps the page size to 100 (issue #000)
- 2026-12-01: `Content/` added: `ContentRepository` (guest-visible content query), `ItemRow`, `Page`; integration tests in `tests/integration/` (issue #000)
- 2026-12-01: invalid collections block saving (`onExtensionBeforeSave`), blank rows are skipped, `collections()` memoised and logs the reason (issue #000)
- 2026-12-01: collections in the settings: `Config/` (Collection, EventMapping, CollectionConfig), subform `collections` in the manifest (issue #000)
- 2026-12-01: `/mcp` guarded by `Endpoint` (failures -> JSON-RPC -32603, HTTP 500); rate limiter fails open, IPv6 per /64; version from manifest; site origin from Uri::root() (issue #000)
- 2026-12-01: HTTP transport and `/mcp` route with per-IP rate limit; plugin params added (issue #000)
- 2026-12-01: Protocol core is dual-era: MCP 2026-07-28 (stateless, `server/discover`) next to legacy `initialize` (issue #000)
- 2026-12-01: Protocol/ added: JSON-RPC and MCP core without Joomla (issue #000)
- 2026-12-01: install script no longer auto-enables the plugin (issue #000)
- 2026-12-01: page created with the scaffold: installable package with an empty system plugin (issue #000)

Last updated: 2026-12-01
Verified against: e4a1838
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
- The server lists the four tools of `src/Tools/` (see Tools below).
- `Endpoint` wraps limiter + serve in try/catch(\Throwable): any failure answers 500 with JSON-RPC `-32603` (no exception text). `RateLimiter` fails open when its storage throws and counts IPv6 per /64 (IPv4-mapped as IPv4). Site origin comes from `Uri::root()`, server version from `publicmcp.xml`.

## Collections (`src/Config/`)

- Joomla-free, unit-tested in `tests/unit/CollectionConfigTest.php`. `CollectionConfig::fromParams()` takes the `collections` param (Joomla keys the subform rows `collections0`, `collections1`, ...; rows may be arrays or stdClass) and returns `array<name, Collection>`.
- Throws `InvalidArgumentException` for a duplicate name, a name outside `^[a-z][a-z0-9_]{0,31}$`, a type other than `articles`/`events`, or an `events` collection without valid `start_source` (`created`, `publish_up`, or `field` plus `start_field`, stored as `field:<name>`). `articles` ignore the event settings (`event` is null).
- Category and tag ids become unique positive ints; `exposed_fields` and `location_fields` are comma lists (trimmed, empties dropped); empty optional event fields become null. Title falls back to the name.
- Manifest: subform `collections` (inline `<form>`), event fields use `showon="type:events"`. `PublicMcp::collections()` returns the parsed set (memoised per request), or `[]` on an invalid config (never throws; logs a warning in category `plg_system_publicmcp`); the tools use it.
- A row whose values are all empty (ignoring the defaulted `type`, `include_subcategories`, `start_source`), i.e. a just added row, is skipped. Any other invalid row fails the whole config (all or nothing). `onExtensionBeforeSave` (context `com_plugins.plugin`, this plugin only) runs `CollectionConfig::fromRaw()` on the submitted params and, on `InvalidArgumentException`, sets the table error and adds result `false`: the save is blocked and the admin sees the reason.

## Content (`src/Content/`)

- `ContentRepository(DatabaseInterface, guestViewLevels, siteLanguage, siteTz, now)`: `latest()` (publish_up, else created, DESC), `upcoming()` (events, start ASC), `search()`, `find()`. Results are `Page(items, nextCursor)`; the page size is clamped to `MAX_LIMIT` (100); the cursor is `base64_encode((string) nextOffset)`, null on the last page (one extra row is fetched to know). Invalid input throws `InvalidArgumentException`: bad `YYYY-MM-DD`, `to` before `from`, limit < 1, offset < 0, search term empty or over 200 characters, unknown tag, `upcoming()` on a non-events collection, empty view levels.
- Visibility, in SQL on every query (`visibility()`): `a.state = 1`; `publish_up` NULL or <= now and `publish_down` NULL or > now (UTC); `a.access` and `c.access` in the guest levels; `a.language` in (site language, `*`); `c.extension = 'com_content'`, `c.published = 1`, `c.lft > 0 AND c.rgt > c.lft` (a category outside the nested set fails closed); and `NOT EXISTS` an ancestor-or-self category (`anc.lft <= c.lft AND anc.rgt >= c.rgt AND anc.parent_id > 0`) that is unpublished or outside the guest levels, so a published category under an unpublished parent leaks nothing. Relies on a consistent nested set.
- Membership: `a.catid IN (ids)`, or for `includeSubcategories` an `EXISTS` on a collection category whose lft/rgt encloses `c`. No categories: `1 = 0`.
- Events window: local midnight of `from` and of the day after `to` (site timezone) converted to UTC in PHP, no `CONVERT_TZ`. Condition `start IS NOT NULL AND (start >= from OR endDate >= fromDate) AND start < toNext`. End date: `EXISTS` on `#__fields_values` of the `endDateField` whose first 10 characters match `^[0-9]{4}-[0-9]{2}-[0-9]{2}$` and are >= `fromDate`, so blank, `0000-00-00` and unparseable values count as no end date. `field:<name>` start: the first 10 characters of that field (same pattern) compared with local date strings; an unknown or non-public start field gives an empty page.
- Tags filter: aliases must be published, guest-accessible children of `tagGroupParentIds`, else `InvalidArgumentException`; one `EXISTS` per group (OR inside, AND between groups).
- Search: `title`, `introtext`, `fulltext`, `metadesc` `LIKE $db->quote('%' . $db->escape($term, true) . '%', false)`, with backslashes doubled first (a lone `\` would otherwise escape the trailing `%`).
- Fields (output and date filtering) follow core `FieldsModel`: field and its group (if `group_id` > 0) published and in the guest levels (`LEFT JOIN #__fields_groups`, a missing group fails closed), and `fieldAssigned()`: no `#__fields_categories` rows, a row for category 0, or a row for the item's category or an ancestor (lft/rgt).
- `ItemRow::$fieldValues`: only such `com_content.article` fields named in `exposedFields` or the event mapping of the collections the item is in (a list when a field has several values). `$tags`: published, guest-accessible tags (`#__contentitem_tag_map`, type `com_content.article`). `$collections`: names of the requested collections the item is in (extra to the plan, for `get_item`).
- Field-value joins compare `fv.item_id` (varchar) with `a.id` without a cast length: `CAST(… AS CHAR(n))` clashed with the column collation on MariaDB (`Illegal mix of collations`).
- Integration tests: `bash tests/integration/run.sh` stages `tests/integration/` and the plugin `src/` in `<ddev project>/publicmcp-tests/` (outside the docroot, removed afterwards) and runs each `*Test.php` with `ddev exec`. Site: `PUBLICMCP_JOOMLA_DIR`, default the `oeteldonk-cr` copy. `Fixture` inserts only `publicmcp-fixture-*` rows (categories/tags above the current max `rgt`, so existing rows never move) and deletes exactly those in `finally`.
- `EventDates::from(ItemRow, EventMapping, tz, locale)` (Joomla-free, `tests/unit/EventDatesTest.php`) returns `start_date`, `end_date`, `start_time`, `end_time`, `when`, `location`. Start like the repository: `created`/`publish_up` UTC to the local date; `field:<name>` first 10 chars, taken as local. A field start that is no real date (blank, missing, `0000-00-00`, `2026-02-30`) gives `start_date` null (`?string`), `end_date` null and `when` `''`: no invented date; `upcoming()` excludes it too (the start expression yields NULL unless the value matches the date pattern and is > `0000-00-00`). An unknown start source throws `InvalidArgumentException`. End date: only a real date >= start, else null. Times are raw trimmed text, never parsed, inserted literally in `when` (`za 14 februari 2026, 20:00–23:00`; multi-day `vr 13 – zo 15 februari 2026`; an end time without start time is left out). Date names via `IntlDateFormatter` (weekday dot stripped), else English via `DateTimeImmutable::format`. Location: non-empty location fields, deduped, joined with `, `.

## Article text (`src/Content/TextRenderer.php`)

- Joomla-free (callables injected), unit-tested in `tests/unit/TextRendererTest.php`. `markdown(ItemRow)` order: (1) the prepare callable (HTML a listener set, or null) else `introtext . fulltext`; (2) plugin tags `/\{[a-z][^{}\n]{0,200}\}/i` removed (also from listener HTML); (3) only when `$hasAllowedPlugins`, the content-plugin runner; (4) `sanitise()`: DOM pass that drops HTML comments, the `href` of links and the whole image (alt text stays) whose URL has a scheme other than http, https, mailto or tel; the URL is entity-decoded (HTML5 named entities too) until stable and stripped of whitespace/control chars first, and counts as relative only without a colon before the first `/`, `?` or `#`; tag stripping repeats until stable; (5) `league/html-to-markdown` with agentready's options except `remove_nodes = script style iframe form`, plus `TableConverter`, then a small tidy.
- `summary(ItemRow, int $maxChars = 300)`: the Markdown with its syntax stripped, whitespace collapsed, cut on a word boundary plus `…` (so at most `$maxChars + 1` characters).
- Wiring in `PublicMcp::textRenderer()` (called by the tools): the prepare callable dispatches a generic `Joomla\Event\Event` `onPublicMcpPrepareArticleText` (`article` = ItemRow, `html` = null; a listener sets `html`) on the plugin's dispatcher. The runner uses a private `Joomla\Event\Dispatcher`, imports only the allowlisted content plugins into it (`PluginHelper::importPlugin('content', $name, true, $dispatcher)`) and dispatches `onContentPrepare` (context `com_content.article`). Param `allowed_content_plugins` (textarea, default empty) via `PublicMcp::parsePluginNames()` (names `[a-z0-9_]{1,64}`, split on whitespace/commas). Event contract: README.
- A throwing listener falls back to `introtext . fulltext`, a throwing plugin keeps the unprocessed HTML; both go to the optional `$onError` callable (the plugin logs a WARNING in category `plg_system_publicmcp`). The private dispatcher is built once per instance (`contentDispatcher()`): PluginHelper caches imports by the dispatcher's object hash, so a fresh one per article would stop the plugins after the first. `PluginHelper` only loads plugins that are enabled in Joomla, so an allowlisted but disabled plugin does nothing.
- The runner is not unit-tested (needs Joomla). `textRenderer()` does `require_once vendor/autoload.php` itself: Joomla's autoloader only knows the plugin namespace, so `league/html-to-markdown` was not found inside Joomla before.

## Tools (`src/Tools/`, `src/Cache/`)

- Joomla-free, unit-tested in `tests/unit/ToolsTest.php` (fake `ContentSource`, through `McpServer`) and `ResponseCacheTest.php`. `ContentSource` is the interface of `ContentRepository`: `latest`, `upcoming`, `search`, `find`, plus `tagGroups(Collection)` (published, guest-accessible group parents with their children, `lft` order) and `fieldLabels(names)` (same field rules as the values).
- `ToolContext`: source factory (the repository is built on the first tool call, never for `tools/list`), collections, `ItemPresenter`, `maxResults` (param `max_results`, clamped 1..100), site tz, now, translator `fn(key, ...args)` (plugin: `Text::sprintf('PLG_SYSTEM_PUBLICMCP_' . key)`, strings in both `.ini`), logger.
- `AbstractTool::call()`: unknown argument names -> error; `ToolException` is the user message; any other `Throwable` is logged and becomes `ERROR_INTERNAL` (no exception text leaves). Checks: collection (error lists valid names), `limit` (absent = max, above max capped, < 1 or non-integer error), `cursor` (`Cursor::decode`: canonical base64 of 0..100000, else error), dates (`YYYY-MM-DD` + `checkdate`).
- `list_collections` (`properties: {}`): `{collections: [{name, title, description, type, tag_groups}]}`. `search`: `query` trimmed 1..200, optional `collection`, `limit`, `cursor`. `list_items`: `collection`; events: `from` default today (site tz), `to`, `tags` (max 20, checked against `tagGroups()`, error lists valid aliases; on articles an error) via `upcoming()`; articles: `from`/`to` on the publication date via `latest()`; `from` after `to` is an error. `get_item`: `id` -> `find()` over all collections, else `ERROR_NOT_FOUND` ("Niet gevonden.").
- Lists: structured `{items, next_cursor}`; text is one Markdown line per item (`- **title** — when|date — location — url (id N)`, the date left out when unknown) plus a "more results" line with the cursor. Item: `id, title, url, collection, date, summary, tags` (aliases); events add the `EventDates` keys and `date = start_date` (may be null, Ruling 6). `get_item` adds `text` (Markdown; `ItemPresenter::absolutise()` makes relative link/image targets absolute against `Uri::root()`, `/x` against its origin; absolute, `//` and `#` targets stay) and `fields` (only the collection's `exposedFields` with a value, keyed by field label; always a JSON object). URL: `Route::link('site', RouteHelper::getArticleRoute(id:alias, catid, language), false, TLS_IGNORE, true)`. Summary: `TextRenderer::summary()`, else the meta description.
- Instructions (`initialize` and `server/discover`): `server_description`, then `ListCollectionsTool::instructions()` (one line per collection).
- Cache: `CachedTool` wraps each tool; it caches the serialised `ToolResult` (not the HTTP response) with `ResponseCache::remember(sha1(name . json(arguments)))` in Joomla cache group `plg_system_publicmcp` (caching forced on, lifetime `cache_minutes`; 0 = off). Same result in both eras, so no era in the key. Errors are never cached; storage failures fail open. `onContentAfterSave`, `onContentChangeState`, `onContentAfterDelete`, `onCategoryChangeState` and `onExtensionAfterSave` (this plugin) empty the group.
- Logging: `PublicMcp::log()` registers a text-file logger `administrator/logs/plg_system_publicmcp.php` for the category once per request (without it Joomla drops `Log::add` entries).
