<?php

declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Tests\Test;

use Lhsazevedo\Sh4ObjTest\Simulator\Arguments\Struct;
use Lhsazevedo\Sh4ObjTest\Simulator\BinaryMemory;
use Lhsazevedo\Sh4ObjTest\Simulator\Exceptions\ExpectationException;
use Lhsazevedo\Sh4ObjTest\Simulator\Simulator;
use Lhsazevedo\Sh4ObjTest\Simulator\Symbol;
use Lhsazevedo\Sh4ObjTest\Simulator\SymbolTable;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\Operations\ControlFlowOperation;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\Operations\ReadOperation;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\Operations\StoreQueueFlushOperation;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\Operations\CacheBlockAction;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\Operations\CacheBlockOperation;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\Operations\WriteOperation;
use Lhsazevedo\Sh4ObjTest\Simulator\Types\U32;
use Lhsazevedo\Sh4ObjTest\Test\ArgumentVerifier;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\CallExpectation;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\ReadExpectation;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\StoreQueueFlushExpectation;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\CacheBlockExpectation;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\StringWriteExpectation;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\WriteExpectation;
use Lhsazevedo\Sh4ObjTest\Test\ExpectationMatcher;
use PHPUnit\Framework\TestCase;

class ExpectationMatcherTest extends TestCase
{
    private function simulator(): Simulator
    {
        $simulator = new Simulator(new BinaryMemory(1024, randomize: false));
        $simulator->setRegister(15, U32::of(512));

        return $simulator;
    }

    /** @param \Lhsazevedo\Sh4ObjTest\Test\Expectations\AbstractExpectation[] $expectations */
    private function matcher(
        array $expectations,
        ?SymbolTable $symbols = null,
    ): ExpectationMatcher
    {
        return new ExpectationMatcher(
            $expectations,
            $symbols ?? new SymbolTable(),
            testRelocations: [],
            defaultCallbacks: [],
            defaultConventions: [],
            unresolvedRelocations: [],
            argumentVerifier: new ArgumentVerifier(),
            onFulfilled: fn (string $m) => null,
            onInfo: fn (string $m) => null,
        );
    }

    public function testOnWriteFulfillsMatchingExpectationAndShifts(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([new WriteExpectation(100, 42, 32)]);

        $matcher->matchWrite($simulator, new WriteOperation(0, 0, U32::of(100), U32::of(42)));

        $this->assertTrue($matcher->isEmpty());
    }

    public function testOnWriteThrowsOnMismatchedValue(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([new WriteExpectation(100, 42, 32)]);

        $this->expectException(ExpectationException::class);
        $matcher->matchWrite($simulator, new WriteOperation(0, 0, U32::of(100), U32::of(1)));
    }

    public function testOnWriteAtWrongAddressNamesTheValue(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([new WriteExpectation(100, 42, 32)]);

        $this->expectException(ExpectationException::class);
        $this->expectExceptionMessage('Unexpected write of 7 (0x00000007) to 0x68');
        $matcher->matchWrite($simulator, new WriteOperation(0, 0, U32::of(104), U32::of(7)));
    }

    public function testOnWriteThrowsOnUnexpectedNonStackWrite(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([]);

        $this->expectException(ExpectationException::class);
        $matcher->matchWrite($simulator, new WriteOperation(0, 0, U32::of(100), U32::of(1)));
    }

    public function testOnWriteAllowsUnexpectedStackWrite(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([]);

        // Address 512 == SP, so it's a stack write and is silently allowed.
        $matcher->matchWrite($simulator, new WriteOperation(0, 0, U32::of(512), U32::of(1)));

        $this->assertTrue($matcher->isEmpty());
    }

    public function testOnWriteFulfillsMatchingStringExpectation(): void
    {
        $simulator = $this->simulator();
        $simulator->getMemory()->writeBytes(200, "hi\0");
        $matcher = $this->matcher([new StringWriteExpectation(100, 'hi')]);

        $matcher->matchWrite($simulator, new WriteOperation(0, 0, U32::of(100), U32::of(200)));

        $this->assertTrue($matcher->isEmpty());
    }

    public function testOnCacheBlockFulfillsMatchingExpectationAndShifts(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([new CacheBlockExpectation(CacheBlockAction::Invalidate, 0x100)]);

        $matcher->matchCacheBlock($simulator, new CacheBlockOperation(0, 0, CacheBlockAction::Invalidate, U32::of(0x100)));

        $this->assertTrue($matcher->isEmpty());
    }

    public function testOnCacheBlockThrowsOnMismatchedAddress(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([new CacheBlockExpectation(CacheBlockAction::Invalidate, 0x100)]);

        $this->expectException(ExpectationException::class);
        $this->expectExceptionMessage('Unexpected OCBI at 0x120, expecting OCBI at 0x100');
        $matcher->matchCacheBlock($simulator, new CacheBlockOperation(0, 0, CacheBlockAction::Invalidate, U32::of(0x120)));
    }

    public function testOnCacheBlockThrowsOnMismatchedAction(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([new CacheBlockExpectation(CacheBlockAction::WriteBack, 0x100)]);

        $this->expectException(ExpectationException::class);
        $this->expectExceptionMessage('Unexpected OCBI at 0x100, expecting OCBWB at 0x100');
        $matcher->matchCacheBlock($simulator, new CacheBlockOperation(0, 0, CacheBlockAction::Invalidate, U32::of(0x100)));
    }

