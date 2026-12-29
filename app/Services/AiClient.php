<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SiteSetting;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * Thin wrapper around any OpenAI-compatible provider.
 *
 * Everything (base URL, key, model list, image mode) is configured from
 * /admin/chat-ai, so swapping providers never needs a deploy. The key is stored
 * encrypted and is never placed in an exception message, log line, or view.
 */
class AiClient
{
    public const DEFAULT_BASE_URL = 'https://api.openai.com/v1';

    /** Request timeout in seconds; a long answer can legitimately take a while. */
    private const TIMEOUT = 120;

    /** Statuses meaning this provider or model has no image editing, unlike 401 or a server error. */
    private const EDIT_UNSUPPORTED = [400, 404, 405, 415, 422, 501];

    /** Statuses a provider uses to refuse multipart where it expects JSON. */
    private const FORMAT_REFUSED = [400, 415, 422];

    private const CONNECT_TIMEOUT = 10;

    /**
     * How long one read of a stream may wait before the loop looks up again.
     * A provider can be quiet for much longer than this while a model thinks.
     */
    private const READ_WAIT = 10;

    /** Seconds between two calls to the idle callback. */
    private const IDLE_EVERY = 10;

    /** Provider word timings are grouped into lines of this many seconds. */
    private const TRANSCRIPT_LINE_SECONDS = 30;

    private const UNREACHABLE = 'Tidak bisa menghubungi penyedia AI (koneksi gagal atau waktu habis). Periksa base URL lalu coba lagi.';

    /** @var (callable(): void)|null */
    private $onIdle = null;

    private float $lastIdle = 0.0;

    /**
     * Have $callback called every few seconds while a provider call is in
     * progress, whether or not anything has arrived yet. The chat page uses it
     * to keep its own response moving: a web server in front of PHP gives up on
     * a request that stays silent for too long.
     *
     * @param  (callable(): void)|null  $callback
     */
    public function onIdle(?callable $callback): static
    {
        $this->onIdle = $callback;
        $this->lastIdle = microtime(true);

        return $this;
    }

    public static function setApiKey(string $plain): void
    {
        SiteSetting::set('ai_api_key', Crypt::encryptString($plain), 'text', 'ai');
    }

    public static function hasApiKey(): bool
    {
        $plain = self::apiKey();

        return $plain !== null && trim($plain) !== '';
    }

    public static function apiKey(): ?string
    {
        $stored = SiteSetting::get('ai_api_key');

        if (! is_string($stored) || $stored === '') {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            // A key encrypted with a previous APP_KEY is unreadable, not fatal.
            return null;
        }
    }

    public static function baseUrl(): string
    {
        $url = trim((string) SiteSetting::get('ai_base_url', self::DEFAULT_BASE_URL));

        return $url === '' ? self::DEFAULT_BASE_URL : rtrim($url, '/');
    }

    public static function imageMode(): string
    {
        return SiteSetting::get('ai_image_mode', 'images') === 'chat' ? 'chat' : 'images';
    }

    public static function streamingEnabled(): bool
    {
        return (string) SiteSetting::get('ai_streaming', '1') !== '0';
    }

    /**
     * Model ids the provider advertises.
     *
     * @return list<string>
     */
    public function listModels(): array
    {
        $json = $this->decode($this->send(fn () => $this->request()->get('/models')));

        $models = [];

        foreach ((array) ($json['data'] ?? []) as $row) {
            if (is_array($row) && isset($row['id']) && is_string($row['id'])) {
                $models[] = $row['id'];
            }
        }

        if ($models === []) {
            throw new AiException('Penyedia tidak mengembalikan daftar model.');
        }

        sort($models);

        return array_values(array_unique($models));
    }

    /**
     * Send a chat completion.
     *
     * With $onDelta the request streams and each text fragment is handed to the
     * callback as it arrives; without it the whole answer is returned at once.
     *
     * @param  list<array<string, mixed>>  $messages  OpenAI-shaped messages
     * @param  callable(string): void|null  $onDelta
     * @param  callable(): bool|null  $shouldStop
     * @return array{content: string, truncated: bool}
     */
    public function chat(
        array $messages,
        string $model,
        ?string $effort = null,
        ?callable $onDelta = null,
        ?callable $shouldStop = null,
    ): array {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => $onDelta !== null,
        ];

