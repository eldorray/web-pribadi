<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AiModel;
use App\Services\ChatTools\Toolbox;
use Illuminate\Support\Facades\Cache;

/**
 * Answers one message in as many rounds as it takes: the model asks for a tool,
 * gets the result, and goes on until it has an answer.
 *
 * Not every model or gateway knows tools. One that refuses them gets the same
 * question without, so switching tools on never takes an answer away.
 */
final class ChatAgent
{
    /** Rounds in which tools still run. After these the model is told to answer. */
    private const ROUNDS = 12;

    private const CALLS = 30;

    /** Statuses for a request a provider does not accept, unlike a bad key or a full quota. */
    private const REFUSED = [400, 404, 415, 422, 500, 501];

    /** Pictures of pages to try with, for a provider that takes fewer or smaller requests. */
    private const PICTURES = [ChatHistory::PAGES, 20, 8];

    private const ENOUGH = 'Tidak dijalankan: batas pemakaian alat untuk satu jawaban sudah tercapai. Jawab sekarang dengan yang sudah ada, dan katakan apa yang belum selesai.';

    /**
     * @param  callable(string): void  $onDelta
     * @param  callable(string): void  $onStatus  given what is being done, in words
     * @param  callable(): bool  $shouldStop
     */
    public function __construct(
        private readonly AiClient $client,
        private readonly Toolbox $tools,
        private $onDelta,
        private $onStatus,
        private $shouldStop,
    ) {}

    /**
     * @param  callable(?Toolbox, int): list<array<string, mixed>>  $messages  builds the conversation, for a model with or without tools and with so many pictures at most
     * @return array{content: string, truncated: bool}
     *
     * @throws AiException when there is nothing to show at all
     */
    public function answer(callable $messages, AiModel $model, ?string $effort): array
    {
        $pictures = null;

        foreach (self::PICTURES as $limit) {
            if ($pictures !== null && $limit >= $pictures) {
                continue;
            }

            $built = 0;
            $build = function (?Toolbox $tools) use ($messages, $limit, &$built): array {
                $talk = $messages($tools, $limit);
                $built = self::pictures($talk);

                return $talk;
            };

            try {
                return $this->attempt($build, $model, $effort);
            } catch (AiException $e) {
                // Every provider has its own ceiling, and few say what it is.
                if (! self::mayBeTooMuch($e) || $built <= self::PICTURES[array_key_last(self::PICTURES)] || ($pictures !== null && $built >= $pictures)) {
                    throw $e;
                }

                $pictures = $built;
                $refusal = $e;
            }
        }

        throw $refusal;
    }

    /** @param  list<array<string, mixed>>  $talk */
    private static function pictures(array $talk): int
    {
        return array_sum(array_map(
            fn (array $message): int => is_array($message['content']) ? count(array_filter($message['content'], fn (array $part): bool => $part['type'] === 'image_url')) : 0,
            $talk,
        ));
    }

    private static function mayBeTooMuch(AiException $e): bool
    {
        return in_array($e->getCode(), [400, 413, 414, 422], true)
            // An error inside the stream, or a gateway's 5xx, only counts when it says so.
            || preg_match('/image|picture|too (large|many|long)|payload|context|token|exceed/i', $e->getMessage()) === 1 && ! in_array($e->getCode(), [401, 402, 403, 429], true);
    }

