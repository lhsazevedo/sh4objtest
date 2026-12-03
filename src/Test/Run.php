<?php

declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Test;

use Lhsazevedo\Sh4ObjTest\Simulator\Arguments\Struct;
use Lhsazevedo\Sh4ObjTest\Simulator\BinaryMemory;
use Lhsazevedo\Sh4ObjTest\Simulator\CallingConventions\CallingConvention;
use Lhsazevedo\Sh4ObjTest\Simulator\CallingConventions\DefaultCallingConvention;
use Lhsazevedo\Sh4ObjTest\Simulator\CallingConventions\StructCallingConvention;
use Lhsazevedo\Sh4ObjTest\Simulator\Simulator;
use Lhsazevedo\Sh4ObjTest\Simulator\Types\U16;
use Lhsazevedo\Sh4ObjTest\Simulator\Types\U32;
use Lhsazevedo\Sh4ObjTest\Simulator\Types\U8;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\GeneralRegister;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\FloatingPointRegister;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\Operations\ControlFlowOperation;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\Operations\ReadOperation;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\Operations\StoreQueueFlushOperation;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\Operations\CacheBlockOperation;
use Lhsazevedo\Sh4ObjTest\Simulator\SuperH4\Operations\WriteOperation;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\CallCommand;
use Lhsazevedo\Sh4ObjTest\Test\Expectations\ReturnExpectation;

class Run
{
    private ?string $disasm = null;

    /** @var string[] */
    private array $registerLog = [];

    /** @var string[] */
    private array $messages = [];

    private CoverageTracker $coverage;

    private ExpectationMatcher $matcher;

    private ?ControlFlowOperation $delayedBranch = null;

    private bool $running = true;

    public function __construct(
        private EventListener $events,
        private TestCaseDTO $testCase,
        private bool $shouldOutputDisasm,
        private ArgumentVerifier $argumentVerifier = new ArgumentVerifier(),
        private ReturnValueVerifier $returnValueVerifier = new ReturnValueVerifier(),
    )
    {
        $this->coverage = new CoverageTracker($this->testCase->linkedProgram->sectionRanges);
    }

