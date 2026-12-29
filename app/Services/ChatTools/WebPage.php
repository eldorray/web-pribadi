<?php

declare(strict_types=1);

namespace App\Services\ChatTools;

use App\Services\AttachmentExtractor;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Reads one public web page as text.
 *
 * The address can come from a stranger's page, so it is checked like user
 * input: only http(s) on the usual ports, only hosts on the public internet,
 * and the connection goes to the very address that was checked.
 */
final class WebPage
{
    private const MAX_BYTES = 3 * 1048576;

    private const MAX_CHARS = 40000;

    private const REDIRECTS = 4;

    /** For the page and every address it passes through together. */
    private const SECONDS = 30;

    /** @var (callable(string): list<string>)|null replaces DNS in tests */
    public static $resolver = null;

    /**
     * @param  (callable(): void)|null  $onWait  called often while the page loads
     * @return array{title: string, url: string, text: string, links: list<string>}
     */
    public static function read(string $url, ?callable $onWait = null): array
    {
        $deadline = microtime(true) + self::SECONDS;

        for ($i = 0; $i <= self::REDIRECTS; $i++) {
            [$response, $body] = self::fetch($url, max(1, (int) ceil($deadline - microtime(true))), $onWait);

            if (! $response->redirect()) {
                break;
            }

            $url = self::absolute($response->header('Location'), $url)
                ?? throw new ToolException('Halaman itu mengalihkan ke alamat yang tidak bisa dibuka.');
        }

        if (! $response->successful()) {
            throw new ToolException('Halaman tidak bisa dibuka (HTTP '.$response->status().').');
        }

        $type = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));

        if ($type === 'application/pdf') {
            return ['title' => basename((string) parse_url($url, PHP_URL_PATH)), 'url' => $url, 'text' => self::pdf($body), 'links' => []];
        }

        if ($type !== '' && $type !== 'application/xhtml+xml' && $type !== 'application/json' && ! str_starts_with($type, 'text/')) {
            throw new ToolException("Isi alamat itu ({$type}) bukan halaman yang bisa dibaca.");
        }

        if (preg_match('/charset=["\']?([\w-]+)/i', $response->header('Content-Type').' '.substr($body, 0, 2048), $m) === 1 && strcasecmp($m[1], 'utf-8') !== 0) {
            $body = @iconv($m[1], 'UTF-8//IGNORE', $body) ?: $body;
        }

        $body = mb_scrub($body, 'UTF-8');

        $page = $type === 'text/plain' || $type === 'application/json' || ! str_contains($body, '<')
            ? ['title' => $url, 'text' => $body, 'links' => []]
            : self::html($body, $url);

        if (mb_strlen($page['text']) > self::MAX_CHARS) {
            $page['text'] = mb_substr($page['text'], 0, self::MAX_CHARS)."\n(Halaman dipotong karena terlalu panjang.)";
        }

        return $page + ['url' => $url];
    }

    /** @return array{Response, string} */
    private static function fetch(string $url, int $seconds, ?callable $onWait): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || ! in_array($port, [80, 443], true)) {
            throw new ToolException('Alamat itu tidak bisa dibuka. Pakai alamat web biasa yang diawali https://.');
        }

        $addresses = self::publicAddresses($host);

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (compatible; ChatReader/1.0)',
                'Accept' => 'text/html,application/xhtml+xml,application/pdf,text/plain;q=0.9',
                'Accept-Language' => 'id,en;q=0.8',
            ])
                ->connectTimeout(8)
                ->timeout($seconds)
                ->withOptions([
                    'allow_redirects' => false,
                    // Unpacking could turn a small answer into a huge one.
                    'decode_content' => false,
                    'proxy' => '',
                    'progress' => function ($total, $loaded) use ($onWait): void {
                        if ($onWait !== null) {
                            $onWait();
                        }

                        if (max($total, $loaded) > self::MAX_BYTES) {
                            throw new ToolException('Halaman itu terlalu besar.');
                        }
                    },
                    // Not streamed: Guzzle would stream through PHP itself, which
                    // looks the name up again and may then find another address.
                    'curl' => [
                        CURLOPT_RESOLVE => ["{$host}:{$port}:".implode(',', $addresses)],
                    ],
                ])
                ->get($url);
        } catch (Throwable) {
            throw new ToolException('Halaman tidak bisa dihubungi, atau terlalu besar.');
        }

        return [$response, $response->body()];
    }

    /** @return non-empty-list<string> */
    private static function publicAddresses(string $host): array
    {
        // "0x7f000001" and "2130706433" are addresses too, to some programs.
        if (filter_var($host, FILTER_VALIDATE_IP) === false && preg_match('/\.[a-z][a-z0-9-]*\.?$/i', $host) !== 1) {
            throw new ToolException('Alamat itu bukan situs publik, jadi tidak dibuka.');
        }

        $addresses = match (true) {
            filter_var($host, FILTER_VALIDATE_IP) !== false => [$host],
            self::$resolver !== null => (self::$resolver)($host),
            default => gethostbynamel($host) ?: [],
        };

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) === false) {
                throw new ToolException('Alamat itu bukan situs publik, jadi tidak dibuka.');
            }
        }

        return $addresses !== [] ? array_values($addresses) : throw new ToolException('Alamat itu tidak ditemukan.');
    }

    private static function absolute(string $link, string $base): ?string
    {
        $link = trim(explode('#', $link)[0]);

        if ($link === '') {
            return null;
        }

        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $link) === 1) {
            return preg_match('/^https?:\/\//i', $link) === 1 ? $link : null;
        }

        $parts = parse_url($base);
        $root = $parts['scheme'].'://'.$parts['host'];

        return match (true) {
            str_starts_with($link, '//') => $parts['scheme'].':'.$link,
            str_starts_with($link, '/') => $root.$link,
            str_starts_with($link, '?') => $root.($parts['path'] ?? '/').$link,
            default => $root.preg_replace('/[^\/]*$/', '', $parts['path'] ?? '/').$link,
        };
    }

    private static function pdf(string $body): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'web');

        try {
            file_put_contents($path, $body);

            return mb_substr(AttachmentExtractor::extract($path, 'application/pdf')
                ?? throw new ToolException('PDF itu tidak berisi teks yang bisa dibaca.'), 0, self::MAX_CHARS);
        } finally {
            @unlink($path);
        }
    }

    /** @return array{title: string, text: string, links: list<string>} */
    private static function html(string $html, string $base): array
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_COMPACT);

        $links = [];
        $walk = function (DOMNode $node, int $depth) use (&$walk, &$links, $base): string {
            if ($node instanceof DOMText) {
                return (string) preg_replace('/\s+/u', ' ', $node->data);
            }

            if (! $node instanceof DOMElement || $depth > 200
                || in_array($node->tagName, ['script', 'style', 'noscript', 'svg', 'nav', 'footer', 'form', 'iframe', 'template', 'head', 'button'], true)) {
                return '';
            }

            $text = '';

            foreach ($node->childNodes as $child) {
                $text .= $walk($child, $depth + 1);
            }

            if ($node->tagName === 'a' && trim($text) !== '' && ($link = self::absolute($node->getAttribute('href'), $base)) !== null) {
                $links[$link] = true;

                return '['.trim($text)."]({$link})";
            }

            return match ($node->tagName) {
                'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => "\n\n# ".trim($text)."\n\n",
                'li' => "\n- ".trim($text),
                'td', 'th' => ' '.trim($text).' |',
                'br', 'tr' => "\n".$text,
                'p', 'div', 'section', 'article', 'table', 'ul', 'ol', 'blockquote', 'pre', 'main', 'header' => "\n".$text."\n",
                default => $text,
            };
        };

        $body = $document->getElementsByTagName('body')->item(0);
        $text = $body === null ? '' : $walk($body, 0);
        $text = trim((string) preg_replace(['/[ \t]+/', '/ ?\n ?/', '/\n{3,}/'], [' ', "\n", "\n\n"], $text));

        return [
            'title' => trim((string) $document->getElementsByTagName('title')->item(0)?->textContent) ?: $base,
            'text' => $text !== '' ? $text : '(Halaman ini tidak berisi teks, mungkin karena dimuat dengan JavaScript.)',
            'links' => array_keys($links),
        ];
    }
}
