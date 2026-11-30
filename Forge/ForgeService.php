<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Forge;

use AstrX\GitBrowse\GitBrowseConfig;
use AstrX\User\Ban\SiteBans;
use AstrX\User\Community\TrustService;

/**
 * The forge's rules: who may create a repository, push to it, open and close
 * issues, and what a webhook is told.
 *
 * A repository lives on the git server as `<owner>.<name>`; the site keeps
 * the row that says who owns it. Creating one asks gitweb first and writes
 * the row after; deleting one deletes it on gitweb first. Errors are short
 * codes the controllers translate ('' means it worked).
 *
 * @phpstan-import-type Repo from ForgeRepository
 * @phpstan-import-type Issue from ForgeRepository
 */
class ForgeService
{
    public const string NAME_RE   = '/^[a-z0-9][a-z0-9_-]{0,39}$/';
    public const string LABEL_RE  = '/^[\p{L}\p{N}][\p{L}\p{N} _.\-]{0,39}$/u';
    public const int MAX_TOKENS   = 20;
    public const int MAX_WEBHOOKS = 5;
    public const int MAX_LABELS   = 50;
    public const int MAX_TEXT     = 20000;
    public const array EVENTS     = ['push', 'issues', 'patches'];

    public function __construct(
        private readonly ForgeRepository  $repo,
        private readonly ForgeAdminClient $admin,
        private readonly WebhookSender    $hooks,
        private readonly GitBrowseConfig  $config,
        private readonly TrustService     $trust,
        private readonly SiteBans         $bans,
    ) {}

    public function enabled(): bool
    {
        return $this->config->forgeEnabled();
    }

    // ── repositories ─────────────────────────────────────────────────────────