    public function run(): RunResult
    {
        $memory = new BinaryMemory(
            1024 * 1024 * 16,
            randomize: $this->testCase->shouldRandomizeMemory,
        );

        $program = $this->testCase->linkedProgram;
        $memory->writeBytes(0, $program->image);

        $this->matcher = new ExpectationMatcher(
            $this->testCase->expectations,
            $program->symbols,
            $this->testCase->testRelocations,
            $this->testCase->defaultCallbacks,
            $this->testCase->defaultConventions,
            $program->unresolvedRelocations,
            $this->argumentVerifier,
            $this->fulfilled(...),
            $this->logInfo(...),
        );

        // Initializations (FIXME: bad name)
        foreach ($this->testCase->initializations as $initialization) {
            switch ($initialization->size) {
                case U8::BIT_COUNT:
                    // TODO: Use SInt value object
                    $memory->writeUInt8($initialization->address, U8::of($initialization->value & U8::MAX_VALUE));
                    break;

                case U16::BIT_COUNT:
                    // TODO: Use SInt value object
                    $memory->writeUInt16($initialization->address, U16::of($initialization->value & U16::MAX_VALUE));
                    break;

                case U32::BIT_COUNT:
                    // TODO: Use SInt value object
                    $memory->writeUInt32($initialization->address, U32::of($initialization->value & U32::MAX_VALUE));
                    break;

                default:
                    throw new \Exception("Unsupported initialization size $initialization->size", 1);
            }
        }

        $simulator = new Simulator($memory, $this->testCase->sr);

        $simulator->onDisasm($this->disasm(...));
        $simulator->onAddLog($this->addLog(...));

        $stackPointer = U32::of(1024 * 1024 * 16 - 4);
        $simulator->setRegister(15, $stackPointer);

        do {
            $this->running = true;

            $command = $this->matcher->peek();
            if (!($command instanceof CallCommand)) {
                throw new \Exception(
                    "First or after return must be a call command", 1
                );
            }

            $entryAddress = $program->resolveEntryAddress($command->symbol);
            if ($entryAddress === null) {
                throw new \Exception("Entry symbol {$command->symbol} not found.", 1);
            }
            $simulator->setPc($entryAddress);

            $convention = new DefaultCallingConvention();
            if ($command->variadicFixed !== null) {
                $convention->variadic($command->variadicFixed);
            }
            $this->matcher->shift();
            $returnArea = $this->setupArguments(
                $simulator,
                $convention,
                $command->arguments,
                $this->structReturn(),
            );
            // An unmocked local call runs, and its RTS returns elsewhere
            $returnAddress = $simulator->getPr();

            while ($this->running || $simulator->nextIsDelaySlot()) {
                // By hadling the returned instruction instead of the actual
                // operation that was done, this code is doomed to be messy.
                // We should have a intermediary class, or even make the simulator
                // emit an event when the actual operation is done.

                $delayedBranch = $this->delayedBranch;

                try {
                    $this->coverage->logExecute($simulator->getPc(), 2);
                    $instruction = $simulator->step();
                } catch (\Exception $e) {
                    throw $e;
                } finally {
                    // TODO: Refator duplicated calls to outputMessages
                    $this->outputMessages();
                }

                // TODO: Refactor to match expression
                if ($instruction instanceof ControlFlowOperation && $instruction->taken) {
                    if ($instruction->hasDelaySlot()) {
                        $this->delayedBranch = $instruction;
                    } elseif ($this->matcher->matchBranch($simulator, $instruction, $entryAddress)) {
                        $this->stop();
                    }
                } else if ($instruction instanceof WriteOperation) {
                    $this->coverage->logWrite($instruction->target->value, (int) $instruction->value::BIT_COUNT / 8);
                    $this->matcher->matchWrite($simulator, $instruction);
                } else if ($instruction instanceof ReadOperation) {
                    $this->coverage->logRead($instruction->source->value, $instruction->value::BIT_COUNT / 8);
                    $this->matcher->matchRead($simulator, $instruction);
                } else if ($instruction instanceof StoreQueueFlushOperation) {
                    $this->matcher->matchStoreQueueFlush($simulator, $instruction);
                } else if ($instruction instanceof CacheBlockOperation) {
                    $this->matcher->matchCacheBlock($simulator, $instruction);
                }

                $this->outputMessages();

                // Stop on the entry's RTS
                if ($instruction instanceof ControlFlowOperation
                    && $instruction->opcode === 0x000B
                    && $instruction->target->value === $returnAddress
                ) {
                    $this->logInfo("Program returned");
                    $this->stop();
                    // TODO: Add return expectation check here,
                    // but we'll need to wait for the delayed return.
                }

                if ($delayedBranch) {
                    // Call matchBranch only if the delayed branch is not an RTS
                    if ($delayedBranch->opcode !== 0x000B) {
                        if ($this->matcher->matchBranch($simulator, $delayedBranch, $entryAddress)) {
                            $this->stop();
                        }
                    }
                    $this->delayedBranch = null;
                }

                $this->outputMessages();

                if ($this->testCase->shouldStopWhenFulfilled && $this->matcher->isEmpty()) {
                    break;
                }
            }

            $returnExpectation = $this->matcher->peek();
            if ($returnExpectation && ($returnExpectation instanceof ReturnExpectation)) {
                $this->matcher->shift();

                $message = $this->returnValueVerifier->verify($simulator, $returnExpectation->value, $returnArea);
                $this->fulfilled($message);
            }
        } while ($this->matcher->peek() instanceof CallCommand);

        if (!$this->matcher->isEmpty()) {
            $names = array_map(fn ($e) => $e::class, $this->matcher->remaining());
            throw new \Exception("Pending expectations: " . implode(', ', $names), 1);
        }

        $this->outputMessages();

        $count = count($this->testCase->expectations);

        $name = self::humanizeName($this->testCase->name);

        $expectationsMessage = match (true) {
            $count === 0 => "<fg=yellow>no expectations</>",
            $count === 1 => "1 expectation",
            default => "$count expectations",
        };

        $this->events->onTestPassed($name, $expectationsMessage);

        return new RunResult(
            name: $name,
            message: $expectationsMessage,
            coverage: $this->coverage,
        );
    }

    public static function humanizeName(string $name): string
    {
        $name = preg_replace('/^test_?/', '', $name, 1);
        $name = str_replace('_', ' ', $name);
        $name = preg_replace('/([a-z])([A-Z])/', '$1 $2', $name);
        return ucfirst(strtolower($name));
    }

    /** The struct the entry call is expected to return, if it returns one. */
    private function structReturn(): ?Struct
    {
        foreach ($this->matcher->remaining() as $expectation) {
            if ($expectation instanceof CallCommand) {
                return null;
            }

            if ($expectation instanceof ReturnExpectation) {
                return $expectation->value instanceof Struct ? $expectation->value : null;
            }
        }

        return null;
    }

    /**
     * Sets up the entry call as an SHC caller would, and returns the address
     * of the area a struct return is written to.
     *
     * @param array<int|float|Struct> $arguments
     */
    private function setupArguments(
        Simulator $simulator,
        CallingConvention $convention,
        array $arguments,
        ?Struct $returns,
    ): ?int
    {
        $memory = $simulator->getMemory();

        /** @var array<int, string> $stack bytes by offset from the new R15 */
        $stack = [];
        $returnArea = null;

        if ($returns !== null) {
            // The caller's frame holds the area, above the arguments
            $returnArea = $simulator->getRegister(15)->value - self::slotSize($returns->size);
            $simulator->setRegister(15, U32::of($returnArea));
            $storage = self::structConvention($convention)->takeReturnAreaStorage();
            $stack[$storage->offset] = pack('V', $returnArea);
        }

        foreach ($arguments as $argument) {
            if ($argument instanceof Struct) {
                $storage = self::structConvention($convention)->takeStructStorage($argument->size);
                $stack[$storage->offset] = $memory->readBytes($argument->address, $argument->size);
                continue;
            }

            $storage = $convention->takeArgumentStorageForValue($argument);

            if ($storage instanceof GeneralRegister) {
                $simulator->setRegister($storage->index(), U32::of($argument & U32::MAX_VALUE));
                continue;
            }

            if ($storage instanceof FloatingPointRegister) {
                $simulator->setFloatRegister($storage->index(), $argument);
                continue;
            }

            $stack[$storage->offset] = pack('V', is_float($argument)
                ? unpack('L', pack('f', $argument))[1]
                : $argument & U32::MAX_VALUE);
        }

        $size = 0;
        foreach ($stack as $offset => $bytes) {
            $size = max($size, $offset + self::slotSize(strlen($bytes)));
        }

        // The first stack argument sits at @(0,R15)
        $stackPointer = $simulator->getRegister(15)->value - $size;
        foreach ($stack as $offset => $bytes) {
            $memory->writeBytes($stackPointer + $offset, $bytes);
        }
        $simulator->setRegister(15, U32::of($stackPointer));

        return $returnArea;
    }

