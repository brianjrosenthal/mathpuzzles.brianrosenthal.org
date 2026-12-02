<?php
declare(strict_types=1);

/**
 * Decides whether what a reader typed is the answer to a puzzle. Pure
 * functions, no database.
 *
 * The rule is "celebrate if the number is right". The numbers are picked out
 * of both the reader's text and the puzzle's stored answer, and compared as
 * exact fractions, so every one of these matches an answer of "8":
 *     8      8 penguins      there are 8.      eight      8.0      16/2
 * and for an answer of "3/4":
 *     3/4    6/8    0.75    .75    three quarters is not understood, though.
 * Fractions never have to be in lowest terms.
 *
 * A stored answer may list several numbers ("7 and 1", "9, 7, 3"): the reader
 * must give all of them and no others, in any order. It may also offer
 * alternatives on separate lines or separated by " or " ("12 or 21"): any one
 * of them is right. An answer with no number in it ("Tuesday", "the red jar")
 * is compared as words instead.
 */
final class AnswerChecker {

    /** Number words a nine-year-old might type instead of digits. */
    private const WORDS = [
        'zero' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6,
        'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12,
        'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17,
        'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20, 'thirty' => 30, 'forty' => 40,
        'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90,
        'hundred' => 100, 'thousand' => 1000,
    ];

    /** Little words that do not change an answer made of words. */
    private const FILLER = ['a', 'an', 'the', 'is', 'it', 'its', 'are', 'was', 'of', 'answer', 'i', 'think', 'that'];

    /** Longest answer a reader may submit, in characters. */
    public const MAX_LENGTH = 200;

    /** True when $submitted is a right answer to a puzzle whose stored answer is $expected. */
    public static function isCorrect(string $submitted, string $expected): bool {
        $submitted = trim($submitted);
        if ($submitted === '' || trim($expected) === '') {
            return false;
        }
        foreach (self::alternatives($expected) as $alternative) {
            if (self::matches($submitted, $alternative)) {
                return true;
            }
        }
        return false;
    }

