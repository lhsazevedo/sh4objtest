<?php

declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Tests\Test;

use Lhsazevedo\Sh4ObjTest\Simulator\Arguments\Struct;
use Lhsazevedo\Sh4ObjTest\Simulator\Exceptions\ExpectationException;
use Lhsazevedo\Sh4ObjTest\Simulator\Symbol;
use Lhsazevedo\Sh4ObjTest\Simulator\SymbolTable;
use Lhsazevedo\Sh4ObjTest\Simulator\Types\U32;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\AbstractExpectation;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\CallCommand;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\CallExpectation;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\ReturnExpectation;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\WriteExpectation;
use Lhsazevedo\Sh4ObjTest\Test\LinkedProgram;
use Lhsazevedo\Sh4ObjTest\Test\MemoryInitialization;
use Lhsazevedo\Sh4ObjTest\Test\NullEventListener;
use Lhsazevedo\Sh4ObjTest\Test\Run;
use Lhsazevedo\Sh4ObjTest\Test\RunResult;
use Lhsazevedo\Sh4ObjTest\Test\TestCaseDTO;
use PHPUnit\Framework\TestCase;

class RunTest extends TestCase
{
    private const RECURSIVE = [
        0x4f22, // _f: STS.L PR,@-R15
        0xbffd, // BSR _f
        0x0009, // NOP
        0x4f26, // LDS.L @R15+,PR
        0x000b, // RTS
        0xe007, // MOV #7,R0
    ];

    public function testCoverageIgnoresAddressesOutsideTheSections(): void
    {
        // MOV.L R4,@R4; RTS; MOV R4,R0, writing 0x100000, outside the program
        $result = $this->runWithMemory(
            ['_f' => 0],
            [0x2442, 0x000b, 0x6043],
            [],
            (new CallCommand('_f'))->with(0x100000),
            new WriteExpectation(0x100000, 0x100000, 32),
            new ReturnExpectation(0x100000),
        );

        $data = $result->coverage->toArray();
        $this->assertSame([0, 1, 2, 3, 4, 5], $data['execute']);
        $this->assertSame([], $data['access']);
    }

    public function testNegativeRegisterArgumentIsTwosComplement(): void
    {
        $this->expectNotToPerformAssertions();

        // MOV R4,R0; RTS; NOP
        $this->runProgram([0x6043, 0x000b, 0x0009], [-2], 0xfffffffe);
    }

    public function testNegativeStackArgumentIsTwosComplement(): void
    {
        $this->expectNotToPerformAssertions();

        // MOV.L @R15,R0; RTS; NOP
        $this->runProgram([0x60f2, 0x000b, 0x0009], [0, 0, 0, 0, -2], 0xfffffffe);
    }

    public function testFirstStackArgumentIsAtStackPointer(): void
    {
        $this->expectNotToPerformAssertions();

        // MOV.L @R15,R0; RTS; NOP
        $this->runProgram([0x60f2, 0x000b, 0x0009], [1, 2, 3, 4, 5, 6], 5);
    }

    public function testSecondStackArgumentIsAbove(): void
    {
        $this->expectNotToPerformAssertions();

        // MOV.L @(4,R15),R0; RTS; NOP
        $this->runProgram([0x50f1, 0x000b, 0x0009], [1, 2, 3, 4, 5, 6], 6);
    }

    public function testStackFloatArgumentIsWrittenAsBits(): void
    {
        $this->expectNotToPerformAssertions();

        // MOV.L @R15,R0; RTS; NOP
        $this->runExpectations(
            ['_f' => 0],
            [0x60f2, 0x000b, 0x0009],
            (new CallCommand('_f'))->with(2.5)->variadic(0),
            new ReturnExpectation(0x40200000),
        );
    }

    public function testUnmockedLocalCallReturnsToTheEntry(): void
    {
        $this->expectNotToPerformAssertions();

        $this->runProgram([
            0x4f22, // STS.L PR,@-R15
            0xb004, // BSR 0x0e
            0x0009, // NOP
            0x4f26, // LDS.L @R15+,PR
            0x000b, // RTS
            0x7001, // ADD #1,R0
            0x0009, // NOP
            0xe029, // 0x0e: MOV #41,R0
            0x000b, // RTS
            0x0009, // NOP
        ], [], 42);
    }

