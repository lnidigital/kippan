<?php

namespace App\Actions\Tallora;

use App\Models\BillRuleComment;
use App\Models\CardPerkComment;
use App\Models\TransactionComment;
use App\Models\User;
use App\Notifications\MentionedInComment;
use App\Notifications\MentionedOnBill;
use App\Notifications\MentionedOnPerk;
use App\Tallora\Mentions;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Changes the text of your own comment, on an entry, a recurring payment or a
 * card perk. Anyone newly mentioned is told, as if the comment were new;
 * people already mentioned are not told again.
 */
class EditComment
{
    public function handle(User $editor, TransactionComment|BillRuleComment|CardPerkComment $comment, string $body): void
    {
        if ($comment->user_id !== $editor->id) {
            throw ValidationException::withMessages(['body' => __('You can only edit your own comments.')]);
        }

        $body = trim($body);

        if ($body === '' || mb_strlen($body) > PostComment::MAX_LENGTH) {
            throw ValidationException::withMessages(['body' => __('Write a comment of up to :max characters.', ['max' => PostComment::MAX_LENGTH])]);
        }

        if ($body === $comment->body) {
            return;
        }

        $others = PostComment::others($editor);
        $before = Mentions::in($comment->body, $others)->pluck('id');
        $comment->update(['body' => $body]);
        $added = Mentions::in($body, $others)->reject(fn (User $person) => $before->contains($person->id));

        if ($added->isNotEmpty() && $comment instanceof TransactionComment) {
            $comment->transaction->flagForLook($editor);
        }

        foreach ($added as $person) {
            try {
                $person->notify(match (true) {
                    $comment instanceof TransactionComment => new MentionedInComment($comment),
                    $comment instanceof BillRuleComment => new MentionedOnBill($comment),
                    default => new MentionedOnPerk($comment),
                });
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
