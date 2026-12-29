<?php

declare(strict_types=1);

namespace App\Services\ChatTools;

use App\Models\SiteSetting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Web search through Tavily, whose results come with readable text.
 *
 * The key is set in /admin/chat-ai and stored like the AI provider's: encrypted,
 * and never shown again. Without one the chat simply has no search tool.
 */
final class WebSearch
{
    private const ENDPOINT = 'https://api.tavily.com/search';

    public static function setApiKey(?string $plain): void
    {
        SiteSetting::set('ai_search_key', $plain === null ? '' : Crypt::encryptString($plain), 'text', 'ai');
    }

    public static function enabled(): bool
    {
        return self::apiKey() !== null;
    }

    private static function apiKey(): ?string
    {
        $stored = SiteSetting::get('ai_search_key');

        if (! is_string($stored) || $stored === '') {
            return null;
        }

        try {
            return trim(Crypt::decryptString($stored)) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<array{title: string, url: string, content: string}> */
    public static function search(string $query, bool $recent = false): array
    {
        $query = trim($query);

        if ($query === '') {
            throw new ToolException('Kata kunci kosong.');
        }

        try {
            $response = Http::withToken((string) self::apiKey())
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(25)
                ->post(self::ENDPOINT, [
                    'query' => mb_substr($query, 0, 400),
                    'max_results' => 6,
                ] + ($recent ? ['time_range' => 'month'] : []));
        } catch (Throwable) {
            throw new ToolException('Layanan pencarian tidak bisa dihubungi.');
        }

        if (! $response->successful()) {
            throw new ToolException(match ($response->status()) {
                401, 403 => 'API key pencarian ditolak. Minta pengguna memeriksanya di admin → Chat AI.',
                429, 432, 433 => 'Jatah pencarian sudah habis atau terlalu sering dipakai.',
                default => 'Pencarian gagal (HTTP '.$response->status().').',
            });
        }

        $results = [];

        foreach ((array) $response->json('results') as $row) {
            if (is_array($row) && is_string($row['url'] ?? null) && preg_match('/^https?:\/\//i', $row['url']) === 1) {
                $results[] = [
                    'title' => trim((string) ($row['title'] ?? '')) ?: $row['url'],
                    'url' => $row['url'],
                    'content' => mb_substr(trim((string) ($row['content'] ?? '')), 0, 1500),
                ];
            }
        }

        return $results;
    }
}
