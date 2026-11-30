<?php

declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Tests\Test;

use PHPUnit\Framework\TestCase;

class CrashedFileTest extends TestCase
{
    public function testParallelReportsEveryCrashAndCarriesOn(): void
    {
        [$status, $document] = self::runSuite('--parallel', '--workers=1');

        $this->assertNotSame(0, $status);
        $this->assertFalse($document['success']);
        $this->assertSame([
            ['type-error.php', 'a.obj'],
            ['fatal.php', 'a.obj'],
            ['type-error.php', 'b.obj'],
            ['fatal.php', 'b.obj'],
        ], self::failures($document));
        $this->assertStringContainsString('must be of type int, null given', $document['files'][0]['error']);
        $this->assertStringContainsString('Cannot redeclare', $document['files'][1]['error']);
    }

    public function testSequentialReportsTheFatalThatEndsIt(): void
    {
        [$status, $document] = self::runSuite();

        $this->assertNotSame(0, $status);
        $this->assertFalse($document['success']);
        $this->assertSame([
            ['type-error.php', 'a.obj'],
            ['fatal.php', 'a.obj'],
        ], self::failures($document));
        $this->assertStringContainsString('must be of type int, null given', $document['files'][0]['error']);
        $this->assertStringContainsString('Cannot redeclare', $document['files'][1]['error']);
    }

    /** @return array{int, array<string, mixed>} */
    private static function runSuite(string ...$options): array
    {
        $command = [
            \PHP_BINARY,
            __DIR__ . '/../../sh4objtest',
            'suite',
            '-s', __DIR__ . '/Fixtures/crash/suite.php',
            '--format=json',
            ...$options,
        ];
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $stdout = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($proc);

        return [$status, json_decode($stdout, true, flags: JSON_THROW_ON_ERROR)];
    }

    /**
     * @param array<string, mixed> $document
     * @return array{string, string}[]
     */
    private static function failures(array $document): array
    {
        return array_map(
            fn (array $file) => [basename($file['testFile']), basename($file['objectFile'])],
            array_filter($document['files'], fn (array $file) => !$file['success']),
        );
    }
}