    /**
     * Why this account can't create a repository now ('' = it can): 'off',
     * 'trust', 'limit', 'username' (a username that can't name a directory).
     */
    public function cannotCreate(string $userHex, string $username): string
    {
        if (!$this->enabled()) {
            return 'off';
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $username) !== 1) {
            return 'username';
        }
        if ($this->trust->levelOf($userHex) < $this->config->forgeMinTrust()) {
            return 'trust';
        }
        if ($this->repo->countOf($userHex) >= $this->config->forgeMaxRepos()) {
            return 'limit';
        }
        return '';
    }

    /**
     * Create a repository (or, with $mirrorUrl, a pull mirror). Errors: those
     * of cannotCreate(), 'name', 'description', 'visibility', 'mirrors_off',
     * 'mirror_url', 'taken', 'server' (gitweb refused or is unreachable; the
     * second value then says why).
     *
     * @return array{0:string, 1:string} [error, detail]
     */
    public function create(string $userHex, string $username, string $name, string $description, string $visibility, string $mirrorUrl = ''): array
    {
        $why = $this->cannotCreate($userHex, $username);
        if ($why !== '') {
            return [$why, ''];
        }
        $name = strtolower(trim($name));
        if (preg_match(self::NAME_RE, $name) !== 1) {
            return ['name', ''];
        }
        $description = self::oneLine($description);
        if (mb_strlen($description) > 500) {
            return ['description', ''];
        }
        if (!in_array($visibility, ['public', 'unlisted'], true)) {
            return ['visibility', ''];
        }
        $mirrorUrl = trim($mirrorUrl);
        if ($mirrorUrl !== '') {
            if (!$this->config->forgeMirrors()) {
                return ['mirrors_off', ''];
            }
            $scheme = strtolower((string) parse_url($mirrorUrl, PHP_URL_SCHEME));
            if (strlen($mirrorUrl) > 512 || !in_array($scheme, ['http', 'https'], true)
                || preg_match('/[\x00-\x20\x7f]/', $mirrorUrl) === 1) {
                return ['mirror_url', ''];
            }
        }
        $dir = $username . '.' . $name;
        if ($this->repo->repoByDir($dir) !== null) {
            return ['taken', ''];
        }
        $r = $mirrorUrl === ''
            ? $this->admin->call('create', ['name' => $dir, 'description' => $description])
            : $this->admin->call('mirror', ['name' => $dir, 'url' => $mirrorUrl, 'description' => $description]);
        if (!$r['ok']) {
            return [$r['status'] === 400 && str_contains($r['error'], 'exists') ? 'taken' : 'server', $r['error']];
        }
        if ($this->repo->createRepo($userHex, $name, $dir, $description, $visibility, $mirrorUrl) === 0) {
            $this->admin->call('delete', ['name' => $dir]);
            return ['taken', ''];
        }
        return ['', $dir];
    }

    /** @param Repo $repo */
    public function update(array $repo, string $description, string $visibility): string
    {
        $description = self::oneLine($description);
        if (mb_strlen($description) > 500) {
            return 'description';
        }
        if (!in_array($visibility, ['public', 'unlisted'], true)) {
            return 'visibility';
        }
        $r = $this->admin->call('describe', ['name' => $repo['dir'], 'description' => $description]);
        if (!$r['ok']) {
            return 'server';
        }
        return $this->repo->updateRepo($repo['id'], $description, $visibility) ? '' : 'error';
    }

    /**
     * Delete a repository: on the git server first, then the site's row (its
     * issues and webhooks with it). A repository already gone from gitweb is
     * forgotten all the same.
     *
     * @param Repo $repo
     */
    public function delete(array $repo): string
    {
        $r = $this->admin->call('delete', ['name' => $repo['dir']]);
        if (!$r['ok'] && $r['status'] !== 404) {
            return 'server';
        }
        return $this->repo->deleteRepo($repo['id']) ? '' : 'error';
    }

    /** @param Repo $repo */
    public function fetchMirror(array $repo): string
    {
        if ($repo['mirror_url'] === '') {
            return 'error';
        }
        return $this->admin->call('fetch', ['name' => $repo['dir']])['ok'] ? '' : 'server';
    }

    /**
     * A mirror's last fetch, as gitweb recorded it: `<unix time> ok` or
     * `<unix time> error: …` ('' when unknown).
     *
     * @param Repo $repo
     */
    public function mirrorStatus(array $repo): string
    {
        if ($repo['mirror_url'] === '') {
            return '';
        }
        $r = $this->admin->call('info', ['name' => $repo['dir']]);
        $s = $r['data']['mirror_status'] ?? '';
        return is_string($s) ? $s : '';
    }

    /** @param Repo $repo */
    public static function canManage(array $repo, string $userHex, bool $staff): bool
    {
        return $staff || ($userHex !== '' && hash_equals($repo['owner'], strtolower($userHex)));
    }

    // ── tokens ───────────────────────────────────────────────────────────────

    /**
     * Make a push token. The token itself is returned once and only its
     * SHA-256 is kept. Errors: 'off', 'name', 'limit', 'error'.
     *
     * @return array{0:string, 1:string} [error, token]
     */
    public function newToken(string $userHex, string $name): array
    {
        if (!$this->enabled()) {
            return ['off', ''];
        }
        $name = self::oneLine($name);
        if ($name === '' || mb_strlen($name) > 64) {
            return ['name', ''];
        }
        if ($this->repo->countTokens($userHex) >= self::MAX_TOKENS) {
            return ['limit', ''];
        }
        $token = 'astrx_' . bin2hex(random_bytes(20));
        return $this->repo->createToken($userHex, $name, hash('sha256', $token)) ? ['', $token] : ['error', ''];
    }

    /**
     * May this username, with this token, push to the repository `$dir`?
     * The account's canonical username when it may, otherwise null: the
     * repository must be the forge's and not a mirror, the account live and
     * not banned, the token its own, and the account the repository's owner.
     */
    public function authorizePush(string $dir, string $username, string $token): ?string
    {
        if (!$this->enabled() || $token === '' || strlen($token) > 256) {
            return null;
        }
        $repo = $this->repo->repoByDir($dir);
        if ($repo === null || $repo['mirror_url'] !== '') {
            return null;
        }
        $account = $this->repo->accountByName($username);
        if ($account === null || !hash_equals($repo['owner'], $account['id'])) {
            return null;
        }
        $ban = $this->bans->forUser($account['id']);
        if (!$ban->isOk() || $ban->unwrap() !== null) {
            return null;
        }
        return $this->repo->useToken($account['id'], hash('sha256', $token)) ? $account['username'] : null;
    }

    // ── issues ───────────────────────────────────────────────────────────────

    /**
     * Open an issue. Errors: 'title', 'body', 'links' (the account's trust
     * level can't post links yet), 'error'.
     *
     * @param Repo $repo
     * @return array{0:string, 1:int} [error, number]
     */
    public function openIssue(array $repo, string $userHex, string $title, string $body): array
    {
        $title = self::oneLine($title);
        $body  = self::text($body);
        if ($title === '' || mb_strlen($title) > 200) {
            return ['title', 0];
        }
        if (mb_strlen($body) > self::MAX_TEXT) {
            return ['body', 0];
        }
        if (!$this->mayPostLinks($userHex) && (TrustService::hasLink($title) || TrustService::hasLink($body))) {
            return ['links', 0];
        }
        $number = $this->repo->createIssue($repo['id'], $userHex, $title, $body);
        if ($number === 0) {
            return ['error', 0];
        }
        $this->fire($repo, 'issues', ['action' => 'opened', 'issue' => ['number' => $number, 'title' => $title]]);
        return ['', $number];
    }

    /**
     * @param Repo  $repo
     * @param Issue $issue
     */
    public function comment(array $repo, array $issue, string $userHex, string $body): string
    {
        $body = self::text($body);
        if (trim($body) === '' || mb_strlen($body) > self::MAX_TEXT) {
            return 'body';
        }
        if (!$this->mayPostLinks($userHex) && TrustService::hasLink($body)) {
            return 'links';
        }
        if (!$this->repo->addComment($issue['id'], $userHex, $body)) {
            return 'error';
        }
        $this->fire($repo, 'issues', ['action' => 'commented', 'issue' => ['number' => $issue['number'], 'title' => $issue['title']]]);
        return '';
    }

    /**
     * Close or reopen. The repository's owner, staff, and the issue's own
     * author may.
     *
     * @param Repo  $repo
     * @param Issue $issue
     */
    public function setState(array $repo, array $issue, string $userHex, bool $staff, string $state): string
    {
        if (!in_array($state, ['open', 'closed'], true)) {
            return 'error';
        }
        if (!self::canManage($repo, $userHex, $staff) && !($issue['author'] !== '' && hash_equals($issue['author'], strtolower($userHex)))) {
            return 'forbidden';
        }
        if (!$this->repo->setState($issue['id'], $state)) {
            return 'error';
        }
        $this->fire($repo, 'issues', ['action' => $state === 'closed' ? 'closed' : 'reopened',
                                      'issue' => ['number' => $issue['number'], 'title' => $issue['title']]]);
        return '';
    }

    /**
     * Set the labels and the assignee (by username, '' for nobody). Owner or
     * staff only.
     *
     * @param Repo      $repo
     * @param Issue     $issue
     * @param list<int> $labelIds
     */
    public function triage(array $repo, array $issue, string $userHex, bool $staff, array $labelIds, string $assignee): string
    {
        if (!self::canManage($repo, $userHex, $staff)) {
            return 'forbidden';
        }
        $assigneeHex = null;
        if (trim($assignee) !== '') {
            $account = $this->repo->accountByName(trim($assignee));
            if ($account === null) {
                return 'assignee';
            }
            $assigneeHex = $account['id'];
        }
        return $this->repo->setIssueLabels($issue['id'], $repo['id'], $labelIds)
            && $this->repo->setAssignee($issue['id'], $assigneeHex) ? '' : 'error';
    }

    /** @param Repo $repo */
    public function addLabel(array $repo, string $name): string
    {
        $name = self::oneLine($name);
        if (preg_match(self::LABEL_RE, $name) !== 1) {
            return 'label';
        }
        if (count($this->repo->labels($repo['id'])) >= self::MAX_LABELS) {
            return 'limit';
        }
        return $this->repo->addLabel($repo['id'], $name) ? '' : 'error';
    }

    private function mayPostLinks(string $userHex): bool
    {
        return $this->trust->levelOf($userHex) >= $this->trust->linkLevel();
    }

    // ── webhooks ─────────────────────────────────────────────────────────────

    /**
     * Add a webhook. Errors: 'off', 'limit', 'events', 'url:<why>' (see
     * WebhookSender::check()), 'error'.
     *
     * @param Repo         $repo
     * @param list<string> $events
     */
    public function addWebhook(array $repo, string $url, array $events): string
    {
        if (!$this->config->webhooksEnabled()) {
            return 'off';
        }
        if ($this->repo->countWebhooks($repo['id']) >= self::MAX_WEBHOOKS) {
            return 'limit';
        }
        $events = array_values(array_intersect(self::EVENTS, $events));
        if ($events === []) {
            return 'events';
        }
        $why = WebhookSender::check(trim($url), $this->config->webhookProxy());
        if ($why !== '') {
            return 'url:' . $why;
        }
        return $this->repo->addWebhook($repo['id'], trim($url), bin2hex(random_bytes(20)), $events) ? '' : 'error';
    }

    /**
     * Tell a repository's webhooks about a push gitweb reported.
     *
     * @param list<array{ref:string, before:string, after:string}> $updates
     */
    public function pushed(string $dir, string $pusher, array $updates): int
    {
        $repo = $this->repo->repoByDir($dir);
        if ($repo === null) {
            return 0;
        }
        $sent = 0;
        foreach ($updates as $u) {
            $sent += $this->fire($repo, 'push', ['ref' => $u['ref'], 'before' => $u['before'], 'after' => $u['after'], 'pusher' => $pusher]);
        }
        return $sent;
    }

    /**
     * Deliver $event to the repository's active webhooks that take it; how
     * many answered 2xx. Each delivery's outcome is recorded on the hook.
     *
     * @param Repo                $repo
     * @param array<string,mixed> $payload
     */
    public function fire(array $repo, string $event, array $payload): int
    {
        if (!$this->config->webhooksEnabled()) {
            return 0;
        }
        $body = json_encode(['event' => $event, 'repository' => [
            'name' => $repo['name'], 'owner' => $repo['owner_name'], 'full_name' => $repo['owner_name'] . '/' . $repo['name'],
            'dir' => $repo['dir'],
        ]] + $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($body)) {
            return 0;
        }
        $ok = 0;
        foreach ($this->repo->webhooks($repo['id']) as $hook) {
            if (!$hook['active'] || !in_array($event, $hook['events'], true)) {
                continue;
            }
            $r = $this->hooks->send($hook['url'], $hook['secret'], $event, $body, $this->config->webhookProxy());
            $this->repo->recordDelivery($hook['id'], $r['status'], $r['error']);
            if ($r['error'] === '') {
                $ok++;
            }
        }
        return $ok;
    }

    // ── text ─────────────────────────────────────────────────────────────────

    /** One line: control characters become spaces, trimmed. */
    public static function oneLine(string $s): string
    {
        return trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $s));
    }

    /** Multi-line text: CRLF to LF, other control characters but tab dropped. */
    public static function text(string $s): string
    {
        return (string) preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/u', '', str_replace("\r\n", "\n", $s));
    }
}
