<?php

declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Console;

use Lhsazevedo\Sh4ObjTest\Test\CompactEventListener;
use Lhsazevedo\Sh4ObjTest\Test\ConsoleEventListener;
use Lhsazevedo\Sh4ObjTest\Test\Controller;
use Lhsazevedo\Sh4ObjTest\Test\CoverageReporter;
use Lhsazevedo\Sh4ObjTest\Test\NullEventListener;
use Lhsazevedo\Sh4ObjTest\Test\Runner;
use Lhsazevedo\Sh4ObjTest\Test\SuiteResult;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'suite',
    description: 'Run a test suite',
)]
class SuiteCommand extends Command
{
    public function  configure(): void
    {
        $this->addOption('suite', 's', InputOption::VALUE_REQUIRED, 'The suite to run')
            ->addOption('disasm', 'd', InputOption::VALUE_NONE, 'Print asm instructions during test execution')
            ->addOption('coverage', 'c', InputOption::VALUE_NONE, 'Print coverage information')
            ->addOption('coverage-full', null, InputOption::VALUE_NONE, 'Show all uncovered ranges and unaccessed variables instead of a trimmed summary')
            ->addOption('fail-fast', null, InputOption::VALUE_NONE, 'Stop at the first failing test instead of running the rest of the suite')
            ->addOption('parallel', 'p', InputOption::VALUE_NONE, 'Run test files across multiple worker processes')
            ->addOption('workers', null, InputOption::VALUE_REQUIRED, 'Number of parallel worker processes (default: number of CPU cores). Only meaningful with --parallel')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: "pretty" or "json"', 'pretty')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Write --format=json output to this file instead of stdout')
            ->addOption('list', null, InputOption::VALUE_NONE, 'List the test files and objects that would run, without running them')
            ->addArgument('testcase', InputArgument::OPTIONAL, 'A test file, or a directory of them, to run alone');
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $suiteFile = getcwd() . '/tests.php';

        if ($suiteFile = $input->getOption('suite')) {
            $suiteFile = realpath($suiteFile);
        }

        $suiteDir = dirname($suiteFile);
        $suite = require $suiteFile;
        $sourcePaths = $suite['sourcePaths'] ?? [];
        $callBlocklist = $suite['callBlocklist'] ?? [];

        $format = $input->getOption('format');
        if (!in_array($format, ['pretty', 'json'], true)) {
            $output->writeln("<error>Invalid --format \"{$format}\", expected \"pretty\" or \"json\".</error>");
            return Command::INVALID;
        }

        $parallel = (bool) $input->getOption('parallel');
        $disasm = (bool) $input->getOption('disasm');

        if ($parallel && $disasm) {
            $output->writeln('<error>--parallel does not support --disasm.</error>');
            return Command::INVALID;
        }

        $shouldTrackCoverage = (bool) $input->getOption('coverage');
        $coverageFull = (bool) $input->getOption('coverage-full');
        $failFast = (bool) $input->getOption('fail-fast');
        $testCaseFilter = null;
        if (($testCase = $input->getArgument('testcase')) !== null) {
            $testCaseFilter = realpath($testCase);
            if ($testCaseFilter === false) {
                $output->writeln("<error>No such test file or directory: {$testCase}</error>");
                return Command::INVALID;
            }
        }

        $workItems = Runner::collectWorkItems($suiteFile, $testCaseFilter);
        if ($testCaseFilter !== null && $workItems === []) {
            $output->writeln("<error>No test in the suite is {$testCase} or under it.</error>");
            return Command::FAILURE;
        }

        if ($input->getOption('list')) {
            $this->printWorkItems($output, $workItems, $format);
            return Command::SUCCESS;
        }

        // json output is a single document printed at the end; live per-test
        // console lines would otherwise interleave with (or precede) it.
        // Otherwise, -v prints every test as it runs; by default only
        // failures are shown, plus a progress line and a final summary.
        $events = match (true) {
            $format === 'json' => new NullEventListener(),
            $output->isVerbose() || $disasm => new ConsoleEventListener($output),
            default => new CompactEventListener($output),
        };

        if ($parallel) {
            $workersOption = $input->getOption('workers');
            $workerCount = $workersOption !== null ? (int) $workersOption : Controller::detectCoreCount();

            $binPath = self::resolveBinPath((string) ($_SERVER['argv'][0] ?? ''));
            if ($binPath === false) {
                $output->writeln('<error>Could not resolve the sh4objtest binary path for spawning workers.</error>');
                return Command::FAILURE;
            }

            $controller = new Controller($events, $binPath, $workerCount, $shouldTrackCoverage, $failFast, $callBlocklist);
            $result = $controller->run($workItems);
        } else {
            $runner = new Runner(
                events: $events,
                shouldOutputDisasm: $disasm,
                failFast: $failFast,
                callBlocklist: $callBlocklist,
            );

            // A fatal error in a test file ends the process before runSuite()
            // returns; report it from here. PHP's own message goes to stderr,
            // off --format=json's stdout.
            ini_set('display_errors', 'stderr');
            register_shutdown_function(function () use ($runner, $output, $format, $input, $shouldTrackCoverage, $coverageFull, $sourcePaths, $suiteDir): void {
                $fatal = Runner::fatalError();
                $result = $fatal !== null ? $runner->abortSuite($fatal) : null;
                if ($result !== null) {
                    $this->printResult($output, $result, $format, $input->getOption('output'), $shouldTrackCoverage, $coverageFull, $sourcePaths, $suiteDir);
                }
            });

            $result = $runner->runSuite($workItems);
        }

        $this->printResult($output, $result, $format, $input->getOption('output'), $shouldTrackCoverage, $coverageFull, $sourcePaths, $suiteDir);

        return $result->success ? Command::SUCCESS : Command::FAILURE;
    }

    private static function resolveBinPath(string $argv0): string|false
    {
        // Inside a PHAR (php foo.phar) or a phpmicro self-executable — the two
        // distributed forms — this is the absolute archive/executable path
        // however it was invoked. Empty only for the raw entry script, where
        // argv[0] is a real relative/CWD path realpath() can resolve.
        $running = \Phar::running(false);
        if ($running !== '') {
            return $running;
        }

        return realpath($argv0);
    }

    /** @param array{testFile: string, objectFile: string}[] $workItems */
    private function printWorkItems(OutputInterface $output, array $workItems, string $format): void
    {
        if ($format === 'json') {
            $output->write(json_encode($workItems, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            return;
        }

        foreach ($workItems as $item) {
            $output->writeln("{$item['testFile']}  {$item['objectFile']}", OutputInterface::OUTPUT_RAW);
        }
    }

    /** @param array<string,string> $sourcePaths */
    private function printResult(
        OutputInterface $output,
        SuiteResult $result,
        string $format,
        ?string $outputPath,
        bool $shouldTrackCoverage,
        bool $coverageFull,
        array $sourcePaths,
        string $suiteDir,
    ): void
    {
        $coverageData = $shouldTrackCoverage ? CoverageReporter::collect($result->objectResults, $sourcePaths, $suiteDir) : null;

        if ($format === 'json') {
            $document = [
                'success' => $result->success,
                'files' => $result->files,
                'coverage' => $coverageData,
            ];

            $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

            if ($outputPath !== null) {
                file_put_contents($outputPath, $json);
                $output->writeln("<info>Wrote results to {$outputPath}</info>");
            } else {
                $output->write($json);
            }

            return;
        }

        if ($coverageData !== null) {
            CoverageReporter::render($output, $coverageData, $coverageFull);
        }
    }
}
