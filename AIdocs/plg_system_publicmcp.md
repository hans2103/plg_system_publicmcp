# Package and system plugin: publicmcp

### History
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
