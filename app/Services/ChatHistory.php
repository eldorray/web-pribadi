<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AiModel;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatUser;
use App\Services\ChatTools\Toolbox;
use Illuminate\Support\Facades\Storage;

/**
 * The OpenAI-shaped message list a conversation is answered from.
 *
 * A long chat has to be shortened to fit. What goes first is old talk; the
 * files the user attached stay, because "what does chapter 2 say?" is as likely
 * twenty messages later as right away. Whatever is left out or cut is said so
 * in the prompt, so the model can tell the user instead of guessing.
 */
final class ChatHistory
{
    /**
     * Rough prompt budget in bytes of text. Models with a smaller context answer
     * with a readable provider error rather than silently losing the document.
     */
    private const CHARS = 400000;

    /** The part of it that documents from earlier messages may take together. */
    private const DOCUMENT_CHARS = 300000;

    /** What earlier documents get even when the newest message fills the budget. */
    private const DOCUMENT_FLOOR = 50000;

    /** Pictures per request. The newest message's own always go; older ones fill up to this. */
    private const IMAGES = 25;

    private const IMAGE_BYTES = 12 * 1048576;

    /**
     * @param  int|null  $before  leave out this message and everything after it
     * @param  Toolbox|null  $tools  what the model can use while answering, if anything
     * @return list<array<string, mixed>>
     */
    public static function build(ChatUser $user, ChatConversation $conversation, AiModel $model, ?int $before = null, ?Toolbox $tools = null): array
    {
        $messages = $conversation->messages()->get()
            ->filter(fn (ChatMessage $m): bool => ! $m->is_error
                && ! ($m->role === 'assistant' && $m->image_path)
                && ($before === null || $m->getKey() < $before))
            ->values();

        $newest = $messages->filter(fn (ChatMessage $m): bool => $m->role === 'user')->last()?->getKey();
        $shares = self::documentShares($messages->all(), $newest);
        $pictures = $model->supports_vision ? self::chosenPictures($messages->all(), $newest) : [];

        $turns = [];

        foreach ($messages as $message) {
            $turn = ['role' => $message->role === 'user' ? 'user' : 'assistant', 'text' => (string) $message->content, 'files' => '', 'images' => []];

            if ($message->role === 'user') {
                foreach (self::attachments($message) as $index => $attachment) {
                    $key = $message->getKey().':'.$index;
                    $paths = $pictures[$key] ?? [];

                    $turn['files'] .= self::describe($attachment, $shares[$key] ?? null, count($paths), (bool) $model->supports_vision);

                    foreach ($paths as $path) {
                        $turn['images'][] = [$path, isset($attachment['pages']) ? 'image/jpeg' : (string) ($attachment['mime'] ?? 'image/png')];
                    }
                }
            }

            $turns[] = $turn;
        }

        [$turns, $dropped] = self::trim($turns);

        $out = array_map(function (array $turn): array {
            $text = $turn['text'].$turn['files'];
            $images = array_values(array_filter(array_map(fn (array $image): ?array => self::imagePart(...$image), $turn['images'])));

            return ['role' => $turn['role'], 'content' => $images === []
                ? $text
                : array_merge($text !== '' ? [['type' => 'text', 'text' => $text]] : [], $images)];
        }, $turns);

        // Added last, so the instructions and memories are never what gets dropped.
        array_unshift($out, [
            'role' => 'system',
            'content' => (new ChatRecall)->systemPrompt($user, $conversation, $dropped, $tools),
        ]);

        return $out;
    }

    /**
     * Drop the oldest turns until the talk fits, handing their files to the
     * first turn that stays.
     *
     * @param  list<array{role: string, text: string, files: string, images: list<array{string, string}>}>  $turns
     * @return array{list<array{role: string, text: string, files: string, images: list<array{string, string}>}>, int}
     */
    private static function trim(array $turns): array
    {
        $files = array_sum(array_map(fn (array $turn): int => strlen($turn['files']), $turns));
        $budget = max(self::CHARS - $files, self::CHARS - self::DOCUMENT_CHARS);
        $talk = array_sum(array_map(fn (array $turn): int => strlen($turn['text']), $turns));

        $dropped = 0;
        $carried = '';
        $images = [];

        // Some providers reject a conversation that opens with the assistant.
        while (count($turns) > 1 && ($talk > $budget || $turns[0]['role'] === 'assistant')) {
            $turn = array_shift($turns);
            $talk -= strlen($turn['text']);
            $carried .= $turn['files'];
            $images = array_merge($images, $turn['images']);
            $dropped++;
        }

        if ($carried !== '' || $images !== []) {
            $turns[0]['text'] = "Lampiran dari pesan sebelumnya:{$carried}\n\n--- Pesan ---\n".$turns[0]['text'];
            $turns[0]['images'] = array_merge($images, $turns[0]['images']);
        }

        return [$turns, $dropped];
    }

