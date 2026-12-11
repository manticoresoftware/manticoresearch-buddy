<?php declare(strict_types=1);

/*
  Copyright (c) 2024, Manticore Software LTD (https://manticoresearch.com)

  This program is free software; you can redistribute it and/or modify
  it under the terms of the GNU General Public License version 3 or any later
  version. You should have received a copy of the GPL license along with this
  program; if you did not, you can find it at http://www.gnu.org/
*/

namespace Manticoresearch\Buddy\Base\Plugin\Sharding;

use ErrorException;
use Manticoresearch\Buddy\Core\Process\BaseProcessor;
use Manticoresearch\Buddy\Core\Tool\Buddy;

final class Processor extends BaseProcessor {
	/** Native errno Swoole reports when the pipe to the processor process is full: EAGAIN = EWOULDBLOCK = 11. */
	private const WRITE_BACKPRESSURE_ERRNO = 11;

	/**
	 * The whole native warning Swoole\Process::write() raises on that errno, e.g.
	 * "Swoole\Process::write(): write() failed, Error: Resource temporarily unavailable[11]".
	 */
	private const WRITE_BACKPRESSURE_WARNING = '/^Swoole\\\\Process::write\(\): write\(\) failed, Error: .+\['
		. self::WRITE_BACKPRESSURE_ERRNO . '\]$/';

	protected Operator $operator;
	protected int $tickerId;

	/** Whether the ongoing backpressure episode is already reported, so a full pipe does not spam the log. */
	private bool $pingBackpressureReported = false;

	/**
	 * Start the processor
	 * @return array<array{0:callable,1:int}>
	 */
	public function start(): array {
		Buddy::debugvv('Starting sharding processor');
		return [[fn() => $this->dispatchPing(), 1]];
	}

	/**
	 * Dispatch the periodic ping to the processor process
	 *
	 * The ping is fire-and-forget and safely deferrable, so the native backpressure warning of a full pipe
	 * must not kill the worker: we report the episode once and let the next scheduled tick try again.
	 * Every other failure keeps its original semantics.
	 * @return void
	 */
	private function dispatchPing(): void {
		try {
			$this->execute('ping');
		} catch (ErrorException $e) {
			$isBackpressure = $e->getSeverity() === E_WARNING
				&& preg_match(self::WRITE_BACKPRESSURE_WARNING, $e->getMessage()) === 1;
			if (!$isBackpressure) {
				throw $e;
			}

			if (!$this->pingBackpressureReported) {
				$this->pingBackpressureReported = true;
				Buddy::warning(
					'Sharding ping was not delivered: the processor pipe is full (EAGAIN), the next tick will retry'
				);
			}

			return;
		}

		$this->pingBackpressureReported = false;
	}

	/**
	 * Stop the processor
	 * @return void
	 */
	public function stop(): void {
		Buddy::debugvv('Stopping sharding processor');
		parent::stop();
	}

	/**
	 * We execute this method in thread periodically
	 * @return bool
	 */
	public function ping(): bool {
		$operator = $this->getOperator();
		$nodeId = $operator->node->id;
		$hasSharding = $operator->hasSharding();
		$sharded = $hasSharding ? 'yes' : 'no';
		Buddy::debugvv("Node ID: $nodeId");
		Buddy::debugvv("Sharded: $sharded");

		// Do nothing when sharding is disabled
		if (!$operator->hasSharding()) {
			return false;
		}

		// Do nothing if the cluster is not synced yet
		$cluster = $operator->getCluster();
		if (!$cluster->isActive()) {
			Buddy::info('Cluster is syncing');
			return false;
		}

		// Only gate queue processing on internal-cluster readiness for ordinary
		// work. During an in-flight rebalance/failover we must keep processing the
		// queue even while some internal clusters are non-primary, otherwise the
		// queued bootstrap/drop/recreate steps can never run and the rebalance
		// deadlocks forever.
		if ($operator->getQueue()->hasPending($operator->node)
			&& !$operator->hasInFlightRebalance()
			&& !Cluster::areAllShardingClustersPrimary($this->client->getSystemClient())
		) {
			return false;
		}

		$operator->processQueue();

		// heartbeat and mark current node state
		$operator->heartbeat()->checkMaster();

		// If this is not master
		/** @var string */
		$master = $operator->state->get('master');
		Buddy::debugvv("Master: $master");
		if ($master !== $nodeId) {
			return false;
		}

		// Next only on master
		$operator->checkRebalanceStatus();
		$operator->checkBalance();

		return false;
	}

	/**
	 * Process the shard event and create table routines
	 * @param  mixed ...$args
	 * @return void
	 */
	public function shard(mixed ...$args): void {
		/** @var array{table:array{cluster:string,name:string,structure:string,extra:string},shardCount:int,replicationFactor:int} $args */
		$this->getOperator()->shard(...$args);
	}

	/**
	 * Process the drop event
	 * @param  mixed ...$args
	 * @return void
	 */
	public function drop(mixed ...$args): void {
		/** @var array{table:array{cluster:string,name:string}} $args */
		$this->getOperator()->drop(...$args);
	}

	/**
	 * Validate the final status of the sharded table
	 * @param string $table
	 * @return bool True when is done and false when need to repeat
	 */
	public function status(string $table): bool {
		if ($this->getOperator()->hasSharding()) {
			return $this->getOperator()->checkTableStatus($table);
		}
		Buddy::debugvv("Sharding: no sharding detected while checking table status of {$table}");
		// In case nothing happened, keep running
		return false;
	}

	/**
	 * Lazy loader for operator that creates it on the first run and returns its instance
	 * @return Operator
	 */
	protected function getOperator(): Operator {
		if (!isset($this->operator)) {
			// Background sharding work has no requesting user and operates on
			// system.* tables, so it runs as the trusted Buddy user
			$this->operator = new Operator($this->client->getSystemClient(), '');
		}
		return $this->operator;
	}
}
