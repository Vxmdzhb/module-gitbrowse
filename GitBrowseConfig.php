<?php
declare(strict_types=1);

namespace AstrX\GitBrowse;

use AstrX\Config\InjectConfig;

/**
 * Where the git server is and how to reach it. Set from GitBrowse.config.php,
 * which the admin page Git server writes.
 *
 *   api_url        the gitweb server the site reads repositories from (its
 *                  JSON API); an address the SITE can reach, e.g.
 *                  http://gitweb:8801 inside Docker
 *   public_url     the same server as VISITORS reach it, for `git clone` and
 *                  the "open in gitweb" link; '' hides both
 *   auth_user,     the account, when gitweb runs with --auth
 *   auth_password
 *   timeout_seconds  per request, 1–10
 *
 * The forge (members' own repositories; gitweb must run with the same
 * secret in --forge-secret-file):
 *
 *   forge_enabled      members can create repositories and push
 *   forge_secret       shared with gitweb (16+ characters): it signs the
 *                      site's calls to gitweb's admin API and gitweb's calls
 *                      to git-auth and git-hook
 *   forge_min_trust    the trust level a member needs to create one (0–3)
 *   forge_max_repos    repositories one member may own
 *   forge_mirrors      members may create pull mirrors (gitweb fetches them)
 *   webhooks_enabled   repositories may have webhooks
 *   webhook_proxy      the proxy webhooks go through, e.g.
 *                      socks5h://127.0.0.1:9050 ('' = direct)
 */
final class GitBrowseConfig
{
    public const string DEFAULT_API_URL = 'http://127.0.0.1:8801';
    public const int DEFAULT_TIMEOUT = 3;

    private string $apiUrl = self::DEFAULT_API_URL;
    private string $publicUrl = '';
    private string $authUser = '';
    private string $authPassword = '';
    private int $timeout = self::DEFAULT_TIMEOUT;
    private bool $forgeEnabled = false;
    private string $forgeSecret = '';
    private int $forgeMinTrust = 1;
    private int $forgeMaxRepos = 10;
    private bool $forgeMirrors = true;
    private bool $webhooksEnabled = true;
    private string $webhookProxy = '';

    #[InjectConfig('api_url')]
    public function setApiUrl(string $v): void { $this->apiUrl = self::httpUrl($v) ?? self::DEFAULT_API_URL; }

    #[InjectConfig('public_url')]
    public function setPublicUrl(string $v): void { $this->publicUrl = self::httpUrl($v) ?? ''; }

    #[InjectConfig('auth_user')]
    public function setAuthUser(string $v): void { $this->authUser = trim($v); }

    #[InjectConfig('auth_password')]
    public function setAuthPassword(string $v): void { $this->authPassword = $v; }

    #[InjectConfig('timeout_seconds')]
    public function setTimeoutSeconds(int $v): void { $this->timeout = max(1, min(10, $v)); }

    #[InjectConfig('forge_enabled')]
    public function setForgeEnabled(bool $v): void { $this->forgeEnabled = $v; }

    #[InjectConfig('forge_secret')]
    public function setForgeSecret(string $v): void { $this->forgeSecret = trim($v); }

    #[InjectConfig('forge_min_trust')]
    public function setForgeMinTrust(int $v): void { $this->forgeMinTrust = max(0, min(3, $v)); }

    #[InjectConfig('forge_max_repos')]
    public function setForgeMaxRepos(int $v): void { $this->forgeMaxRepos = max(0, min(1000, $v)); }

    #[InjectConfig('forge_mirrors')]
    public function setForgeMirrors(bool $v): void { $this->forgeMirrors = $v; }

    #[InjectConfig('webhooks_enabled')]
    public function setWebhooksEnabled(bool $v): void { $this->webhooksEnabled = $v; }

    #[InjectConfig('webhook_proxy')]
    public function setWebhookProxy(string $v): void { $this->webhookProxy = self::proxyUrl($v) ?? ''; }

    public function apiUrl(): string { return $this->apiUrl; }
    public function publicUrl(): string { return $this->publicUrl; }
    public function authUser(): string { return $this->authUser; }
    public function authPassword(): string { return $this->authPassword; }
    public function authorizationHeader(): string
    {
        return $this->authUser === '' ? '' : 'Authorization: Basic '
            . base64_encode($this->authUser . ':' . $this->authPassword) . "\r\n";
    }

    public function timeoutSeconds(): int { return $this->timeout; }
    /** The forge is on only with a secret long enough to be one. */
    public function forgeEnabled(): bool { return $this->forgeEnabled && strlen($this->forgeSecret) >= 16; }
    public function forgeSecret(): string { return $this->forgeSecret; }
    public function forgeMinTrust(): int { return $this->forgeMinTrust; }
    public function forgeMaxRepos(): int { return $this->forgeMaxRepos; }
    public function forgeMirrors(): bool { return $this->forgeMirrors; }
    public function webhooksEnabled(): bool { return $this->webhooksEnabled; }
    public function webhookProxy(): string { return $this->webhookProxy; }

    /** A socks5h://, socks5:// or http:// proxy address, or null. */
    public static function proxyUrl(string $v): ?string
    {
        $v = trim($v);
        if ($v === '' || preg_match('#^(socks5h?|http)://[A-Za-z0-9.\-\[\]:]+/?$#', $v) !== 1) {
            return null;
        }
        return rtrim($v, '/');
    }

    /** An http(s) URL without its trailing slash, or null for anything else. */
    public static function httpUrl(string $v): ?string
    {
        $v = rtrim(trim($v), '/');
        if ($v === '' || preg_match('/[\x00-\x20\x7f]/', $v) === 1) {
            return null;
        }
        $scheme = parse_url($v, PHP_URL_SCHEME);
        $host   = parse_url($v, PHP_URL_HOST);
        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)
            || !is_string($host) || $host === '') {
            return null;
        }
        return $v;
    }
}
