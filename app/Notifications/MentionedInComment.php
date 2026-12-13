<?php

namespace App\Notifications;

use App\Models\TransactionComment;
use App\Models\User;
use App\Notifications\Concerns\SendsPush;
use App\Tallora\Format;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Someone @mentioned this person in a comment on an entry.
 */
class MentionedInComment extends Notification
{
    use SendsPush;

    /**
     * @param  bool  $mentioned  false when it goes to the entry's creator,
     *                           who was not mentioned: page and phone only.
     */
    public function __construct(public TransactionComment $comment, public bool $mentioned = true) {}

    private function kind(): string
    {
        return $this->mentioned ? 'entry-mention' : 'entry-comment';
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
        $transaction = $this->comment->transaction;
        $organization = $transaction->organization;
        $what = $transaction->note !== null && $transaction->note !== ''
            ? $transaction->note
            : ($transaction->category->name ?? __('an entry'));

        return [
            'kind' => $this->kind(),
            'author' => $this->comment->user->name ?? __('Someone'),
            'author_id' => $this->comment->user_id,
            'title' => $what.' · '.Format::money(abs($transaction->amount_cents), $organization->currency_symbol).' · '.$transaction->date->format('j M'),
            'body' => Str::limit($this->comment->body, 300),
            'organization' => $organization->name,
            'organization_id' => $organization->id,
            'entry_id' => $transaction->client_id,
            'url' => route('entries.show', [$organization->id, $transaction->client_id]),
        ];
    }

    /** @return array<string, string|int> */
    protected function pushData(): array
    {
        $transaction = $this->comment->transaction;

        return ['kind' => $this->kind(), 'organization_id' => $transaction->organization_id, 'entry_id' => $transaction->client_id];
    }

    protected function pushAuthor(): ?User
    {
        return $this->comment->user;
    }

    /** @return array{string, string} */
    protected function pushText(): array
    {
        $transaction = $this->comment->transaction;
        $what = $transaction->note !== null && $transaction->note !== ''
            ? $transaction->note
            : ($transaction->category->name ?? __('an entry'));

        return [
            ($this->mentioned ? __(':name asked you about :what', ['name' => $this->comment->user->name ?? __('Someone'), 'what' => Str::limit($what, 40)]) : __(':name commented on :what', ['name' => $this->comment->user->name ?? __('Someone'), 'what' => Str::limit($what, 40)])),
            Str::limit($this->comment->body, 180),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $transaction = $this->comment->transaction;
        $organization = $transaction->organization;
        $author = $this->comment->user->name ?? __('Someone');
        $what = $transaction->note !== null && $transaction->note !== ''
            ? $transaction->note
            : ($transaction->category->name ?? __('an entry'));
        $amount = Format::money(abs($transaction->amount_cents), $organization->currency_symbol);
        $date = $transaction->date->format('j M');

        return (new MailMessage)
            ->subject(__(':name asked you about :what', ['name' => $author, 'what' => Str::limit($what, 40)]))
            ->line(__(':name mentioned you on :what, :amount on :date, in :organization:', [
                'name' => $author, 'what' => $what, 'amount' => $amount, 'date' => $date, 'organization' => $organization->name,
            ]))
            ->line('“'.Str::limit($this->comment->body, 500).'”')
            ->action(__('Open the entry'), route('entries.show', [$organization->id, $transaction->client_id]))
            ->line(__('You get these emails when someone mentions you. Turn them off under Me → Organizations.'));
    }
}
