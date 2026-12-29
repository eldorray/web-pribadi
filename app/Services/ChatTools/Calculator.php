<?php

declare(strict_types=1);

namespace App\Services\ChatTools;

use DateTimeImmutable;

/** Arithmetic a model would otherwise guess at. Nothing here runs code. */
final class Calculator
{
    private const DEPTH = 60;

    /** @var list<string> */
    private array $tokens;

    private int $at = 0;

    private int $depth = 0;

    private function __construct(string $expression)
    {
        if (strlen($expression) > 5000) {
            throw new ToolException('Rumus terlalu panjang.');
        }

        $expression = strtr($expression, ['×' => '*', '÷' => '/', '−' => '-', '–' => '-', '**' => '^', '“' => '"', '”' => '"']);
        $pattern = '/\s*(\d+(?:\.\d+)?(?:[eE][+-]?\d+)?|\.\d+|"[^"]*"|\'[^\']*\'|[A-Za-z_]\w*|[-+*\/^%(),])/A';
        $this->tokens = [];

        for ($at = 0, $end = strlen(rtrim($expression)); $at < $end; $at += strlen($m[0])) {
            if (preg_match($pattern, $expression, $m, 0, $at) !== 1) {
                throw new ToolException('Rumus tidak dikenali di dekat "'.mb_strcut($expression, $at, 20).'". Pakai titik untuk desimal, tanpa pemisah ribuan.');
            }

            $this->tokens[] = $m[1];
        }
    }

