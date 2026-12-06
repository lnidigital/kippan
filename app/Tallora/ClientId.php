<?php

namespace App\Tallora;

/**
 * Ids for records created on the web, in the app's own format
 * (`txn-hotm4f1qbv-001`): a prefix, the time in microseconds in base 36, and
 * a counter. The app treats ids as opaque strings, so this only has to be
 * unique per user and readable in a backup file.
 */
final class ClientId
{
    private static int $counter = 0;

    public static function next(string $prefix): string
    {
        self::$counter = (self::$counter + 1) % 1000;
        $micros = (int) floor(microtime(true) * 1_000_000);

        return sprintf('%s-%s-%03d', $prefix, base_convert((string) $micros, 10, 36), self::$counter);
    }
}
