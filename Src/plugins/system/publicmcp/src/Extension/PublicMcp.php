<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Extension;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use HKweb\Plugin\System\PublicMcp\Cache\LogThrottle;
use HKweb\Plugin\System\PublicMcp\Cache\ResponseCache;
use HKweb\Plugin\System\PublicMcp\Config\Collection;
use HKweb\Plugin\System\PublicMcp\Config\CollectionConfig;
use HKweb\Plugin\System\PublicMcp\Content\ContentRepository;
use HKweb\Plugin\System\PublicMcp\Content\ItemRow;
use HKweb\Plugin\System\PublicMcp\Content\TextRenderer;
use HKweb\Plugin\System\PublicMcp\Http\Endpoint;
use HKweb\Plugin\System\PublicMcp\Http\HttpResponse;
use HKweb\Plugin\System\PublicMcp\Http\RateLimiter;
use HKweb\Plugin\System\PublicMcp\Http\ServerCard;
use HKweb\Plugin\System\PublicMcp\Http\Transport;
use HKweb\Plugin\System\PublicMcp\Protocol\McpServer;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolInterface;
use HKweb\Plugin\System\PublicMcp\Tools\CachedTool;
use HKweb\Plugin\System\PublicMcp\Tools\GetItemTool;
use HKweb\Plugin\System\PublicMcp\Tools\ItemPresenter;
use HKweb\Plugin\System\PublicMcp\Tools\ListCollectionsTool;
use HKweb\Plugin\System\PublicMcp\Tools\ListItemsTool;
use HKweb\Plugin\System\PublicMcp\Tools\SearchTool;
use HKweb\Plugin\System\PublicMcp\Tools\ToolContext;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Event\Content\ContentPrepareEvent;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\Event\Model\BeforeSaveEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Content\Site\Helper\RouteHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\Dispatcher;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;

/**
 * Public MCP: a public, read-only MCP endpoint for Joomla content.
 *
 * @since  26.49.0
 */
final class PublicMcp extends CMSPlugin implements SubscriberInterface
{
	/** @var array<string, Collection>|null Parsed collections, memoised per request. */
	private ?array $collections = null;

	/** @var Dispatcher|null Private dispatcher holding only the allowlisted content plugins, built once per request. */
	private ?Dispatcher $contentDispatcher = null;

	/** Cache group that holds the rate limit counters. */
	private const RATE_GROUP = 'plg_system_publicmcp_rate';

	/** Cache group that holds the log throttle markers. */
	private const LOG_GROUP = 'plg_system_publicmcp_log';

	/** A distinct log message is written at most once per this many minutes. */
	private const LOG_THROTTLE_MINUTES = 15;

	/**
	 * Returns the events this plugin listens to.
	 *
	 * @return  array<string, string>
	 *
	 * @since   26.49.0
	 */
	public static function getSubscribedEvents(): array
	{
		return [
			'onAfterInitialise'      => 'onAfterInitialise',
			'onExtensionBeforeSave'  => 'onExtensionBeforeSave',
			'onExtensionAfterSave'   => 'onExtensionAfterSave',
			'onContentAfterSave'     => 'onContentChanged',
			'onContentChangeState'   => 'onContentChanged',
			'onContentAfterDelete'   => 'onContentChanged',
			'onCategoryChangeState'  => 'onContentChanged',
		];
	}

	/**
	 * Tells whether a request path is the MCP endpoint: exactly {base}/mcp, with or without a trailing slash.
	 *
	 * @param   string  $requestPath  The path of the request.
	 * @param   string  $basePath     The path Joomla is installed under ('' for the root).
	 *
	 * @return  boolean
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function isMcpPath(string $requestPath, string $basePath): bool
	{
		$base = rtrim($basePath, '/');
		$path = rtrim($requestPath, '/');

		return $path === $base . '/mcp' || $path === $base . '/index.php/mcp';
	}

	/**
	 * Entry point of the MCP endpoint: answers requests for /mcp and ends the request.
	 *
	 * @return  void
	 *
	 * @since   26.49.0
	 */
	public function onAfterInitialise(): void
	{
		$app = $this->getApplication();

		if (!$app->isClient('site')) {
			return;
		}

		$path = Uri::getInstance()->getPath();
		$base = Uri::base(true);

		if (self::isMcpPath($path, $base)) {
			$serve = fn (): HttpResponse => $this->serve();
			$what  = 'MCP request failed';
		} elseif (ServerCard::isCardPath($path, $base)) {
			$serve = fn (): HttpResponse => $this->serveCard();
			$what  = 'Server card failed';
		} else {
			return;
		}

		$endpoint = new Endpoint(
			fn (): bool => $this->rateLimiter()->allow($this->clientIp(), time()),
			$serve,
			static function (\Throwable $e) use ($what): void {
				self::log($what, $e);
			},
			(bool) $app->get('offline', false)
		);

		$response = $endpoint->run();

		// The 429, 500 and 503 answers come from Endpoint, not Transport: give them the CORS headers too.
		if (self::isMcpPath($path, $base) && !isset($response->headers['Access-Control-Allow-Origin'])) {
			$response = $response->withHeaders(
				Transport::corsHeaders($this->requestHeaders()['origin'] ?? null, $this->allowedOrigins(), $this->siteOrigin())
			);
		}

		$this->send($app, $response);
	}

