<?php

namespace App\Actions\Tallora;

use App\Models\CardPerk;
use App\Models\CardPerkComment;
use App\Models\User;
use App\Notifications\MentionedOnPerk;
use App\Tallora\Mentions;
use Illuminate\Validation\ValidationException;
use Throwable;

class PostPerkComment
{
    /**
     * @return array{0: CardPerkComment, 1: list<string>} The comment, and who was emailed.
     */
    public function handle(User $author, CardPerk $perk, string $body): array
    {
        $body = trim($body);

        if ($body === '' || mb_strlen($body) > PostComment::MAX_LENGTH) {
            throw ValidationException::withMessages(['body' => __('Write a comment of up to :max characters.', ['max' => PostComment::MAX_LENGTH])]);
        }

        /** @var CardPerkComment $comment */
        $comment = $perk->comments()->create(['user_id' => $author->id, 'body' => $body]);
        $emailed = [];

        foreach (Mentions::in($body, PostComment::others($author)) as $person) {
            try {
                $person->notify(new MentionedOnPerk($comment));

                if ($person->mention_emails !== false) {
                    $emailed[] = $person->name;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return [$comment, $emailed];
    }
}
