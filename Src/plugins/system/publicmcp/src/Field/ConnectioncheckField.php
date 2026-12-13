<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Field;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Session\Session;

/**
 * A button in the plugin settings that runs ConnectionCheck through com_ajax (PublicMcp::onAjaxPublicmcp)
 * and shows the results. It stores nothing.
 *
 * @since  __DEPLOY_VERSION__
 */
final class ConnectioncheckField extends FormField
{
	/**
	 * @var    string
	 * @since  __DEPLOY_VERSION__
	 */
	protected $type = 'Connectioncheck';

	private const SCRIPT = <<<'JS'
		document.addEventListener('click', async (event) => {
			const button = event.target.closest('[data-publicmcp-check]');

			if (!button) {
				return;
			}

			const list = document.getElementById(button.getAttribute('aria-controls'));
			const show = (results) => list.replaceChildren(...results.map((result) => {
				const item = document.createElement('li');
				const look = { ok: 'success', warning: 'warning', error: 'danger' }[result.status] ?? 'danger';

				item.className = `alert alert-${look} mb-2 py-2`;
				item.textContent = result.message;

				return item;
			}));

			button.disabled = true;
			list.replaceChildren();

			try {
				const response = await fetch(button.dataset.publicmcpCheck, {
					method: 'POST',
					headers: { 'X-CSRF-Token': button.dataset.token },
				});
				const json = await response.json();
				const results = json.success ? json.data?.[0] : null;

				show(Array.isArray(results) ? results : [{ status: 'error', message: json.message || button.dataset.failed }]);
			} catch {
				show([{ status: 'error', message: button.dataset.failed }]);
			} finally {
				button.disabled = false;
			}
		});
		JS;

	/**
	 * The button and the (empty) result list, or a hint while the plugin is disabled.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	protected function getInput(): string
	{
		// com_ajax only reaches enabled plugins, and /mcp only answers then.
		if (!PluginHelper::isEnabled('system', 'publicmcp')) {
			return '<p class="form-text">' . Text::_('PLG_SYSTEM_PUBLICMCP_CHECK_PLUGIN_DISABLED') . '</p>';
		}

		Factory::getApplication()->getDocument()->getWebAssetManager()
			->addInlineScript(self::SCRIPT, ['name' => 'plg_system_publicmcp.check'], ['type' => 'module']);

		$escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

		return '<button type="button" class="btn btn-secondary" id="' . $escape($this->id) . '"'
			. ' aria-controls="' . $escape($this->id) . '-results"'
			. ' data-publicmcp-check="index.php?option=com_ajax&amp;group=system&amp;plugin=publicmcp&amp;format=json"'
			. ' data-token="' . $escape(Session::getFormToken()) . '"'
			. ' data-failed="' . $escape(Text::_('PLG_SYSTEM_PUBLICMCP_CHECK_FAILED')) . '">'
			. $escape(Text::_('PLG_SYSTEM_PUBLICMCP_CHECK_BUTTON')) . '</button>'
			. '<ul class="list-unstyled mt-3" id="' . $escape($this->id) . '-results" aria-live="polite"></ul>';
	}
}
