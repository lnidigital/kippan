<?php

namespace App\Notifications;

use App\Models\BillRuleComment;
use App\Models\User;
use App\Notifications\Concerns\SendsPush;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Someone mentioned the person in a comment on a recurring payment.
 */
class MentionedOnBill extends Notification
{
    use SendsPush;

    /**
     * @param  bool  $mentioned  false when it goes to the bill's creator,
     *                           who was not mentioned: page and phone only.
     */
    public function __construct(public BillRuleComment $comment, public bool $mentioned = true) {}

    private function kind(): string
    {
        return $this->mentioned ? 'bill-mention' : 'bill-comment';
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return [
            'database',
            ...(! $this->mentioned || ($notifiable instanceof User && $notifiable->mention_emails === false) ? [] : ['mail']),
            ...$this->pushChannels($notifiable),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $rule = $this->comment->billRule;

        return [
            'kind' => $this->kind(),
            'author' => $this->comment->user->name ?? __('Someone'),
            'author_id' => $this->comment->user_id,
            'title' => $rule->name,
            'body' => Str::limit($this->comment->body, 300),
            'organization' => $rule->organization->name,
            'organization_id' => $rule->organization_id,
            'bill_id' => $rule->client_id,
            'url' => $this->url(),
        ];
    }

    /** @return array<string, string|int> */
    protected function pushData(): array
    {
        $rule = $this->comment->billRule;

        return ['kind' => $this->kind(), 'organization_id' => $rule->organization_id, 'bill_id' => $rule->client_id];
    }

    protected function pushAuthor(): ?User
    {
        return $this->comment->user;
    }

    /** @return array{string, string} */
    protected function pushText(): array
    {
        return [
            ($this->mentioned ? __(':name asked you about :bill', ['name' => $this->comment->user->name ?? __('Someone'), 'bill' => Str::limit($this->comment->billRule->name, 40)]) : __(':name commented on :bill', ['name' => $this->comment->user->name ?? __('Someone'), 'bill' => Str::limit($this->comment->billRule->name, 40)])),
            Str::limit($this->comment->body, 180),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $rule = $this->comment->billRule;
        $author = $this->comment->user->name ?? __('Someone');

        return (new MailMessage)
            ->subject(__(':name asked you about :bill', ['name' => $author, 'bill' => Str::limit($rule->name, 40)]))
            ->line(__(':name mentioned you on the recurring payment :bill, in :organization:', [
                'name' => $author, 'bill' => $rule->name, 'organization' => $rule->organization->name,
            ]))
            ->line('“'.Str::limit($this->comment->body, 500).'”')
            ->action(__('Open the recurring payment'), $this->url())
            ->line(__('You get these emails when someone mentions you. Turn them off under Me → Organizations.'));
    }

    private function url(): string
    {
        $rule = $this->comment->billRule;

        return route('bills.show', [$rule->organization_id, $rule->client_id]);
    }
}
