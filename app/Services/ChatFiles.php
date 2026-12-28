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

            // A scanned PDF also has its pages stored as pictures.
            foreach ([$attachment['path'] ?? null, ...(array) ($attachment['pages'] ?? [])] as $path) {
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
