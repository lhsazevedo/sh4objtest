<?php

declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Test;

use Lhsazevedo\Sh4ObjTest\ObjectParser;
use Lhsazevedo\Sh4ObjTest\Parser\ParsedObject;
use Lhsazevedo\Sh4ObjTest\Simulator\Exceptions\ExpectationException;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\CallCommand;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\ReturnExpectation;
use Lhsazevedo\Sh4ObjTest\TestCase;

class Runner
{
    /** @var array<string, array{0: ParsedObject, 1: string}> keyed by object file path */
    private static array $linkedObjectCache = [];

    /** @var array<string, ObjectResult> */
    private array $objectResults = [];
    /** @var array{testFile: string, objectFile: string, success: bool, tests: array{name: string, status: string, message: string}[], error?: string}[] */
    private array $files = [];
    private bool $success = true;
    /** @var ?array{testFile: string, objectFile: string} */
    private ?array $currentItem = null;

    public function __construct(
        private EventListener $events,
        private bool $shouldOutputDisasm = false,
        private bool $failFast = false,
        /** @var string[] */
        private array $callBlocklist = [],
    )
    {}

    public function runFile(string $testFile, string $objectFile): FileResult
    {
        $testCase = require $testFile;
        $reflectedBaseTestCase = new \ReflectionClass(TestCase::class);
        $reflectedTestCase = new \ReflectionClass($testCase);

        // TODO: Check if it is really necessary to
        // pass the parsed object to the test case.
        // A suite's groups fan multiple test files out against the same
        // objects, so cache the parsed+linked object across test files
        // instead of redoing it per test file (safe: rellocate() only
        // happens here, and nothing downstream mutates the parsed object).
        if (!isset(self::$linkedObjectCache[$objectFile])) {
            $parsedObject = ObjectParser::parse($objectFile);
            $linkedCode = self::linkObject($parsedObject);
            self::$linkedObjectCache[$objectFile] = [$parsedObject, $linkedCode];
        }
        [$parsedObject, $linkedCode] = self::$linkedObjectCache[$objectFile];

        $result = new FileResult();

        $this->events->onFileStarted($testFile, $objectFile);

        foreach ($reflectedTestCase->getMethods() as $reflectionMethod) {
            if (!$reflectionMethod->isPublic()) {
                continue;
            }

            if (!str_starts_with($reflectionMethod->name, 'test')) {
                continue;
            }

            /** @var TestCase */
            $currentTestCase = require $testFile;
            $currentTestCase->setParsedObject($parsedObject);
            $currentTestCase->setObjectFile($objectFile);
            call_user_func([$currentTestCase, $reflectionMethod->name]);

            $expectations = $reflectedBaseTestCase
                ->getProperty('expectations')
                ->getValue($currentTestCase);

            /** @var Entry */
            $entry = $reflectedBaseTestCase->getProperty('entry')
                ->getValue($currentTestCase);

            if ($entry->symbol) {
                $callCommand = new CallCommand($entry->symbol);
                // TODO: Rename to arguments
                $callCommand->arguments = $entry->parameters;
                array_unshift($expectations, $callCommand);

                if ($entry->return !== null || $entry->floatReturn !== null) {
                    $expectations[] = new ReturnExpectation(
                        $entry->return ?? $entry->floatReturn,
                    );
                }
            }

            $testRelocations = $reflectedBaseTestCase->getProperty('testRelocations')->getValue($currentTestCase);
            // TODO: Check if it's necessary to link on every test. Only the
            // external resolution depends on the per-test relocations; the
            // internal relocations and exports could be linked once per object.
            $callBlocklist = $reflectedBaseTestCase->getProperty('callBlocklist')->getValue($currentTestCase)
                ?? $this->callBlocklist;
            $linkedProgram = (new Linker())->link($parsedObject, $linkedCode, $testRelocations, $callBlocklist);

            $testCaseDto = new TestCaseDTO(
                name: $reflectionMethod->name,
                objectFile: $objectFile,
                linkedProgram: $linkedProgram,
                initializations: $reflectedBaseTestCase->getProperty('initializations')->getValue($currentTestCase),
                testRelocations: $testRelocations,
                expectations: $expectations,
                defaultCallbacks: $reflectedBaseTestCase->getProperty('defaultCallbacks')->getValue($currentTestCase),
                defaultConventions: $reflectedBaseTestCase->getProperty('defaultConventions')->getValue($currentTestCase),
                shouldRandomizeMemory: $reflectedBaseTestCase->getProperty('randomizeMemory')->getValue($currentTestCase),
                sr: $reflectedBaseTestCase->getProperty('sr')->getValue($currentTestCase),
                shouldStopWhenFulfilled: $reflectedBaseTestCase->getProperty('forceStop')->getValue($currentTestCase),
            );

            $run = new Run(
                $this->events,
                $testCaseDto,
                $this->shouldOutputDisasm,
            );

            try {
                $result->addRun($run->run());
            } catch (ExpectationException $e) {
                $name = Run::humanizeName($reflectionMethod->name);
                $this->events->onTestFailed($name, $e->getMessage());
                $result->addFailure($name, $e->getMessage());

                if ($this->failFast) {
                    break;
                }
            }
        }

        return $result;
    }

