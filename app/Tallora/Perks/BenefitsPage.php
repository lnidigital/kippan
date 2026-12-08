<?php

namespace App\Tallora\Perks;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Fetches a card's public benefits page and turns it into plain text.
 *
 * The server is not the user: a page behind the bank's sign-in comes back
 * as a sign-in form, and many bank sites refuse automated visitors or
 * build the page with scripts. Each of those says so, so the user can
 * paste the text instead.
 *
 * 🔴 The address is typed by the user and fetched by the server, so it
 * may only reach public addresses: every hop is resolved and checked, and
 * the connection is pinned to the checked address.
 */
class BenefitsPage
{
    private const MAX_BYTES = 12_000_000;

    private const MAX_REDIRECTS = 3;

    public function text(string $url): string
    {
        $html = $this->fetch($url);
        $text = self::toText($html);

        if (self::looksLikeSignIn($html, $text)) {
            throw new PerksReadFailed(__('That page asks you to sign in, and Kippan cannot sign in to your bank. Open it in your browser, select all the text, and paste it below instead.'));
        }

        if (mb_strlen($text) < 400) {
            throw new PerksReadFailed(__('That page came back almost empty: it is probably built by scripts Kippan does not run. Open it in your browser, select all the text, and paste it below instead.'));
        }

        return $text;
    }

    protected function fetch(string $url): string
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$host, $port, $ip] = self::checkedTarget($url);

            try {
                $response = Http::withOptions([
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]],
                ])
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0 (compatible; KippanBenefitsReader/1.0)',
                        'Accept' => 'text/html,application/xhtml+xml',
                    ])
                    ->timeout(15)
                    ->get($url);
            } catch (ConnectionException) {
                throw new PerksReadFailed(__('Kippan could not reach that page. Check the link, or paste the text instead.'));
            }

            if ($response->redirect()) {
                $next = (string) $response->header('Location');
                $url = self::absolute($next, $url);

                continue;
            }

            if (in_array($response->status(), [401, 403, 429], true)) {
                throw new PerksReadFailed(__('That site refused to let Kippan read the page. Open it in your browser, select all the text, and paste it below instead.'));
            }

            if (! $response->successful()) {
                throw new PerksReadFailed(__('That page could not be loaded (error :code). Check the link, or paste the text instead.', ['code' => $response->status()]));
            }

            $type = strtolower((string) $response->header('Content-Type'));

            if ($type !== '' && ! str_contains($type, 'html') && ! str_contains($type, 'text/plain')) {
                throw new PerksReadFailed(__('That link is not a web page Kippan can read. Paste the text instead.'));
            }

            $body = $response->body();

            if (strlen($body) > self::MAX_BYTES) {
                throw new PerksReadFailed(__('That page is too large to read. Paste just the benefits section instead.'));
            }

            return $body;
        }

        throw new PerksReadFailed(__('That link redirects too many times. Paste the text instead.'));
    }

    /**
     * The host, port and the one public address it will be fetched from.
     *
     * @return array{string, int, string}
     */
    public static function checkedTarget(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new PerksReadFailed(__('Enter a web address starting with https://.'));
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if (! in_array($port, [80, 443], true)) {
            throw new PerksReadFailed(__('Kippan only reads ordinary web pages (ports 80 and 443).'));
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);

        if ($ips === []) {
            throw new PerksReadFailed(__('Kippan could not find that site. Check the link, or paste the text instead.'));
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new PerksReadFailed(__('Kippan only reads public web pages.'));
            }
        }

        return [$host, $port, $ips[0]];
    }

    private static function absolute(string $location, string $base): string
    {
        if ($location === '') {
            throw new PerksReadFailed(__('That page could not be loaded. Paste the text instead.'));
        }

        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        return str_starts_with($location, '/') ? $origin.$location : $origin.'/'.$location;
    }

    public static function toText(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|noscript|svg|template)\b[^>]*>.*?</\1>#is', ' ', $html);
        $html = (string) preg_replace('#<(br|/p|/div|/li|/h[1-6]|/tr|/section)\b[^>]*>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = (string) preg_replace('/\s*\n\s*/', "\n", $text);

        return trim($text);
    }

    private static function looksLikeSignIn(string $html, string $text): bool
    {
        $hasPassword = (bool) preg_match('#<input[^>]+type=["\']?password#i', $html);
        $short = mb_strlen($text) < 3000;
        $words = (bool) preg_match('/\b(sign in|log in|login|user ?id)\b/i', $text);

        return $hasPassword || ($short && $words && mb_strlen($text) < 1500);
    }
}
