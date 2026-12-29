<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use Illuminate\Support\Facades\Storage;

/**
 * Attachment and generated-image files live on the private `local` disk, so
 * nothing is reachable without the PIN. Deleting a conversation or a user has
 * to take the bytes with it.
 */
final class ChatFiles
{
    public static function deleteForMessage(ChatMessage $message): void
    {
        $disk = Storage::disk('local');

        if (is_string($message->image_path) && $message->image_path !== '') {
            $disk->delete($message->image_path);
        }

        foreach ((array) $message->attachments as $attachment) {
            if (! is_array($attachment)) {
                continue;
            }

            // Pages and pictures inside a document are stored next to it, also
            // those of an old PDF that is only half prepared.
            foreach ([$attachment['path'] ?? null, ...(array) ($attachment['pages'] ?? []), ...(array) ($attachment['preparing']['pages'] ?? [])] as $path) {
                if (is_string($path) && $path !== '') {
                    $disk->delete($path);
                }
            }
        }
    }

    public static function deleteForConversation(ChatConversation $conversation): void
    {
        foreach ($conversation->messages()->get() as $message) {
            self::deleteForMessage($message);
        }
    }
}