    public function testEachEntryCallStartsFromTheFirstArgumentRegister(): void
    {
        $this->expectNotToPerformAssertions();

        // MOV R4,R0; RTS; NOP
        $this->runExpectations(
            ['_f' => 0],
            [0x6043, 0x000b, 0x0009],
            (new CallCommand('_f'))->with(1, 2, 3, 4),
            new ReturnExpectation(1),
            (new CallCommand('_f'))->with(5),
            new ReturnExpectation(5),
        );
    }

    public function testEachEntryCallStartsAtItsEntry(): void
    {
        $this->expectNotToPerformAssertions();

        $this->runExpectations(
            ['_f' => 0, '_g' => 6],
            [
                0xe009, // _f: MOV #9,R0
                0x000b, // RTS
                0x0009, // NOP
                0x6043, // _g: MOV R4,R0
                0x000b, // RTS
                0x0009, // NOP
            ],
            (new CallCommand('_g'))->with(1),
            new ReturnExpectation(1),
            (new CallCommand('_g'))->with(5),
            new ReturnExpectation(5),
            new CallCommand('_f'),
            new ReturnExpectation(9),
        );
    }

    public function testTakenBtOntoAFunctionIsATailCall(): void
    {
        $this->expectNotToPerformAssertions();

        $this->runExpectations(
            ['_f' => 0, '_g' => 10],
            [
                0xe000, // MOV #0,R0
                0x2008, // TST R0,R0
                0x8901, // BT _g
                0x000b, // RTS
                0x0009, // NOP
                0xe005, // _g: MOV #5,R0
                0x000b, // RTS
                0x0009, // NOP
            ],
            new CallCommand('_f'),
            new CallExpectation('_g', 10),
        );
    }

    public function testTakenBfsOntoAFunctionIsATailCall(): void
    {
        $this->expectNotToPerformAssertions();

        $this->runExpectations(
            ['_f' => 0, '_g' => 12],
            [
                0xe001, // MOV #1,R0
                0x2008, // TST R0,R0
                0x8f02, // BF/S _g
                0x0009, // NOP
                0x000b, // RTS
                0x0009, // NOP
                0xe005, // _g: MOV #5,R0
                0x000b, // RTS
                0x0009, // NOP
            ],
            new CallCommand('_f'),
            new CallExpectation('_g', 12),
        );
    }

    public function testUntakenBtOntoAFunctionFallsThrough(): void
    {
        $this->expectNotToPerformAssertions();

        $this->runExpectations(
            ['_f' => 0, '_g' => 10],
            [
                0xe001, // MOV #1,R0
                0x2008, // TST R0,R0
                0x8901, // BT _g
                0x000b, // RTS
                0x0009, // NOP
                0xe005, // _g: MOV #5,R0
                0x000b, // RTS
                0x0009, // NOP
            ],
            new CallCommand('_f'),
            new ReturnExpectation(1),
        );
    }

    public function testTakenBfOntoTheEntryLoops(): void
    {
        $this->expectNotToPerformAssertions();

        $this->runProgram([
            0x74ff, // _f: ADD #-1,R4
            0x2448, // TST R4,R4
            0x8bfc, // BF _f
            0x000b, // RTS
            0x6043, // MOV R4,R0
        ], [3], 0);
    }

    public function testTakenBfsOntoTheEntryLoops(): void
    {
        $this->expectNotToPerformAssertions();

        $this->runProgram([
            0x74ff, // _f: ADD #-1,R4
            0x2448, // TST R4,R4
            0x8ffc, // BF/S _f
            0x0009, // NOP
            0x000b, // RTS
            0x6043, // MOV R4,R0
        ], [3], 0);
    }

    public function testBraOntoTheEntryLoops(): void
    {
        $this->expectNotToPerformAssertions();

        $this->runProgram([
            0x74ff, // _f: ADD #-1,R4
            0x2448, // TST R4,R4
            0x8901, // BT 0x0a
            0xaffb, // BRA _f
            0x0009, // NOP
            0x000b, // 0x0a: RTS
            0x6043, // MOV R4,R0
        ], [3], 0);
    }

    public function testBsrOntoTheEntryIsACall(): void
    {
        $this->expectNotToPerformAssertions();

        $this->runExpectations(
            ['_f' => 0],
            self::RECURSIVE,
            new CallCommand('_f'),
            new CallExpectation('_f', 0),
            new ReturnExpectation(7),
        );
    }

