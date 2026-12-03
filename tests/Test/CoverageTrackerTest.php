<?php

declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Tests\Test;

use Lhsazevedo\Sh4ObjTest\Test\CoverageTracker;
use PHPUnit\Framework\TestCase;

class CoverageTrackerTest extends TestCase
{
    public function testLargeRangeOutsideTheSectionsIsNotRecorded(): void
    {
        $tracker = new CoverageTracker([[0x100, 0x200]]);

        for ($address = 0x0c310000; $address < 0x0c310000 + 0x40000; $address += 4) {
            $tracker->logWrite($address, 4);
            $tracker->logRead($address, 4);
            $tracker->logExecute($address, 2);
        }

        $this->assertSame(['execute' => [], 'access' => []], $tracker->toArray());
    }

    public function testAddressesInsideTheSectionsAreRecorded(): void
    {
        $tracker = new CoverageTracker([[0x100, 0x200], [0x300, 0x310]]);

        $tracker->logExecute(0x100, 2);
        $tracker->logWrite(0x1fe, 4); // straddles the end of the first section
        $tracker->logRead(0x30c, 4);

        $this->assertSame([0x100, 0x101], $tracker->toArray()['execute']);
        $this->assertSame([0x1fe, 0x1ff, 0x30c, 0x30d, 0x30e, 0x30f], $tracker->toArray()['access']);
    }

    public function testWithoutRangesEverythingIsRecorded(): void
    {
        $tracker = new CoverageTracker();
        $tracker->logRead(0x500, 1);

        $this->assertSame([0x500], $tracker->toArray()['access']);
    }
}
