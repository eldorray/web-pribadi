<?php

declare(strict_types=1);

namespace App\Support\Pdf;

use App\Support\UploadLimits;

/**
 * A PDF as a set of objects that can be changed and written back.
 *
 * Whatever is not touched stays as it was, forms, links and fonts included,
 * which is why pages are edited here rather than redrawn by a PDF library.
 */
final class PdfFile
{
    /** Refuse streams that unpack to more than this. */
    private const MAX_STREAM = 64 * 1048576;

    /** @var array<int, array{0: string|array, 1: ?string}> value and raw stream per object number */
    private array $objects = [];

    /** @var array<string, string|array> */
    private array $trailer = [];

    /** @var array<int, array{int, int}> object stream and index, for objects packed in one */
    private array $packed = [];

    /** @var array<int, int> */
    private array $offsets = [];

    private function __construct(private readonly string $data) {}

    public static function parse(string $data): self
    {
        $file = new self($data);

        try {
            $file->readTables();
            $ok = $file->pageIds() !== [];
        } catch (PdfException) {
            $ok = false;
        }

        // A damaged table is common enough that every reader rebuilds it.
        if (! $ok) {
            $file->rebuildTables();
        }

        if (isset($file->trailer['/Encrypt'])) {
            throw new PdfException('PDF ini terkunci atau dilindungi, jadi tidak bisa diubah. Simpan dulu salinan tanpa perlindungan.');
        }

        if ($file->pageIds() === []) {
            throw new PdfException('Struktur PDF ini rusak atau tidak dikenali, jadi tidak bisa diubah.');
        }

        return $file;
    }

    // ── Objects ─────────────────────────────────────────────────────────────

    /** Follow references until there is a real value; null for a missing object. */
    public function resolve(string|array|null $value): string|array|null
    {
        for ($i = 0; $i < 20 && is_array($value) && $value[0] === 'r'; $i++) {
            $value = $this->object($value[1])[0] ?? null;
        }

        return $value;
    }

    /**
     * Entries of a dictionary, given as one or as a reference to one.
     *
     * @return array<string, string|array>
     */
    public function dict(string|array|null $value): array
    {
        $value = $this->resolve($value);

        return is_array($value) && $value[0] === 'd' ? $value[1] : [];
    }

    /** @return list<string|array> */
    public function items(string|array|null $value): array
    {
        $value = $this->resolve($value);

        return is_array($value) && $value[0] === 'a' ? $value[1] : [];
    }

    public function number(string|array|null $value, float $default = 0.0): float
    {
        $value = $this->resolve($value);

        return is_string($value) && is_numeric($value) ? (float) $value : $default;
    }

    public function set(int $id, string|array $value, ?string $stream = null): void
    {
        $this->objects[$id] = [$value, $stream];
    }

    public function add(string|array $value, ?string $stream = null): int
    {
        $id = max([0, ...array_keys($this->objects), ...array_keys($this->offsets), ...array_keys($this->packed)]) + 1;
        $this->set($id, $value, $stream);

        return $id;
    }

    public function addStream(string $content): int
    {
        return $this->add(['d', ['/Filter' => '/FlateDecode']], (string) gzcompress($content));
    }

    /** The decoded stream of an object. Only filters that carry text or structure are known. */
    public function stream(string|array|null $reference): string
    {
        $object = is_array($reference) && $reference[0] === 'r' ? $this->object($reference[1]) : null;

        if ($object === null || $object[1] === null) {
            return '';
        }

        $entries = $object[0][1];
        $filters = $this->resolve($entries['/Filter'] ?? null);
        $filters = match (true) {
            $filters === null => [],
            is_string($filters) => [$filters],
            default => array_map($this->resolve(...), $filters[1]),
        };
        $parameters = $this->resolve($entries['/DecodeParms'] ?? null);
        $parameters = is_array($parameters) && $parameters[0] === 'a' ? $parameters[1] : [$parameters];
        $data = $object[1];

        foreach ($filters as $index => $filter) {
            $data = match ($filter) {
                '/FlateDecode', '/Fl' => $this->unpredict(self::inflate($data), $this->dict($parameters[$index] ?? null)),
                '/ASCIIHexDecode', '/AHx' => PdfLexer::bytes('<'.$data.'>'),
                '/ASCII85Decode', '/A85' => self::ascii85($data),
                default => throw new PdfException('PDF ini memakai kompresi yang tidak didukung.'),
            };
        }

        return $data;
    }

