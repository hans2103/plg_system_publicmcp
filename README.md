# Public MCP for Joomla

A public, read-only [MCP](https://modelcontextprotocol.io) endpoint for Joomla content: events (agenda), news and any other article collection. AI assistants (Claude, ChatGPT and other MCP clients) can search and read what an anonymous visitor sees on the site, and nothing else.

- Read-only: no tool writes anything, there is no authentication and the endpoint keeps no MCP sessions.
- Only published, publicly accessible content in the site language: article state, publish window, access level and language, and the same for the category and every parent category.
- Only custom fields that a collection explicitly releases.

Requirements: Joomla 5.3.3+ (Joomla 6 ready), PHP 8.1+.

## What it serves

| URL | Answer |
|---|---|
| `POST /mcp` | The MCP endpoint (Streamable HTTP, JSON responses, stateless). Speaks MCP 2026-07-28 (`server/discover`, `_meta` per request) and the older versions 2025-11-25, 2025-06-18 and 2025-03-26 (`initialize`). `GET` gives 405, `OPTIONS` 204. |
| `GET /.well-known/mcp/server-card.json` | The MCP server card (name, description, version, endpoint URL), for discovery. |

### Tools

| Tool | What it does |
|---|---|
| `list_collections` | Lists the configured collections with their description and, for events, the tag groups that can filter them. |
| `search` | Full-text search (title, text, meta description) in one or all collections. Term 1–200 characters. |
| `list_items` | Lists a collection: for events the upcoming items from `from` (default today, site timezone) to `to`, filtered by tags (OR within a tag group, AND between groups); for articles the newest first. Paged with `limit` and `cursor`. |
| `get_item` | One item in full: title, URL, dates, tags, the text as Markdown and the released fields. |

Every result carries the canonical article URL. Results go out as Markdown text plus structured JSON.

## Settings

| Setting | Default | Meaning |
|---|---|---|
| Server name / Instructions for clients | `Public MCP` / empty | What the server reports to clients; the instructions tell the assistant what the site offers. |
| Registry name (server card) | derived from the host | Optional `namespace/name` for the card, for example `org.oeteldonk/mcp`. |
| Maximum results per call | 20 | Upper limit per call (at most 100). |
| Cache (minutes) | 5 | How long tool results are cached. 0 turns the cache off. |
| Requests per minute per IP | 60 | Rate limit per client IP (IPv6 per /64). 0 turns it off. |
| Client IP header | empty | Header with the visitor IP behind a proxy, see "Client IP behind a proxy". |
| Allowed origins | empty | Browser clients that may call `/mcp` (CORS). Requests without an `Origin` header (AI connectors, curl) always pass; other origins get 403. |
| Allowed content plugins | empty | Content plugins that may run over article text (see "Article text"). |
| Collections | none | What the endpoint exposes. Nothing is exposed until you add one. |

### Collections

A collection is a named set of categories. Per collection:

- **Name** (`agenda`, `nieuws`; what clients use), **title** and **description** (the assistant reads it to decide when to use the collection).
- **Type**: `articles` (plain items, newest first) or `events` (agenda items with dates).
- **Categories**, optionally with their subcategories.
- **Exposed fields**: the custom fields that may leave the site, comma separated. Values are made readable by type: list, radio and checkbox fields give their option text, calendar fields a local date (or date and time), editor fields Markdown, media fields the absolute image URL. User and subform fields are left out. Labels are translated when they are language constants. Expose plain fields only: what you list is public.
- For events: **start date source** (created date, start publishing, or a custom field), an optional **end date field**, **start/end time fields** (text, passed on literally), **location fields** and **tag groups** (parent tags whose children are the filter values).

Date fields are read in the format Joomla stores them in. A calendar field is stored in UTC (14 February entered in Europe/Amsterdam is stored as `2026-02-13 23:00:00`) and is converted to the site timezone; a text field is read as the local date it holds. A multi-day event stays in `list_items` up to and including its end date.

Example for an agenda: name `agenda`, type events, category Agenda, start date source "Created date", end date field `edate`, start time field `stime`, end time field `etime`, location field `location`, exposed fields `prijs, uitverkocht, ticketsale-start`, tag groups "Organisator" and "Doelgroep".

## Before you enable it on a public site

Work through this list in order. The plugin is installed disabled on purpose.

1. **Set `live_site`** (Global Configuration → Server → Website URL). Without it Joomla derives URLs from the request Host header, so item links and the server card would follow a foreign Host. The card is sent with `Vary: Host` and the cache key includes the site root, but `live_site` is the real fix.
2. **Route `/.well-known/mcp/` to Joomla, before enabling the plugin.** The server card is answered by the plugin. If the webserver serves `/.well-known/` as static files (CloudPanel does by default), the card URL returns 404 from nginx. Put this location **inside** the existing `location ^~ /.well-known/ { … }` block of the vhost, as its first nested location:

   ```nginx
   location ^~ /.well-known/ {
     auth_basic off;
     allow all;
     ## MCP server card (plg_system_publicmcp) comes from Joomla, not from disk.
     location ^~ /.well-known/mcp/ {
       try_files $uri /index.php?$args;
     }
     # … the block's other nested locations stay as they are
   }
   ```

   - The nested `^~` wins over a nested regex such as `location ~ \.(json|md)$`, which would otherwise catch `server-card.json` and return a static 404.
   - `try_files` falls back to `/index.php`; Joomla still sees the original path in `REQUEST_URI`, so the plugin recognises the card URL.
   - **CloudPanel keeps its own copy of each vhost** (database `site.vhost_template`). Change the vhost in the dashboard (Sites → the site → Vhost), or update both the file in `/etc/nginx/sites-enabled/` and that database copy. If you change only the file, the next save in the dashboard undoes it.
   - Then run `nginx -t` and reload nginx.

   Before the plugin is installed, the card URL gives Joomla's own 404 page instead of nginx's. That shows the rule works.

   plg_system_agentready (setting `link_mcp_server_card`, on by default) advertises the card in a `Link: rel="describedby"` header as soon as this plugin is enabled, so the rule must be in place first. Check after enabling: `curl -sI https://<site>/.well-known/mcp/server-card.json` returns `200`.
3. **Real client IP.** Behind Cloudflare or another proxy, `REMOTE_ADDR` is the proxy's address, so all visitors behind one edge would share one rate-limit bucket. Preferred: let nginx restore the real IP with `real_ip_header CF-Connecting-IP;` and `set_real_ip_from` for each [Cloudflare range](https://www.cloudflare.com/ips/), and leave "Client IP header" empty. Only set "Client IP header" to `CF-Connecting-IP` when the origin accepts traffic from Cloudflare alone (firewall); otherwise anyone who reaches the server directly can fake the header and bypass the limit.
4. **Keep `/mcp` out of the HTML edge cache.** Responses carry `Cache-Control: no-store`, but a CDN rule that caches HTML regardless (Cloudflare Cache Rule "eligible for cache") must exclude the path `/mcp`.
5. **Let the AI connectors through.** Claude and ChatGPT call `/mcp` from their own backends (user agents such as `Claude-User` and `ChatGPT-User`), not from the visitor's browser. Check that Cloudflare AI Crawl Control, Bot Fight Mode, JavaScript detections and WAF rules allow a `POST` to `/mcp` from them. A block on AI training crawlers must not block these user-triggered fetchers.
6. **Rate limit.** The plugin limits per IP (default 60 per minute). A batch request (protocol 2025-03-26) holds at most 10 messages, and each tool call in it counts against the limit. An extra Cloudflare rate-limiting rule on `/mcp` is a good second line.
7. **Enable the plugin**, configure at least one collection, and test with `curl` and with a real Claude and ChatGPT connector.

### Operating notes

- **Sessions.** Joomla starts a session before system plugins run, so each `/mcp` request can write a row in `#__session` (a metadata row while "Track Guest Session Metadata" is on, `session_metadata_for_guest`; a data row with the database session handler). The plugin removes the session cookie; Joomla's session garbage collection removes the rows. To avoid the metadata rows, set "Track Guest Session Metadata" to No; that applies to the whole site.
- **Offline.** While the site is offline (Global Configuration or `site:down`), `/mcp` and the card answer `503` with a JSON-RPC error and `Retry-After`; no content goes out.
- **Cache.** Tool results are cached for "Cache (minutes)" in Joomla's cache group `plg_system_publicmcp` (also when Joomla's own caching is off) and cleared when articles, categories, tags, fields or the plugin settings are saved. An item whose "Finish publishing" passes can stay in cached results for at most that many minutes. Rate-limit counters live in `plg_system_publicmcp_rate`, log markers in `plg_system_publicmcp_log`; "Clear expired cache" removes old entries.
- **Log.** Failures are logged (throttled, each failure site at most once per 15 minutes) to `administrator/logs/plg_system_publicmcp.php`. Clients never see exception text.
- **Errors for clients.** Over the rate limit: `429` with `Retry-After: 60`. Broken JSON: JSON-RPC `-32700`. A batch of more than 10 messages: `-32600`.

