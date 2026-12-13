<?php

namespace App\Notifications;

use App\Models\CardPerkComment;
use App\Models\User;
use App\Notifications\Concerns\SendsPush;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class MentionedOnPerk extends Notification
{
    use SendsPush;

    /**
     * @param  bool  $mentioned  false when it goes to the perk's creator,
     *                           who was not mentioned: page and phone only.
     */
    public function __construct(public CardPerkComment $comment, public bool $mentioned = true) {}

    private function kind(): string
    {
        return $this->mentioned ? 'perk-mention' : 'perk-comment';
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        // Always on the Notifications page; by email unless the person turned those
        // off; and to their phones when the app is signed in on one.
        return [
            'database',
            ...(! $this->mentioned || ($notifiable instanceof User && $notifiable->mention_emails === false) ? [] : ['mail']),
            ...$this->pushChannels($notifiable),
        ];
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
            'kind' => $this->kind(),
            'author' => $this->comment->user->name ?? __('Someone'),
            'author_id' => $this->comment->user_id,
            'title' => $perk->name,
            'body' => Str::limit($this->comment->body, 300),
            'organization' => $perk->organization->name,
            'organization_id' => $perk->organization_id,
            'perk_id' => $perk->id,
            'url' => route('perks.show', [$perk->organization_id, $perk->id]),
        ];
    }

    /** @return array<string, string|int> */
    protected function pushData(): array
    {
        $perk = $this->comment->cardPerk;

        return ['kind' => $this->kind(), 'organization_id' => $perk->organization_id, 'perk_id' => $perk->id];
    }

    protected function pushAuthor(): ?User
    {
        return $this->comment->user;
    }

    /** @return array{string, string} */
    protected function pushText(): array
    {
        return [
            ($this->mentioned ? __(':name mentioned you on :perk', ['name' => $this->comment->user->name ?? __('Someone'), 'perk' => Str::limit($this->comment->cardPerk->name, 40)]) : __(':name commented on :perk', ['name' => $this->comment->user->name ?? __('Someone'), 'perk' => Str::limit($this->comment->cardPerk->name, 40)])),
            Str::limit($this->comment->body, 180),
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
