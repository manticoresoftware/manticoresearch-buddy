<?php declare(strict_types=1);

/*
 Copyright (c) 2026, Manticore Software LTD (https://manticoresearch.com)

 This program is free software; you can redistribute it and/or modify
 it under the terms of the GNU General Public License version 2 or any later
 version. You should have received a copy of the GPL license along with this
 program; if you did not, you can find it at http://www.gnu.org/
 */

use Manticoresearch\Buddy\Base\Lib\MetricThread;
use Manticoresearch\Buddy\Core\ManticoreSearch\Client;
use Manticoresearch\Buddy\Core\ManticoreSearch\Response;
use Manticoresearch\Buddy\Core\Tool\ConfigManager;
use Manticoresearch\BuddyTest\Lib\TelemetrySpyHttpsWrapper;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Swoole\Process;
use Swoole\Table;

final class TelemetryBackpressureTest extends TestCase {

	private const WRITERS = 3;
	private const EVENTS_PER_WRITER = 10000;
	private const TIMEOUT_SECONDS = 10;

	public function testEventsSurviveSlowTelemetrySend(): void {
		// Use a fresh CLI process instead of PHPUnit's process isolation: Buddy's
		// error handler turns the isolated runner's rewind(STDOUT) warning into an exception.
		if (getenv('BUDDY_TELEMETRY_BACKPRESSURE_CHILD') === '1') {
			$this->runScenario();
			return;
		}

		$root = dirname(__DIR__, 4);
		$command = 'BUDDY_TELEMETRY_BACKPRESSURE_CHILD=1 '
			. escapeshellarg(PHP_BINARY) . ' -d memory_limit=4G '
			. escapeshellarg($root . '/vendor/bin/phpunit')
			. ' --do-not-cache-result --colors=never --configuration '
			. escapeshellarg($root . '/phpunit.xml') . ' '
			. escapeshellarg(__FILE__) . ' 2>&1';
		$output = [];
		$exitCode = 0;
		exec($command, $output, $exitCode);
		$result = implode(PHP_EOL, $output);
		self::assertSame(0, $exitCode, $result);
		self::assertStringContainsString('OK (1 test,', $result);
	}

	private function runScenario(): void {
		ConfigManager::set('TELEMETRY', '1');
		ConfigManager::set('TELEMETRY_PERIOD', '0');
		$this->mockDaemon();

		// Initialize the worker before forking, just as Buddy does.
		$thread = MetricThread::instance();
		$tickers = $thread->start();
		self::assertCount(1, $tickers);
		$snapshot = $tickers[0][0];

		$gate = new Table(64);
		$gate->column('ready', Table::TYPE_INT);
		self::assertTrue($gate->create());
		$gate->set('send', ['ready' => 0]);

		$workers = [];
		$exits = [];
		self::assertTrue(stream_wrapper_unregister('https'));
		self::assertTrue(stream_wrapper_register('https', TelemetrySpyHttpsWrapper::class));
		try {
			for ($i = 0; $i < self::WRITERS; $i++) {
				$worker = self::makeWriter($gate);
				$pid = $worker->start();
				self::assertIsInt($pid);
				$workers[$pid] = $worker;
			}

			// Keep the first POST open until every writer has finished.
			// The old per-event pipe writes would fill the pipe during this wait.
			TelemetrySpyHttpsWrapper::$onOpen = static function () use ($gate, &$workers, &$exits): void {
				$gate->set('send', ['ready' => 1]);
				$exits = self::waitForWriters($workers);
			};
			buddy_metric('backpressure_event');
			$snapshot();

			self::assertSame(
				array_fill(0, self::WRITERS, [0, 0]),
				$exits,
				'All writers must finish successfully while telemetry is blocked'
			);
			self::assertSamples('backpressure_event', 1);
			self::assertSamples('backpressure_writer', 0);

			TelemetrySpyHttpsWrapper::$onOpen = null;
			$snapshot();
			self::assertSamples('backpressure_event', self::WRITERS * self::EVENTS_PER_WRITER);
			self::assertSamples('backpressure_writer', self::WRITERS);

			// The next snapshot must not resend any of the events.
			$snapshot();
			self::assertSamples('backpressure_event', 0);
			self::assertSamples('backpressure_writer', 0);
		} finally {
			TelemetrySpyHttpsWrapper::$onOpen = null;
			stream_wrapper_restore('https');
			foreach (array_keys($workers) as $pid) {
				Process::kill($pid, SIGKILL);
			}
			for ($i = 0; $i < sizeof($workers); $i++) {
				Process::wait();
			}
		}
	}

	private function mockDaemon(): void {
		$client = $this->getMockBuilder(Client::class)
			->disableOriginalConstructor()
			->onlyMethods(['sendRequest'])
			->getMock();
		$client->method('sendRequest')->willReturnCallback(
			static function (string $query): Response {
				$data = match ($query) {
					'SHOW STATUS' => [['Counter' => 'version', 'Value' => '1.0']],
					'SHOW SETTINGS' => [['Setting_name' => 'searchd.data_dir', 'Value' => '']],
					default => [],
				};
				$body = json_encode(
					[['data' => $data, 'total' => sizeof($data), 'error' => '', 'warning' => '']],
					JSON_THROW_ON_ERROR
				);
				return Response::fromBody($body);
			}
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with('manticoreClient')->willReturn($client);
		MetricThread::setContainer($container);
	}

	private static function makeWriter(Table $gate): Process {
		return new Process(
			static function (Process $worker) use ($gate): void {
				$deadline = microtime(true) + self::TIMEOUT_SECONDS;
				while ($gate->get('send', 'ready') !== 1) {
					if (microtime(true) >= $deadline) {
						$worker->exit(1);
						return;
					}
					usleep(1000);
				}
				for ($i = 0; $i < self::EVENTS_PER_WRITER; $i++) {
					buddy_metric('backpressure_event');
				}
				buddy_metric('backpressure_writer');
				$worker->exit(0);
			},
			false,
			0
		);
	}

	/**
	 * @param array<int,Process> $workers
	 * @return array<array{int,int}>
	 */
	private static function waitForWriters(array &$workers): array {
		$exits = [];
		$deadline = microtime(true) + self::TIMEOUT_SECONDS;
		while ($workers && microtime(true) < $deadline) {
			/** @var array{pid:int,code:int,signal:int}|false $result */
			$result = Process::wait(false);
			if ($result === false) {
				usleep(1000);
				continue;
			}
			unset($workers[$result['pid']]);
			$exits[] = [$result['code'], $result['signal']];
		}
		return $exits;
	}

	private static function assertSamples(string $name, int $expected): void {
		$opts = TelemetrySpyHttpsWrapper::$contextOptions;
		/** @var array<string,mixed> $http */
		$http = $opts['http'];
		self::assertIsString($http['content']);
		$body = gzdecode($http['content']);
		self::assertIsString($body);
		preg_match_all('/^' . $name . '_total\{[^\n]*\} ([^\n]+)$/m', $body, $matches);
		self::assertSame(array_fill(0, $expected, '1.000000'), $matches[1], $name);
	}
}
