<?php

namespace App\Services;

use App\Models\Contact;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Finds an email the way a person does by hand: open the company's website, look at the
 * home page and its contact / about / team pages, and read the addresses published there.
 *
 * Only public web addresses are fetched, never the server's own network (no SSRF).
 */
class CompanyWebsiteEmailFinder
{
    private const MAX_PAGES = 6;

    /** Link texts or paths that usually lead to contact details. */
    private const CONTACT_LINK = '/contact|about|team|reach|enquir|inquir|impressum|imprint|connect/i';

    private const COMMON_PATHS = ['/contact', '/contact-us', '/about', '/about-us'];

    /** General business inboxes, best first. */
    private const INBOXES = ['contact', 'info', 'hello', 'sales', 'business', 'enquiry', 'enquiries', 'inquiry', 'office', 'mail', 'admin'];

    /** Never used for outreach. */
    private const BLOCKED = '/^(no-?reply|do-?not-?reply|careers?|jobs?|hr|recruit\w*|privacy|legal|abuse|postmaster|webmaster|support|help|billing|press|media|dpo|gdpr|unsubscribe)$/i';

    private const FREE_MAIL = ['gmail.com', 'yahoo.com', 'yahoo.co.in', 'outlook.com', 'hotmail.com', 'live.com', 'rediffmail.com', 'icloud.com', 'zoho.com', 'protonmail.com'];

    /**
     * @return array{email: string, source_url: string, type: 'person'|'company'}|null
     */
    public function find(Contact $contact, string $website): ?array
    {
        $start = $this->normalizeUrl($website);
        $home = $start ? $this->fetch($start) : null;

        if (! $home) {
            return null;
        }

        [$homeUrl, $html] = $home;
        $host = $this->bareHost($homeUrl);
        $found = []; // email => first page it was seen on
        $visited = [$this->key($start) => true, $this->key($homeUrl) => true];

        // Contact-like links from the home page first, then the usual paths.
        $queue = [...$this->contactLinks($html, $homeUrl), ...array_map(fn ($path) => $this->origin($homeUrl).$path, self::COMMON_PATHS)];
        $page = $home;

        while ($page) {
            [$url, $body] = $page;

            foreach ($this->emailsIn($body) as $email) {
                $found[$email] ??= $url;
            }

            // The person's own address beats any general inbox: stop looking.
            if ($email = $this->personMatch($contact, array_keys($found))) {
                return ['email' => $email, 'source_url' => $found[$email], 'type' => 'person'];
            }

            $page = null;

            while (! $page && $queue && count($visited) <= self::MAX_PAGES) {
                $next = array_shift($queue);

                if (! isset($visited[$this->key($next)])) {
                    $visited[$this->key($next)] = true;
                    $page = $this->fetch($next);
                }
            }
        }

        $email = $this->bestInbox(array_keys($found), $host);

        return $email ? ['email' => $email, 'source_url' => $found[$email], 'type' => 'company'] : null;
    }

    /**
     * @return list<string> valid, lower-case addresses found in the page
     */
    public function emailsIn(string $html): array
    {
        $html = substr($html, 0, 2_000_000);
        $emails = [];

        // Cloudflare "email protection" hides addresses as hex; the first byte is the XOR key.
        preg_match_all('/data-cfemail="([0-9a-f]+)"|email-protection#([0-9a-f]+)/i', $html, $hidden, PREG_SET_ORDER);
        foreach ($hidden as $match) {
            $emails[] = $this->decodeCloudflare(($match[2] ?? '') !== '' ? $match[2] : $match[1]);
        }

        $text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5);

        preg_match_all('/mailto:([^"\'?>\s]+)/i', $text, $mailto);
        foreach ($mailto[1] as $address) {
            $emails[] = rawurldecode($address);
        }

        // Written out to fool spam bots: "name [at] company [dot] com".
        $text = preg_replace(['/\s*[\[(]\s*at\s*[\])]\s*/i', '/\s*[\[(]\s*dot\s*[\])]\s*/i'], ['@', '.'], $text);
        preg_match_all('/[a-z0-9][a-z0-9._%+-]{0,63}@[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,24}/i', $text, $plain);
        array_push($emails, ...$plain[0]);