    /**
     * @param  callable(?Toolbox): list<array<string, mixed>>  $messages
     * @return array{content: string, truncated: bool}
     */
    private function attempt(callable $messages, AiModel $model, ?string $effort): array
    {
        $id = $model->model_id;

        if ($model->supports_tools === false || Cache::has(self::refusalKey($id))) {
            return $this->plain($messages, $id, $effort);
        }

        $talk = $messages($this->tools);
        $texts = [];
        $ran = 0;
        $shown = [];

        for ($round = 0; ; $round++) {
            // The limit is per round: each is a request of its own.
            @set_time_limit(180);

            try {
                $turn = $round === 0
                    ? $this->first($talk, $id, $effort)
                    : $this->next($talk, $id, $effort, $shown);
            } catch (AiException $e) {
                if ($texts === [] && $this->tools->created() === []) {
                    throw $e;
                }

                return ['content' => implode("\n\n", $texts), 'truncated' => true];
            }

            if ($turn === null) {
                return $this->plain($messages, $id, $effort);
            }

            if (trim($turn['content']) !== '') {
                $texts[] = trim($turn['content']);
            }

            if ($turn['truncated'] || $turn['calls'] === [] || $round > self::ROUNDS) {
                return ['content' => implode("\n\n", $texts), 'truncated' => $turn['truncated']];
            }

            if (trim($turn['content']) !== '') {
                ($this->onDelta)("\n\n");
            }

            $talk[] = $turn['message'];

            foreach ($turn['calls'] as $call) {
                if (($this->shouldStop)()) {
                    return ['content' => implode("\n\n", $texts), 'truncated' => true];
                }

                @set_time_limit(180);
                ($this->onStatus)(Toolbox::status($call['name']));

                $talk[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'],
                    'content' => $round < self::ROUNDS && $ran++ < self::CALLS
                        ? mb_scrub($this->tools->call($call['name'], $call['arguments']), 'UTF-8')
                        : self::ENOUGH,
                ];
            }

            $pictures = $this->tools->shown();

            if ($pictures !== []) {
                $shown[] = count($talk);
                $talk[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Gambar yang kamu minta lihat:'], ...$pictures]];
            }

            ($this->onStatus)('Sedang berpikir…');
        }
    }

    public static function forgetRefusal(string $model): void
    {
        Cache::forget(self::refusalKey($model));
    }

    /**
     * The first request, which shows what the provider accepts. Null means it
     * wants no tools.
     *
     * @param  list<array<string, mixed>>  $talk
     * @return array<string, mixed>|null
     */
    private function first(array $talk, string $id, ?string &$effort): ?array
    {
        try {
            return $this->turn($talk, $id, $effort);
        } catch (AiException $e) {
            if (! in_array($e->getCode(), self::REFUSED, true)) {
                throw $e;
            }

            $refusal = $e;
        }

        // Some models take tools or an effort, but not both.
        if ($effort !== null && $effort !== '' && preg_match('/effort|reasoning/i', $refusal->getMessage()) === 1) {
            try {
                $turn = $this->turn($talk, $id, null);
                $effort = null;

                return $turn;
            } catch (AiException) {
                // Then it was the tools.
            }
        }

        // Fewer pictures come first; the tools may be fine.
        if (preg_match('/image|picture|too (large|many|long)|payload|context/i', $refusal->getMessage()) === 1 && self::pictures($talk) > self::PICTURES[array_key_last(self::PICTURES)]) {
            throw $refusal;
        }

        $aboutTools = preg_match('/tool|function/i', $refusal->getMessage()) === 1;

        if ($refusal->getCode() >= 500 && ! $aboutTools) {
            throw $refusal;
        }

        if ($aboutTools) {
            // Not for good: a gateway can learn it, and an error can be a mishap.
            Cache::put(self::refusalKey($id), true, now()->addDay());
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $talk
     * @param  list<int>  $shown  messages in it that hold pictures the model asked for
     * @return array<string, mixed>
     */
    private function next(array &$talk, string $id, ?string $effort, array $shown): array
    {
        try {
            return $this->turn($talk, $id, $effort);
        } catch (AiException $e) {
            // Not every provider takes pictures at this point of a conversation.
            if ($shown !== [] && is_array($talk[end($shown)]['content']) && self::mayBeTooMuch($e)) {
                foreach ($shown as $at) {
                    $talk[$at]['content'] = 'Gambar yang kamu minta tidak bisa ditampilkan: penyedia menolaknya. Katakan kepada pengguna bahwa berkasnya perlu dilampirkan ulang supaya gambarnya terlihat.';
                }

                return $this->next($talk, $id, $effort, []);
            }

            $extras = ['reasoning_content' => 1, 'reasoning' => 1, 'reasoning_details' => 1];
            $bare = array_map(fn (array $message): array => array_diff_key($message, $extras), $talk);

            // A gateway may send a model's reasoning and yet refuse to take it back.
            if (! in_array($e->getCode(), [400, 422], true) || $bare === $talk) {
                throw $e;
            }

            return $this->turn($bare, $id, $effort);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $talk
     * @return array<string, mixed>
     */
    private function turn(array $talk, string $id, ?string $effort): array
    {
        return $this->client->turn(
            $talk,
            $id,
            $effort,
            $this->tools->definitions(),
            $this->onDelta,
            $this->shouldStop,
            fn (string $name) => ($this->onStatus)(Toolbox::status($name)),
        );
    }

    /**
     * @param  callable(?Toolbox): list<array<string, mixed>>  $messages
     * @return array{content: string, truncated: bool}
     */
    private function plain(callable $messages, string $id, ?string $effort): array
    {
        return $this->client->chat($messages(null), $id, $effort, $this->onDelta, $this->shouldStop);
    }

    private static function refusalKey(string $model): string
    {
        return 'chat-tools-refused:'.md5(AiClient::baseUrl().'|'.$model);
    }
}
