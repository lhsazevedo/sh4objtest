<?php

declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Test;

use Lhsazevedo\Sh4ObjTest\Simulator\Arguments\Struct;
use Lhsazevedo\Sh4ObjTest\Simulator\Exceptions\ExpectationException;
use Lhsazevedo\Sh4ObjTest\Simulator\Simulator;

class ReturnValueVerifier
{
    /**
     * Verifies R0 (int, or the C string it points to), FR0 (float) or the return area (struct) against
     * $expected, and returns a human-readable "Returned ..." message for the
     * fulfilled expectation.
     */
    public function verify(Simulator $simulator, int|float|string|Struct $expected, ?int $returnArea = null): string
    {
        if ($expected instanceof Struct) {
            if ($returnArea === null) {
                throw new \LogicException('A struct return needs the return area');
            }

            $memory = $simulator->getMemory();
            $actual = bin2hex($memory->readBytes($returnArea, $expected->size));
            $expectedBytes = bin2hex($memory->readBytes($expected->address, $expected->size));

            if ($actual !== $expectedBytes) {
                throw new ExpectationException("Unexpected returned struct 0x$actual, expecting 0x$expectedBytes");
            }

            return "Returned struct 0x$expectedBytes";
        }

        if (is_string($expected)) {
            $address = $simulator->getRegister(0)->value;
            $actual = $simulator->getMemory()->readString($address);

            if ($actual !== $expected) {
                $hex = dechex($address);
                throw new ExpectationException("Unexpected returned char*. Expected \"$expected\", got \"$actual\" (at 0x$hex)");
            }

            return "Returned string \"$expected\"";
        }

        if (is_int($expected)) {
            $actual = $simulator->getRegister(0);

            if (!$actual->equals($expected)) {
                throw new ExpectationException("Unexpected return value $actual, expecting $expected");
            }

            return "Returned $expected";
        }

        $actual = $simulator->getFloatRegister(0);
        $expectedDecRepresentation = unpack('L', pack('f', $expected))[1];
        $actualDecRepresentation = unpack('L', pack('f', $actual))[1];

        if ($actualDecRepresentation !== $expectedDecRepresentation) {
            throw new ExpectationException("Unexpected return value $actual, expecting $expected");
        }

        return "Returned float $expected";
    }
}