    /** @param array{testFile: string, objectFile: string}[] $workItems */
    public function runSuite(array $workItems): SuiteResult
    {
        $this->objectResults = [];
        $this->files = [];
        $this->success = true;

        $this->events->onSuiteStarted(count($workItems));

        foreach ($workItems as $item) {
            $this->currentItem = $item;

            try {
                $fileResult = $this->runFile($item['testFile'], $item['objectFile']);
            } catch (\Throwable $e) {
                $this->recordError($e->getMessage());

                if ($this->failFast) {
                    break;
                }

                continue;
            }

            $this->objectResults[$item['objectFile']] ??= new ObjectResult($item['objectFile']);
            $this->objectResults[$item['objectFile']]->mergeCoverage($fileResult->coverage);

            $fileSuccess = $fileResult->isSuccessful();
            $this->files[] = [
                'testFile' => $item['testFile'],
                'objectFile' => $item['objectFile'],
                'success' => $fileSuccess,
                'tests' => $fileResult->getTests(),
            ];

            $this->events->onFileFinished($item['testFile'], $item['objectFile'], $fileSuccess);

            if (!$fileSuccess) {
                $this->success = false;

                if ($this->failFast) {
                    break;
                }
            }
        }

        $this->currentItem = null;

        return $this->finishSuite();
    }

    /**
     * Ends a suite whose running file hit a fatal error, which runSuite()
     * can't catch (a redeclared method, out of memory). For a shutdown
     * function; null if no file was running.
     */
    public function abortSuite(string $message): ?SuiteResult
    {
        if ($this->currentItem === null) {
            return null;
        }

        $this->recordError($message);
        $this->currentItem = null;

        return $this->finishSuite();
    }

    /** The fatal error ending the process, if any; for shutdown functions. */
    public static function fatalError(): ?string
    {
        $error = error_get_last();
        if ($error === null || !($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR))) {
            return null;
        }

        return "{$error['message']} in {$error['file']}:{$error['line']}";
    }

    private function recordError(string $message): void
    {
        ['testFile' => $testFile, 'objectFile' => $objectFile] = $this->currentItem;

        $this->events->onFileError($testFile, $objectFile, $message);
        $this->events->onFileFinished($testFile, $objectFile, false);

        $this->files[] = [
            'testFile' => $testFile,
            'objectFile' => $objectFile,
            'success' => false,
            'tests' => [],
            'error' => $message,
        ];
        $this->success = false;
    }

    private function finishSuite(): SuiteResult
    {
        $result = new SuiteResult($this->success, $this->objectResults, $this->files);
        $this->events->onSuiteFinished($result);

        return $result;
    }

    /**
     * Flattens a suite file's groups into the (testFile, objectFile) pairs
     * that need to run — the cartesian product of each group's objects and
     * tests. Shared by sequential runSuite() and the parallel Controller so
     * both dispatch identical work. $testCaseFilter, an absolute path, keeps
     * the tests that are that file or under that directory.
     *
     * @return array{testFile: string, objectFile: string}[]
     */
    public static function collectWorkItems(string $suiteFile, ?string $testCaseFilter): array
    {
        $suite = require $suiteFile;
        $suiteDir = dirname($suiteFile);

        $items = [];
        foreach ($suite['groups'] as $group) {
            foreach ($group['objects'] as $object) {
                foreach ($group['tests'] as $test) {
                    $filePath = realpath("$suiteDir/$test");
                    if ($testCaseFilter !== null && !self::isUnder($filePath, $testCaseFilter)) {
                        continue;
                    }

                    // As the suite wrote it: tests may inspect the path,
                    // and realpath() would turn it native.
                    $objectPath = "$suiteDir/$object";
                    $items[] = ['testFile' => $filePath, 'objectFile' => $objectPath];
                }
            }
        }

        return $items;
    }

    private static function isUnder(string|false $path, string $filter): bool
    {
        $dir = rtrim($filter, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return $path === $filter || str_starts_with((string) $path, $dir);
    }

    public static function linkObject(ParsedObject $object): string {
        // TODO: Handle multiple units?
        $linkedCode = '';
        $address = 0;
        $sections = $object->unit->sections;
        // Link initialised sections first
        $initialised = array_filter($sections, fn ($section) => $section->objectDataEntries !== []);
        $uninitialised = array_diff_key($sections, $initialised);
        foreach ([...$initialised, ...$uninitialised] as $section) {
            $remainder = $address % $section->alignment;
            if ($remainder) {
                $address += $section->alignment - $remainder;
            }

            $section->rellocate($address);
            $address += $section->length;

            if ($section->objectDataEntries !== []) {
                $linkedCode = str_pad($linkedCode, $section->linkedAddress, "\0")
                    . $section->assembleObjectData();
            }
        }

        return $linkedCode;
    }
}
