<?php

namespace App\Support;

/**
 * A seeded stream of random numbers that belongs to its caller.
 *
 * PHP's own generator is global state. Seeding it with mt_srand() to make a
 * simulation reproducible would reach outside this object and change what every
 * other caller in the request gets, and Laravel's Str::random(), the queue and
 * the session are all in that blast radius. So this is a self-contained
 * generator instead: constructing one with the same seed always yields the same
 * stream, and constructing one changes nothing anywhere else.
 *
 * The algorithm is Marsaglia's xorshift128 over **four 32-bit words**. The
 * word size is the load-bearing choice and not an arbitrary one: PHP has no
 * unsigned integer and no wrapping arithmetic, so a 64-bit generator's
 * multiplies and adds silently promote to float the moment they overflow — the
 * first draft of this class did exactly that and emitted nothing but zeros.
 * Every operation below is a XOR or a shift on a value masked to 32 bits, so
 * all of it stays comfortably inside PHP's 64-bit int and there is nothing to
 * overflow.
 *
 * It is emphatically **not** cryptographic and must never be used where that
 * matters; it exists to make a Monte Carlo fan reproducible, which is close to
 * the opposite requirement.
 */
final class RandomSource
{
    private const MASK = 0xFFFFFFFF;

    /** @var list<int> Four 32-bit words. */
    private array $state;

    /** A drawn-but-unused second normal from the last Box-Muller pair. */
    private ?float $spare = null;

    public function __construct(int $seed)
    {
        // Expanded through sha256 rather than by arithmetic, which sidesteps the
        // 64-bit multiply a splitmix-style seeder would need. It also means
        // neighboring seeds — 1000 and 1001, say, or two courses one id apart —
        // produce unrelated streams rather than correlated ones.
        $words = unpack('N4', hash('sha256', (string) $seed, binary: true));

        $this->state = array_values($words);

        // All-zero is xorshift's single fixed point: it would emit zeros
        // forever. Unreachable from sha256 in practice, guarded anyway because
        // the failure is silent and total.
        if (array_sum($this->state) === 0) {
            $this->state = [0x9E3779B9, 0x243F6A88, 0xB7E15162, 0x85A308D3];
        }
    }

    /**
     * A standard normal deviate, mean 0 and standard deviation 1.
     *
     * Box-Muller, which produces two at a time; the second is kept rather than
     * thrown away, halving the transcendental cost across a run of hundreds of
     * thousands of draws. The `1 - u` guards the log against a u of exactly
     * zero, which the polar form cannot survive.
     */
    public function normal(): float
    {
        if ($this->spare !== null) {
            $normal = $this->spare;
            $this->spare = null;

            return $normal;
        }

        $u = 1.0 - $this->float();
        $v = $this->float();

        $radius = sqrt(-2.0 * log($u));
        $angle = 2.0 * M_PI * $v;

        $this->spare = $radius * sin($angle);

        return $radius * cos($angle);
    }

    /**
     * A float in [0, 1), carrying a full 53 bits of entropy.
     *
     * Two draws rather than one because a 32-bit word cannot fill a double's
     * mantissa, and a float built from 32 bits would visibly quantize the tails
     * of the normal above.
     */
    public function float(): float
    {
        $high = $this->next() >> 5;   // 27 bits
        $low = $this->next() >> 6;    // 26 bits

        return ($high * 67108864.0 + $low) / 9007199254740992.0;
    }

    /**
     * xorshift128, one 32-bit word per call.
     *
     * The state is a shift register: each call drops x, slides y and z down, and
     * writes the freshly mixed word into the last slot. Every value stays masked
     * to 32 bits and therefore non-negative, which is what lets `>>` be written
     * plainly — on a negative int PHP's arithmetic shift would sign-extend and
     * feed the generator its own high bits back.
     */
    private function next(): int
    {
        [$x, $y, $z, $w] = $this->state;

        $t = ($x ^ (($x << 11) & self::MASK)) & self::MASK;
        $next = ($w ^ ($w >> 19) ^ ($t ^ ($t >> 8))) & self::MASK;

        $this->state = [$y, $z, $w, $next];

        return $next;
    }
}
