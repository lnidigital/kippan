<?php

namespace App\Notifications\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use NotificationChannels\Fcm\FcmChannel;
use Throwable;

/**
 * Push to the app through Firebase Cloud Messaging. Sent while the comment
 * is being posted, so a Firebase problem is reported, not thrown: the
 * comment is still saved. Tokens Firebase rejects are removed by
 * DeleteInvalidDeviceToken.
 */
class PushChannel extends FcmChannel
{
    /**
     * @return Collection<array-key, mixed>|null
     */
    public function send(mixed $notifiable, Notification $notification): ?Collection
    {
        try {
            return parent::send($notifiable, $notification);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Whether pushes can be sent at all: Firebase credentials are set. */
    public static function configured(): bool
    {
        return filled(config('firebase.projects.'.config('firebase.default').'.credentials'));
    }
}