## Article text

Article text is read raw and converted to Markdown. Content plugins do **not** run by default, and plugin tags such as `{loadposition x}` or `{field 12}` are removed (the tag pattern also strips prose such as `{x}`), so a plugin cannot add fields or modules that a collection did not release. Element names of content plugins that may run anyway go in the `allowed_content_plugins` setting (default empty). HTML comments and `script`, `style`, `iframe` and `form` content are dropped, and links or images with a scheme other than http(s), mailto or tel lose their target. Relative links become absolute.

Search also finds words in intro text stored as JSON (a block editor that saves `caf\u00e9` for "café" is found with "café").

### Event `onPublicMcpPrepareArticleText`

A site can supply the HTML of an article itself (for example when the intro text is not plain HTML). The plugin dispatches a generic `Joomla\Event\Event` with these arguments:

| Argument | Type | Meaning |
|---|---|---|
| `article` | `HKweb\Plugin\System\PublicMcp\Content\ItemRow` | The article, raw from the database (`introtext`, `fulltext`, `fieldValues`, ...). |
| `html` | `null` | A listener sets this (`$event->setArgument('html', $html)`) to the **raw HTML** of the article text. |

When no listener sets a string, `introtext` followed by `fulltext` is used. The event goes to listeners of plugin groups that are already imported in the request, in practice the `system` group. Whatever the listener returns goes through the same steps as the default text: plugin tags removed, optional allowlisted content plugins, sanitising, Markdown.

## Uninstalling

Uninstalling removes the plugin and its cache groups. The log file stays.

License: GNU General Public License version 2 or later.