    /**
     * How much of each earlier document fits. The newest message's documents
     * are not listed: they go whole. The rest is shared evenly, and what a short
     * document does not need goes to the longer ones, so none disappears.
     *
     * @param  list<ChatMessage>  $messages
     * @return array<string, int>
     */
    private static function documentShares(array $messages, ?int $newest): array
    {
        $sizes = [];
        $spent = 0;

        foreach ($messages as $message) {
            foreach (self::attachments($message) as $index => $attachment) {
                $size = strlen((string) ($attachment['text'] ?? ''));

                if ($message->getKey() === $newest) {
                    $spent += $size;
                } elseif ($size > 0) {
                    $sizes[$message->getKey().':'.$index] = $size;
                }
            }
        }

        asort($sizes);

        $left = max(self::DOCUMENT_CHARS - $spent, self::DOCUMENT_FLOOR);
        $waiting = count($sizes);
        $shares = [];

        foreach ($sizes as $key => $size) {
            $shares[$key] = min($size, intdiv($left, $waiting--));
            $left -= $shares[$key];
        }

        return $shares;
    }

    /**
     * The picture files to send, per attachment. Newest first, because that is
     * what a follow-up question is usually about.
     *
     * @param  list<ChatMessage>  $messages
     * @return array<string, list<string>>
     */
    private static function chosenPictures(array $messages, ?int $newest): array
    {
        $disk = Storage::disk('local');
        $chosen = [];
        $count = 0;
        $bytes = 0;

        foreach (array_reverse($messages) as $message) {
            foreach (self::attachments($message) as $index => $attachment) {
                foreach (self::pictures($attachment) as $path) {
                    if (! $disk->exists($path)) {
                        continue;
                    }

                    $size = $disk->size($path);

                    // Encoded into a JSON body a picture takes about four times its size.
                    if ($message->getKey() !== $newest && ($count >= self::IMAGES
                        || $bytes + $size > self::IMAGE_BYTES
                        || ! AttachmentExtractor::fits(($bytes + $size) * 4))) {
                        continue;
                    }

                    $chosen[$message->getKey().':'.$index][] = $path;
                    $count++;
                    $bytes += $size;
                }
            }
        }

        return $chosen;
    }

    /**
     * What the prompt says about one attachment, its text included.
     *
     * @param  array<string, mixed>  $attachment
     */
    private static function describe(array $attachment, ?int $share, int $sent, bool $vision): string
    {
        $name = (string) ($attachment['name'] ?? 'berkas');
        $blind = $vision ? '' : ', tidak terlihat oleh model ini';

        if (str_starts_with((string) ($attachment['mime'] ?? ''), 'image/')) {
            return $sent > 0 ? '' : "\n[gambar: {$name}{$blind}]";
        }

        $text = (string) ($attachment['text'] ?? '');
        $notes = [];

        if (($attachment['truncated'] ?? false) === true) {
            $notes[] = 'Dokumen ini sangat panjang. Hanya bagian awalnya yang terbaca.';
        }

        if ($text !== '' && $share !== null && $share < strlen($text)) {
            $notes[] = 'Karena percakapan sudah panjang, hanya '.max(1, intdiv($share * 100, strlen($text))).'% bagian awal dokumen ini yang disertakan.';
            $text = mb_strcut($text, 0, $share);
        }

        $pages = count((array) ($attachment['pages'] ?? []));

        if ($pages > 0) {
            $total = max($pages, (int) ($attachment['page_count'] ?? $pages));
            $notes[] = $sent > 0
                ? "PDF hasil scan. Halaman 1 sampai {$sent} dari {$total} dilampirkan sebagai gambar."
                : "PDF hasil scan, {$total} halaman. Gambar halamannya tidak disertakan{$blind}.";
        } elseif ($text === '') {
            $notes[] = 'Teks tidak bisa dibaca';
        }

        return "\n\n--- {$name} ---"
            .($notes === [] ? '' : "\n(".implode(' ', $notes).')')
            .($text === '' ? '' : "\n{$text}");
    }

    /** @return array<int, array<string, mixed>> */
    private static function attachments(ChatMessage $message): array
    {
        return $message->role === 'user' ? array_filter((array) $message->attachments, 'is_array') : [];
    }

    /**
     * @param  array<string, mixed>  $attachment
     * @return list<string>
     */
    private static function pictures(array $attachment): array
    {
        $paths = str_starts_with((string) ($attachment['mime'] ?? ''), 'image/')
            ? [$attachment['path'] ?? null]
            : (array) ($attachment['pages'] ?? []);

        return array_values(array_filter($paths, fn ($path): bool => is_string($path) && $path !== ''));
    }

    /** @return array<string, mixed>|null */
    private static function imagePart(string $path, string $mime): ?array
    {
        $bytes = (string) Storage::disk('local')->get($path);

        return $bytes === '' ? null : [
            'type' => 'image_url',
            'image_url' => ['url' => 'data:'.$mime.';base64,'.base64_encode($bytes)],
        ];
    }
}
