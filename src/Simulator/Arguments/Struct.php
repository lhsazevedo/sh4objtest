<?php

declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Simulator\Arguments;

/**
 * A struct passed or returned by value: the $size bytes at $address, read
 * when the run uses them. SHC copies struct arguments onto the stack and
 * returns structs through an area whose address the caller pushes last.
 */
final readonly class Struct
{
    public function __construct(
        public int $address,
        public int $size,
    ) {}
}
