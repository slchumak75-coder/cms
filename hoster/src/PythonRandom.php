<?php
declare(strict_types=1);

/**
 * The small subset of Python's random.Random API used by the storefront.
 * Python seeds MT19937 with init_by_array for an integer seed; PHP's mt_srand
 * uses a different initialization path, so using mt_srand would change cards.
 */
final class PythonRandom
{
    private const N = 624;
    private const M = 397;
    private array $mt = [];
    private int $index = self::N;

    public function __construct(int $seed)
    {
        $this->initGenrand(19650218);
        $key = [$seed & 0xffffffff];
        $keyLength = count($key);
        $i = 1;
        $j = 0;
        for ($k = max(self::N, $keyLength); $k > 0; $k--) {
            $previous = $this->mt[$i - 1];
            $mixed = ($previous ^ ($previous >> 30)) * 1664525;
            $this->mt[$i] = $this->u32(($this->mt[$i] ^ $mixed) + $key[$j] + $j);
            $i++;
            $j++;
            if ($i >= self::N) {
                $this->mt[0] = $this->mt[self::N - 1];
                $i = 1;
            }
            if ($j >= $keyLength) {
                $j = 0;
            }
        }
        for ($k = self::N - 1; $k > 0; $k--) {
            $previous = $this->mt[$i - 1];
            $mixed = ($previous ^ ($previous >> 30)) * 1566083941;
            $this->mt[$i] = $this->u32(($this->mt[$i] ^ $mixed) - $i);
            $i++;
            if ($i >= self::N) {
                $this->mt[0] = $this->mt[self::N - 1];
                $i = 1;
            }
        }
        $this->mt[0] = 0x80000000;
        $this->index = self::N;
    }

    public function shuffle(array &$items): void
    {
        for ($i = count($items) - 1; $i > 0; $i--) {
            $j = $this->randBelow($i + 1);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }
    }

    public function getRandBits(int $bits): int
    {
        if ($bits <= 0) {
            return 0;
        }
        if ($bits <= 32) {
            return $this->genrandUint32() >> (32 - $bits);
        }
        // Not needed by shuffle(), but keeping the general form makes the
        // implementation less surprising to maintainers.
        $result = 0;
        $remaining = $bits;
        while ($remaining > 0) {
            $take = min(32, $remaining);
            $result = ($result << $take) | $this->getRandBits($take);
            $remaining -= $take;
        }
        return $result;
    }

    private function randBelow(int $n): int
    {
        if ($n <= 0) {
            throw new InvalidArgumentException('randBelow expects a positive integer');
        }
        $bits = strlen(decbin($n));
        do {
            $value = $this->getRandBits($bits);
        } while ($value >= $n);
        return $value;
    }

    private function initGenrand(int $seed): void
    {
        $this->mt[0] = $seed & 0xffffffff;
        for ($i = 1; $i < self::N; $i++) {
            $previous = $this->mt[$i - 1];
            $this->mt[$i] = $this->u32(1812433253 * ($previous ^ ($previous >> 30)) + $i);
        }
    }

    private function genrandUint32(): int
    {
        if ($this->index >= self::N) {
            for ($kk = 0; $kk < self::N - self::M; $kk++) {
                $y = ($this->mt[$kk] & 0x80000000) | ($this->mt[$kk + 1] & 0x7fffffff);
                $this->mt[$kk] = $this->mt[$kk + self::M] ^ ($y >> 1) ^ (($y & 1) ? 0x9908b0df : 0);
            }
            for ($kk = self::N - self::M; $kk < self::N - 1; $kk++) {
                $y = ($this->mt[$kk] & 0x80000000) | ($this->mt[$kk + 1] & 0x7fffffff);
                $this->mt[$kk] = $this->mt[$kk + self::M - self::N] ^ ($y >> 1) ^ (($y & 1) ? 0x9908b0df : 0);
            }
            $y = ($this->mt[self::N - 1] & 0x80000000) | ($this->mt[0] & 0x7fffffff);
            $this->mt[self::N - 1] = $this->mt[self::M - 1] ^ ($y >> 1) ^ (($y & 1) ? 0x9908b0df : 0);
            $this->index = 0;
        }
        $y = $this->mt[$this->index++];
        $y ^= $y >> 11;
        $y ^= ($y << 7) & 0x9d2c5680;
        $y ^= ($y << 15) & 0xefc60000;
        $y ^= $y >> 18;
        return $this->u32($y);
    }

    private function u32(int $value): int
    {
        return $value & 0xffffffff;
    }
}
