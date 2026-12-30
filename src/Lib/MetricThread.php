<?php declare(strict_types=1);

/*
  Copyright (c) 2024, Manticore Software LTD (https://manticoresearch.com)

  This program is free software; you can redistribute it and/or modify
  it under the terms of the GNU General Public License version 3 or any later
  version. You should have received a copy of the GPL license along with this
  program; if you did not, you can find it at http://www.gnu.org/
*/

namespace Manticoresearch\Buddy\Base\Lib;

use Manticoresearch\Buddy\Core\ManticoreSearch\Client;
use Manticoresearch\Buddy\Core\Process\BaseProcessor;
use Manticoresearch\Buddy\Core\Tool\Buddy;
use Manticoresearch\Buddy\Core\Tool\ConfigManager;
use Psr\Container\ContainerInterface;
use Swoole\Table;

/**
 * Separate process that collects telemetry and sends it
 *
 * Every Buddy process counts its events in shared memory, and the snapshot
 * runs on a ticker inside this process. Nothing periodic or per request goes
 * through its pipe, so a slow snapshot can no longer fill the pipe and crash
 * the process that writes to it.
 */
final class MetricThread extends BaseProcessor {
	/** How often the process checks whether a snapshot is due */
	const SNAPSHOT_CHECK_SECONDS = 10;

	/** Distinct event names that fit in shared memory: one per plugin plus a few of Buddy's own */
	const MAX_EVENT_NAMES = 1024;

	/** @var static */
	protected static self $instance;

	/** @var ContainerInterface */
	// We set this on initialization (init.php) so we are sure we have it in class
	protected static ContainerInterface $container;

	/** Event counts shared by all Buddy processes, so counting needs no message */
	protected static Table $events;

	/**
	 * Setter for container property
	 *
	 * @param ContainerInterface $container
	 *  The container object to resolve the executor's dependencies in case such exist
	 * @return void
	 */
	public static function setContainer(ContainerInterface $container): void {
		self::$container = $container;
	}

	/**
	 * Get single instance of the thread for metrics
	 *
	 * It must be created before the server forks its processes,
	 * so all of them share the same event counts
	 * @return static
	 */
	public static function instance(): static {
		if (!isset(static::$instance)) {
			static::$events = new Table(static::MAX_EVENT_NAMES);
			static::$events->column('count', Table::TYPE_INT);
			static::$events->create();
			static::$instance = new static();
		}

		return static::$instance;
	}

	/**
	 * @return array<array{0:callable,1:int}>
	 */
	public function start(): array {
		if (!is_telemetry_enabled()) {
			return [];
		}

		return [[fn() => $this->snapshot(), static::SNAPSHOT_CHECK_SECONDS]];
	}

	/**
	 * Count one occurrence of the event, from any Buddy process
	 *
	 * @param string $name
	 * @return void
	 */
	public function count(string $name): void {
		static::$events->incr($name, 'count');
	}

	/**
	 * Hand the counted events to the metric and send a snapshot when it is due
	 *
	 * @return void
	 */
	private function snapshot(): void {
		/** @var Client $client */
		$client = static::$container->get('manticoreClient');
		$metric = Metric::instance($client);
		/** @var string $name */
		/** @var int $count */
		foreach (static::$events as $name => ['count' => $count]) {
			if ($count === 0) {
				continue;
			}

			// Subtract only what was read: events counted meanwhile wait for the next pass
			static::$events->decr($name, 'count', $count);
			Buddy::debugvv("metric: {$name} {$count}");
			// One sample per event, the same batch the per-event messages built before
			for ($i = 0; $i < $count; $i++) {
				$metric->add($name, 1);
			}
		}

		$metric->checkAndSnapshot(ConfigManager::getInt('TELEMETRY_PERIOD', 300));
	}
}
