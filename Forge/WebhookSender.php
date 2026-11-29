<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Forge;

/**
 * Delivers webhooks: a JSON body POSTed to the member's address, signed with
 * the hook's secret (`X-AstrX-Signature: sha256=<HMAC-SHA256 of the body>`,
 * as GitHub and Gitea sign theirs), naming the event in `X-AstrX-Event`.
 *
 * An address can't point the server at itself or its network:
 * * only http(s), at most 512 bytes, no credentials in it;
 * * never `localhost`, `*.local`, or a private, loopback or link-local IP;
 * * without a proxy, the name is resolved first, every address it has must
 *   be public, and the connection goes to the address that was checked
 *   (CURLOPT_RESOLVE), so the name can't change in between;
 * * through a proxy (Tor's SOCKS port), the proxy resolves the name; `.onion`
 *   addresses work only that way;
 * * no redirects, a 5-second timeout, the reply is not read past 4 KiB.
 *
 * Needs PHP's curl extension; without it nothing is sent.
 */
class WebhookSender
{
    /** The longest a delivery may take. */
    private const int TIMEOUT = 5;

    /**
     * Why an address is refused ('' = accepted): 'scheme', 'length', 'host',
     * 'private', 'onion' (a .onion needs the proxy), 'resolve'.
     */
    public static function check(string $url, string $proxy): string
    {
        if (strlen($url) > 512 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return 'length';
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return 'scheme';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'host';
        }
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if ($host === '') {
            return 'host';
        }
        if (self::privateName($host)) {
            return 'private';
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::publicIp($host) ? '' : 'private';
        }
        if (str_ends_with($host, '.onion')) {
            return $proxy === '' ? 'onion' : '';
        }
        if ($proxy !== '') {
            return '';
        }
        return self::resolvePublic($host) === null ? 'resolve' : '';
    }

    /** `sha256=` and the HMAC of $body under $secret. */
    public static function signature(string $secret, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    /**
     * POST $body. Answers the HTTP status (0: not sent or no answer) and an
     * error message ('' when it was delivered with a 2xx).
     *
     * @return array{status:int, error:string}
     */
    public function send(string $url, string $secret, string $event, string $body, string $proxy): array
    {
        $why = self::check($url, $proxy);
        if ($why !== '') {
            return ['status' => 0, 'error' => 'refused address: ' . $why];
        }
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'error' => 'the curl extension is missing'];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'error' => 'curl failed'];
        }
        $headers = [
            'Content-Type: application/json',
            'User-Agent: AstrX-Hookshot',
            'X-AstrX-Event: ' . $event,
            'X-AstrX-Signature: ' . self::signature($secret, $body),
        ];
        $options = [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_BUFFERSIZE     => 4096,
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
        }
        if ($proxy !== '') {
            $options[CURLOPT_PROXY] = $proxy;
        } else {
            // Connect to the address that was checked, not whatever the name
            // resolves to a moment later.
            $parts = parse_url($url);
            $host  = is_array($parts) ? trim($parts['host'] ?? '', '[]') : '';
            if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP) === false) {
                $ip   = self::resolvePublic(strtolower($host));
                $port = is_array($parts) && isset($parts['port']) ? (int) $parts['port']
                    : (strtolower((string) ($parts['scheme'] ?? '')) === 'https' ? 443 : 80);
                if ($ip === null) {
                    return ['status' => 0, 'error' => 'refused address: resolve'];
                }
                $pinned = str_contains($ip, ':') ? "[{$ip}]" : $ip;
                $options[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$pinned}"];
            }
        }
        curl_setopt_array($ch, $options);
        $reply  = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = $reply === false ? curl_error($ch) : '';
        curl_close($ch);
        if ($error === '' && ($status < 200 || $status > 299)) {
            $error = 'HTTP ' . $status;
        }
        return ['status' => $status, 'error' => $error];
    }

    private static function privateName(string $host): bool
    {
        return $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal') || !str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    private static function publicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** One public address of $host, when every address it has is public. */
    private static function resolvePublic(string $host): ?string
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $ips = [];
        foreach (is_array($records) ? $records : [] as $r) {
            if (is_string($r['ip'] ?? null)) {
                $ips[] = $r['ip'];
            } elseif (is_string($r['ipv6'] ?? null)) {
                $ips[] = $r['ipv6'];
            }
        }
        if ($ips === []) {
            return null;
        }
        foreach ($ips as $ip) {
            if (!self::publicIp($ip)) {
                return null;
            }
        }
        return $ips[0];
    }
}
