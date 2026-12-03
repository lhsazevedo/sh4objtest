<?php
declare(strict_types=1);

namespace Lhsazevedo\Sh4ObjTest\Simulator;

use Lhsazevedo\Sh4ObjTest\Simulator\Types\U32;

class SymbolTable {
    /**
     * @var Symbol[]
     */
    private array $symbols = [];

    /** Sorting on every add made linking a large object quadratic: sort on the first ordered read instead. */
    private bool $sorted = true;

    /**
     * Add a symbol to the map. The first symbol added at an address wins, but
     * a function wins over a label.
     *
     * TODO: Keep every symbol at an address and choose when reading.
     *
     * @param Symbol $symbol The symbol to add.
     */
    public function addSymbol(Symbol $symbol): void {
        $address = $symbol->address->value;
        $current = $this->symbols[$address] ?? null;
        if ($current !== null && ($current->callable || !$symbol->callable)) {
            return;
        }

        $this->symbols[$address] = $symbol;
        $this->sorted = false;
    }

    private function sort(): void {
        if (!$this->sorted) {
            ksort($this->symbols);
            $this->sorted = true;
        }
    }

    public function getSymbolForAddress(U32 $address): ?Symbol {
        $this->sort();
        $addressValue = $address->value;
        $prevSymbol = null;

        foreach ($this->symbols as $startAddress => $symbol) {
            if ($addressValue < $startAddress) {
                // Address is between prevAddress and startAddress
                return $prevSymbol;
            }
            $prevSymbol = $symbol;
        }

        // If the address is beyond the last symbol's range, return the last symbol
        return $prevSymbol;
    }

    public function getSymbolAtAddress(U32 $address): ?Symbol {
        return $this->symbols[$address->value] ?? null;
    }

    /**
     * @return Symbol[]
     */
    public function getSymbols(): array {
        $this->sort();
        return $this->symbols;
    }
}