	/**
	 * The configured extra origins (allowed_origins, one per line, without a trailing slash).
	 *
	 * @return  list<string>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function allowedOrigins(): array
	{
		$allowed = preg_split('/\R/', (string) $this->params->get('allowed_origins', '')) ?: [];

		return array_values(array_filter(array_map(static fn (string $o): string => rtrim(trim($o), '/'), $allowed)));
	}

	/**
	 * Blocks saving this plugin's settings when the collections are invalid, and tells the admin why.
	 *
	 * @param   BeforeSaveEvent  $event  The event.
	 *
	 * @return  void
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function onExtensionBeforeSave(BeforeSaveEvent $event): void
	{
		$item = $event->getItem();

		if (
			$event->getContext() !== 'com_plugins.plugin'
			|| ($item->element ?? '') !== 'publicmcp'
			|| ($item->folder ?? '') !== 'system'
		) {
			return;
		}

		$data   = (array) $event->getData();
		$params = (array) ($data['params'] ?? []);

		try {
			CollectionConfig::fromRaw($params['collections'] ?? []);
		} catch (\InvalidArgumentException $e) {
			$this->loadLanguage();
			$message = Text::sprintf('PLG_SYSTEM_PUBLICMCP_ERROR_COLLECTIONS_INVALID', $e->getMessage());

			if (method_exists($item, 'setError')) {
				$item->setError($message);
			}

			$event->addResult(false);
		}
	}

	/**
	 * Empties the tool-result cache after this plugin's settings are saved.
	 *
	 * @param   AfterSaveEvent  $event  The event.
	 *
	 * @return  void
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function onExtensionAfterSave(AfterSaveEvent $event): void
	{
		$item = $event->getItem();

		if (
			$event->getContext() === 'com_plugins.plugin'
			&& ($item->element ?? '') === 'publicmcp'
			&& ($item->folder ?? '') === 'system'
		) {
			$this->clearCache();
		}
	}

	/**
	 * Empties the tool-result cache after content was saved, (un)published, trashed or deleted.
	 *
	 * @param   Event  $event  The event (not inspected: any content change may alter what a guest sees).
	 *
	 * @return  void
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function onContentChanged(Event $event): void
	{
		$this->clearCache();
	}

	/**
	 * Empties the tool-result cache; never throws.
	 *
	 * @return  void
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function clearCache(): void
	{
		try {
			$this->responseCache()->clear();
		} catch (\Throwable $e) {
			self::log('Clearing the cache failed', $e);
		}
	}

	/**
	 * Returns the configured collections, keyed by name; an invalid configuration yields none (never throws).
	 *
	 * The reason is logged (category plg_system_publicmcp); saving an invalid configuration is blocked in the admin.
	 *
	 * @return  array<string, Collection>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function collections(): array
	{
		if ($this->collections !== null) {
			return $this->collections;
		}

		try {
			$this->collections = CollectionConfig::fromRaw($this->params->get('collections', []));
		} catch (\Throwable $e) {
			$this->collections = [];

			self::log('Invalid collections configuration', $e);
		}

		return $this->collections;
	}

	/** Name of the event a site listens to for supplying the HTML of an article. */
	public const PREPARE_EVENT = 'onPublicMcpPrepareArticleText';

