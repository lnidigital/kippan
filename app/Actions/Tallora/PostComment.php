<?php

namespace App\Actions\Tallora;

use App\Models\Transaction;
use App\Models\TransactionComment;
use App\Models\User;
use App\Notifications\MentionedInComment;
use App\Tallora\Mentions;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Posts a comment on an entry, from the web or the app. People @mentioned
 * get an email (unless they turned those off) and the entry is flagged as
 * needing a look; a reply from someone other than the asker answers it.
 */
class PostComment
{
    public const MAX_LENGTH = 2000;

    /**
     * @return array{0: TransactionComment, 1: list<string>} The comment, and who was emailed.
     */
    public function handle(User $author, Transaction $transaction, string $body): array
    {
        $body = trim($body);

        if ($body === '' || mb_strlen($body) > self::MAX_LENGTH) {
            throw ValidationException::withMessages(['body' => __('Write a comment of up to :max characters.', ['max' => self::MAX_LENGTH])]);
        }

        $comment = $transaction->comments()->create(['user_id' => $author->id, 'body' => $body]);
        $mentioned = Mentions::in($body, self::others($author));

        if ($mentioned->isNotEmpty()) {
            $transaction->flagForLook($author);
        } elseif ($transaction->needs_look_by !== null && $transaction->needs_look_by !== $author->id) {
            $transaction->flagForLook(null);
        }

        $emailed = [];

        foreach ($mentioned as $person) {
            try {
                $person->notify(new MentionedInComment($comment));

                if ($person->mention_emails !== false) {
                    $emailed[] = $person->name;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        // Whoever added it hears about every comment, mentioned or not.
        $creator = $transaction->creator;
        if ($creator !== null && $creator->id !== $author->id && ! $mentioned->contains('id', $creator->id)
            && $creator->belongsToOrganization($transaction->organization)) {
            try {
                $creator->notify(new MentionedInComment($comment, mentioned: false));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return [$comment, $emailed];
    }

    /**
     * The other people in the author's working organization: who can be mentioned.
     *
     * @return Collection<int, User>
     */
    public static function others(User $user): Collection
    {
        return $user->organization()->users()->whereKeyNot($user->id)->orderBy('name')->get();
    }
}
