<?php declare(strict_types=1);

/*
  Copyright (c) 2026, Manticore Software LTD (https://manticoresearch.com)

  This program is free software; you can redistribute it and/or modify
  it under the terms of the GNU General Public License version 3 or any later
  version. You should have received a copy of the GPL license along with this
  program; if you did not, you can find it at http://www.gnu.org/
*/

use Manticoresearch\Buddy\Base\Plugin\Sharding\Processor;
use Manticoresearch\Buddy\Core\Process\BaseProcessor;
use Manticoresearch\Buddy\Core\Process\Process;
use Manticoresearch\Buddy\Core\Process\ProcessReader;
use PHPUnit\Framework\TestCase;
use Swoole\Process as SwooleProcess;

/**
 * The ping ticker from Processor::start() must return control even when the native write warns. The
 * warning is injected via the real Buddy error handler, not a kernel failure; it goes green when dispatch survives it.
 */
final class ProcessorPingWriteTest extends TestCase {

	private const BACKPRESSURE_WARNING
		= 'Swoole\Process::write(): write() failed, Error: Resource temporarily unavailable[11]';
	private const PERMANENT_WRITE_WARNING = 'Swoole\Process::write(): write() failed, Error: Broken pipe[32]';
	private const UNRELATED_WARNING = 'Undefined variable $node';

	public function testPingDispatchCallbackSurvivesTemporaryWriteWarning(): void {
		$swooleProcess = $this->createMock(SwooleProcess::class);
		$swooleProcess->expects($this->once())
			->method('write')
			->with(ProcessReader::packMessage(['ping', []]))
			->willReturnCallback(
				static function (): void {
					buddy_error_handler(
						E_WARNING,
						'Swoole\Process::write(): write() failed, Error: Resource temporarily unavailable[11]',
						__FILE__, __LINE__
					);
				}
			);

		// The final constructor only builds the native transport replaced here, so it is skipped.
		$processor = (new \ReflectionClass(Processor::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(BaseProcessor::class, 'process'))->setValue($processor, new Process($swooleProcess));

		$callback = $processor->start()[0][0];
		$callback();
	}

	public function testBackpressureIsReportedOncePerEpisodeAndResetsAfterSuccess(): void {
		$processor = $this->makeProcessor(
			[
				self::nativeWarning(E_WARNING, self::BACKPRESSURE_WARNING),
				self::nativeWarning(E_WARNING, self::BACKPRESSURE_WARNING),
				self::nativeWarning(E_WARNING, self::BACKPRESSURE_WARNING),
				self::successfulWrite(),
				self::nativeWarning(E_WARNING, self::BACKPRESSURE_WARNING),
			]
		);
		$callback = $processor->start()[0][0];

		ob_start();
		$callback(); // First tick of the episode: reported.
		$callback(); // Same episode: nothing more is reported.
		$callback(); // Same episode: nothing more is reported.
		$callback(); // The pipe drained: the episode is over.
		$callback(); // Fresh episode: reported again.
		$output = (string)ob_get_clean();

		$this->assertSame(2, substr_count($output, '[!] '));
	}

	public function testSuccessfulPingIsUnaffected(): void {
		$processor = $this->makeProcessor([self::successfulWrite()]);
		$callback = $processor->start()[0][0];

		ob_start();
		$callback();
		$output = (string)ob_get_clean();

		$this->assertStringNotContainsString('[!] ', $output);
	}

	public function testPermanentWriteFailureIsRethrown(): void {
		$processor = $this->makeProcessor([self::nativeWarning(E_WARNING, self::PERMANENT_WRITE_WARNING)]);
		$this->assertTickRethrows($processor, E_WARNING, self::PERMANENT_WRITE_WARNING);
	}

	public function testUnrelatedWarningIsRethrown(): void {
		$processor = $this->makeProcessor([self::nativeWarning(E_WARNING, self::UNRELATED_WARNING)]);
		$this->assertTickRethrows($processor, E_WARNING, self::UNRELATED_WARNING);
	}

	public function testBackpressureMessageAtAnotherSeverityIsRethrown(): void {
		$processor = $this->makeProcessor([self::nativeWarning(E_NOTICE, self::BACKPRESSURE_WARNING)]);
		$this->assertTickRethrows($processor, E_NOTICE, self::BACKPRESSURE_WARNING);
	}

	public function testUnrelatedExceptionIsRethrown(): void {
		$exception = new \RuntimeException('processor transport is gone');
		$processor = $this->makeProcessor(
			[
				static function () use ($exception): void {
					throw $exception;
				},
			]
		);
		$callback = $processor->start()[0][0];

		try {
			$callback();
		} catch (\RuntimeException $e) {
			$this->assertSame($exception, $e);
			return;
		}

		$this->fail('An unrelated exception must not be swallowed by the ping tick');
	}

	/**
	 * The tick must let everything but the native backpressure warning escape unchanged.
	 * @param Processor $processor
	 * @param int $severity
	 * @param string $message
	 * @return void
	 */
	private function assertTickRethrows(Processor $processor, int $severity, string $message): void {
		$callback = $processor->start()[0][0];

		ob_start();
		try {
			$callback();
		} catch (\ErrorException $e) {
			$output = (string)ob_get_clean();
			$this->assertSame($message, $e->getMessage());
			$this->assertSame($severity, $e->getSeverity());
			$this->assertSame(0, $e->getCode());
			$this->assertStringNotContainsString('[!] ', $output);
			return;
		}

		ob_end_clean();
		$this->fail("The ping tick must not swallow: $message");
	}

	/**
	 * Build the real processor with only the native transport replaced, so the tick callback and the
	 * dispatcher run exactly as in production. Each tick must consume exactly one outcome, which also
	 * proves the tick never retries on its own.
	 * @param list<callable():void> $writeOutcomes
	 * @return Processor
	 */
	private function makeProcessor(array $writeOutcomes): Processor {
		$swooleProcess = $this->createMock(SwooleProcess::class);
		$swooleProcess->expects($this->exactly(sizeof($writeOutcomes)))
			->method('write')
			->with(ProcessReader::packMessage(['ping', []]))
			->willReturnCallback(
				static function (string $data) use (&$writeOutcomes): int {
					$outcome = array_shift($writeOutcomes);
					if ($outcome === null) {
						throw new \LogicException('Unexpected write to the processor process');
					}

					$outcome();
					return strlen($data);
				}
			);

		// The final constructor only builds the native transport replaced here, so it is skipped.
		$processor = (new \ReflectionClass(Processor::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(BaseProcessor::class, 'process'))->setValue($processor, new Process($swooleProcess));

		return $processor;
	}

	/**
	 * @param int $severity
	 * @param string $message
	 * @return callable():void
	 */
	private static function nativeWarning(int $severity, string $message): callable {
		return static function () use ($severity, $message): void {
			buddy_error_handler($severity, $message, __FILE__, __LINE__);
		};
	}

	/**
	 * @return callable():void
	 */
	private static function successfulWrite(): callable {
		return static function (): void {
		};
	}
}
