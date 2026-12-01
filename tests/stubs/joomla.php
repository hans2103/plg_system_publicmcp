<?php

declare(strict_types=1);

/**
 * Minimal stand-ins for the Joomla classes the plugin class extends, so the unit tests can load it
 * without Joomla. Only what the tests need; never loaded inside Joomla.
 */

namespace Joomla\Event {
	if (!interface_exists(SubscriberInterface::class, false)) {
		interface SubscriberInterface
		{
			public static function getSubscribedEvents(): array;
		}
	}

	if (!interface_exists(DispatcherInterface::class, false)) {
		interface DispatcherInterface
		{
		}
	}
}

namespace Joomla\CMS\Plugin {
	if (!class_exists(CMSPlugin::class, false)) {
		abstract class CMSPlugin
		{
			public function __construct(&$subject = null, $config = [])
			{
			}
		}
	}
}
