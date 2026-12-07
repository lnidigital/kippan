<?php

namespace App\Tallora;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * @mentions in comments. A person is mentioned by "@" and their full name,
 * or their first name when no one else in the organization shares it.
 */
final class Mentions
{
    /**
     * @param  Collection<int, User>  $people  Everyone who could be mentioned.
     * @return Collection<int, User>
     */
    public static function in(string $body, Collection $people): Collection
    {
        $handles = self::handles($people);

        return $people->filter(function (User $person) use ($body, $handles) {
            foreach ($handles[$person->id] ?? [] as $handle) {
                if (preg_match('/(?<![\w@])@'.preg_quote($handle, '/').'(?![\p{L}\p{N}])/iu', $body) === 1) {
                    return true;
                }
            }

            return false;
        })->values();
    }

    /**
     * The comment as HTML, escaped, with each mention picked out.
     *
     * @param  Collection<int, User>  $people
     */
    public static function highlight(string $body, Collection $people): HtmlString
    {
        $html = e($body);
        $all = collect(self::handles($people))->flatten()->unique()->sortByDesc(fn (string $h) => mb_strlen($h))->values();

        if ($all->isEmpty()) {
            return new HtmlString($html);
        }

        // One pass, longest name first, so "@Jane Kim" is not also caught as "@Jane".
        $pattern = $all->map(fn (string $h) => preg_quote(e($h), '/'))->implode('|');
        $html = (string) preg_replace(
            '/(?<![\w@&;])@(?:'.$pattern.')(?![\p{L}\p{N}])/iu',
            '<span class="font-medium text-sky-700 dark:text-sky-400" data-test="mention">$0</span>',
            $html,
        );

        return new HtmlString($html);
    }

    /**
     * Who to offer in the @ picker: full names.
     *
     * @param  Collection<int, User>  $people
     * @return list<string>
     */
    public static function names(Collection $people): array
    {
        return array_values(array_filter($people->map(fn (User $p): string => $p->name)->all()));
    }

    /**
     * @param  Collection<int, User>  $people
     * @return array<int, list<string>>
     */
    private static function handles(Collection $people): array
    {
        $firstNames = $people->countBy(fn (User $p) => Str::lower(Str::before(trim($p->name), ' ')));
        $handles = [];

        foreach ($people as $person) {
            $name = trim($person->name);
            $first = Str::before($name, ' ');
            $handles[$person->id] = array_values(array_unique(array_filter([
                $name,
                $first !== $name && $firstNames[Str::lower($first)] === 1 ? $first : null,
            ])));
        }

        return $handles;
    }
}
