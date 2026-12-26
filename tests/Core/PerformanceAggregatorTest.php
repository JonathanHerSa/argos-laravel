<?php

namespace Argos\Tests\Core;

use Argos\Core\ArrayStore;
use Argos\Core\Buffer\PerformanceAggregator;
use PHPUnit\Framework\TestCase;

class PerformanceAggregatorTest extends TestCase
{
    /** @return array<string, mixed> */
    private function summary(array $durations, float $weight = 1.0): array
    {
        $aggregator = new PerformanceAggregator(new ArrayStore(), 10, fn () => 1797000000);
        foreach ($durations as $ms) {
            $aggregator->record('POST', '/resumenes', $ms, false, 0, $weight);
        }
        $method = new \ReflectionMethod($aggregator, 'summary');
        $method->setAccessible(true);

        return $method->invoke($aggregator, gmdate('YmdH', 1797000000))[0];
    }

    public function test_percentiles_never_exceed_the_slowest_request_and_report_real_samples(): void
    {
        $item = $this->summary([12400.0], 4.0);

        $this->assertSame([4, 1, 12400, 12400, 12400], [$item['count'], $item['sampleCount'], $item['p50Ms'], $item['p99Ms'], $item['maxMs']]);
    }

    public function test_requests_past_thirty_seconds_are_not_cut_to_thirty(): void
    {
        $item = $this->summary([45000.0, 900000.0]);

        $this->assertSame([60000, 900000, 900000], [$item['p50Ms'], $item['p99Ms'], $item['maxMs']]);
    }
}
