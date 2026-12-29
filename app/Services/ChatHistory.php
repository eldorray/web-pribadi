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

    /** Pages and pictures out of documents per request, and per message: Page stops there too. */
    public const PAGES = 50;

    /** Photos per request. The newest message's own always go; older ones fill up to this. */
    private const PHOTOS = 25;

    private const PICTURE_BYTES = 16 * 1048576;

    /**
     * @param  int|null  $before  leave out this message and everything after it
     * @param  Toolbox|null  $tools  what the model can use while answering, if anything
     * @param  int  $limit  pictures to send at most, for a provider that refused more
     * @param  list<array{message: int, index: int, unsent: list<int>, blind: bool}>|null  $report  what became of the pictures that were due
     * @return list<array<string, mixed>>
     */
    public static function build(
        ChatUser $user,
        ChatConversation $conversation,
        AiModel $model,
        ?int $before = null,
        ?Toolbox $tools = null,
        int $limit = self::PAGES,
        ?array &$report = null,
    ): array {
        $messages = $conversation->messages()->get()
            ->filter(fn (ChatMessage $m): bool => ! $m->is_error
                && ! ($m->role === 'assistant' && $m->image_path)
                && ($before === null || $m->getKey() < $before))
            ->values();

        $newest = $messages->filter(fn (ChatMessage $m): bool => $m->role === 'user')->last()?->getKey();
        $shares = self::documentShares($messages->all(), $newest);
        $due = self::due($messages->all());
        $pictures = $model->supports_vision ? self::chosenPictures($messages->all(), $newest, $due, $limit) : [];
        $report = [];

        $turns = [];

        foreach ($messages as $message) {
            $turn = ['role' => $message->role === 'user' ? 'user' : 'assistant', 'text' => (string) $message->content, 'files' => '', 'images' => []];

            if ($message->role === 'user') {
                foreach (self::attachments($message) as $index => $attachment) {
                    $key = $message->getKey().':'.$index;
                    $paths = $pictures[$key] ?? [];
                    $documents = isset($attachment['pages']);

                    $turn['files'] .= self::describe($attachment, $shares[$key] ?? null, array_keys($paths), (bool) $model->supports_vision, $tools);

                    foreach ($paths as $number => $path) {
                        $turn['images'][] = [
                            $path,
                            $documents ? 'image/jpeg' : (string) ($attachment['mime'] ?? 'image/png'),
                            $documents ? self::label($attachment, $number) : '',
                        ];
                    }

                    if ($documents && ($message->getKey() === $newest || isset($due[$key]))) {
                        $report[] = [
                            'message' => $message->getKey(),
                            'index' => $index,
                            'unsent' => $model->supports_vision ? array_values(array_diff(array_keys(self::pictures($attachment)), array_keys($paths))) : [],
                            'blind' => ! $model->supports_vision,
                        ];
                    }
                }
            }

            $turns[] = $turn;
        }

        [$turns, $dropped] = self::trim($turns);

        $out = array_map(function (array $turn): array {
            $text = $turn['text'].$turn['files'];
            $images = array_merge(...array_map(fn (array $image): array => self::imageParts(...$image), $turn['images']));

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
     * @param  list<array{role: string, text: string, files: string, images: list<array{string, string, string}>}>  $turns
     * @return array{list<array{role: string, text: string, files: string, images: list<array{string, string, string}>}>, int}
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
     * The documents whose pictures have not been looked at yet. A page costs far
     * more than its text, so once a model that can see has answered, they stay
     * behind; the model can ask for one again. A scan is nothing but pictures and
     * is never listed here: it goes along with every question, like a photo.
     *
     * @param  list<ChatMessage>  $messages
     * @return array<string, true>
     */
    private static function due(array $messages): array
    {
        $blind = AiModel::where('supports_vision', false)->pluck('model_id')->all();
        $seen = 0;

        foreach ($messages as $message) {
            if ($message->role === 'assistant' && ! in_array($message->model, $blind, true)) {
                $seen = max($seen, $message->getKey());
            }
        }

        $due = [];

        foreach ($messages as $message) {
            foreach (self::attachments($message) as $index => $attachment) {
                // Pages prepared later count from the moment they were ready.
                if (($attachment['once'] ?? false) === true && ($attachment['since'] ?? $message->getKey()) >= $seen) {
                    $due[$message->getKey().':'.$index] = true;
                }
            }
        }

        return $due;
    }

    /**
     * The picture files to send, per attachment and by page number. What was
     * just attached goes first, then newest first, because that is what a
     * follow-up question is usually about.
     *
     * @param  list<ChatMessage>  $messages
     * @param  array<string, true>  $due
     * @return array<string, array<int, string>>
     */
    private static function chosenPictures(array $messages, ?int $newest, array $due, int $limit): array
    {
        $disk = Storage::disk('local');
        $chosen = [];
        $count = $bytes = $photos = 0;

        $first = $later = [];

        foreach (array_reverse($messages) as $message) {
            foreach (self::attachments($message) as $index => $attachment) {
                $key = $message->getKey().':'.$index;
                $now = isset($due[$key]) || $message->getKey() === $newest;

                if (! $now && ($attachment['once'] ?? false) === true) {
                    continue;
                }

                if ($now) {
                    // Photos before pages: the user picked each of them by hand.
                    isset($attachment['pages']) ? $first[] = [$key, $attachment, false] : array_unshift($first, [$key, $attachment, $message->getKey() === $newest]);
                } else {
                    $later[] = [$key, $attachment, false];
                }
            }
        }

        foreach ([...$first, ...$later] as [$key, $attachment, $always]) {
            $photo = ! isset($attachment['pages']);
            $pictures = self::pictures($attachment);

            // When not all fit, the pages with something to look at go before the rest.
            $pictured = array_flip(array_map(intval(...), (array) ($attachment['pictured'] ?? [])));
            $pictures = array_intersect_key($pictures, $pictured) + $pictures;

            foreach ($pictures as $number => $path) {
                if (! $disk->exists($path)) {
                    continue;
                }

                $size = $disk->size($path);

                // Encoded into a JSON body a picture takes about four times its size.
                if (! $always && ($count >= $limit
                    || ($photo && $photos >= self::PHOTOS)
                    || $bytes + $size > self::PICTURE_BYTES
                    || ! AttachmentExtractor::fits(($bytes + $size) * 4))) {
                    continue;
                }

                $chosen[$key][$number] = $path;
                $count++;
                $photos += $photo ? 1 : 0;
                $bytes += $size;
            }

            if (isset($chosen[$key])) {
                ksort($chosen[$key]);
            }
        }

        return $chosen;
    }

    /**
     * What the prompt says about one attachment, its text included.
     *
     * @param  array<string, mixed>  $attachment
     * @param  list<int>  $sent  numbers of the pages or pictures that go along
     */
    private static function describe(array $attachment, ?int $share, array $sent, bool $vision, ?Toolbox $tools): string
    {
        $name = (string) ($attachment['name'] ?? 'berkas');
        $blind = $vision ? '' : ', tidak terlihat oleh model ini';

        if (str_starts_with((string) ($attachment['mime'] ?? ''), 'image/')) {
            return $sent !== [] ? '' : "\n[gambar: {$name}{$blind}]";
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

        $pages = self::pictures($attachment);

        if ($pages !== []) {
            array_push($notes, ...self::describePictures($attachment, array_keys($pages), $sent, $blind, $tools?->canShow() ?? false));
        } elseif ($text === '') {
            $notes[] = 'Teks tidak bisa dibaca';
        }

        if (($attachment['unreadable'] ?? 0) > 0) {
            $notes[] = "{$attachment['unreadable']} grafik atau gambar di dokumen ini formatnya tidak bisa dibaca. Katakan itu kalau memengaruhi jawabanmu.";
        }

        return "\n\n--- {$name} ---"
            .($notes === [] ? '' : "\n(".implode(' ', $notes).')')
            .($text === '' ? '' : "\n{$text}");
    }

    /**
     * @param  array<string, mixed>  $attachment
     * @param  list<int>  $all
     * @param  list<int>  $sent
     * @return list<string>
     */
    private static function describePictures(array $attachment, array $all, array $sent, string $blind, bool $canShow): array
    {
        $word = ($attachment['mime'] ?? '') === Toolbox::DOCX;
        $total = max(count($all), (int) ($attachment['page_count'] ?? 0));

        if (($attachment['once'] ?? false) !== true) {
            return [$sent !== []
                ? 'PDF hasil scan. Halaman '.self::ranges($sent)." dari {$total} dilampirkan sebagai gambar."
                : "PDF hasil scan, {$total} halaman. Gambar halamannya tidak disertakan{$blind}."];
        }

        $notes = [];
        $missing = array_values(array_diff($all, $sent));
        $again = $canShow
            ? ' Kalau perlu melihatnya, pakai view_pages.'
            : ' Kalau perlu melihatnya, minta pengguna melampirkan ulang berkasnya.';

        if ($sent !== []) {
            $notes[] = $word
                ? 'Gambar '.self::ranges($sent).' di dokumen ini dilampirkan; letaknya ditandai di teks.'
                : 'Halaman '.self::ranges($sent)." dari {$total} juga dilampirkan sebagai gambar.";
        }

        if ($blind !== '') {
            $notes[] = ($word ? 'Gambar di dokumen ini' : 'Gambar di halamannya').' tidak terlihat oleh model ini. Katakan itu kalau memengaruhi jawabanmu.';
        } elseif ($missing !== []) {
            $notes[] = ($word ? 'Gambar ' : 'Gambar halaman ').self::ranges($missing).' tidak disertakan di sini.'.$again;
        }

        if ($word && $total > max($all)) {
            $notes[] = "Dokumen ini memuat {$total} gambar. Gambar setelah nomor ".max($all).' tidak bisa dilihat.';
        }

        $pictured = array_map(intval(...), (array) ($attachment['pictured'] ?? []));

        if (! $word && $pictured !== [] && count($pictured) < $total) {
            $notes[] = 'Halaman yang memuat gambar atau grafik: '.self::ranges($pictured).'.';
        }

        return $notes;
    }

    /**
     * "1 sampai 5, 8".
     *
     * @param  array<int, int>  $numbers
     */
    public static function ranges(array $numbers): string
    {
        sort($numbers);
        $runs = [];

        foreach ($numbers as $number) {
            $last = array_key_last($runs);
            $last !== null && $runs[$last][1] === $number - 1 ? $runs[$last][1] = $number : $runs[] = [$number, $number];
        }

        return implode(', ', array_map(fn (array $run): string => match ($run[1] - $run[0]) {
            0 => (string) $run[0],
            1 => "{$run[0]}, {$run[1]}",
            default => "{$run[0]} sampai {$run[1]}",
        }, $runs));
    }

    /** @param  array<string, mixed>  $attachment */
    public static function label(array $attachment, int $number): string
    {
        return ($attachment['name'] ?? 'berkas').(($attachment['mime'] ?? '') === Toolbox::DOCX ? ", gambar {$number}" : ", halaman {$number}");
    }

    /** @return array<int, array<string, mixed>> */
    private static function attachments(ChatMessage $message): array
    {
        return $message->role === 'user' ? array_filter((array) $message->attachments, 'is_array') : [];
    }

    /**
     * The pictures of an attachment by number: the page of a PDF, or the mark in
     * the text of a Word file.
     *
     * @param  array<string, mixed>  $attachment
     * @return array<int, string>
     */
    public static function pictures(array $attachment): array
    {
        if (str_starts_with((string) ($attachment['mime'] ?? ''), 'image/')) {
            $paths = [1 => $attachment['path'] ?? null];
        } else {
            $pages = array_values((array) ($attachment['pages'] ?? []));
            $numbers = array_map(intval(...), array_values((array) ($attachment['page_numbers'] ?? [])));
            $paths = $pages === [] ? [] : array_combine(count($numbers) === count($pages) ? $numbers : range(1, count($pages)), $pages);
        }

        return array_filter($paths, fn ($path): bool => is_string($path) && $path !== '');
    }

    /** @return list<array<string, mixed>> the picture, after a line saying which it is */
    public static function imageParts(string $path, string $mime, string $label = ''): array
    {
        $bytes = (string) Storage::disk('local')->get($path);

        if ($bytes === '') {
            return [];
        }

        $picture = ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$mime.';base64,'.base64_encode($bytes)]];

        return $label === '' ? [$picture] : [['type' => 'text', 'text' => "[{$label}]"], $picture];
    }
}