    /** @return array{0: string|array, 1: ?string}|null */
    private function object(int $id): ?array
    {
        if (isset($this->objects[$id])) {
            return $this->objects[$id];
        }

        if (isset($this->offsets[$id])) {
            return $this->objects[$id] = $this->readObject($this->offsets[$id]);
        }

        if (isset($this->packed[$id])) {
            $this->unpack($this->packed[$id][0]);
        }

        return $this->objects[$id] ?? null;
    }

    /** @return array{0: string|array, 1: ?string} */
    private function readObject(int $offset): array
    {
        $lexer = new PdfLexer($this->data, $offset);

        if (! ctype_digit((string) $lexer->token()) || ! ctype_digit((string) $lexer->token()) || $lexer->token() !== 'obj') {
            throw new PdfException('Struktur PDF ini rusak.');
        }

        $value = $lexer->value() ?? 'null';

        if ($value === 'endobj') {
            return ['null', null];
        }

        if (! is_array($value) || $value[0] !== 'd' || $lexer->token() !== 'stream') {
            return [$value, null];
        }

        $start = $lexer->at + (substr($this->data, $lexer->at, 2) === "\r\n" ? 2 : 1);
        $length = (int) $this->number($value[1]['/Length'] ?? null, -1);

        // The stated length is wrong often enough to be checked.
        if ($length < 0 || preg_match('/\G\s*endstream/', $this->data, $m, 0, min($start + $length, strlen($this->data))) !== 1) {
            $end = strpos($this->data, 'endstream', $start);

            if ($end === false) {
                throw new PdfException('Struktur PDF ini rusak.');
            }

            $length = $end - $start;
            $length -= match (true) {
                substr($this->data, $end - 2, 2) === "\r\n" => 2,
                in_array($this->data[$end - 1], ["\n", "\r"], true) => 1,
                default => 0,
            };
        }

        return [$value, substr($this->data, $start, max(0, $length))];
    }

    private function unpack(int $container): void
    {
        $entries = $this->dict(['r', $container]);
        $content = $this->stream(['r', $container]);
        $lexer = new PdfLexer($content);
        $first = (int) $this->number($entries['/First'] ?? null);
        $positions = [];

        for ($i = 0, $count = (int) $this->number($entries['/N'] ?? null); $i < $count; $i++) {
            $id = (int) $lexer->token();
            $positions[$id] = $first + (int) $lexer->token();
        }

        foreach ($positions as $id => $position) {
            // An older copy may linger here after a newer one was written elsewhere.
            if (($this->packed[$id][0] ?? null) === $container && ! isset($this->objects[$id])) {
                $this->objects[$id] = [(new PdfLexer($content, $position))->value() ?? 'null', null];
            }
        }
    }

    // ── Cross-reference tables ──────────────────────────────────────────────

    private function readTables(): void
    {
        $tail = strrpos($this->data, 'startxref');

        if ($tail === false) {
            throw new PdfException('Struktur PDF ini rusak.');
        }

        $queue = [(int) (new PdfLexer($this->data, $tail + 9))->token()];
        $seen = [];

        while ($queue !== []) {
            $offset = array_shift($queue);

            if (isset($seen[$offset]) || $offset < 0 || $offset >= strlen($this->data)) {
                continue;
            }

            $seen[$offset] = true;
            $lexer = new PdfLexer($this->data, $offset);
            $entries = $lexer->token() === 'xref' ? $this->readTable($lexer) : $this->readTableStream($offset);

            // The newest table comes first, so what is known already wins.
            $this->trailer += $entries;

            foreach (['/XRefStm', '/Prev'] as $key) {
                if (isset($entries[$key]) && is_string($entries[$key])) {
                    $queue[] = (int) $entries[$key];
                }
            }
        }
    }

    /** @return array<string, string|array> */
    private function readTable(PdfLexer $lexer): array
    {
        while (($token = $lexer->token()) !== null && $token !== 'trailer') {
            $first = (int) $token;
            $count = (int) $lexer->token();

            for ($id = $first; $id < $first + $count; $id++) {
                $offset = (int) $lexer->token();
                $lexer->token();

                if ($lexer->token() === 'n' && ! isset($this->offsets[$id]) && ! isset($this->packed[$id])) {
                    $this->offsets[$id] = $offset;
                }
            }
        }

        return $this->dict($lexer->value());
    }

