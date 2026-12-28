<?php

namespace App\Payroll;

final class Formulas
{
    public const INPUTS = ['regular', 'overtime', 'premium', 'night', 'allowance', 'minutes', 'overtime_minutes'];

    public static function run(array $program, array $inputs): array
    {
        PayInput::check(array_is_list($program) && count($program) <= 20, 'Expected up to 20 ordered formulas.');
        $vars = array_intersect_key($inputs, array_flip(self::INPUTS));
        $lines = [];
        foreach ($program as $step) {
            $name = $step['code'] ?? null;
            PayInput::check(is_string($name) && preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name) && ! isset($vars[$name]) && count($step) === 2, 'Invalid or duplicate formula code.');
            $vars[$name] = $lines[$name] = self::evaluate($step['expression'] ?? null, $vars, 0);
        }

        return $lines;
    }

    private static function evaluate(mixed $expr, array $vars, int $depth): int
    {
        PayInput::check($depth <= 8, 'Formula exceeds nesting limit.');
        if (is_string($expr) && isset($vars[$expr])) {
            return $vars[$expr];
        }
        if (is_int($expr)) {
            PayInput::check($expr >= 0 && $expr <= 1000000000, 'Invalid formula constant.');

            return $expr;
        }
        PayInput::check(is_array($expr) && array_is_list($expr) && count($expr) === 3, 'Expected [operator, left, right] or known variable.');
        [$op,$left,$right] = $expr;
        $a = self::evaluate($left, $vars, $depth + 1);
        $b = self::evaluate($right, $vars, $depth + 1);
        PayInput::check(in_array($op, ['add', 'subtract', 'min', 'max', 'bps', 'at_least', 'when'], true) && ($op !== 'bps' || $b <= 100000), 'Invalid formula operator or multiplier.');
        $value = match ($op) {
            'add' => $a + $b,'subtract' => max(0, $a - $b),'min' => min($a, $b),'max' => max($a, $b),
            'at_least' => $a >= $b ? 1 : 0,
            'when' => $a > 0 ? $b : 0,
            'bps' => (int) bcdiv(bcadd(bcmul((string) $a, (string) $b, 0), '5000', 0), '10000', 0),
        };
        PayInput::check($value <= 1000000000, 'Formula amount exceeds limit.');

        return $value;
    }
}
