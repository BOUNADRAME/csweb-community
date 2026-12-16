<?php

namespace Tests\Unit\Service;

use AppBundle\Service\SyncActivityService;
use PHPUnit\Framework\TestCase;

class SyncActivityServiceTest extends TestCase
{
    private const SETTINGS = ['late_minutes' => 1440, 'silent_minutes' => 4320];

    public function testNeverSynced(): void
    {
        $this->assertSame('never', SyncActivityService::statusOf(null, 1000000, self::SETTINGS));
    }

    public function testUpToDateUnderLateThreshold(): void
    {
        $now = 2000000;
        $this->assertSame('ok', SyncActivityService::statusOf($now - 3600, $now, self::SETTINGS));
        $this->assertSame('ok', SyncActivityService::statusOf($now - (1440 * 60 - 1), $now, self::SETTINGS));
    }

    public function testLateBetweenThresholds(): void
    {
        $now = 2000000;
        $this->assertSame('late', SyncActivityService::statusOf($now - 1440 * 60, $now, self::SETTINGS));
        $this->assertSame('late', SyncActivityService::statusOf($now - 30 * 3600, $now, self::SETTINGS));
    }

    public function testSilentFromSilentThreshold(): void
    {
        $now = 2000000;
        $this->assertSame('silent', SyncActivityService::statusOf($now - 4320 * 60, $now, self::SETTINGS));
        $this->assertSame('silent', SyncActivityService::statusOf($now - 10 * 86400, $now, self::SETTINGS));
    }

    public function testCensusThresholdsInMinutes(): void
    {
        $now = 2000000;
        $census = ['late_minutes' => 30, 'silent_minutes' => 240];
        $this->assertSame('ok', SyncActivityService::statusOf($now - 10 * 60, $now, $census));
        $this->assertSame('late', SyncActivityService::statusOf($now - 45 * 60, $now, $census));
        $this->assertSame('silent', SyncActivityService::statusOf($now - 5 * 3600, $now, $census));
    }

    public function testFutureTimeCountsAsUpToDate(): void
    {
        // Device clock ahead of the server: never negative, never "late".
        $this->assertSame('ok', SyncActivityService::statusOf(2000100, 2000000, self::SETTINGS));
    }
}