        if ($effort !== null && $effort !== '') {
            $payload['reasoning_effort'] = $effort;
        }

        if ($onDelta === null) {
            $json = $this->decode($this->send(fn () => $this->request()->post('/chat/completions', $payload)));

            return ['content' => $this->messageContent($json), 'truncated' => false];
        }

        return array_intersect_key($this->streamChat($payload, $onDelta, $shouldStop), ['content' => 1, 'truncated' => 1]);
    }

    /**
     * One round of an answer that may use tools. When the model asks for some,
     * `calls` lists them, and `message` is what the next request has to repeat
     * before the results.
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools  OpenAI-shaped definitions
     * @param  callable(string): void  $onDelta
     * @param  callable(): bool|null  $shouldStop
     * @param  callable(string): void|null  $onTool  given a tool's name as soon as the model starts writing its call
     * @return array{content: string, truncated: bool, calls: list<array{id: string, name: string, arguments: string}>, message: array<string, mixed>}
     */
    public function turn(
        array $messages,
        string $model,
        ?string $effort,
        array $tools,
        callable $onDelta,
        ?callable $shouldStop = null,
        ?callable $onTool = null,
    ): array {
        $payload = ['model' => $model, 'messages' => $messages, 'stream' => true];

        if ($tools !== []) {
            $payload['tools'] = $tools;
        }

        if ($effort !== null && $effort !== '') {
            $payload['reasoning_effort'] = $effort;
        }

        $result = $this->streamChat($payload, $onDelta, $shouldStop, $onTool);

        // A call that was cut off is not one to act on.
        $raw = $result['truncated'] ? [] : $result['tool_calls'];
        $calls = [];

        foreach ($raw as $index => $call) {
            $arguments = $call['function']['arguments'];
            $calls[] = ['id' => $call['id'], 'name' => $call['function']['name'], 'arguments' => $arguments];

            unset($raw[$index]['given_id']);

            // Providers parse this again, and refuse the request when they cannot.
            $raw[$index]['function']['arguments'] = is_array(json_decode($arguments, true)) ? $arguments : '{}';
        }

        return [
            'content' => $result['content'],
            'truncated' => $result['truncated'],
            'calls' => $calls,
            'message' => ['role' => 'assistant', 'content' => $result['content'] !== '' ? $result['content'] : null]
                + ($raw !== [] ? ['tool_calls' => $raw] : [])
                // Some models lose their train of thought, or fail, without it.
                + $result['reasoning'],
        ];
    }

    /**
     * Transcribe one audio file into lines marked `[mm:ss]`, so a grade can
     * point at a moment in the video. $offsetSeconds is where this chunk starts.
     *
     * Providers disagree on timings: some send `segments`, some `words`, some
     * none, in which case the only known time is the start of the chunk.
     */
    public function transcribe(string $path, string $model, int $offsetSeconds = 0): string
    {
        $response = $this->send(fn () => $this->connection()
            ->attach('file', fopen($path, 'r'), basename($path).'.wav')
            ->post('/audio/transcriptions', ['model' => $model, 'response_format' => 'verbose_json']));

        $json = $this->decode($response);

        $lines = [];

        foreach ((array) ($json['segments'] ?? []) as $segment) {
            if (is_array($segment) && isset($segment['start'], $segment['text'])) {
                $lines[] = $this->timestamp((float) $segment['start'] + $offsetSeconds).' '.trim((string) $segment['text']);
            }
        }

        if ($lines === []) {
            $lines = $this->linesFromWords((array) ($json['words'] ?? []), $offsetSeconds);
        }

        if ($lines !== []) {
            return implode("\n", $lines);
        }

        $text = trim((string) ($json['text'] ?? ''));

        return $text === '' ? '' : $this->timestamp($offsetSeconds).' '.$text;
    }

    /**
     * Generate one image and return the raw bytes.
     *
     * Two provider shapes are supported because OpenAI-compatible gateways
     * disagree: /images/generations, or /chat/completions with image modality.
     *
     * $aspectRatio is a hint like "16:9". Providers that only do squares reject
     * it with unsupported_image_controls, so the call is retried without it
     * rather than failing the request.
     */
    public function generateImage(string $model, string $prompt, ?string $aspectRatio = null): string
    {
        return $this->generateImageResult($model, $prompt, $aspectRatio)['bytes'];
    }

    /**
     * Generate an image and report whether the provider honoured the canvas.
     *
     * @return array{bytes: string, requested_ratio: ?string, used_ratio: ?string, fell_back: bool}
     */
    public function generateImageResult(string $model, string $prompt, ?string $aspectRatio = null): array
    {
        return $this->renderImage(fn (?string $ratio): string => self::imageMode() === 'chat'
            ? $this->imageViaChat($model, $prompt)
            : $this->imageViaImagesEndpoint($model, $prompt, $ratio), $aspectRatio);
    }

    /**
     * Change an existing picture. A provider without an edit endpoint redraws
     * from the prompt instead, and `edited` is false so the page can say so:
     * that picture can differ, and pretending otherwise would hide why.
     *
     * @return array{bytes: string, requested_ratio: ?string, used_ratio: ?string, fell_back: bool, edited: bool}
     */
    public function editImageResult(string $model, string $prompt, string $image, ?string $aspectRatio = null): array
    {
        try {
            return $this->renderImage(fn (?string $ratio): string => self::imageMode() === 'chat'
                ? $this->imageViaChat($model, $prompt, $image)
                : $this->imageViaEdits($model, $prompt, $image, $ratio), $aspectRatio) + ['edited' => true];
        } catch (AiException $e) {
            if (! in_array($e->getCode(), self::EDIT_UNSUPPORTED, true)) {
                throw $e;
            }
        }

        return $this->generateImageResult($model, $prompt, $aspectRatio) + ['edited' => false];
    }

    /**
     * @param  callable(?string): string  $render
     * @return array{bytes: string, requested_ratio: ?string, used_ratio: ?string, fell_back: bool}
     */
    private function renderImage(callable $render, ?string $aspectRatio): array
    {
        $fellBack = false;
        $usedRatio = $aspectRatio;

        try {
            $bytes = $render($aspectRatio);
        } catch (AiException $e) {
            if ($aspectRatio === null || ! str_contains($e->getMessage(), 'unsupported_image_controls')) {
                throw $e;
            }

            $fellBack = true;
            $usedRatio = null;
            $bytes = $render(null);
        }

        if ($bytes === '') {
            throw new AiException('Penyedia tidak mengembalikan gambar.');
        }

        $dimensions = @getimagesizefromstring($bytes);

        if (is_array($dimensions) && $dimensions[0] > 0 && $dimensions[1] > 0) {
            $usedRatio = $this->simplifyRatio((int) $dimensions[0], (int) $dimensions[1]);
        }

        return [
            'bytes' => $bytes,
            'requested_ratio' => $aspectRatio,
            'used_ratio' => $usedRatio,
            'fell_back' => $fellBack || ($aspectRatio !== null && $usedRatio !== $aspectRatio),
        ];
    }

    /**
     * Turn a conversational request ("buatkan saya flyer ppdb 16:9") into a
     * prompt an image model can follow. Sent as-is, that sentence is mostly
     * instruction to us, not a description of the picture — which is how a
     * request for a school flyer comes back as a kitten.
     *
     * Returns null when no chat model is available or the rewrite failed; the
     * caller then falls back to the user's own words.
     */
    public function planImagePrompt(string $request, string $model, ?string $aspectRatio = null): ?string
    {
        $request = trim($request);

        if ($request === '') {
            return null;
        }

        $ratioInstruction = $aspectRatio !== null
            ? "The final canvas MUST be {$aspectRatio}. Compose for that exact orientation and never call it vertical/horizontal incorrectly."
            : 'Infer orientation only when the user clearly asks for one.';

        try {
            $result = $this->chat([
                ['role' => 'system', 'content' => <<<TXT
                    You turn a user's request into ONE prompt for an image generator.
                    Describe subject, composition, layout, colours, style and the exact text that
                    must appear, quoting it verbatim in the user's own language.
                    {$ratioInstruction}
                    Never invent phone numbers, addresses, logos or academic years the user did not give.
                    Do not add blank placeholder panels, empty QR boxes, or empty contact areas; compose
                    the available content as a finished visual instead.
                    Reply with the prompt only — no preamble, no explanation, no markdown.
                    TXT],
                ['role' => 'user', 'content' => $request],
            ], $model);
        } catch (AiException) {
            return null;
        }

        $planned = trim($result['content']);

        return $planned === '' ? null : Str::limit($planned, 1200, '');
    }

    /**
     * Decide whether a message changes the previous image or asks for another,
     * and write the prompt for it. The prompt repeats the whole description, so
     * it still works when a provider can only redraw.
     *
     * Returns null when no usable plan came back; the caller then edits with the
     * user's own words, because that is the likelier intent in an ongoing image.
     *
     * @return array{edit: bool, prompt: string}|null
     */
    public function planImageEdit(string $request, string $previousPrompt, string $model, ?string $aspectRatio = null): ?array
    {
        $ratioInstruction = $aspectRatio !== null ? "The final canvas MUST be {$aspectRatio}." : 'Keep the canvas of the previous image.';

        try {
            $result = $this->chat([
                ['role' => 'system', 'content' => <<<TXT
                    An image generator made a picture, described below as the previous image. Decide what the user's new message wants.
                    Use "edit" when it changes that picture: a different colour, text, element, position or style. This is the usual case.
                    Use "new" only when it clearly asks for a different picture about another subject.

                    For "edit", write the prompt so that the requested change comes first, followed by the rest of the previous description unchanged, and end with: keep everything else exactly the same.
                    For "new", describe subject, composition, layout, colours and style.
                    Quote any text that must appear verbatim, in the user's own language.
                    {$ratioInstruction}
                    Never invent phone numbers, addresses, logos or academic years the user did not give.

                    Reply with JSON only, no markdown:
                    {"action": "edit", "prompt": "..."}
                    TXT],
                ['role' => 'user', 'content' => "Previous image:\n{$previousPrompt}\n\nUser's new message:\n{$request}"],
            ], $model);
        } catch (AiException) {
            return null;
        }

        $content = $result['content'];
        $start = strpos($content, '{');
        $end = strrpos($content, '}');
        $json = $start === false || $end === false ? null : json_decode(substr($content, $start, $end - $start + 1), true);

        $action = $json['action'] ?? null;
        $prompt = is_string($json['prompt'] ?? null) ? trim($json['prompt']) : '';

        if (! in_array($action, ['edit', 'new'], true) || $prompt === '') {
            return null;
        }

        return ['edit' => $action === 'edit', 'prompt' => Str::limit($prompt, 1200, '')];
    }

    /**
     * Pull a canvas ratio out of plain language, so "rasio 16:9" or
     * "landscape" reaches the provider instead of being ignored.
     */
    public static function requestedAspectRatio(string $text): ?string
    {
        // Only canvas ratios the providers actually understand; this keeps
        // "jam 10:30" or a price from being read as a canvas.
        static $ratios = ['1:1', '4:3', '3:4', '3:2', '2:3', '16:9', '9:16', '21:9', '5:4', '4:5', '2:1', '1:2'];

        if (preg_match('/(?<![\d:.])(\d{1,2})\s*[:x×]\s*(\d{1,2})(?![\d:])/u', $text, $m) === 1) {
            $ratio = ((int) $m[1]).':'.((int) $m[2]);

            if (in_array($ratio, $ratios, true)) {
                return $ratio;
            }
        }

        $lower = Str::lower($text);

        return match (true) {
            str_contains($lower, 'landscape'), str_contains($lower, 'horizontal') => '16:9',
            str_contains($lower, 'potret'), str_contains($lower, 'portrait'),
            str_contains($lower, 'vertikal'), str_contains($lower, 'story') => '9:16',
            str_contains($lower, 'persegi'), str_contains($lower, 'square') => '1:1',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  callable(string): void  $onDelta
     * @param  callable(): bool|null  $shouldStop
     * @param  callable(string): void|null  $onTool
     * @return array{content: string, truncated: bool, tool_calls: list<array<string, mixed>>, reasoning: array<string, mixed>}
     */
    private function streamChat(array $payload, callable $onDelta, ?callable $shouldStop, ?callable $onTool = null): array
    {
        $response = $this->send(fn () => $this->request()
            // A short read wait, so a silent provider cannot hold the loop
            // below; lines() keeps waiting up to TIMEOUT in total.
            ->withOptions(['stream' => true, 'read_timeout' => self::READ_WAIT])
            ->post('/chat/completions', $payload));

        if (! $response->successful()) {
            throw $this->failure($response);
        }

        $body = $response->toPsrResponse()->getBody();
        $content = '';
        $truncated = false;
        $sawEvent = false;
        $unframed = '';
        $toolCalls = [];
        $reasoning = [];

        try {
            foreach ($this->lines($body) as $line) {
                // A null line: nothing arrived for a while, and nothing went wrong.
                if ($line !== null && str_starts_with($line, 'data:')) {
                    $sawEvent = true;
                    $data = trim(substr($line, 5));

                    if ($data === '[DONE]') {
                        break;
                    }

                    $json = json_decode($data, true);

                    if (is_array($json)) {
                        $error = $this->errorDetail($json);

                        if ($error !== null) {
                            if ($content === '') {
                                throw new AiException('Penyedia AI mengirim error: '.$error);
                            }

                            $truncated = true;
                            break;
                        }

                        $fragment = $json['choices'][0]['delta'] ?? null;

                        if (is_array($fragment)) {
                            $this->collectCalls($toolCalls, $fragment, $onTool);
                            $this->collectReasoning($reasoning, $fragment);
                        }

                        $delta = $fragment['content'] ?? null;

                        if (is_string($delta) && $delta !== '') {
                            $content .= $delta;
                            $onDelta($delta);
                        }
                    }
                } elseif ($line !== null && ! $sawEvent && ! str_starts_with($line, ':')) {
                    $unframed .= $line;
                }

                $this->idle();

                // Checked on every line and every quiet interval, so a stop
                // works while a model is still thinking and has sent no text.
                if ($shouldStop !== null && $shouldStop()) {
                    $truncated = true;
                    break;
                }
            }
        } catch (AiException $e) {
            throw $e;
        } catch (RuntimeException) {
            // A dropped connection or a read timeout: keep what already arrived.
            if ($content === '') {
                throw new AiException(self::UNREACHABLE);
            }

            return ['content' => $content, 'truncated' => true, 'tool_calls' => [], 'reasoning' => []];
        } finally {
            $this->hangUp($body);
        }

        // Some gateways ignore stream:true and answer with one plain JSON body.
        if (! $sawEvent && ! $truncated && $unframed !== '') {
            $json = json_decode($unframed, true);

            if (! is_array($json)) {
                throw new AiException('Penyedia mengembalikan respons yang tidak dikenali. Periksa base URL.');
            }

            $error = $this->errorDetail($json);

            if ($error !== null) {
                throw new AiException('Penyedia AI mengirim error: '.$error);
            }

            $content = $this->messageContent($json);

            if ($content !== '') {
                $onDelta($content);
            }

            if (is_array($message = $json['choices'][0]['message'] ?? null)) {
                $this->collectCalls($toolCalls, $message, $onTool);
                $this->collectReasoning($reasoning, $message);
            }
        }

        return [
            'content' => $content,
            'truncated' => $truncated,
            // A call without a name cannot be answered.
            'tool_calls' => array_values(array_filter($toolCalls, fn (array $call): bool => $call['function']['name'] !== '')),
            'reasoning' => $reasoning,
        ];
    }

    /**
     * Put tool calls together from their fragments. By the book each fragment
     * has an index and only the first has an id; gateways also leave the index
     * out, or number every call 0.
     *
     * @param  array<int, array<string, mixed>>  $calls
     * @param  array<string, mixed>  $delta
     * @param  callable(string): void|null  $onTool
     */
    private function collectCalls(array &$calls, array $delta, ?callable $onTool): void
    {
        foreach (is_array($delta['tool_calls'] ?? null) ? $delta['tool_calls'] : [] as $part) {
            if (! is_array($part)) {
                continue;
            }

            $id = is_string($part['id'] ?? null) ? $part['id'] : '';
            $function = is_array($part['function'] ?? null) ? $part['function'] : [];
            $name = is_string($function['name'] ?? null) ? $function['name'] : '';
            $last = array_key_last($calls);

            $slot = is_int($part['index'] ?? null)
                ? $part['index']
                : ($last === null
                    || ($id !== '' && $id !== $calls[$last]['id'])
                    || ($id === '' && $name !== '' && is_array(json_decode($calls[$last]['function']['arguments'], true)))
                        ? ($last ?? -1) + 1 : $last);

            if (isset($calls[$slot]) && $id !== '' && ($calls[$slot]['given_id'] ?? '') !== '' && $id !== $calls[$slot]['given_id']) {
                $same = array_filter($calls, fn (array $call): bool => ($call['given_id'] ?? '') === $id);
                $slot = array_key_first($same) ?? $last + 1;
            }

            $calls[$slot] ??= ['id' => '', 'type' => 'function', 'function' => ['name' => '', 'arguments' => '']];
            $call = &$calls[$slot];

            // Whatever else is attached is the provider's own and goes back with the call.
            $call += array_diff_key($part, ['index' => 1, 'id' => 1, 'type' => 1, 'function' => 1]);

            if ($id !== '') {
                $call['id'] = $call['given_id'] = $id;
            } elseif ($call['id'] === '') {
                $call['id'] = 'call_'.Str::random(20);
            }

            if ($name !== '' && $call['function']['name'] === '') {
                $call['function']['name'] = $name;

                if ($onTool !== null) {
                    $onTool($name);
                }
            }

            $arguments = $function['arguments'] ?? '';
            $call['function']['arguments'] .= is_string($arguments) ? $arguments : (string) json_encode($arguments);
            unset($call);
        }
    }

    /**
     * @param  array<string, mixed>  $reasoning
     * @param  array<string, mixed>  $delta
     */
    private function collectReasoning(array &$reasoning, array $delta): void
    {
        foreach (['reasoning_content', 'reasoning'] as $key) {
            if (is_string($delta[$key] ?? null) && $delta[$key] !== '') {
                $reasoning[$key] = ($reasoning[$key] ?? '').$delta[$key];
            }
        }

        if (is_array($delta['reasoning_details'] ?? null)) {
            $reasoning['reasoning_details'] = array_merge($reasoning['reasoning_details'] ?? [], array_values($delta['reasoning_details']));
        }
    }

    /**
     * Trimmed lines of a response body as they arrive, including a last line
     * that has no trailing newline. A null stands for a quiet interval: the
     * read gave up waiting, but the provider is still there.
     *
     * @return Generator<int, string|null>
     *
     * @throws RuntimeException when the connection drops, or stays silent for TIMEOUT seconds
     */
    private function lines(StreamInterface $body): Generator
    {
        $buffer = '';
        $silent = 0.0;

        do {
            $started = microtime(true);

            try {
                $chunk = $this->readAvailable($body);
            } catch (RuntimeException $e) {
                $waited = microtime(true) - $started;

                // Over TLS `timed_out` stays set after the first timeout, so a
                // read that failed at once is a broken connection, not a wait.
                if (! $body->getMetadata('timed_out') || $body->getMetadata('eof') || $waited < 1.0) {
                    throw $e;
                }

                $silent += $waited;

                if ($silent >= self::TIMEOUT) {
                    throw $e;
                }

                yield null;

                continue;
            }

            if ($chunk === '') {
                // eof() asks the socket, where the flag below only remembers.
                if ($body->eof()) {
                    break;
                }

                continue;
            }

            $silent = 0.0;
            $buffer .= $chunk;

            while (($pos = strpos($buffer, "\n")) !== false) {
                yield trim(substr($buffer, 0, $pos));

                $buffer = substr($buffer, $pos + 1);
            }
        } while (! $body->getMetadata('eof'));

        if (trim($buffer) !== '') {
            yield trim($buffer);
        }
    }

    /**
     * Whatever has arrived, without waiting for more. Asking a live response
     * for a fixed number of bytes blocks until that many are there, because
     * PHP fills the request through its chunked-encoding filter; the answer
     * would reach the page in bursts and a stop would wait for the next one.
     */
    private function readAvailable(StreamInterface $body): string
    {
        // A body that is already complete (a buffered response) cannot block.
        if ($body->isSeekable()) {
            return $body->read(8192);
        }

        $chunk = $body->read(1);
        $waiting = (int) $body->getMetadata('unread_bytes');

        return $chunk !== '' && $waiting > 0 ? $chunk.$body->read($waiting) : $chunk;
    }

    /**
     * Drop the connection to the provider. Merely closing the stream waits for
     * the rest of the answer, which is exactly what a stop is meant to avoid.
     */
    private function hangUp(StreamInterface $body): void
    {
        $socket = $body->detach();

        if (is_resource($socket)) {
            @stream_socket_shutdown($socket, STREAM_SHUT_RDWR);
            @fclose($socket);
        }
    }

    /** Call the idle callback, at most once every IDLE_EVERY seconds. */
    private function idle(): void
    {
        if ($this->onIdle === null) {
            return;
        }

        $now = microtime(true);

        if ($now - $this->lastIdle < self::IDLE_EVERY) {
            return;
        }

        $this->lastIdle = $now;
        ($this->onIdle)();
    }

    /**
     * @param  array<int, mixed>  $words
     * @return list<string>
     */
    private function linesFromWords(array $words, int $offsetSeconds): array
    {
        $lines = [];
        $line = [];
        $lineStart = null;

        foreach ($words as $word) {
            if (! is_array($word) || ! isset($word['start'])) {
                continue;
            }

            $start = (float) $word['start'];
            $text = trim((string) ($word['word'] ?? $word['text'] ?? ''));

            if ($lineStart === null || $start - $lineStart >= self::TRANSCRIPT_LINE_SECONDS) {
                if ($line !== []) {
                    $lines[] = $this->timestamp($lineStart + $offsetSeconds).' '.implode(' ', $line);
                }

                $line = [];
                $lineStart = $start;
            }

            $line[] = $text;
        }

        if ($line !== []) {
            $lines[] = $this->timestamp($lineStart + $offsetSeconds).' '.implode(' ', $line);
        }

        return $lines;
    }

    private function timestamp(float $seconds): string
    {
        $whole = (int) $seconds;

        return sprintf('[%02d:%02d]', intdiv($whole, 60), $whole % 60);
    }

    private function imageViaImagesEndpoint(string $model, string $prompt, ?string $aspectRatio = null): string
    {
        $payload = [
            'model' => $model,
            'prompt' => $prompt,
            'n' => 1,
            'quality' => 'auto',
            'output_format' => 'png',
        ];

        // Some gateways only accept 1:1 and answer 400 to any canvas control.
        if ($aspectRatio !== null && $aspectRatio !== '') {
            $payload['aspect_ratio'] = $aspectRatio;
        }

        return $this->imageFromRows($this->decode($this->send(fn () => $this->request()
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->post('/images/generations', $payload))));
    }

    /**
     * Gateways disagree here too: OpenAI takes a multipart file, xAI a JSON data
     * URL. The file goes first, and a refusal of that format gets the other one.
     */
    private function imageViaEdits(string $model, string $prompt, string $image, ?string $aspectRatio): string
    {
        $fields = ['model' => $model, 'prompt' => $prompt];

        if ($aspectRatio !== null && $aspectRatio !== '') {
            $fields['aspect_ratio'] = $aspectRatio;
        }

        $mime = $this->imageMime($image);

        try {
            return $this->imageFromRows($this->decode($this->send(fn () => $this->connection()
                ->attach('image', $image, 'image.'.substr($mime, 6), ['Content-Type' => $mime])
                ->post('/images/edits', $fields))));
        } catch (AiException $e) {
            if (! in_array($e->getCode(), self::FORMAT_REFUSED, true) || str_contains($e->getMessage(), 'unsupported_image_controls')) {
                throw $e;
            }
        }

        return $this->imageFromRows($this->decode($this->send(fn () => $this->request()
            ->post('/images/edits', $fields + ['image' => ['url' => $this->dataUrl($image)]]))));
    }

    /** Not from the file name: providers return JPEG or WebP under a .png path too. */
    private function imageMime(string $image): string
    {
        $mime = @getimagesizefromstring($image)['mime'] ?? null;

        return is_string($mime) ? $mime : 'image/png';
    }

    private function dataUrl(string $image): string
    {
        return 'data:'.$this->imageMime($image).';base64,'.base64_encode($image);
    }

    /** @param  array<string, mixed>  $json */
    private function imageFromRows(array $json): string
    {
        $row = $json['data'][0] ?? null;

        if (! is_array($row)) {
            throw new AiException('Penyedia tidak mengembalikan gambar.');
        }

        if (isset($row['b64_json']) && is_string($row['b64_json'])) {
            return $this->decodeBase64($row['b64_json']);
        }

        if (isset($row['url']) && is_string($row['url'])) {
            return $this->fetchImage($row['url']);
        }

        throw new AiException('Penyedia tidak mengembalikan gambar.');
    }

    private function imageViaChat(string $model, string $prompt, ?string $image = null): string
    {
        $content = $image === null ? $prompt : [
            ['type' => 'text', 'text' => $prompt],
            ['type' => 'image_url', 'image_url' => ['url' => $this->dataUrl($image)]],
        ];

        $json = $this->decode($this->send(fn () => $this->request()->post('/chat/completions', [
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => $content]],
            'modalities' => ['image', 'text'],
        ])));

        $images = $json['choices'][0]['message']['images'] ?? null;

        if (! is_array($images) || $images === []) {
            throw new AiException('Penyedia tidak mengembalikan gambar.');
        }

        $first = $images[0];
        $url = $first['image_url']['url'] ?? $first['image_url'] ?? $first['url'] ?? null;

        if (! is_string($url) || $url === '') {
            throw new AiException('Penyedia tidak mengembalikan gambar.');
        }

        return $this->fetchImage($url);
    }

    private function fetchImage(string $url): string
    {
        if (str_starts_with($url, 'data:')) {
            $comma = strpos($url, ',');

            return $comma === false ? '' : $this->decodeBase64(substr($url, $comma + 1));
        }

        $response = $this->send(fn () => Http::timeout(self::TIMEOUT)->get($url));

        if (! $response->successful()) {
            throw new AiException('Gagal mengunduh gambar dari penyedia ('.$response->status().').');
        }

        return $response->body();
    }

    private function decodeBase64(string $value): string
    {
        $decoded = base64_decode(preg_replace('/\s+/', '', $value) ?? '', true);

        return $decoded === false ? '' : $decoded;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function messageContent(array $json): string
    {
        $content = $json['choices'][0]['message']['content'] ?? '';

        return is_array($content) ? $this->flattenParts($content) : (string) $content;
    }

    /**
     * The provider's own error text, in either of the shapes gateways use.
     *
     * @param  array<string, mixed>  $json
     */
    private function errorDetail(array $json): ?string
    {
        $error = $json['error'] ?? null;
        $detail = is_array($error) ? ($error['message'] ?? null) : $error;

        return is_string($detail) && $detail !== '' ? $detail : null;
    }

    /**
     * @param  array<int, mixed>  $parts
     */
    private function flattenParts(array $parts): string
    {
        $text = '';

        foreach ($parts as $part) {
            if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            }
        }

        return $text;
    }

    private function simplifyRatio(int $width, int $height): string
    {
        $a = $width;
        $b = $height;

        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return (int) ($width / $a).':'.(int) ($height / $a);
    }

    /**
     * Timeouts and refused connections are thrown, not returned as a response,
     * so they have to become an AiException here for callers to show them.
     *
     * @param  callable(): Response  $call
     */
    private function send(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new AiException(self::UNREACHABLE);
        }
    }

    private function request(): PendingRequest
    {
        return $this->connection()->asJson();
    }

    /** Without a body format: a JSON Content-Type would break multipart uploads. */
    private function connection(): PendingRequest
    {
        $key = self::apiKey();

        if ($key === null || trim($key) === '') {
            throw new AiException('API key belum diatur di admin.');
        }

        $request = Http::baseUrl(self::baseUrl())
            ->withToken(trim($key))
            ->acceptJson()
            ->timeout(self::TIMEOUT)
            ->connectTimeout(self::CONNECT_TIMEOUT);

        // cURL reports progress about once a second, also while it only waits.
        return $this->onIdle === null
            ? $request
            : $request->withOptions(['progress' => fn () => $this->idle()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        if (! $response->successful()) {
            throw $this->failure($response);
        }

        $json = json_decode($response->body(), true);

        if (! is_array($json)) {
            throw new AiException('Penyedia mengembalikan respons yang tidak dikenali ('.$response->status().'). Periksa base URL.');
        }

        return $json;
    }

    /**
     * Build a readable error that names the status and the provider's own
     * message when it sent one — never the request headers.
     */
    private function failure(Response $response): AiException
    {
        $status = $response->status();
        $json = json_decode($response->body(), true);
        $detail = is_array($json) ? ($this->errorDetail($json) ?? $json['message'] ?? null) : null;

        $message = 'Penyedia AI menolak permintaan (HTTP '.$status.').';

        if (is_string($detail) && $detail !== '') {
            $message .= ' '.$detail;
        } elseif ($status === 401 || $status === 403) {
            $message .= ' Periksa API key di admin.';
        } elseif ($status === 404) {
            $message .= ' Periksa base URL dan nama model.';
        }

        return new AiException($message, $status);
    }
}
