<?php

namespace App\Notifications;

use App\Models\CardPerkComment;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class MentionedOnPerk extends Notification
{
    public function __construct(public CardPerkComment $comment) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        // Always on the Notifications page; by email unless the person turned those off.
        return $notifiable instanceof User && $notifiable->mention_emails === false ? ['database'] : ['database', 'mail'];
    }

    /**
     * What the Notifications page shows.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $perk = $this->comment->cardPerk;

        return [
            'kind' => 'perk-mention',
            'author' => $this->comment->user->name ?? __('Someone'),
            'title' => $perk->name,
            'body' => Str::limit($this->comment->body, 300),
            'organization' => $perk->organization->name,
            'url' => route('perks.show', [$perk->organization_id, $perk->id]),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $perk = $this->comment->cardPerk;
        $author = $this->comment->user->name ?? __('Someone');

        return (new MailMessage)
            ->subject(__(':name mentioned you on :perk', ['name' => $author, 'perk' => Str::limit($perk->name, 40)]))
            ->line(__(':name mentioned you on the card perk :perk, in :organization:', [
                'name' => $author, 'perk' => $perk->name, 'organization' => $perk->organization->name,
            ]))
            ->line('“'.Str::limit($this->comment->body, 500).'”')
            ->action(__('Open the perk'), route('perks.show', [$perk->organization_id, $perk->id]))
            ->line(__('You get these emails when someone mentions you. Turn them off under Me → Organizations.'));
    }
}