    public static function evaluate(string $expression): string
    {
        $calculator = new self($expression);
        $value = $calculator->sum();

        if (isset($calculator->tokens[$calculator->at])) {
            throw new ToolException('Rumus tidak dikenali di dekat "'.$calculator->tokens[$calculator->at].'".');
        }

        if (! is_float($value)) {
            throw new ToolException('Hasil rumus bukan angka.');
        }

        if (! is_finite($value)) {
            throw new ToolException('Hasilnya tidak terdefinisi atau terlalu besar.');
        }

        // 0.1 + 0.2 is 0.3 to everyone but a computer.
        $rounded = (float) sprintf('%.12e', $value);

        if ($rounded === 0.0) {
            return '0';
        }

        if (abs($rounded) < 1e-6 || abs($rounded) >= 1e15) {
            return sprintf('%.10G', $rounded);
        }

        return str_contains($text = sprintf('%.10F', $rounded), '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    private function take(string ...$tokens): ?string
    {
        $token = $this->tokens[$this->at] ?? null;

        if ($token === null || ! in_array($token, $tokens, true)) {
            return null;
        }

        $this->at++;

        return $token;
    }

    private function sum(): float|string
    {
        if (++$this->depth > self::DEPTH) {
            throw new ToolException('Rumus terlalu bertingkat.');
        }

        $value = $this->product();

        while (($operator = $this->take('+', '-')) !== null) {
            $right = $this->number($this->product());
            $value = $this->number($value) + ($operator === '+' ? $right : -$right);
        }

        $this->depth--;

        return $value;
    }

    private function product(): float|string
    {
        $value = $this->sign();

        while (($operator = $this->take('*', '/')) !== null) {
            $right = $this->number($this->sign());

            if ($operator === '/' && $right === 0.0) {
                throw new ToolException('Pembagian dengan nol.');
            }

            $value = $operator === '*' ? $this->number($value) * $right : $this->number($value) / $right;
        }

        return $value;
    }

    private function sign(): float|string
    {
        $negative = false;
        $signed = false;

        while (($operator = $this->take('+', '-')) !== null) {
            $negative = $negative !== ($operator === '-');
            $signed = true;
        }

        $value = $this->power();

        return $signed ? ($negative ? -1 : 1) * $this->number($value) : $value;
    }

    private function power(): float|string
    {
        $value = $this->atom();

        while ($this->take('%') !== null) {
            $value = $this->number($value) / 100;
        }

        return $this->take('^') === null ? $value : (float) $this->number($value) ** $this->number($this->sign());
    }

    private function atom(): float|string
    {
        $token = $this->tokens[$this->at++] ?? throw new ToolException('Rumus belum lengkap.');

        if (is_numeric($token)) {
            return (float) $token;
        }

        if ($token[0] === '"' || $token[0] === "'") {
            return substr($token, 1, -1);
        }

        if ($token === '(') {
            $value = $this->sum();
            $this->close();

            return $value;
        }

        if (preg_match('/^[A-Za-z_]/', $token) !== 1) {
            throw new ToolException("Rumus tidak dikenali di dekat \"{$token}\".");
        }

        $name = strtolower($token);

        if ($this->take('(') === null) {
            return match ($name) {
                'pi' => M_PI,
                'e' => M_E,
                default => throw new ToolException("\"{$token}\" tidak dikenal."),
            };
        }

        $arguments = [];

        if ($this->take(')') === null) {
            do {
                $arguments[] = $this->sum();
            } while ($this->take(',') !== null);

            $this->close();
        }

        return $this->call($name, $arguments);
    }

    private function close(): void
    {
        if ($this->take(')') === null) {
            throw new ToolException('Kurung tutup kurang.');
        }
    }

    private function number(float|string $value): float
    {
        return is_float($value) ? $value : throw new ToolException("\"{$value}\" bukan angka.");
    }

    /** @param  list<float|string>  $arguments */
    private function call(string $name, array $arguments): float
    {
        if ($name === 'days') {
            [$from, $to] = [$arguments[0] ?? '', $arguments[1] ?? ''];
            $dates = array_map(fn ($date) => DateTimeImmutable::createFromFormat('!Y-m-d', (string) $date), [$from, $to]);

            if (in_array(false, $dates, true)) {
                throw new ToolException('days() memerlukan dua tanggal, misalnya days("2027-01-12", "2027-02-01").');
            }

            return (float) $dates[0]->diff($dates[1])->format('%r%a');
        }

        $numbers = array_map($this->number(...), $arguments);
        $count = count($numbers);

        if ($count === 0) {
            throw new ToolException("{$name}() memerlukan angka.");
        }

        $first = $numbers[0];
        $mean = array_sum($numbers) / $count;
        $spread = fn (int $by): float => $by < 1
            ? throw new ToolException("{$name}() memerlukan lebih banyak angka.")
            : sqrt(array_sum(array_map(fn (float $x): float => ($x - $mean) ** 2, $numbers)) / $by);

        return (float) match ($name) {
            'sum' => array_sum($numbers),
            'avg', 'average', 'mean' => $mean,
            'min' => min($numbers),
            'max' => max($numbers),
            'count' => $count,
            'median' => $this->median($numbers),
            'stdev' => $spread($count - 1),
            'stdevp' => $spread($count),
            'round' => round($first, (int) ($numbers[1] ?? 0)),
            'floor' => floor($first),
            'ceil' => ceil($first),
            'abs' => abs($first),
            'sqrt' => $first < 0 ? throw new ToolException('Akar dari angka negatif.') : sqrt($first),
            'pow' => $first ** ($numbers[1] ?? 1.0),
            'mod' => ($numbers[1] ?? 0.0) === 0.0 ? throw new ToolException('Pembagian dengan nol.') : fmod($first, $numbers[1]),
            'ln' => $first > 0 ? log($first) : throw new ToolException('Logaritma dari angka yang tidak positif.'),
            'log' => $first > 0 ? log10($first) : throw new ToolException('Logaritma dari angka yang tidak positif.'),
            'exp' => exp($first),
            'sin' => sin($first),
            'cos' => cos($first),
            'tan' => tan($first),
            default => throw new ToolException("Fungsi \"{$name}\" tidak dikenal."),
        };
    }

    /** @param  non-empty-list<float>  $numbers */
    private function median(array $numbers): float
    {
        sort($numbers);
        $middle = intdiv(count($numbers), 2);

        return count($numbers) % 2 === 1 ? $numbers[$middle] : ($numbers[$middle - 1] + $numbers[$middle]) / 2;
    }
}
