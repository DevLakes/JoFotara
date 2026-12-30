<?php

namespace JBadarneh\JoFotara\Compliance\Support;

use InvalidArgumentException;

/**
 * Exact decimal number. No floating point is involved at any step, and no PHP
 * extension is required.
 *
 * Values are created from strings or integers. Floats are refused: by the time
 * an amount is a float it may already be wrong.
 */
final class Decimal
{
    private const LIMB = 7;

    private function __construct(
        private readonly bool $negative,
        private readonly string $digits, // unscaled value, no leading zeros
        private readonly int $scale,
    ) {}

    public static function of(string|int|self $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/D', (string) $value, $m)) {
            throw new InvalidArgumentException("'$value' is not a plain decimal number");
        }

        $fraction = $m[3] ?? '';

        return self::make($m[1] === '-', $m[2].$fraction, strlen($fraction));
    }

    public static function zero(): self
    {
        return new self(false, '0', 0);
    }

    /**
     * @param  iterable<self>  $values
     */
    public static function sum(iterable $values): self
    {
        $total = self::zero();
        foreach ($values as $value) {
            $total = $total->plus($value);
        }

        return $total;
    }

    public function plus(string|int|self $other): self
    {
        $other = self::of($other);
        $scale = max($this->scale, $other->scale);
        $a = $this->unscaled($scale);
        $b = $other->unscaled($scale);

        if ($this->negative === $other->negative) {
            return self::make($this->negative, self::add($a, $b), $scale);
        }

        return self::compareDigits($a, $b) >= 0
            ? self::make($this->negative, self::subtract($a, $b), $scale)
            : self::make($other->negative, self::subtract($b, $a), $scale);
    }

    public function minus(string|int|self $other): self
    {
        return $this->plus(self::of($other)->negated());
    }

    public function times(string|int|self $other): self
    {
        $other = self::of($other);

        return self::make(
            $this->negative !== $other->negative,
            self::multiply($this->digits, $other->digits),
            $this->scale + $other->scale
        );
    }

    /**
     * Divide, rounding half away from zero at the given number of decimals
     */
    public function dividedBy(string|int|self $other, int $scale): self
    {
        $other = self::of($other);
        if ($other->isZero()) {
            throw new InvalidArgumentException('Division by zero');
        }

        // One extra digit decides the rounding: the remainder below it can only
        // confirm a 5 as "at least half"
        $shift = $scale + 1 + $other->scale - $this->scale;
        $dividend = $this->digits.str_repeat('0', max(0, $shift));
        $divisor = $other->digits.str_repeat('0', max(0, -$shift));

        return self::make($this->negative !== $other->negative, self::divide($dividend, $divisor), $scale + 1)
            ->rounded($scale);
    }

    /**
     * Round half away from zero. This is the only rounding mode of the engine.
     */
    public function rounded(int $scale): self
    {
        if ($this->scale <= $scale) {
            return self::make($this->negative, $this->unscaled($scale), $scale);
        }

        $drop = $this->scale - $scale;
        $digits = str_pad($this->digits, $drop + 1, '0', STR_PAD_LEFT);
        $kept = substr($digits, 0, -$drop);

        if ($digits[strlen($digits) - $drop] >= '5') {
            $kept = self::add($kept, '1');
        }

        return self::make($this->negative, $kept, $scale);
    }

    public function negated(): self
    {
        return self::make(! $this->negative, $this->digits, $this->scale);
    }

    public function absolute(): self
    {
        return new self(false, $this->digits, $this->scale);
    }

    public function compareTo(string|int|self $other): int
    {
        $difference = $this->minus($other);

        return $difference->isZero() ? 0 : ($difference->negative ? -1 : 1);
    }

    public function equals(string|int|self $other): bool
    {
        return $this->compareTo($other) === 0;
    }

    public function isGreaterThan(string|int|self $other): bool
    {
        return $this->compareTo($other) > 0;
    }

    public function isLessThan(string|int|self $other): bool
    {
        return $this->compareTo($other) < 0;
    }

    public function isZero(): bool
    {
        return $this->digits === '0';
    }

    public function isNegative(): bool
    {
        return $this->negative;
    }

    public function isPositive(): bool
    {
        return ! $this->negative && ! $this->isZero();
    }

    /**
     * Number of decimals actually used, ignoring trailing zeros
     */
    public function significantScale(): int
    {
        if ($this->isZero()) {
            return 0;
        }

        $trailing = strlen($this->digits) - strlen(rtrim($this->digits, '0'));

        return max(0, $this->scale - $trailing);
    }

    /**
     * The value with exactly the given number of decimals
     */
    public function toFixed(int $scale): string
    {
        return (string) $this->rounded($scale);
    }

    public function __toString(): string
    {
        $digits = str_pad($this->digits, $this->scale + 1, '0', STR_PAD_LEFT);
        $text = $this->scale === 0
            ? $digits
            : substr($digits, 0, -$this->scale).'.'.substr($digits, -$this->scale);

        return ($this->negative ? '-' : '').$text;
    }

    private static function make(bool $negative, string $digits, int $scale): self
    {
        $digits = ltrim($digits, '0');

        return $digits === '' ? new self(false, '0', $scale) : new self($negative, $digits, $scale);
    }

    private function unscaled(int $scale): string
    {
        return $this->digits.str_repeat('0', $scale - $this->scale);
    }

    private static function compareDigits(string $a, string $b): int
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');

        return strlen($a) <=> strlen($b) ?: strcmp($a, $b) <=> 0;
    }

    /**
     * @return list<int> Limbs, least significant first
     */
    private static function limbs(string $digits): array
    {
        return array_map(
            fn (string $chunk) => (int) strrev($chunk),
            str_split(strrev($digits), self::LIMB)
        );
    }

    /**
     * @param  list<int>  $limbs
     */
    private static function join(array $limbs): string
    {
        $digits = '';
        foreach (array_reverse($limbs) as $limb) {
            $digits .= str_pad((string) $limb, self::LIMB, '0', STR_PAD_LEFT);
        }

        return $digits;
    }

    private static function add(string $a, string $b): string
    {
        $x = self::limbs($a);
        $y = self::limbs($b);
        $result = [];
        $carry = 0;
        for ($i = 0, $n = max(count($x), count($y)); $i < $n || $carry; $i++) {
            $sum = ($x[$i] ?? 0) + ($y[$i] ?? 0) + $carry;
            $result[] = $sum % 10 ** self::LIMB;
            $carry = intdiv($sum, 10 ** self::LIMB);
        }

        return self::join($result);
    }

    /**
     * $a must not be smaller than $b
     */
    private static function subtract(string $a, string $b): string
    {
        $x = self::limbs($a);
        $y = self::limbs($b);
        $borrow = 0;
        foreach ($x as $i => $limb) {
            $difference = $limb - ($y[$i] ?? 0) - $borrow;
            $borrow = $difference < 0 ? 1 : 0;
            $x[$i] = $difference + $borrow * 10 ** self::LIMB;
        }

        return self::join($x);
    }

    private static function multiply(string $a, string $b): string
    {
        $x = self::limbs($a);
        $y = self::limbs($b);
        $result = array_fill(0, count($x) + count($y), 0);
        foreach ($x as $i => $left) {
            $carry = 0;
            foreach ($y as $j => $right) {
                $value = $result[$i + $j] + $left * $right + $carry;
                $result[$i + $j] = $value % 10 ** self::LIMB;
                $carry = intdiv($value, 10 ** self::LIMB);
            }
            $result[$i + count($y)] += $carry;
        }

        return self::join($result);
    }

    private static function divide(string $dividend, string $divisor): string
    {
        $quotient = '';
        $remainder = '0';
        foreach (str_split($dividend) as $digit) {
            $remainder = ltrim($remainder.$digit, '0');
            $count = 0;
            while (self::compareDigits($remainder, $divisor) >= 0) {
                $remainder = ltrim(self::subtract($remainder, $divisor), '0');
                $count++;
            }
            $quotient .= $count;
        }

        return $quotient;
    }
}
