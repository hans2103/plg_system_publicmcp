# Public MCP for Joomla

A public, read-only [MCP](https://modelcontextprotocol.io) endpoint for Joomla content: events (agenda), news and any other article collection. AI agents can search and read what an anonymous visitor sees on the site, and nothing else.

- Read-only: no tool writes anything, no authentication, no sessions.
- Only published, publicly accessible content in the site language.
- Only fields that a collection explicitly releases.

Status: scaffold. The endpoint itself is not built yet.

## Installing and rolling out

- **Set `live_site`** (Joomla Global Configuration, Server) on production. Without it Joomla derives URLs from the request Host header, so item links and the server card would follow a foreign Host. The card is sent with `Vary: Host`, but `live_site` is the real fix.
- **Route the discovery URL to Joomla.** The MCP server card is answered by the plugin at `/.well-known/mcp/server-card.json`. If the webserver serves `/.well-known/` as static files (CloudPanel does by default), that URL returns 404. Add to the nginx vhost, before the static `/.well-known/` rule:

  ```nginx
  location ^~ /.well-known/mcp/ { try_files $uri /index.php?$args; }
  ```

  Then check that `curl -sI https://<site>/.well-known/mcp/server-card.json` returns `200` before you enable the `link_mcp_server_card` link in plg_system_agentready, which advertises the card.
- Optional `server_registry_name` (`namespace/name`, for example `org.oeteldonk/mcp`) sets the card's registry name; empty means derived from the host.

## Article text

Article text is read raw and converted to Markdown. Content plugins do **not** run by default, and plugin tags such as `{loadposition x}` or `{field 12}` are removed (the tag pattern also strips prose such as `{x}`), so a plugin cannot add fields or modules that a collection did not release. Element names of content plugins that may run anyway go in the `allowed_content_plugins` setting (default empty). HTML comments and `script`, `style`, `iframe` and `form` content are dropped, and links or images with a scheme other than http(s), mailto or tel lose their target.

### Event `onPublicMcpPrepareArticleText`

A site can supply the HTML of an article itself (for example when the intro text is not plain HTML). The plugin dispatches a generic `Joomla\Event\Event` with these arguments:

| Argument | Type | Meaning |
|---|---|---|
| `article` | `HKweb\Plugin\System\PublicMcp\Content\ItemRow` | The article, raw from the database (`introtext`, `fulltext`, `fieldValues`, ...). |
| `html` | `null` | A listener sets this (`$event->setArgument('html', $html)`) to the **raw HTML** of the article text. |

When no listener sets a string, `introtext` followed by `fulltext` is used. The event goes to listeners of plugin groups that are already imported in the request, in practice the `system` group. Whatever the listener returns goes through the same steps as the default text: plugin tags removed, optional allowlisted content plugins, sanitising, Markdown.

Requirements: Joomla 5.3.3+ (Joomla 6 ready), PHP 8.1+.

License: GNU General Public License version 2 or later.