    /** @return array<string, string|array> */
    private function readTableStream(int $offset): array
    {
        [$value, $raw] = $this->readObject($offset);

        if (! is_array($value) || $raw === null || ($value[1]['/Type'] ?? null) !== '/XRef') {
            throw new PdfException('Struktur PDF ini rusak.');
        }

        // Read like any other stream, through a number no file uses.
        $this->objects[PHP_INT_MAX] = [$value, $raw];
        $data = $this->stream(['r', PHP_INT_MAX]);
        unset($this->objects[PHP_INT_MAX]);

        $widths = array_map(fn ($width): int => (int) $width, $this->items($value[1]['/W'] ?? null));
        $index = $this->items($value[1]['/Index'] ?? null) ?: ['0', $value[1]['/Size'] ?? '0'];
        $at = 0;

        $field = function (int $width, int $default) use ($data, &$at): int {
            $number = 0;

            for ($i = 0; $i < $width; $i++) {
                $number = ($number << 8) | ord($data[$at++] ?? "\0");
            }

            return $width === 0 ? $default : $number;
        };

        foreach (array_chunk($index, 2) as [$first, $count]) {
            for ($id = (int) $first; $id < (int) $first + (int) $count && $at < strlen($data); $id++) {
                [$type, $a, $b] = [$field($widths[0] ?? 0, 1), $field($widths[1] ?? 0, 0), $field($widths[2] ?? 0, 0)];

                if (isset($this->offsets[$id]) || isset($this->packed[$id])) {
                    continue;
                }

                if ($type === 1) {
                    $this->offsets[$id] = $a;
                } elseif ($type === 2) {
                    $this->packed[$id] = [$a, $b];
                }
            }
        }

        return $value[1];
    }

    /** Find the objects by looking for them, when the file's own table is no use. */
    private function rebuildTables(): void
    {
        $this->objects = $this->packed = $this->offsets = [];
        $trailer = [];

        preg_match_all('/(?<![0-9])(\d{1,8})[\0\t\n\f\r ]+\d{1,5}[\0\t\n\f\r ]+obj(?![a-z])/', $this->data, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[1] as [$id, $offset]) {
            $this->offsets[(int) $id] = $offset;
        }

        for ($at = 0; ($at = strpos($this->data, 'trailer', $at)) !== false; $at += 7) {
            $entries = (new PdfLexer($this->data, $at + 7))->value();
            $trailer = (is_array($entries) && $entries[0] === 'd' ? $entries[1] : []) + $trailer;
        }

        foreach (array_keys($this->offsets) as $id) {
            try {
                $entries = $this->dict(['r', $id]);
                $type = $entries['/Type'] ?? null;

                if ($type === '/ObjStm') {
                    $lexer = new PdfLexer($this->stream(['r', $id]));

                    for ($i = 0, $count = (int) $this->number($entries['/N'] ?? null); $i < $count; $i++) {
                        $this->packed[(int) $lexer->token()] ??= [$id, $i];
                        $lexer->token();
                    }
                } elseif ($type === '/XRef') {
                    $trailer += $entries;
                } elseif ($type === '/Catalog') {
                    $trailer['/Root'] = ['r', $id];
                }
            } catch (PdfException) {
                unset($this->offsets[$id]);
            }
        }

        $this->trailer = $trailer;
    }

    // ── Pages ───────────────────────────────────────────────────────────────

    /** @return list<int> object numbers of the pages, in order */
    public function pageIds(): array
    {
        $pages = [];
        $seen = [];

        $walk = function (string|array|null $node) use (&$walk, &$pages, &$seen): void {
            if (! is_array($node) || $node[0] !== 'r' || isset($seen[$node[1]])) {
                return;
            }

            $seen[$node[1]] = true;
            $entries = $this->dict($node);

            if (isset($entries['/Kids'])) {
                array_map($walk, $this->items($entries['/Kids']));
            } elseif ($entries !== []) {
                $pages[] = $node[1];
            }
        };

        $walk($this->dict($this->trailer['/Root'] ?? null)['/Pages'] ?? null);

        return $pages;
    }

    /**
     * A page's entries, with what it inherits from the tree above it.
     *
     * @return array<string, string|array>
     */
    public function page(int $id): array
    {
        $page = $entries = $this->dict(['r', $id]);

        for ($i = 0; $i < 50 && isset($entries['/Parent']); $i++) {
            $entries = $this->dict($entries['/Parent']);
            $page += array_intersect_key($entries, ['/Resources' => 1, '/MediaBox' => 1, '/CropBox' => 1, '/Rotate' => 1]);
        }

        return $page;
    }

    /** @return array{float, float, float, float} left, bottom, right, top as shown */
    public function pageBox(int $id): array
    {
        $page = $this->page($id);
        $box = array_map(fn ($side): float => $this->number($side), $this->items($page['/CropBox'] ?? $page['/MediaBox'] ?? null));

        if (count($box) !== 4) {
            return [0.0, 0.0, 595.0, 842.0];
        }

        return [min($box[0], $box[2]), min($box[1], $box[3]), max($box[0], $box[2]), max($box[1], $box[3])];
    }