    public function testOnCacheBlockThrowsWhenUnexpected(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([new WriteExpectation(100, 1, 32)]);

        $this->expectException(ExpectationException::class);
        $this->expectExceptionMessage('Unexpected OCBI at 0x100');
        $matcher->matchCacheBlock($simulator, new CacheBlockOperation(0, 0, CacheBlockAction::Invalidate, U32::of(0x100)));
    }

    public function testOnStoreQueueFlushFulfillsMatchingExpectationAndShifts(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([new StoreQueueFlushExpectation(0xe0001000)]);

        $matcher->matchStoreQueueFlush($simulator, new StoreQueueFlushOperation(0, 0, U32::of(0xe0001000)));

        $this->assertTrue($matcher->isEmpty());
    }

    public function testOnStoreQueueFlushThrowsOnMismatchedAddress(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([new StoreQueueFlushExpectation(0xe0001000)]);

        $this->expectException(ExpectationException::class);
        $matcher->matchStoreQueueFlush($simulator, new StoreQueueFlushOperation(0, 0, U32::of(0xe0002000)));
    }

    public function testOnStoreQueueFlushThrowsWhenUnexpected(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([]);

        $this->expectException(ExpectationException::class);
        $matcher->matchStoreQueueFlush($simulator, new StoreQueueFlushOperation(0, 0, U32::of(0xe0001000)));
    }

    public function testOnReadFulfillsMatchingExpectationAndShifts(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([new ReadExpectation(100, 42, 32)]);

        $matcher->matchRead($simulator, new ReadOperation(0, 0, U32::of(100), U32::of(42)));

        $this->assertTrue($matcher->isEmpty());
    }

    public function testOnReadThrowsOnMismatchedValueAtExpectedAddress(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([new ReadExpectation(100, 42, 32)]);

        $this->expectException(ExpectationException::class);
        $matcher->matchRead($simulator, new ReadOperation(0, 0, U32::of(100), U32::of(1)));
    }

    public function testOnReadIgnoresUnrelatedRead(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([new ReadExpectation(100, 42, 32)]);

        $matcher->matchRead($simulator, new ReadOperation(0, 0, U32::of(999), U32::of(1)));

        $this->assertFalse($matcher->isEmpty());
    }

    public function testOnBranchFulfillsCallToKnownSymbolAndDoesNotStop(): void
    {
        $symbols = new SymbolTable();
        $symbols->addSymbol(new Symbol('sprintf', U32::of(0x1000), callable: true));

        $simulator = $this->simulator();
        $matcher = $this->matcher([new CallExpectation('sprintf', 0x1000)], $symbols);

        // BSR opcode (0xB000) marks a call.
        $shouldStop = $matcher->matchBranch($simulator, new ControlFlowOperation(0, 0xB000, U32::of(0x1000)), 0);

        $this->assertFalse($shouldStop);
        $this->assertTrue($matcher->isEmpty());
    }

    public function testOnBranchThrowsOnUnexpectedCall(): void
    {
        $symbols = new SymbolTable();
        $symbols->addSymbol(new Symbol('sprintf', U32::of(0x1000), callable: true));

        $simulator = $this->simulator();
        $matcher = $this->matcher([new CallExpectation('memcpy', 0x2000)], $symbols);

        $this->expectException(ExpectationException::class);
        $matcher->matchBranch($simulator, new ControlFlowOperation(0, 0xB000, U32::of(0x1000)), 0);
    }

    public function testOnBranchStopsWhenJumpingToSymbolInsteadOfCalling(): void
    {
        $symbols = new SymbolTable();
        $symbols->addSymbol(new Symbol('sprintf', U32::of(0x1000), callable: true));

        $simulator = $this->simulator();
        $matcher = $this->matcher([new CallExpectation('sprintf', 0x1000)], $symbols);

        // BRA opcode (0xA000): a jump, not a call.
        $shouldStop = $matcher->matchBranch($simulator, new ControlFlowOperation(0, 0xA000, U32::of(0x1000)), 0);

        $this->assertTrue($shouldStop);
    }

    public function testOnBranchIgnoresUnrelatedBranch(): void
    {
        $simulator = $this->simulator();
        $matcher = $this->matcher([]);

        $shouldStop = $matcher->matchBranch($simulator, new ControlFlowOperation(0, 0xB000, U32::of(0x1000)), 0);

        $this->assertFalse($shouldStop);
    }

    public function testOnBranchWritesAMockedStructReturnThroughTheCallersArea(): void
    {
        $symbols = new SymbolTable();
        $symbols->addSymbol(new Symbol('f', U32::of(0x1000), callable: true));

        $simulator = $this->simulator();
        $memory = $simulator->getMemory();
        foreach ([1, 2, 3, 4] as $i => $value) {
            $simulator->setRegister(4 + $i, U32::of($value));
        }
        // The area's address, then the 5th argument
        $memory->writeUInt32(512, U32::of(0x100));
        $memory->writeUInt32(516, U32::of(5));
        $memory->writeBytes(0x300, 'abcd');

        $expectation = (new CallExpectation('f', 0x1000))
            ->with(1, 2, 3, 4, 5)
            ->andReturn(new Struct(0x300, 4));
        $this->matcher([$expectation], $symbols)
            ->matchBranch($simulator, new ControlFlowOperation(0, 0xB000, U32::of(0x1000)), 0);

        $this->assertSame('abcd', $memory->readBytes(0x100, 4));
    }
}