    public function testUnexpectedBsrOntoTheEntryThrows(): void
    {
        $this->expectException(ExpectationException::class);

        $this->runExpectations(
            ['_f' => 0],
            self::RECURSIVE,
            new CallCommand('_f'),
            new ReturnExpectation(7),
        );
    }

    public function testVariadicEntryPutsTheRestOnTheStack(): void
    {
        $this->expectNotToPerformAssertions();

        // MOV.L @R15,R0; ADD R4,R0; RTS; NOP
        $this->runExpectations(
            ['_f' => 0],
            [0x60f2, 0x304c, 0x000b, 0x0009],
            (new CallCommand('_f'))->with(10, 20)->variadic(1),
            new ReturnExpectation(30),
        );
    }

    public function testStructArgumentIsCopiedToTheStackAndTakesNoRegister(): void
    {
        $this->expectNotToPerformAssertions();

        // MOV.L @(4,R15),R0; ADD R5,R0; RTS; NOP
        $this->runWithMemory(
            ['_f' => 0],
            [0x50f1, 0x305c, 0x000b, 0x0009],
            [new MemoryInitialization(32, 0x1000, 0x11223344), new MemoryInitialization(32, 0x1004, 0x55667788)],
            (new CallCommand('_f'))->with(1, new Struct(0x1000, 8), 2),
            new ReturnExpectation(0x5566778a),
        );
    }

    public function testStructReturnAreaAddressIsBelowTheStackArguments(): void
    {
        $this->expectNotToPerformAssertions();

        // MOV.L @R15,R1; MOV.L @(4,R15),R0; RTS; MOV.L R0,@R1
        $this->runWithMemory(
            ['_f' => 0],
            [0x61f2, 0x50f1, 0x000b, 0x2102],
            [new MemoryInitialization(32, 0x1000, 5)],
            (new CallCommand('_f'))->with(1, 2, 3, 4, 5),
            new ReturnExpectation(new Struct(0x1000, 4)),
        );
    }

    public function testStructReturnMismatchThrows(): void
    {
        $this->expectException(ExpectationException::class);

        // MOV.L @R15,R1; MOV.L @(4,R15),R0; RTS; MOV.L R0,@R1
        $this->runWithMemory(
            ['_f' => 0],
            [0x61f2, 0x50f1, 0x000b, 0x2102],
            [new MemoryInitialization(32, 0x1000, 6)],
            (new CallCommand('_f'))->with(1, 2, 3, 4, 5),
            new ReturnExpectation(new Struct(0x1000, 4)),
        );
    }

    /**
     * @param int[] $code
     * @param array<int|float> $arguments
     */
    private function runProgram(array $code, array $arguments, int|float $return): void
    {
        $this->runExpectations(
            ['_f' => 0],
            $code,
            (new CallCommand('_f'))->with(...$arguments),
            new ReturnExpectation($return),
        );
    }

    /**
     * @param array<string, int> $entries
     * @param int[] $code
     */
    private function runExpectations(array $entries, array $code, AbstractExpectation ...$expectations): void
    {
        $this->runWithMemory($entries, $code, [], ...$expectations);
    }

    /**
     * @param array<string, int> $entries
     * @param int[] $code
     * @param MemoryInitialization[] $initializations
     */
    private function runWithMemory(array $entries, array $code, array $initializations, AbstractExpectation ...$expectations): RunResult
    {
        $symbols = new SymbolTable();
        foreach ($entries as $name => $address) {
            $symbols->addSymbol(new Symbol($name, U32::of($address), callable: true));
        }

        $program = new LinkedProgram(
            pack('v*', ...$code),
            $symbols,
            [],
            $entries,
            [[0, count($code) * 2]],
        );

        return (new Run(
            new NullEventListener(),
            new TestCaseDTO(
                name: 'test',
                objectFile: '',
                linkedProgram: $program,
                initializations: $initializations,
                testRelocations: [],
                expectations: $expectations,
                defaultCallbacks: [],
                defaultConventions: [],
                shouldRandomizeMemory: false,
                sr: 0,
                shouldStopWhenFulfilled: false,
            ),
            false,
        ))->run();
    }
}