    /**
     * Make these the pages of the document, in this order. A page listed twice
     * appears twice.
     *
     * @param  list<int>  $ids
     */
    public function setPages(array $ids): void
    {
        $root = $this->trailer['/Root'];
        $catalog = $this->dict($root);
        $tree = $this->add('null');
        $kids = [];

        foreach ($ids as $id) {
            $page = $this->page($id);
            $page['/Parent'] = ['r', $tree];
            $target = in_array(['r', $id], $kids, true) ? $this->add('null') : $id;
            $this->set($target, ['d', $page]);
            $kids[] = ['r', $target];
        }

        $this->set($tree, ['d', ['/Type' => '/Pages', '/Count' => (string) count($kids), '/Kids' => ['a', $kids]]]);

        $catalog['/Pages'] = ['r', $tree];
        // Printed page numbers no longer match, and the outline may name pages that are gone.
        unset($catalog['/PageLabels'], $catalog['/Outlines'], $catalog['/StructTreeRoot'], $catalog['/MarkInfo']);
        $this->set($root[1], ['d', $catalog]);
    }

    /** @param  int  $degrees  clockwise, added to the current rotation */
    public function rotatePage(int $id, int $degrees): void
    {
        $page = $this->page($id);
        $page['/Rotate'] = (string) ((((int) $this->number($page['/Rotate'] ?? null) + $degrees) % 360 + 360) % 360);
        $this->set($id, ['d', $page]);
    }

    /**
     * Copy another file's pages into this one, without adding them to the page
     * list yet.
     *
     * @return list<int> their object numbers here
     */
    public function import(self $other): array
    {
        $map = [];
        $next = $this->add('null');

        $copy = function (string|array $value) use (&$copy, &$map, &$next, $other): string|array {
            if (is_string($value)) {
                return $value;
            }

            if ($value[0] !== 'r') {
                return [$value[0], array_map($copy, $value[1])];
            }

            if (! isset($map[$value[1]])) {
                $map[$value[1]] = $next++;
                $object = $other->object($value[1]) ?? ['null', null];
                $this->set($map[$value[1]], $copy($object[0]), $object[1]);
            }

            return ['r', $map[$value[1]]];
        };

        return array_map(function (int $id) use ($copy, $other, &$map, &$next): int {
            // Not the parent, which would bring every other page along.
            $page = array_diff_key($other->page($id), ['/Parent' => 1, '/B' => 1, '/StructParents' => 1]);
            $map[$id] ??= $next++;
            $this->set($map[$id], $copy(['d', $page]));

            return $map[$id];
        }, $other->pageIds());
    }

    /** The page's drawing instructions, its pieces joined. */
    public function pageContent(int $id): string
    {
        $contents = $this->page($id)['/Contents'] ?? null;
        $resolved = $this->resolve($contents);
        $parts = is_array($resolved) && $resolved[0] === 'a' ? $resolved[1] : [$contents];

        return implode("\n", array_map($this->stream(...), $parts));
    }

    public function setPageContent(int $id, string $content): void
    {
        $page = $this->page($id);
        $page['/Contents'] = ['r', $this->addStream($content)];
        $this->set($id, ['d', $page]);
    }

    /** Give a page a font, and return the name its content can use for it. */
    public function addPageFont(int $id, int $font): string
    {
        $page = $this->page($id);
        // A copy, because pages often share one resource dictionary.
        $resources = $this->dict($page['/Resources'] ?? null);
        $fonts = $this->dict($resources['/Font'] ?? null);

        $known = array_search(['r', $font], $fonts, true);

        if (is_string($known)) {
            return $known;
        }

        for ($i = 1; isset($fonts['/Edit'.$i]); $i++);

        $fonts['/Edit'.$i] = ['r', $font];
        $resources['/Font'] = ['d', $fonts];
        $page['/Resources'] = ['d', $resources];
        $this->set($id, ['d', $page]);

        return '/Edit'.$i;
    }

    // ── Writing ─────────────────────────────────────────────────────────────