        return array_values(array_unique(array_filter(
            array_map(fn ($email) => strtolower(trim($email, " \t\n\r.")), $emails),
            fn ($email) => $this->usable($email),
        )));
    }

    private function usable(string $email): bool
    {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        [$local, $domain] = explode('@', $email, 2);

        return ! preg_match(self::BLOCKED, $local)
            // Image names such as "logo@2x.png" look like addresses.
            && ! preg_match('/\.(png|jpe?g|gif|svg|webp|ico|css|js)$/', $domain)
            && ! preg_match('/(^|\.)(example\.(com|org)|domain\.com|email\.com|yourdomain\.com|sentry\.io|wixpress\.com)$/', $domain);
    }

    private function decodeCloudflare(string $hex): string
    {
        $key = hexdec(substr($hex, 0, 2));
        $email = '';

        for ($i = 2; $i < strlen($hex); $i += 2) {
            $email .= chr(hexdec(substr($hex, $i, 2)) ^ $key);
        }

        return $email;
    }

    /**
     * An address that is clearly this person's: priya@, priya.tripathi@, ptripathi@, tripathi@ …
     *
     * @param  list<string>  $emails
     */
    private function personMatch(Contact $contact, array $emails): ?string
    {
        $first = Str::lower(Str::ascii(Str::before(trim((string) $contact->first_name), ' ')));
        $last = Str::lower(Str::ascii(Str::afterLast(trim((string) $contact->last_name), ' ')));

        if (strlen($first) < 3 && strlen($last) < 3) {
            return null;
        }

        $names = array_filter([
            strlen($first) >= 3 ? $first : null,
            strlen($last) >= 3 ? $last : null,
            $first && $last ? $first.$last : null,
            $first && $last ? $first[0].$last : null,
            $first && $last ? $first.$last[0] : null,
        ]);

        foreach ($emails as $email) {
            $local = Str::before($email, '@');
            $parts = preg_split('/[._\-+0-9]+/', $local, -1, PREG_SPLIT_NO_EMPTY);

            if (array_intersect([...$parts, preg_replace('/[^a-z]/', '', $local)], $names)) {
                return $email;
            }
        }

        return null;
    }

    /**
     * The company's general inbox on its own domain; or its only address; or, for small
     * businesses that only list a Gmail-style address, that one.
     *
     * @param  list<string>  $emails
     */
    private function bestInbox(array $emails, string $host): ?string
    {
        $onSite = array_values(array_filter($emails, fn ($email) => $this->sameSite(Str::after($email, '@'), $host)));

        foreach (self::INBOXES as $inbox) {
            foreach ($onSite as $email) {
                if (Str::before($email, '@') === $inbox) {
                    return $email;
                }
            }
        }

        if (count($onSite) === 1) {
            return $onSite[0];
        }

        if (count($emails) === 1 && in_array(Str::after($emails[0], '@'), self::FREE_MAIL, true)) {
            return $emails[0];
        }

        return null;
    }

    private function sameSite(string $domain, string $host): bool
    {
        return $domain === $host || str_ends_with($host, '.'.$domain) || str_ends_with($domain, '.'.$host);
    }

    /**
     * @return list<string> absolute links on the same site whose path or text suggests contact details
     */
    private function contactLinks(string $html, string $base): array
    {
        preg_match_all('/<a\s[^>]*href\s*=\s*["\']([^"\'#]+)["\'][^>]*>(.*?)<\/a>/is', $html, $links, PREG_SET_ORDER);
        $urls = [];

        foreach ($links as [, $href, $label]) {
            if (! preg_match(self::CONTACT_LINK, $href.' '.strip_tags($label))) {
                continue;
            }

            $url = $this->absolute(html_entity_decode($href), $base);

            if ($url && $this->bareHost($url) === $this->bareHost($base)) {
                $urls[] = $url;
            }
        }

        return array_slice(array_values(array_unique($urls)), 0, 4);
    }

    /**
     * GET a public HTML page, following up to 3 redirects (each one checked again).
     *
     * @return array{0: string, 1: string}|null [final URL, HTML]
     */
    private function fetch(string $url): ?array
    {
        for ($hop = 0; $hop <= 3; $hop++) {
            if (! $this->isPublicUrl($url)) {
                return null;
            }

            try {
                $response = Http::withoutRedirecting()
                    ->timeout(10)
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; AnixsoftConnect/1.0)', 'Accept' => 'text/html'])
                    ->get($url);
            } catch (Exception) {
                // An unreachable page should not stop the search.
                return null;
            }

            if ($response->redirect() && $response->header('Location')) {
                $url = $this->absolute($response->header('Location'), $url);

                if (! $url) {
                    return null;
                }

                continue;
            }

            $type = strtolower($response->header('Content-Type') ?: 'text/html');

            return $response->successful() && str_contains($type, 'html') ? [$url, $response->body()] : null;
        }

        return null;
    }

    private function isPublicUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])
            || isset($parts['user']) || (isset($parts['port']) && ! in_array($parts['port'], [80, 443], true))) {
            return false;
        }

        $ips = $this->resolveHost(trim($parts['host'], '[]'));

        return $ips && collect($ips)->every(
            fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
        );
    }

    /**
     * @return list<string> the host's IP addresses (empty when it doesn't resolve)
     */
    protected function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        return gethostbynamel($host) ?: [];
    }

    private function normalizeUrl(string $website): ?string
    {
        $website = trim($website);

        if (! preg_match('#^https?://#i', $website)) {
            $website = 'https://'.$website;
        }

        return filter_var($website, FILTER_VALIDATE_URL) ? Str::before($website, '#') : null;
    }

    private function absolute(string $href, string $base): ?string
    {
        $href = trim($href);

        if (preg_match('#^(mailto|tel|javascript|data):#i', $href)) {
            return null;
        }

        if (preg_match('#^https?://#i', $href)) {
            return Str::before($href, '#');
        }

        if (str_starts_with($href, '//')) {
            return parse_url($base, PHP_URL_SCHEME).':'.Str::before($href, '#');
        }

        $path = str_starts_with($href, '/')
            ? $href
            : rtrim(Str::beforeLast(parse_url($base, PHP_URL_PATH) ?: '/', '/'), '/').'/'.$href;

        return $this->origin($base).Str::before($path, '#');
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);

        return strtolower($parts['scheme']).'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private function bareHost(string $url): string
    {
        return preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    /** Same page regardless of a trailing slash or "www.". */
    private function key(string $url): string
    {
        return $this->bareHost($url).rtrim((string) parse_url($url, PHP_URL_PATH), '/');
    }
}
