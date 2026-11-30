<?php

declare(strict_types=1);

use Lhsazevedo\Sh4ObjTest\TestCase;

// A compile-time fatal: kills the process running it.
return new class extends TestCase {
    public function test_twice(): void {}
    public function test_twice(): void {}
};
