<?php

declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Tests\Test;

use Lhsazevedo\Sh4ObjTest\Simulator\Arguments\Struct;
use Lhsazevedo\Sh4ObjTest\Simulator\Arguments\WildcardArgument;
use Lhsazevedo\Sh4ObjTest\Simulator\BinaryMemory;
use Lhsazevedo\Sh4ObjTest\Simulator\CallingConventions\DefaultCallingConvention;
use Lhsazevedo\Sh4ObjTest\Simulator\Exceptions\ExpectationException;
use Lhsazevedo\Sh4ObjTest\Simulator\Simulator;
use Lhsazevedo\Sh4ObjTest\Simulator\Types\U32;
use Lhsazevedo\Sh4ObjTest\Test\ArgumentVerifier;
use PHPUnit\Framework\TestCase;

class ArgumentVerifierTest extends TestCase
{
    private function simulator(): Simulator
    {
        $simulator = new Simulator(new BinaryMemory(1024, randomize: false));
        $simulator->setRegister(15, U32::of(512));

        return $simulator;
    }

    public function testIntVerifyPassesOnMatchingRegister(): void
    {
        $this->expectNotToPerformAssertions();

        $simulator = $this->simulator();
        $simulator->setRegister(4, U32::of(42));

        (new ArgumentVerifier())->verify($simulator, new DefaultCallingConvention(), 42, 'fn');
    }

    public function testIntVerifyThrowsOnMismatchedRegister(): void
    {
        $simulator = $this->simulator();
        $simulator->setRegister(4, U32::of(1));

        $this->expectException(ExpectationException::class);
        (new ArgumentVerifier())->verify($simulator, new DefaultCallingConvention(), 2, 'fn');
    }

    public function testIntVerifyPassesOnStackWhenRegistersExhausted(): void
    {
        $this->expectNotToPerformAssertions();

        $simulator = $this->simulator();
        $convention = new DefaultCallingConvention();
        // Fill R4-R7 so the 5th int argument spills to the stack.
        foreach ([1, 2, 3, 4] as $i => $value) {
            $simulator->setRegister(4 + $i, U32::of($value));
        }
        $simulator->getMemory()->writeUInt32(512, U32::of(5));

        $verifier = new ArgumentVerifier();
        $verifier->verify($simulator, $convention, 1, 'fn');
        $verifier->verify($simulator, $convention, 2, 'fn');
        $verifier->verify($simulator, $convention, 3, 'fn');
        $verifier->verify($simulator, $convention, 4, 'fn');
        $verifier->verify($simulator, $convention, 5, 'fn');
    }

    public function testFloatVerifyPassesOnMatchingRegister(): void
    {
        $this->expectNotToPerformAssertions();

        $simulator = $this->simulator();
        $simulator->setFloatRegister(4, 1.5);

        (new ArgumentVerifier())->verify($simulator, new DefaultCallingConvention(), 1.5, 'fn');
    }

    public function testFloatVerifyThrowsOnMismatchedRegister(): void
    {
        $simulator = $this->simulator();
        $simulator->setFloatRegister(4, 1.0);

        $this->expectException(ExpectationException::class);
        (new ArgumentVerifier())->verify($simulator, new DefaultCallingConvention(), 2.0, 'fn');
    }

    public function testFloatVerifyPassesOnStack(): void
    {
        $this->expectNotToPerformAssertions();

        $simulator = $this->simulator();
        $simulator->getMemory()->writeUInt32(512, U32::of(unpack('L', pack('f', 12.375))[1]));

        (new ArgumentVerifier())->verify($simulator, (new DefaultCallingConvention())->variadic(0), 12.375, 'fn');
    }

    public function testFloatVerifyThrowsOnMismatchedStack(): void
    {
        $simulator = $this->simulator();
        $simulator->getMemory()->writeUInt32(512, U32::of(unpack('L', pack('f', 1.0))[1]));

        $this->expectException(ExpectationException::class);
        $this->expectExceptionMessage('Expected 2, got 1');
        (new ArgumentVerifier())->verify($simulator, (new DefaultCallingConvention())->variadic(0), 2.0, 'fn');
    }

    public function testStringVerifyPassesOnMatchingRegister(): void
    {
        $this->expectNotToPerformAssertions();

        $simulator = $this->simulator();
        $simulator->getMemory()->writeBytes(100, "hello\0");
        $simulator->setRegister(4, U32::of(100));

        (new ArgumentVerifier())->verify($simulator, new DefaultCallingConvention(), 'hello', 'fn');
    }

    public function testStringVerifyThrowsOnMismatchedRegister(): void
    {
        $simulator = $this->simulator();
        $simulator->getMemory()->writeBytes(100, "hello\0");
        $simulator->setRegister(4, U32::of(100));

        $this->expectException(ExpectationException::class);
        (new ArgumentVerifier())->verify($simulator, new DefaultCallingConvention(), 'bye', 'fn');
    }

    public function testStringVerifyPassesOnStack(): void
    {
        $this->expectNotToPerformAssertions();

        $simulator = $this->simulator();
        $simulator->getMemory()->writeBytes(100, "hello\0");
        $convention = (new DefaultCallingConvention())->variadic(0);
        $simulator->getMemory()->writeUInt32(512, U32::of(100));

        (new ArgumentVerifier())->verify($simulator, $convention, 'hello', 'fn');
    }

    public function testWildcardConsumesArgumentSlotWithoutVerifying(): void
    {
        $this->expectNotToPerformAssertions();

        $simulator = $this->simulator();
        $convention = new DefaultCallingConvention();

        (new ArgumentVerifier())->verify($simulator, $convention, new WildcardArgument(), 'fn');

        // The wildcard must have consumed R4, so the next int argument lands in R5.
        $simulator->setRegister(5, U32::of(7));
        (new ArgumentVerifier())->verify($simulator, $convention, 7, 'fn');
    }

    public function testVerifyThrowsForUnsupportedType(): void
    {
        $simulator = $this->simulator();

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Unexpected argument type');

        (new ArgumentVerifier())->verify($simulator, new DefaultCallingConvention(), null, 'fn');
    }

    public function testStructVerifyComparesTheStackSlotAndPadsItToFourBytes(): void
    {
        $this->expectNotToPerformAssertions();

        $simulator = $this->simulator();
        $memory = $simulator->getMemory();
        $memory->writeBytes(0x100, "\x01\x02");
        $memory->writeBytes(512, "\x01\x02");
        $memory->writeUInt32(516, U32::of(5));
        foreach ([1, 2, 3, 4] as $i => $value) {
            $simulator->setRegister(4 + $i, U32::of($value));
        }

        $convention = new DefaultCallingConvention();
        $verifier = new ArgumentVerifier();
        foreach ([1, 2, 3, 4, new Struct(0x100, 2), 5] as $expected) {
            $verifier->verify($simulator, $convention, $expected, 'fn');
        }
    }

    public function testStructVerifyThrowsOnMismatchedBytes(): void
    {
        $simulator = $this->simulator();
        $simulator->getMemory()->writeBytes(0x100, "\x01\x02");
        $simulator->getMemory()->writeBytes(512, "\x01\x03");

        $this->expectException(ExpectationException::class);
        (new ArgumentVerifier())->verify($simulator, new DefaultCallingConvention(), new Struct(0x100, 2), 'fn');
    }
}
