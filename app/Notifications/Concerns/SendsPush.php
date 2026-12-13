<?php

namespace App\Notifications\Concerns;

use App\Models\User;
use App\Notifications\Channels\PushChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

/**
 * Also pushes the notification to the person's phones, when they have the
 * app signed in on one and Firebase is set up. Turning pushes off is done
 * in the phone's own settings.
 */
trait SendsPush
{
    /**
     * What the app needs to open the right screen when the push is tapped.
     *
     * @return array<string, string|int>
     */
    abstract protected function pushData(): array;

    /**
     * @return array{string, string} Title and body.
     */
    abstract protected function pushText(): array;

    /**
     * @return list<string>
     */
    protected function pushChannels(object $notifiable): array
    {
        return $notifiable instanceof User && PushChannel::configured() && $notifiable->deviceTokens()->exists()
            ? [PushChannel::class]
            : [];
    }

    /** Who the push is from, so it can carry their profile photo. */
    protected function pushAuthor(): ?User
    {
        return null;
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        [$title, $body] = $this->pushText();
        // Firebase fetches the picture itself, without signing in: a link signed for a week.
        $author = $this->pushAuthor();
        $image = $author?->signedAvatarUrl();
        $data = $this->pushData();
        if ($author !== null) {
            // The iPhone's notification service shows the sender's face in
            // place of the app icon (a "communication notification").
            $data += ['sender_id' => $author->id, 'sender_name' => $author->name, 'sender_avatar' => $image ?? ''];
        }

        $message = (new FcmMessage(notification: new FcmNotification(title: $title, body: $body, image: $image)))
            ->data(array_map('strval', $data));

        if ($author !== null) {
            // Android shows it on its own; iPhones need the app's notification
            // service extension to download it.
            $message->custom([
                'apns' => ['payload' => ['aps' => ['mutable-content' => 1]], 'fcm_options' => array_filter(['image' => $image])],
            ]);
        }

        return $message;
    }
}
