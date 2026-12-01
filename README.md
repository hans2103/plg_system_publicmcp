# Public MCP for Joomla

A public, read-only [MCP](https://modelcontextprotocol.io) endpoint for Joomla content: events (agenda), news and any other article collection. AI agents can search and read what an anonymous visitor sees on the site, and nothing else.

- Read-only: no tool writes anything, no authentication, no sessions.
- Only published, publicly accessible content in the site language.
- Only fields that a collection explicitly releases.

Status: scaffold. The endpoint itself is not built yet.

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
