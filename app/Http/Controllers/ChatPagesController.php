<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Livewire\Chat\Page;
use App\Models\ChatMessage;
use App\Services\AttachmentExtractor;
use App\Services\ChatHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Takes the pages of a PDF that was attached before pages were sent as
 * pictures. The browser draws them when the conversation is opened, because
 * most hosting cannot.
 *
 * Three steps: `start`, `pages` in small batches, `done`. Until the last one
 * the file counts as it did before, so a closed tab leaves nothing half done.
 * Not a Livewire call: those would wait for, or disturb, an answer in progress.
 */
class ChatPagesController extends Controller
{
    /** A file that keeps failing, or crashes the tab, is not offered for ever. */
    private const TRIES = 2;

    public function __invoke(Request $request, ChatMessage $message, int $index): JsonResponse
    {
        $chatUser = app('chatUser');

        abort_unless(
            $message->conversation !== null
            && $message->conversation->chat_user_id === $chatUser->getKey()
            && $message->role === 'user'
            && self::isWaiting((array) ($message->attachments[$index] ?? []), started: true),
            404,
        );

        $data = $request->validate([
            'step' => ['required', 'in:start,pages,done'],
            'run' => ['required', 'string', 'max:64'],
            'total' => ['required_if:step,done', 'integer', 'min:0', 'max:99999'],
            'numbers' => ['required_if:step,pages', 'array', 'max:8'],
            'numbers.*' => ['integer', 'min:1', 'max:99999'],
            'pages' => ['required_if:step,pages', 'array', 'size:'.count((array) $request->input('numbers'))],
            'pages.*' => ['file', 'mimes:jpg,jpeg', 'max:8192'],
            'pictured' => ['array', 'max:'.ChatHistory::PAGES],
            'pictured.*' => ['integer', 'min:1', 'max:99999'],
        ]);

        // The answer being written now would count as having seen these pages.
        if ($data['step'] === 'done' && Cache::has(Page::busyKey($message->conversation))) {
            return response()->json(['busy' => true], 423);
        }

        $disk = Storage::disk('local');
        $paths = [];

        if ($data['step'] === 'pages') {
            foreach (array_values($data['numbers']) as $i => $number) {
                $paths[(int) $number] = $data['pages'][$i]->store("chat/{$chatUser->getKey()}", 'local');
            }
        }

        $stale = [];

        $saved = $message->changeAttachment($index, function (array $attachment) use ($data, $paths, $message, &$stale): ?array {
            $work = (array) ($attachment['preparing'] ?? []);

            if ($data['step'] === 'start') {
                // Another tab, or one that was closed halfway: the newest takes over.
                $stale = (array) ($work['pages'] ?? []);

                return ['preparing' => ['run' => $data['run'], 'tries' => ($work['tries'] ?? 0) + 1, 'pages' => []]] + $attachment;
            }

            if (($work['run'] ?? null) !== $data['run']) {
                return null;
            }

            if ($data['step'] === 'pages') {
                $work['pages'] += $paths;

                return count($work['pages']) > ChatHistory::PAGES ? null : ['preparing' => $work] + $attachment;
            }

            unset($attachment['preparing']);
            $attachment['surveyed'] = true;
            ksort($work['pages']);

            if ($work['pages'] === []) {
                return $attachment;
            }

            $attachment['pages'] = array_values($work['pages']);
            $attachment['page_numbers'] = array_keys($work['pages']);
            $attachment['page_count'] = max((int) $data['total'], ...$attachment['page_numbers']);

            if (! AttachmentExtractor::isScan($attachment['text'] ?? null, $attachment['page_count'])) {
                $attachment['once'] = true;
                $attachment['pictured'] = array_map(intval(...), $data['pictured'] ?? []);
                // Seen by no answer up to here, so the next question takes them along.
                $attachment['since'] = (int) $message->conversation->messages()->max('id');
            }

            return $attachment;
        });

        $disk->delete($saved ? $stale : array_values($paths));

        return response()->json(['ok' => $saved], $saved ? 200 : 409);
    }

    /**
     * Whether nobody has looked for pictures in this PDF yet.
     *
     * @param  array<string, mixed>  $attachment
     * @param  bool  $started  count one that is being prepared right now
     */
    public static function isWaiting(array $attachment, bool $started = false): bool
    {
        return ($attachment['mime'] ?? '') === 'application/pdf'
            && ! isset($attachment['surveyed'])
            && ($attachment['pages'] ?? []) === []
            && ($started || ($attachment['preparing']['tries'] ?? 0) < self::TRIES);
    }
}