    private static function slotSize(int $size): int
    {
        return ($size + 3) & ~3;
    }

    private static function structConvention(CallingConvention $convention): StructCallingConvention
    {
        if (!$convention instanceof StructCallingConvention) {
            throw new \Exception(get_class($convention) . " does not support struct arguments or returns");
        }

        return $convention;
    }

    /**
     * @param string[] $operands
     */
    private function disasm(Simulator $simulator, string $instruction, array $operands = []): void
    {
        if (!$this->shouldOutputDisasm) {
            return;
        }

        $fg = 'default';

        if (preg_match('/^(B.*|J.*|RTS)/', $instruction)) {
            $fg = 'red';
        } elseif (preg_match('/^(TST|CMP.*|FCMP.*)$/', $instruction)) {
            $fg = 'yellow';
        } elseif (preg_match('/^(.*\.(L|W|B|S)|MOVA)$/', $instruction, $matches)) {
            $fg = 'white';
        } elseif ($instruction === 'NOP') {
            $fg = 'gray';
        }

        $addr = str_pad(dechex($simulator->getDisasmPc()), 6, '0', STR_PAD_LEFT);

        $line = "<fg=gray>0x$addr " . $simulator->getMemory()->readUInt16($simulator->getDisasmPc())->hex() . "</> ";
        $line .= $simulator->inDelaySlot() ? '_' : ' ';

        $instruction = str_pad($instruction, 8, ' ', STR_PAD_RIGHT);
        $line .= "<fg=$fg>$instruction</>";

        $styleOperand = function ($operand) {
            $fg = 'default';

            // FIXME
            $operand = trim($operand);

            $prefix = '';
            $suffix = '';
            if (preg_match('/^([@+-]*)(F?R\d+|PR|PC|MACL|FPUL)([+-]*)$/', $operand, $matches)) {
                $prefix = $matches[1];
                $operand = $matches[2];
                $suffix = $matches[3];
                $fg = 'bright-magenta';

                if (in_array($operand, ['PR', 'PC', 'MACL', 'FPUL'])) {
                    $fg = 'magenta';
                }
            } else if (preg_match('/^#-?(:?H\')?[0-9A-Za-z]+$/', $operand, $matches)) {
                $fg = 'bright-green';
            }

            return "$prefix<fg=$fg>$operand</>$suffix";
        };

        $operands = array_map(function ($operand) use ($styleOperand) {
            if (str_starts_with($operand, '@(')) {
                $operands = explode(',', substr($operand, 2, -1));
                $operands = join('<fg=default>,</>', array_map($styleOperand, $operands));
                return "@<fg=default>(</>$operands<fg=default>)</>";
            }

            return $styleOperand($operand);
        }, $operands);

        $line .= ' ' . implode('<fg=default>,</>', $operands);

        $this->disasm = $line;
    }

    private function outputMessages(): void
    {
        $addLog = function ($line, $log) {
            $len = strlen(strip_tags($line));
            $padn = 40 - $len;

            if ($padn > 0) {
                $line .= str_repeat(' ', $padn);
            }

            $line .= '<fg=gray>' . implode(' ', $log) . '</>';

            return $line;
        };

        if ($this->disasm) {
            $disasm = $addLog($this->disasm, $this->registerLog);
            $this->events->onDisasm($disasm);
        }

        foreach ($this->messages as $message) {
            $this->events->onMessage($message);
        }

        $this->disasm = null;
        $this->messages = [];
        $this->registerLog = [];
    }

    private function fulfilled(string $message): void {
        $this->handleMessage("<fg=green>✔ Fulfilled: $message</>");
    }

    private function logInfo(string $str): void {
        $this->handleMessage("<fg=blue>$str</>");
    }

    private function addLog(Simulator $simulator, string $str): void {
        $this->registerLog[] = $str;
    }

    /**
     * Either output message or store it for later when in disasm mode
     */
    private function handleMessage(string $message): void
    {
        if (!$this->shouldOutputDisasm) {
            return;
        }

        $this->messages[] = $message;
    }

    private function stop(): void
    {
        $this->running = false;
    }
}
