<?php

declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Simulator\CallingConventions;

interface StructCallingConvention
{
    /** A struct argument's stack slot, its size rounded up to 4; never a register. */
    public function takeStructStorage(int $size): StackOffset;

    /**
     * The slot holding the return area's address, @(0,R15) below the stack
     * arguments. Must be taken before any of them.
     */
    public function takeReturnAreaStorage(): StackOffset;
}
