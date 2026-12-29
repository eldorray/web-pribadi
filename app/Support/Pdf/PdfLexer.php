<?php

declare(strict_types=1);

namespace App\Support\Pdf;

/**
 * Reads PDF syntax, for both files and page content.
 *
 * Values keep their raw spelling, so that writing a file back changes nothing
 * that was not meant to change:
 *
 * - number, name, string, keyword: the raw token as a PHP string
 * - array: ['a', list of values]
 * - dictionary: ['d', [raw name => value]]
 * - reference: ['r', object number]
 */
final class PdfLexer
{
    private const SPACE = "\0\t\n\f\r ";

    private const STOP = "\0\t\n\f\r ()<>[]{}/%";

    public function __construct(public readonly string $data, public int $at = 0) {}

    /** The next raw token, or null at the end. */
    public function token(): ?string
    {
        $length = strlen($this->data);

        while (true) {
            $this->at += strspn($this->data, self::SPACE, $this->at);

            if ($this->at >= $length) {
                return null;
            }

            if ($this->data[$this->at] !== '%') {
                break;
            }

            $this->at += strcspn($this->data, "\r\n", $this->at);
        }

        $start = $this->at;
        $char = $this->data[$start];

        if ($char === '(') {
            return $this->literal();
        }

        if ($char === '<' || $char === '>') {
            if (($this->data[$start + 1] ?? '') === $char) {
                $this->at += 2;
            } elseif ($char === '<') {
                $end = strpos($this->data, '>', $start);
                $this->at = $end === false ? $length : $end + 1;
            } else {
                $this->at++;
            }
        } elseif (str_contains('[]{})', $char)) {
            $this->at++;
        } else {
            $this->at++;
            $this->at += strcspn($this->data, self::STOP, $this->at);
        }

        return substr($this->data, $start, $this->at - $start);
    }

    /** The next value, or null at the end. A closing bracket comes back as itself. */
    public function value(int $depth = 0): string|array|null
    {
        $token = $this->token();

        if ($depth > 100) {
            throw new PdfException('Struktur PDF ini rusak.');
        }

        if ($token === '[') {
            $items = [];

            while (($item = $this->value($depth + 1)) !== null && $item !== ']') {
                $items[] = $item;
            }

            return ['a', $items];
        }

        if ($token === '<<') {
            $entries = [];

            while (($key = $this->value($depth + 1)) !== null && $key !== '>>') {
                $value = $this->value($depth + 1);

                if ($value === null || $value === '>>') {
                    break;
                }

                if (is_string($key)) {
                    $entries[$key] = $value;
                }
            }

            return ['d', $entries];
        }

        // "12 0 R" is one value.
        if ($token !== null && ctype_digit($token)
            && preg_match('/\G[\0\t\n\f\r ]+\d+[\0\t\n\f\r ]+R(?![^\0\t\n\f\r ()<>\[\]{}\/%])/', $this->data, $m, 0, $this->at) === 1) {
            $this->at += strlen($m[0]);

            return ['r', (int) $token];
        }

        return $token;
    }

    private function literal(): string
    {
        $start = $this->at;
        $depth = 0;

        do {
            $this->at += strcspn($this->data, '()\\', $this->at);
            $char = $this->data[$this->at] ?? null;

            if ($char === null) {
                break;
            }

            $this->at += $char === '\\' ? 2 : 1;
            $depth += match ($char) {
                '(' => 1, ')' => -1, default => 0
            };
        } while ($depth > 0);

        return substr($this->data, $start, $this->at - $start);
    }

    /** The bytes a string token stands for. */
    public static function bytes(string $token): string
    {
        if (str_starts_with($token, '<')) {
            $hex = (string) preg_replace('/[^0-9A-Fa-f]/', '', $token);

            return (string) hex2bin(strlen($hex) % 2 === 1 ? $hex.'0' : $hex);
        }

        return (string) preg_replace_callback(
            '/\\\\(\r\n|[0-7]{1,3}|.)/s',
            fn (array $m): string => match (true) {
                ctype_digit($m[1]) && $m[1] < '8' => chr(octdec($m[1]) & 255),
                default => ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f", "\n" => '', "\r" => '', "\r\n" => ''][$m[1]] ?? $m[1],
            },
            substr($token, 1, -1),
        );
    }

    public static function write(string|array $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        [$type, $content] = $value;

        if ($type === 'r') {
            return $content.' 0 R';
        }

        if ($type === 'a') {
            return '['.implode(' ', array_map(self::write(...), $content)).']';
        }

        $out = '<<';

        foreach ($content as $key => $item) {
            $out .= $key.' '.self::write($item)."\n";
        }

        return $out.'>>';
    }
}
