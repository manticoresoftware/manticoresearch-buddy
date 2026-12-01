<?php declare(strict_types=1);

use Manticoresearch\Buddy\Base\Plugin\Metrics\PrometheusTextRenderer;
use PHPUnit\Framework\TestCase;

final class PrometheusTextRendererTest extends TestCase {

	private const MEMORY_LIMIT = '128M';
	private const SAMPLE_COUNT = 200000;
	private const LABEL_LENGTH = 256;

	public function testEmptyMetrics(): void {
		$this->assertSame('', PrometheusTextRenderer::render([]));
	}

	public function testMetricFormatting(): void {
		$metrics = [
			'legacy' => [
				'type' => 'gauge',
				'info' => 'Legacy metric',
				'deprecated_use' => 'current',
				'data' => [
					['value' => 42, 'label' => ['table' => 'a"b\\c', 'index' => 2]],
					['value' => -2.5, 'label' => []],
					['value' => '1.25e2', 'label' => []],
					['value' => true, 'label' => []],
					['value' => false, 'label' => []],
					['value' => null, 'label' => []],
					['value' => 'OFF', 'label' => []],
					['value' => '-', 'label' => []],
					['value' => 'unavailable', 'label' => []],
				],
			],
			'current' => [
				'type' => 'counter',
				'info' => 'Empty metric family',
				'deprecated_use' => '',
				'data' => [],
			],
		];
		$expected = <<<'TEXT'
# DEPRECATED: manticore_legacy use manticore_current
# HELP manticore_legacy Legacy metric
# TYPE manticore_legacy gauge
manticore_legacy{table="a\"b\\c", index="2"} 42
manticore_legacy -2.5
manticore_legacy 1.25e2
manticore_legacy 1
manticore_legacy 0
manticore_legacy 0
manticore_legacy 0
manticore_legacy 0
manticore_legacy 0
# HELP manticore_current Empty metric family
# TYPE manticore_current counter
TEXT;

		$this->assertSame($expected . "\n", PrometheusTextRenderer::render($metrics));
	}

	/**
	 * Keep the memory cap local to this test, including when the suite runs with a higher limit.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function testLargeResponseWithinMemoryLimit(): void {
		try {
			$this->assertNotFalse(ini_set('memory_limit', self::MEMORY_LIMIT));
			$this->assertSame(self::MEMORY_LIMIT, ini_get('memory_limit'));

			$table = str_repeat('t', self::LABEL_LENGTH);
			// Shared input keeps setup small while rendering still produces every sample line.
			// Repeated series are intentional: this exercises allocation without creating real tables.
			$sample = ['value' => 1, 'label' => ['table' => $table]];
			$metrics = [
				'repro' => [
					'type' => 'gauge',
					'info' => 'Synthetic renderer memory reproduction',
					'data' => array_fill(0, self::SAMPLE_COUNT, $sample),
				],
			];

			$output = PrometheusTextRenderer::render($metrics);
			$header = "# HELP manticore_repro Synthetic renderer memory reproduction\n"
				. "# TYPE manticore_repro gauge\n";
			$line = 'manticore_repro{table="' . $table . '"} 1' . "\n";

			// Inspect the full response without allocating a second response or an array of lines.
			$this->assertSame(strlen($header) + self::SAMPLE_COUNT * strlen($line), strlen($output));
			$this->assertSame($header, substr($output, 0, strlen($header)));
			$this->assertSame(self::SAMPLE_COUNT, substr_count($output, $line));
			$this->assertSame($line, substr($output, -strlen($line)));
		} finally {
			// Only in this isolated process: let PHPUnit suppress its STDOUT seek warning on exit.
			// Buddy's bootstrap handler otherwise throws even for PHPUnit's @rewind(STDOUT).
			restore_error_handler();
		}
	}
}
