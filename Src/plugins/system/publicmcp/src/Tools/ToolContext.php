<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Tools;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use HKweb\Plugin\System\PublicMcp\Config\Collection;
use HKweb\Plugin\System\PublicMcp\Content\ContentRepository;
use HKweb\Plugin\System\PublicMcp\Content\ContentSource;

/**
 * What every tool shares: the content source (built lazily, so tools/list never touches the
 * database), the collections, the presenter, the result limit, messages and error logging.
 *
 * @since  26.49.1
 */
final class ToolContext
{
	/** @var  callable(): ContentSource */
	private $sourceFactory;

	/** @var  callable(string, string...): string */
	private $translate;

	/** @var  callable(\Throwable): void|null */
	private $logger;

	private ?ContentSource $source = null;

	/** Largest page size a client gets, 1..ContentRepository::MAX_LIMIT. */
	public readonly int $maxResults;

	/**
	 * @param   callable                   $sourceFactory  fn(): ContentSource, called at most once.
	 * @param   array<string, Collection>  $collections    The configured collections by name.
	 * @param   ItemPresenter              $presenter      Turns rows into output.
	 * @param   int                        $maxResults     The max_results param.
	 * @param   \DateTimeZone              $tz             Site timezone.
	 * @param   \DateTimeImmutable         $now            The current moment.
	 * @param   callable                   $translate      fn(string $key, string ...$args): string, user-facing messages.
	 * @param   callable|null              $logger         fn(\Throwable): void, told about unexpected failures.
	 * @param   ItemLocator|null           $locator        Finds the item behind a URL.
	 *
	 * @since   26.49.1
	 */
	public function __construct(
		callable $sourceFactory,
		public readonly array $collections,
		public readonly ItemPresenter $presenter,
		int $maxResults,
		public readonly \DateTimeZone $tz,
		public readonly \DateTimeImmutable $now,
		callable $translate,
		?callable $logger = null,
		public readonly ?ItemLocator $locator = null
	) {
		$this->sourceFactory = $sourceFactory;
		$this->translate     = $translate;
		$this->logger        = $logger;
		$this->maxResults    = max(1, min($maxResults, ContentRepository::MAX_LIMIT));
	}

	/**
	 * The content source, built on first use.
	 *
	 * @return  ContentSource
	 *
	 * @since   26.49.1
	 */
	public function source(): ContentSource
	{
		return $this->source ??= ($this->sourceFactory)();
	}

	/**
	 * A user-facing message.
	 *
	 * @param   string  $key   Message key (suffix of PLG_SYSTEM_PUBLICMCP_).
	 * @param   string  ...$args  Values for the placeholders.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	public function t(string $key, string ...$args): string
	{
		return (string) ($this->translate)($key, ...$args);
	}

	/**
	 * Reports an unexpected failure; never throws.
	 *
	 * @param   \Throwable  $e  The failure.
	 *
	 * @return  void
	 *
	 * @since   26.49.1
	 */
	public function log(\Throwable $e): void
	{
		if ($this->logger === null) {
			return;
		}

		try {
			($this->logger)($e);
		} catch (\Throwable) {
			// Logging must never break a request.
		}
	}

	/**
	 * Today in the site timezone, YYYY-MM-DD.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	public function today(): string
	{
		return $this->now->setTimezone($this->tz)->format('Y-m-d');
	}
}