    /** True when a stored answer is one readers can be checked against. */
    public static function isUsable(string $expected): bool {
        foreach (self::alternatives($expected) as $alternative) {
            if (self::numbersIn($alternative) !== [] || self::wordsIn($alternative) !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * The separate right answers a stored answer offers: one per line, and
     * " or " between them on a line.
     * @return string[]
     */
    public static function alternatives(string $expected): array {
        $out = [];
        foreach (preg_split('/\R/u', $expected) ?: [] as $line) {
            foreach (preg_split('/\s+or\s+|\s*\|\s*/iu', $line) ?: [] as $part) {
                if (trim($part) !== '') {
                    $out[] = trim($part);
                }
            }
        }
        return $out;
    }

    private static function matches(string $submitted, string $expected): bool {
        $want = self::numbersIn($expected);
        if ($want !== []) {
            // Same numbers, in any order: "1 for Omar and 7 for Lena" answers "7 and 1".
            $got = self::numbersIn($submitted);
            sort($want);
            sort($got);
            return $got === $want;
        }
        // No number in the answer: every word of it must be in what was typed.
        $wantWords = self::wordsIn($expected);
        return $wantWords !== [] && array_diff($wantWords, self::wordsIn($submitted)) === [];
    }

    /**
     * Every number in a piece of text, each as a fraction in lowest terms
     * written "numerator/denominator" ("0.75" and "6/8" both give "3/4").
     * Understands whole numbers (with or without thousands commas), decimals,
     * fractions, mixed numbers ("2 1/3"), a leading minus sign and the number
     * words in WORDS. Units and other words are ignored; "%" and "$" too.
     *
     * @return string[] in the order they appear
     */
    public static function numbersIn(string $text): array {
        $t = mb_strtolower($text, 'UTF-8');
        // Typographic variants a phone keyboard or a paste may produce.
        $t = strtr($t, ['−' => '-', '–' => '-', '⁄' => '/', '÷' => '/', '½' => ' 1/2', '¼' => ' 1/4', '¾' => ' 3/4', '⅓' => ' 1/3', '⅔' => ' 2/3']);
        // "1,000" -> "1000" (a comma between a digit and exactly three digits).
        $t = preg_replace('/(?<=\d),(?=\d{3}(?!\d))/', '', $t) ?? $t;
        // "twenty-one" / "twenty one" -> 21, then single number words -> digits.
        $t = preg_replace_callback(
            '/\b(twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety)[\s-]+(one|two|three|four|five|six|seven|eight|nine)\b/',
            static fn(array $m): string => (string)(self::WORDS[$m[1]] + self::WORDS[$m[2]]),
            $t
        ) ?? $t;
        $t = preg_replace_callback(
            '/\b(' . implode('|', array_keys(self::WORDS)) . ')\b/',
            static fn(array $m): string => (string)self::WORDS[$m[1]],
            $t
        ) ?? $t;

        $number = '\d+(?:\.\d+)?|\.\d+';
        $pattern = '~(?<![\d.])(-)?(?:'
                 . '(\d+)\s+(\d+)\s*/\s*(\d+)'            // mixed number: 2 1/3
                 . '|(' . $number . ')\s*/\s*(' . $number . ')'   // fraction: 3/4
                 . '|(' . $number . ')'                    // whole number or decimal
                 . ')~';
        if (!preg_match_all($pattern, $t, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $out = [];
        foreach ($all as $m) {
            // A "-" straight after a letter or digit is a hyphen or a range ("3-4"), not a minus sign.
            $start = $m[0][1];
            $negative = ($m[1][0] ?? '') === '-' && ($start === 0 || preg_match('/[\p{L}\d]$/u', substr($t, 0, $start)) !== 1);
            if (($m[2][0] ?? '') !== '') {
                $whole = self::fraction($m[2][0], '1');
                $part = self::fraction($m[3][0], $m[4][0]);
                $value = $whole !== null && $part !== null ? self::add($whole, $part) : null;
            } elseif (($m[5][0] ?? '') !== '') {
                $value = self::fraction($m[5][0], $m[6][0]);
            } else {
                $value = self::fraction($m[7][0], '1');
            }
            if ($value === null) {
                continue;                       // division by zero, or too big to compare exactly
            }
            if ($negative) {
                $value[0] = -$value[0];
            }
            $out[] = $value[0] . '/' . $value[1];
        }
        return $out;
    }

    /** The words of an answer that carry meaning, lower case, without punctuation. */
    private static function wordsIn(string $text): array {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_unique(array_diff($words, self::FILLER)));
    }

    // ---- exact arithmetic on [numerator, denominator] pairs ------------------

    /** "$top / $bottom" (each a whole number or a decimal) in lowest terms, or null. */
    private static function fraction(string $top, string $bottom): ?array {
        $a = self::decimal($top);
        $b = self::decimal($bottom);
        if ($a === null || $b === null || $b[0] === 0) {
            return null;
        }
        // (a0/a1) / (b0/b1) = (a0*b1) / (a1*b0)
        return self::reduce($a[0] * $b[1], $a[1] * $b[0]);
    }

    /** "0.75" -> [75, 100]; null when it would not fit an integer exactly. */
    private static function decimal(string $s): ?array {
        $parts = explode('.', $s, 2);
        $digits = ltrim(($parts[0] === '' ? '0' : $parts[0]) . ($parts[1] ?? ''), '0');
        $places = strlen($parts[1] ?? '');
        if (strlen($digits) > 15 || $places > 9) {
            return null;
        }
        return [(int)($digits === '' ? '0' : $digits), 10 ** $places];
    }

    private static function add(array $x, array $y): ?array {
        return self::reduce($x[0] * $y[1] + $y[0] * $x[1], $x[1] * $y[1]);
    }

    private static function reduce($n, $d): ?array {
        if (!is_int($n) || !is_int($d) || $d === 0) {
            return null;                        // overflowed into a float
        }
        $g = self::gcd(abs($n), abs($d));
        return [intdiv($n, $g), intdiv($d, $g)];
    }

    private static function gcd(int $a, int $b): int {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }
        return max($a, 1);
    }
}
