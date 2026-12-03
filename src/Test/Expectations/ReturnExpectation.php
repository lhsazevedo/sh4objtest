<?php

declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Test\Expectations;

use Lhsazevedo\Sh4ObjTest\Simulator\Arguments\Struct;

class ReturnExpectation extends AbstractExpectation
{
    public function __construct(
        public readonly int|float|string|Struct $value,
    ) {}
}