    public function write(): string
    {
        // Only what can still be reached, so removed pages leave the file too.
        $order = [];
        $queue = array_values(array_intersect_key($this->trailer, ['/Root' => 1, '/Info' => 1]));

        while ($queue !== []) {
            $value = array_pop($queue);

            if (! is_array($value)) {
                continue;
            }

            if ($value[0] !== 'r') {
                foreach ($value[1] as $item) {
                    $queue[] = $item;
                }
            } elseif (! isset($order[$value[1]])) {
                $order[$value[1]] = true;
                $queue[] = $this->object($value[1])[0] ?? null;
            }
        }

        ksort($order);
        $out = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach (array_keys($order) as $id) {
            [$value, $stream] = $this->object($id) ?? ['null', null];
            $offsets[$id] = strlen($out);

            if ($stream !== null) {
                $value[1]['/Length'] = (string) strlen($stream);
            }

            $out .= "{$id} 0 obj\n".PdfLexer::write($value).($stream !== null ? "\nstream\n{$stream}\nendstream" : '')."\nendobj\n";
        }

        $table = "xref\n0 1\n0000000000 65535 f \n";

        foreach ($offsets as $id => $offset) {
            $table .= sprintf("%d 1\n%010d 00000 n \n", $id, $offset);
        }

        $trailer = array_intersect_key($this->trailer, ['/Root' => 1, '/Info' => 1, '/ID' => 1]);
        $trailer['/Size'] = (string) (max(array_keys($offsets)) + 1);

        return $out.$table."trailer\n".PdfLexer::write(['d', $trailer])."\nstartxref\n".strlen($out)."\n%%EOF\n";
    }

    // ── Filters ─────────────────────────────────────────────────────────────

    private static function inflate(string $data): string
    {
        // Running out of memory cannot be caught, so stop well before it.
        $limit = UploadLimits::parse((string) ini_get('memory_limit'));
        $most = $limit <= 0 ? self::MAX_STREAM : max(1, min(self::MAX_STREAM, intdiv($limit - memory_get_usage(), 3)));
        $out = @gzuncompress($data, $most);

        if ($out === false) {
            // A missing or wrong checksum: keep whatever unpacks.
            $context = inflate_init(ZLIB_ENCODING_DEFLATE);
            $out = '';

            foreach (str_split($data, 4096) as $piece) {
                $more = $context === false || strlen($out) > $most ? false : @inflate_add($context, $piece, ZLIB_SYNC_FLUSH);

                if ($more === false) {
                    break;
                }

                $out .= $more;
            }

            $out = $out === '' ? false : $out;
        }

        if ($out === false || strlen($out) > $most) {
            throw new PdfException('Sebagian isi PDF ini rusak dan tidak bisa dibaca.');
        }

        return $out;
    }

    /** @param  array<string, string|array>  $parameters */
    private function unpredict(string $data, array $parameters): string
    {
        $predictor = (int) $this->number($parameters['/Predictor'] ?? null, 1);

        if ($predictor < 10) {
            return $data;
        }

        $columns = (int) $this->number($parameters['/Columns'] ?? null, 1);
        $bits = (int) $this->number($parameters['/Colors'] ?? null, 1) * (int) $this->number($parameters['/BitsPerComponent'] ?? null, 8);
        $step = max(1, intdiv($bits + 7, 8));
        $width = intdiv($columns * $bits + 7, 8);
        $above = array_fill(0, $width, 0);
        $out = '';

        foreach (str_split($data, $width + 1) as $row) {
            $kind = ord($row[0]);
            $line = array_values((array) unpack('C*', substr($row, 1)));

            foreach ($line as $i => $byte) {
                $left = $i >= $step ? $line[$i - $step] : 0;
                $up = $above[$i];
                $corner = $i >= $step ? $above[$i - $step] : 0;

                $line[$i] = ($byte + match ($kind) {
                    1 => $left,
                    2 => $up,
                    3 => intdiv($left + $up, 2),
                    4 => self::paeth($left, $up, $corner),
                    default => 0,
                }) & 255;
            }

            $above = array_pad($line, $width, 0);
            $out .= pack('C*', ...$line);
        }

        return $out;
    }

    private static function paeth(int $left, int $up, int $corner): int
    {
        $estimate = $left + $up - $corner;
        [$a, $b, $c] = [abs($estimate - $left), abs($estimate - $up), abs($estimate - $corner)];

        return $a <= $b && $a <= $c ? $left : ($b <= $c ? $up : $corner);
    }

    private static function ascii85(string $data): string
    {
        $data = (string) preg_replace('/\s+|^<~|~>.*$/s', '', $data);
        $out = '';

        foreach (str_split(str_replace('z', '!!!!!', $data), 5) as $group) {
            $missing = 5 - strlen($group);
            $number = 0;

            foreach (str_split(str_pad($group, 5, 'u')) as $char) {
                $number = $number * 85 + ord($char) - 33;
            }

            $out .= substr(pack('N', $number), 0, 4 - $missing);
        }

        return $out;
    }
}