	/**
	 * Builds the renderer that turns article text into Markdown (used by the tools).
	 *
	 * @return  TextRenderer
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function textRenderer(): TextRenderer
	{
		// The bundled league/html-to-markdown; Joomla's autoloader only knows the plugin namespace.
		require_once \dirname(__DIR__, 2) . '/vendor/autoload.php';

		$allowed = self::parsePluginNames((string) $this->params->get('allowed_content_plugins', ''));
		$self    = $this;

		return new TextRenderer(
			function (ItemRow $row): ?string {
				$event = new Event(self::PREPARE_EVENT, ['article' => $row, 'html' => null]);
				$this->getDispatcher()->dispatch(self::PREPARE_EVENT, $event);
				$html = $event->getArgument('html');

				return \is_string($html) ? $html : null;
			},
			static function (string $html, ItemRow $row) use ($allowed, $self): string {
				$dispatcher = $self->contentDispatcher($allowed);

				$article = (object) [
					'id'        => $row->id,
					'title'     => $row->title,
					'alias'     => $row->alias,
					'catid'     => $row->catid,
					'text'      => $html,
					'introtext' => $html,
				];

				$dispatcher->dispatch('onContentPrepare', new ContentPrepareEvent('onContentPrepare', [
					'context' => 'com_content.article',
					'subject' => $article,
					'params'  => new Registry(),
					'page'    => 0,
				]));

				return (string) $article->text;
			},
			$allowed !== [],
			static function (\Throwable $e): void {
				self::log('Article text failed', $e);
			}
		);
	}

	/**
	 * The private dispatcher with only the allowlisted content plugins, built once and kept referenced:
	 * PluginHelper caches imports by the dispatcher's object hash, which a freed object would hand on.
	 *
	 * @param   list<string>  $allowed  Plugin element names.
	 *
	 * @return  Dispatcher
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function contentDispatcher(array $allowed): Dispatcher
	{
		if ($this->contentDispatcher === null) {
			$this->contentDispatcher = new Dispatcher();

			foreach ($allowed as $name) {
				PluginHelper::importPlugin('content', $name, true, $this->contentDispatcher);
			}
		}

		return $this->contentDispatcher;
	}

	/**
	 * Parses the allowlist of content plugin element names (one per line or comma separated); anything that
	 * is not a plain element name is ignored.
	 *
	 * @param   string  $raw  The parameter value.
	 *
	 * @return  list<string>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function parsePluginNames(string $raw): array
	{
		$names = preg_split('/[\s,]+/', strtolower($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];

		return array_values(array_unique(array_filter($names, static fn (string $n): bool => preg_match('/^[a-z0-9_]{1,64}$/', $n) === 1)));
	}

	/**
	 * Builds the server and transport and handles the current request.
	 *
	 * @return  HttpResponse
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function serve(): HttpResponse
	{
		$this->loadLanguage();

		// Field labels and option texts may be language constants (of com_fields or the site's overrides).
		try {
			$language = $this->getApplication()->getLanguage();
			$language->load('com_fields', JPATH_ADMINISTRATOR);
			$language->load('com_content', JPATH_SITE);
		} catch (\Throwable $e) {
			self::log('Loading field languages failed', $e);
		}

		$collections = $this->collections();
		$server      = new McpServer(
			trim((string) $this->params->get('server_name', '')) ?: 'Public MCP',
			$this->pluginVersion(),
			ListCollectionsTool::instructions((string) $this->params->get('server_description', ''), $collections),
			...$this->tools($collections)
		);

		$ip        = $this->clientIp();
		$transport = new Transport(
			$server,
			$this->allowedOrigins(),
			$this->siteOrigin(),
			fn (int $units): bool => $this->rateLimiter()->allow($ip, time(), $units)
		);

		return $transport->handle(
			(string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
			$this->requestHeaders(),
			(string) file_get_contents('php://input', false, null, 0, Transport::MAX_BODY + 1)
		);
	}

	/**
	 * Answers the server card request: served under the same conditions as /mcp (plugin enabled,
	 * same rate limit), with the absolute endpoint URL, the configured name and description and the
	 * manifest version.
	 *
	 * @return  HttpResponse
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function serveCard(): HttpResponse
	{
		$endpoint   = rtrim(Uri::root(), '/') . '/mcp';
		$configured = trim((string) $this->params->get('server_registry_name', ''));

		if ($configured !== '' && !ServerCard::isValidName($configured)) {
			self::log('Invalid server_registry_name', new \InvalidArgumentException($configured . ' does not match namespace/name'));
			$configured = '';
		}

		if ($configured === '' && ServerCard::derivedName($endpoint) === null) {
			self::log('Server card name', new \RuntimeException('No usable host in ' . $endpoint . ', using ' . ServerCard::FALLBACK_NAME));
		}

		$card = ServerCard::build(
			trim((string) $this->params->get('server_name', '')),
			trim((string) $this->params->get('server_description', '')),
			$this->pluginVersion(),
			$endpoint,
			$configured
		);

		return ServerCard::respond((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $card);
	}

	/**
	 * Builds the four tools, each behind the result cache.
	 *
	 * Guest view levels come from Joomla's guest user group, the language is the active site language
	 * and the timezone the site's `offset` setting. The repository is only built when a tool needs it.
	 *
	 * @param   array<string, Collection>  $collections  The collections.
	 *
	 * @return  list<ToolInterface>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function tools(array $collections): array
	{
		$app      = $this->getApplication();
		$language = $app->getLanguage()->getTag();
		$now      = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		try {
			$tz = new \DateTimeZone((string) $app->get('offset', 'UTC') ?: 'UTC');
		} catch (\Throwable) {
			$tz = new \DateTimeZone('UTC');
		}

		$presenter = new ItemPresenter(
			$this->textRenderer(),
			static fn (ItemRow $row): string => Route::link(
				'site',
				RouteHelper::getArticleRoute($row->id . ':' . $row->alias, $row->catid, $row->language),
				false,
				Route::TLS_IGNORE,
				true
			),
			Uri::root(),
			$collections,
			$tz,
			str_replace('-', '_', $language),
			static fn (string $text): string => Text::_($text)
		);

		$context = new ToolContext(
			static fn (): ContentRepository => new ContentRepository(
				Factory::getContainer()->get(DatabaseInterface::class),
				Access::getAuthorisedViewLevels(0),
				$language,
				$tz,
				$now
			),
			$collections,
			$presenter,
			(int) $this->params->get('max_results', 20),
			$tz,
			$now,
			static fn (string $key, string ...$args): string => Text::sprintf('PLG_SYSTEM_PUBLICMCP_' . $key, ...$args),
			static function (\Throwable $e): void {
				self::log('Tool failed', $e);
			}
		);

		$cache   = $this->responseCache();
		$root    = Uri::root();
		$resolve = static fn (string $name, array $arguments): array => self::cacheArguments($name, $arguments, $context->today());

		return array_map(
			static fn (ToolInterface $tool): ToolInterface => new CachedTool($tool, $cache, $root, $language, $resolve),
			[new ListCollectionsTool($context), new SearchTool($context), new ListItemsTool($context), new GetItemTool($context)]
		);
	}

	/**
	 * The arguments a cached call is keyed on: list_items without `from` gets the local today it will
	 * use for events, so a result from before midnight is not served after it.
	 *
	 * @param   string                $name       Tool name.
	 * @param   array<string, mixed>  $arguments  The call arguments.
	 * @param   string                $today      Local today, YYYY-MM-DD.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function cacheArguments(string $name, array $arguments, string $today): array
	{
		if ($name === 'list_items' && \in_array($arguments['from'] ?? null, [null, ''], true)) {
			$arguments['from'] = $today;
		}

		return $arguments;
	}

	/**
	 * The tool-result cache on Joomla's cache (group plg_system_publicmcp, lifetime cache_minutes);
	 * it works also when global caching is off, and cache_minutes 0 turns it off.
	 *
	 * @return  ResponseCache
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function responseCache(): ResponseCache
	{
		$minutes = max(0, (int) $this->params->get('cache_minutes', 5));
		$cache   = Factory::getContainer()->get(CacheControllerFactoryInterface::class)->createCacheController('output', [
			'defaultgroup' => ResponseCache::GROUP,
			'caching'      => true,
			'lifetime'     => max(1, $minutes),
		]);

		return new ResponseCache(
			static fn (string $key): mixed => $cache->get($key),
			static function (string $key, string $value) use ($cache): void {
				$cache->store($value, $key);
			},
			static function () use ($cache): void {
				$cache->clean(ResponseCache::GROUP);
			},
			$minutes,
			static function (\Throwable $e): void {
				self::log('Tool cache failed', $e);
			}
		);
	}

	/**
	 * Registers a text-file logger for this plugin's category once per request
	 * (administrator/logs/plg_system_publicmcp.php); without one Joomla drops the entries.
	 *
	 * @return  void
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function registerLogger(): void
	{
		static $registered = false;

		if (!$registered) {
			$registered = true;
			Log::addLogger(['text_file' => 'plg_system_publicmcp.php'], Log::ALL, ['plg_system_publicmcp']);
		}
	}

	/**
	 * Throttle for log lines: each distinct message at most once per LOG_THROTTLE_MINUTES, with
	 * markers in Joomla cache group plg_system_publicmcp_log (caching forced on).
	 *
	 * @return  LogThrottle
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function logThrottle(): LogThrottle
	{
		$cache = Factory::getContainer()->get(CacheControllerFactoryInterface::class)->createCacheController('output', [
			'defaultgroup' => self::LOG_GROUP,
			'caching'      => true,
			'lifetime'     => self::LOG_THROTTLE_MINUTES,
		]);

		return new LogThrottle(
			static fn (string $key): bool => $cache->get($key) !== false,
			static function (string $key) use ($cache): void {
				$cache->store('1', $key);
			}
		);
	}

	/**
	 * Logs a failure with its origin (server-side only; clients never see it), throttled per
	 * LogThrottle::keyFor() (what, class, file and line; not the message). Never throws.
	 *
	 * @param   string      $what  What failed.
	 * @param   \Throwable  $e     The failure.
	 *
	 * @return  void
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function log(string $what, \Throwable $e): void
	{
		$message = $what . ': ' . \get_class($e) . ': ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')';

		try {
			if (!self::logThrottle()->allow(LogThrottle::keyFor($what, $e))) {
				return;
			}
		} catch (\Throwable) {
			// A broken throttle never stops the message.
		}

		try {
			self::registerLogger();
			Log::add($message, Log::WARNING, 'plg_system_publicmcp');
		} catch (\Throwable) {
			// Logging must never break a request.
		}
	}

	/**
	 * Returns the origin (scheme://host[:port]) of Uri::root(). That is the configured live_site when set,
	 * otherwise Joomla derives it from the request Host header.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function siteOrigin(): string
	{
		$root = new Uri(Uri::root());

		return $root->toString(['scheme', 'host', 'port']);
	}

	/**
	 * Reads the plugin version from its manifest.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function pluginVersion(): string
	{
		$xml = @simplexml_load_file(\dirname(__DIR__, 2) . '/publicmcp.xml');

		return $xml !== false && (string) $xml->version !== '' ? (string) $xml->version : '0.0.0';
	}

	/**
	 * Sends a response and ends the request.
	 *
	 * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app       The application.
	 * @param   HttpResponse                                        $response  The response.
	 *
	 * @return  never
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function send($app, HttpResponse $response): never
	{
		// Joomla starts a session before this event; an anonymous, stateless endpoint must not set its cookie.
		header_remove('Set-Cookie');
		http_response_code($response->status);

		foreach ($response->headers as $name => $value) {
			header($name . ': ' . $value, true);
		}

		echo $response->body;

		$app->close();

		exit;
	}

	/**
	 * Collects the request headers with lower-case names.
	 *
	 * @return  array<string, string>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function requestHeaders(): array
	{
		$headers = [];

		foreach ($_SERVER as $key => $value) {
			if (\is_string($value) && str_starts_with($key, 'HTTP_')) {
				$headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
			}
		}

		return $headers;
	}

	/**
	 * Returns the client IP: from the configured header when that holds a valid address, otherwise REMOTE_ADDR.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function clientIp(): string
	{
		$header = trim((string) $this->params->get('client_ip_header', ''));

		if ($header !== '') {
			$value = trim((string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $header))] ?? ''));

			if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
				return $value;
			}
		}

		return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
	}

	/**
	 * Builds the rate limiter on Joomla's cache; it works also when global caching is off.
	 *
	 * @return  RateLimiter
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function rateLimiter(): RateLimiter
	{
		$cache = Factory::getContainer()->get(CacheControllerFactoryInterface::class)->createCacheController('output', [
			'defaultgroup' => self::RATE_GROUP,
			'caching'      => true,
			'lifetime'     => 2,
		]);

		return new RateLimiter(
			static function (string $key) use ($cache): ?array {
				$value = $cache->get($key);

				return \is_string($value) && \is_array($decoded = json_decode($value, true)) ? $decoded : null;
			},
			static function (string $key, array $value) use ($cache): void {
				$cache->store((string) json_encode($value), $key);
			},
			(int) $this->params->get('rate_limit_per_minute', 60)
		);
	}
}
