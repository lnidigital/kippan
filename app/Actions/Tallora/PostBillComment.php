<?php

namespace App\Actions\Tallora;

use App\Models\BillRule;
use App\Models\BillRuleComment;
use App\Models\User;
use App\Notifications\MentionedOnBill;
use App\Tallora\Mentions;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Posts a comment on a recurring payment and notifies anyone mentioned in it.
 */
class PostBillComment
{
    /**
     * @return array{0: BillRuleComment, 1: list<string>} The comment, and who was emailed.
     */
    public function handle(User $author, BillRule $rule, string $body): array
    {
        $body = trim($body);

        if ($body === '' || mb_strlen($body) > PostComment::MAX_LENGTH) {
            throw ValidationException::withMessages(['body' => __('Write a comment of up to :max characters.', ['max' => PostComment::MAX_LENGTH])]);
        }

        /** @var BillRuleComment $comment */
        $comment = $rule->comments()->create(['user_id' => $author->id, 'body' => $body]);
        $emailed = [];

        $mentioned = Mentions::in($body, PostComment::others($author));

        foreach ($mentioned as $person) {
            try {
                $person->notify(new MentionedOnBill($comment));

                if ($person->mention_emails !== false) {
                    $emailed[] = $person->name;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        // Whoever added it hears about every comment, mentioned or not.
        $creator = $rule->creator;
        if ($creator !== null && $creator->id !== $author->id && ! $mentioned->contains('id', $creator->id)
            && $creator->belongsToOrganization($rule->organization)) {
            try {
                $creator->notify(new MentionedOnBill($comment, mentioned: false));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return [$comment, $emailed];
    }
}
