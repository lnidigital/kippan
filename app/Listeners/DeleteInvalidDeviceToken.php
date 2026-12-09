<?php

namespace App\Listeners;

use App\Models\DeviceToken;
use Illuminate\Notifications\Events\NotificationFailed;
use Kreait\Firebase\Messaging\SendReport;
use NotificationChannels\Fcm\FcmChannel;

/**
 * Forgets a phone Firebase no longer knows (the app was removed, or its
 * token changed), so pushes stop going to it.
 */
class DeleteInvalidDeviceToken
{
    public function handle(NotificationFailed $event): void
    {
        $report = $event->data['report'] ?? null;

        if (! is_a($event->channel, FcmChannel::class, true) || ! $report instanceof SendReport) {
            return;
        }

        if ($report->messageWasSentToUnknownToken() || $report->messageTargetWasInvalid()) {
            DeviceToken::query()->where('device_token', $report->target()->value())->delete();
        }
    }
}
