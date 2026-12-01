<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Forge;

use AstrX\GitBrowse\GitBrowseConfig;
use AstrX\User\Community\TrustService;

/**
 * The rules for patches: who may propose one, update it, review it, comment
 * and merge, and the calls to gitweb that fetch, inspect and merge it.
 *
 * - **Proposing** takes a member who may post (not banned; links follow the
 *   comment rule) and a branch of a repository of their own on this server,
 *   or, with mirrors on, of an http(s) address. Nobody has more than
 *   {@see MAX_OPEN} open patches on one repository. Mirrors take none.
 * - **Updating** (a new revision, fetched again from the source) is for the
 *   author, the repository's owner and staff.
 * - **Reviewing** (approve, or ask for changes) is for the owner and staff,
 *   never on one's own patch. Anyone signed in may comment, on the patch or
 *   on a line of its diff, and reply.
 * - **Merging** is for the owner and staff, and needs the newest revision
 *   approved (each reviewer's latest verdict on it, none asking for changes)
 *   unless the owner merges a patch of their own. gitweb merges only if the
 *   patch and the target branch are still what the page showed.
 * - **Closing** and reopening: the author, the owner, staff.
 *
 * Errors are short codes the controller translates ('' means it worked).
 *
 * @phpstan-import-type Repo from ForgeRepository
 * @phpstan-import-type Patch from PatchRepository
 * @phpstan-import-type PatchComment from PatchRepository
 * @phpstan-import-type DiffFile from DiffParser
 * @phpstan-type PatchState array{ok:bool, error:string, head:string, target:string, merge_base:string,
 *     ahead:int, behind:int, mergeable:?bool, conflicts:list<string>}
 * @phpstan-type PatchCommit array{sha:string, short:string, author:string, ts:int, subject:string}
 */
class PatchService
{
    public const int MAX_OPEN     = 10;
    public const string BRANCH_RE = '#^(?!-)(?!refs/)(?!.*\.\.)(?!.*@\{)(?!.*\.lock(?:/|$))(?!.*//)[A-Za-z0-9._/+-]{1,200}(?<![/.])$#';
    /** The longest diff read from gitweb. */
    private const int MAX_DIFF_BYTES = 1_200_000;
    /** How long a fetch may take (an address can be slow, through Tor). */
    private const int FETCH_TIMEOUT = 300;

    public function __construct(
        private readonly PatchRepository  $patches,
        private readonly ForgeRepository  $forge,
        private readonly ForgeService     $service,
        private readonly ForgeAdminClient $admin,
        private readonly GitBrowseConfig  $config,
        private readonly TrustService     $trust,
    ) {}

    public static function validBranch(string $b): bool
    {
        return preg_match(self::BRANCH_RE, $b) === 1;
    }

    /**
     * Why this account can't propose a patch to `$repo` now ('' = it can):
     * 'off', 'mirror', 'limit'.
     *
     * @param Repo $repo
     */
    public function cannotOpen(array $repo, string $userHex): string
    {
        if (!$this->service->enabled()) {
            return 'off';
        }
        if ($repo['mirror_url'] !== '') {
            return 'mirror';
        }
        if ($this->patches->openBy($repo['id'], $userHex) >= self::MAX_OPEN) {
            return 'limit';
        }
        return '';
    }

    /**
     * Propose a patch. `$from` is the directory of one of the author's
     * repositories, or '' with `$url` an http(s) address. Errors: those of
     * {@see cannotOpen()}, 'title', 'body', 'links', 'branch', 'source',
     * 'url', 'fetch:<gitweb's message>', 'error'.
     *
     * @param Repo $repo
     * @return array{0:string, 1:int} [error, number]
     */
    public function open(array $repo, string $userHex, string $title, string $body, string $from,
                         string $url, string $branch, string $target): array
    {
        $why = $this->cannotOpen($repo, $userHex);
        if ($why !== '') {
            return [$why, 0];
        }
        $title = ForgeService::oneLine($title);
        $body  = ForgeService::text($body);
        if ($title === '' || mb_strlen($title) > 200) {
            return ['title', 0];
        }
        if (mb_strlen($body) > ForgeService::MAX_TEXT) {
            return ['body', 0];
        }
        if (!$this->mayPostLinks($userHex) && (TrustService::hasLink($title) || TrustService::hasLink($body))) {
            return ['links', 0];
        }
        $branch = trim($branch);
        $target = trim($target);
        if (!self::validBranch($branch) || !self::validBranch($target)) {
            return ['branch', 0];
        }
        $url = trim($url);
        $sourceRepo = null;
        if ($url === '') {
            $sourceRepo = $this->forge->repoByDir(trim($from));
            if ($sourceRepo === null || !hash_equals($sourceRepo['owner'], strtolower($userHex))) {
                return ['source', 0];
            }
            if ($sourceRepo['id'] === $repo['id'] && $branch === $target) {
                return ['branch', 0];
            }
        } elseif (!$this->config->forgeMirrors() || preg_match('#^https?://[^\s/?\#]+[^\s]*$#i', $url) !== 1 || strlen($url) > 512) {
            return ['url', 0];
        }

        $number = $this->patches->create($repo['id'], $userHex, $title, $body, $sourceRepo['id'] ?? null, $url, $branch, $target);
        if ($number === 0) {
            return ['error', 0];
        }
        $patch = $this->patches->patch($repo['id'], $number);
        if ($patch === null) {
            return ['error', 0];
        }
        $err = $this->fetchRevision($repo, $patch);
        if ($err !== '') {
            $this->patches->discard($patch['id']);
            return [$err, 0];
        }
        $this->fireEvent($repo, $patch, 'opened');
        return ['', $number];
    }

    /**
     * Fetch the source again as a new revision. Errors: 'forbidden', 'state',
     * 'source' (the source repository is gone), 'unchanged', 'fetch:…',
     * 'error'.
     *
     * @param Repo  $repo
     * @param Patch $patch
     */
    public function update(array $repo, array $patch, string $userHex, bool $staff): string
    {
        if (!$this->isAuthor($patch, $userHex) && !ForgeService::canManage($repo, $userHex, $staff)) {
            return 'forbidden';
        }
        if ($patch['state'] !== 'open') {
            return 'state';
        }
        $err = $this->fetchRevision($repo, $patch);
        if ($err === '') {
            $this->fireEvent($repo, $patch, 'updated');
        }
        return $err;
    }

    /**
     * Fetch revision revisions+1 and record it, unless it is the same commit
     * as the newest one.
     *
     * @param Repo  $repo
     * @param Patch $patch
     */
    private function fetchRevision(array $repo, array $patch): string
    {
        $next = $patch['revisions'] + 1;
        $form = ['name' => $repo['dir'], 'number' => (string) $patch['number'], 'revision' => (string) $next,
                 'branch' => $patch['source_branch']];
        if ($patch['source_url'] !== '') {
            $form['url'] = $patch['source_url'];
        } elseif ($patch['source_dir'] !== '') {
            $form['from'] = $patch['source_dir'];
        } else {
            return 'source';
        }
        $r = $this->admin->call('patchfetch', $form, 65536, self::FETCH_TIMEOUT);
        $head = is_string($r['data']['head'] ?? null) ? $r['data']['head'] : '';
        if (!$r['ok'] || preg_match('/^[0-9a-f]{40}$/', $head) !== 1) {
            return 'fetch:' . ($r['error'] !== '' ? $r['error'] : 'gitweb did not answer');
        }
        $revs = $this->patches->revisions($patch['id']);
        $last = $revs === [] ? '' : $revs[count($revs) - 1]['head'];
        if ($last === $head) {
            return 'unchanged';
        }
        return $this->patches->addRevision($patch['id'], $next, $head) ? '' : 'error';
    }

    /**
     * Where a revision stands against the target branch.
     *
     * @param Repo  $repo
     * @param Patch $patch
     * @return PatchState
     */
    public function state(array $repo, array $patch, int $revision): array
    {
        $r = $this->admin->call('patchstate', $this->form($repo, $patch, $revision));
        $d = $r['data'];
        $conflicts = [];
        foreach (is_array($d['conflicts'] ?? null) ? $d['conflicts'] : [] as $c) {
            if (is_string($c)) {
                $conflicts[] = $c;
            }
        }
        $m = $d['mergeable'] ?? null;
        return [
            'ok'         => $r['ok'] && self::sha($d['head'] ?? null) !== ''
                && $this->patches->revisionHead($patch['id'], $revision) === $d['head'],
            'error'      => $r['error'],
            'head'       => self::sha($d['head'] ?? null),
            'target'     => self::sha($d['target'] ?? null),
            'merge_base' => self::sha($d['merge_base'] ?? null),
            'ahead'      => is_int($d['ahead'] ?? null) ? $d['ahead'] : 0,
            'behind'     => is_int($d['behind'] ?? null) ? $d['behind'] : 0,
            'mergeable'  => is_bool($m) ? $m : null,
            'conflicts'  => $conflicts,
        ];
    }

    /**
     * @param Repo  $repo
     * @param Patch $patch
     * @return list<PatchCommit>
     */
    public function commits(array $repo, array $patch, int $revision): array
    {
        $r = $this->admin->call('patchcommits', $this->form($repo, $patch, $revision), 512 * 1024);
        $out = [];
        foreach (is_array($r['data']['commits'] ?? null) ? $r['data']['commits'] : [] as $c) {
            if (!is_array($c) || self::sha($c['sha'] ?? null) === '') {
                continue;
            }
            $out[] = ['sha' => self::sha($c['sha'] ?? null),
                      'short' => is_string($c['short'] ?? null) ? substr($c['short'], 0, 16) : '',
                      'author' => is_string($c['author'] ?? null) ? $c['author'] : '',
                      'ts' => is_int($c['ts'] ?? null) ? $c['ts'] : 0,
                      'subject' => is_string($c['subject'] ?? null) ? $c['subject'] : ''];
        }
        return $out;
    }

    /**
     * A revision's diff, read into files: against the target, or with
     * `$since` > 0 against that earlier revision.
     *
     * @param Repo  $repo
     * @param Patch $patch
     * @return array{ok:bool, truncated:bool, files:list<DiffFile>}
     */
    public function diff(array $repo, array $patch, int $revision, int $since = 0): array
    {
        $form = $this->form($repo, $patch, $revision);
        if ($since > 0 && $since < $revision) {
            $form['since'] = (string) $since;
        }
        $r = $this->admin->call('patchdiff', $form, self::MAX_DIFF_BYTES);
        $text = is_string($r['data']['diff'] ?? null) ? $r['data']['diff'] : '';
        return ['ok' => $r['ok'], 'truncated' => ($r['data']['truncated'] ?? false) === true,
                'files' => DiffParser::parse($text)];
    }

    /**
     * Approve the revision, or ask for changes. Errors: 'forbidden' (not the
     * owner or staff, or one's own patch), 'state', 'revision', 'body',
     * 'links', 'error'.
     *
     * @param Repo  $repo
     * @param Patch $patch
     */
    public function review(array $repo, array $patch, string $userHex, bool $staff, int $revision,
                           string $verdict, string $body): string
    {
        if (!ForgeService::canManage($repo, $userHex, $staff) || $this->isAuthor($patch, $userHex)) {
            return 'forbidden';
        }
        if ($patch['state'] !== 'open') {
            return 'state';
        }
        if ($revision !== $patch['revisions'] || !$this->state($repo, $patch, $revision)['ok']) {
            return 'revision';
        }
        if (!in_array($verdict, ['approve', 'changes'], true)) {
            return 'error';
        }
        $body = ForgeService::text($body);
        if (mb_strlen($body) > ForgeService::MAX_TEXT || ($verdict === 'changes' && trim($body) === '')) {
            return 'body';
        }
        if (!$this->mayPostLinks($userHex) && TrustService::hasLink($body)) {
            return 'links';
        }
        if (!$this->patches->addReview($patch['id'], $revision, $userHex, $verdict, $body)) {
            return 'error';
        }
        $this->fireEvent($repo, $patch, $verdict === 'approve' ? 'approved' : 'changes_requested');
        return '';
    }

    /**
     * Comment on the patch, on a line of a revision's diff (`$path`, `$side`,
     * `$line`), or in reply to a comment (`$parentId`, which decides where it
     * goes). Errors: 'body', 'links', 'line', 'revision', 'error'.
     *
     * @param Repo  $repo
     * @param Patch $patch
     */
    public function comment(array $repo, array $patch, string $userHex, string $body, int $revision,
                            string $path = '', string $side = 'new', int $line = 0, int $parentId = 0): string
    {
        $body = ForgeService::text($body);
        if (trim($body) === '' || mb_strlen($body) > ForgeService::MAX_TEXT) {
            return 'body';
        }
        if (!$this->mayPostLinks($userHex) && TrustService::hasLink($body)) {
            return 'links';
        }
        if ($parentId > 0) {
            $parent = $this->patches->comment($patch['id'], $parentId);
            if ($parent === null) {
                return 'error';
            }
            // replies hang under the thread's first comment
            $root = $parent['parent_id'] > 0 ? $parent['parent_id'] : $parent['id'];
            $ok = $this->patches->addComment($patch['id'], $parent['revision'], $root, $userHex,
                $parent['path'], $parent['side'], $parent['line'], $body);
            return $ok ? '' : 'error';
        }
        if ($revision < 1 || $revision > $patch['revisions']) {
            return 'revision';
        }
        $side = $side === 'old' ? 'old' : 'new';
        if ($path !== '') {
            $found = false;
            foreach ($this->diff($repo, $patch, $revision)['files'] as $f) {
                if ($f['path'] === $path || ($side === 'old' && $f['old_path'] === $path)) {
                    $found = DiffParser::hasLine($f, $side, $line);
                    break;
                }
            }
            if (!$found) {
                return 'line';
            }
        } else {
            $line = 0;
        }
        if (!$this->patches->addComment($patch['id'], $revision, null, $userHex, $path, $side, $line, $body)) {
            return 'error';
        }
        $this->fireEvent($repo, $patch, 'commented');
        return '';
    }

    /**
     * Whether the newest revision is approved: each reviewer's latest verdict
     * on it, one approval at least, nobody asking for changes.
     *
     * @param Patch $patch
     */
    public function approved(array $patch): bool
    {
        $latest = [];
        foreach ($this->patches->reviews($patch['id']) as $v) {
            if ($v['revision'] === $patch['revisions'] && $v['author'] !== '') {
                $latest[$v['author']] = $v['verdict'];
            }
        }
        return in_array('approve', $latest, true) && !in_array('changes', $latest, true);
    }

    /**
     * Why this account can't merge the patch now ('' = it can): 'forbidden',
     * 'state', 'approval'.
     *
     * @param Repo  $repo
     * @param Patch $patch
     */
    public function cannotMerge(array $repo, array $patch, string $userHex, bool $staff): string
    {
        if (!ForgeService::canManage($repo, $userHex, $staff)) {
            return 'forbidden';
        }
        if ($patch['state'] !== 'open' || $patch['revisions'] < 1) {
            return 'state';
        }
        $ownersOwn = $this->isAuthor($patch, $userHex) && hash_equals($repo['owner'], strtolower($userHex));
        if (!$ownersOwn && !$this->approved($patch)) {
            return 'approval';
        }
        return '';
    }

    /**
     * Merge the newest revision, as a merge commit or (`$fastForward`) only
     * by moving the branch. `$expectedHead` and `$expectedTarget` are what
     * the page showed. Errors: those of {@see cannotMerge()}, 'revision',
     * 'merge:<gitweb's message>', 'error'.
     *
     * @param Repo  $repo
     * @param Patch $patch
     */
    public function merge(array $repo, array $patch, string $userHex, string $username, bool $staff,
                          bool $fastForward, int $revision, string $expectedHead, string $expectedTarget): string
    {
        $why = $this->cannotMerge($repo, $patch, $userHex, $staff);
        if ($why !== '') {
            return $why;
        }
        if ($revision !== $patch['revisions']) {
            return 'revision';
        }
        if ($expectedHead === '' || !hash_equals($this->patches->revisionHead($patch['id'], $revision), $expectedHead)) {
            return 'revision';
        }
        $reviewers = [];
        foreach ($this->patches->reviews($patch['id']) as $v) {
            if ($v['revision'] === $revision && $v['verdict'] === 'approve' && $v['author_name'] !== '') {
                $reviewers[$v['author_name']] = true;
            }
        }
        $message = 'Merge patch #' . $patch['number'] . ': ' . $patch['title'] . "\n\n"
            . 'From ' . ($patch['source_url'] !== '' ? $patch['source_url'] : $patch['source_dir'])
            . ' ' . $patch['source_branch'] . ', revision ' . $revision . '.'
            . ($reviewers !== [] ? "\nApproved by " . implode(', ', array_keys($reviewers)) . '.' : '') . "\n";
        $form = $this->form($repo, $patch, $revision) + [
            'expected_head'   => $expectedHead,
            'expected_target' => $expectedTarget,
            'method'          => $fastForward ? 'ff' : 'merge',
            'author_name'     => $username,
            'author_email'    => $username . '@' . $this->mailDomain(),
            'message'         => $message,
        ];
        $r = $this->admin->call('patchmerge', $form, 65536, 120);
        $commit = self::sha($r['data']['commit'] ?? null);
        if (!$r['ok'] || $commit === '') {
            return 'merge:' . ($r['error'] !== '' ? $r['error'] : 'gitweb did not answer');
        }
        if (!$this->patches->markMerged($patch['id'], $commit, $userHex)) {
            return 'error';
        }
        $this->service->fire($repo, 'push', ['ref' => 'refs/heads/' . $patch['target_branch'],
            'before' => $expectedTarget, 'after' => $commit, 'pusher' => $username]);
        $this->fireEvent($repo, $patch, 'merged');
        return '';
    }

    /**
     * Close or reopen. Errors: 'forbidden', 'state', 'error'.
     *
     * @param Repo  $repo
     * @param Patch $patch
     */
    public function setState(array $repo, array $patch, string $userHex, bool $staff, string $state): string
    {
        if (!$this->isAuthor($patch, $userHex) && !ForgeService::canManage($repo, $userHex, $staff)) {
            return 'forbidden';
        }
        if ($patch['state'] === 'merged' || !in_array($state, ['open', 'closed'], true) || $patch['state'] === $state) {
            return 'state';
        }
        if (!$this->patches->setState($patch['id'], $state)) {
            return 'error';
        }
        $this->fireEvent($repo, $patch, $state === 'closed' ? 'closed' : 'reopened');
        return '';
    }

    /** @param Patch $patch */
    public function isAuthor(array $patch, string $userHex): bool
    {
        return $userHex !== '' && $patch['author'] !== '' && hash_equals($patch['author'], strtolower($userHex));
    }

    private function mayPostLinks(string $userHex): bool
    {
        return $this->trust->levelOf($userHex) >= $this->trust->linkLevel();
    }

    /** The host part of merge commits' addresses: the public clone address's host, or "forge". */
    private function mailDomain(): string
    {
        $host = parse_url($this->config->publicUrl(), PHP_URL_HOST);
        return is_string($host) && preg_match('/^[a-z0-9.-]{1,253}$/i', $host) === 1 ? strtolower($host) : 'forge';
    }

    /**
     * @param Repo  $repo
     * @param Patch $patch
     * @return array<string,string>
     */
    private function form(array $repo, array $patch, int $revision): array
    {
        return ['name' => $repo['dir'], 'number' => (string) $patch['number'], 'revision' => (string) $revision,
                'target' => $patch['target_branch']];
    }

    /**
     * @param Repo  $repo
     * @param Patch $patch
     */
    private function fireEvent(array $repo, array $patch, string $action): void
    {
        $this->service->fire($repo, 'patches', ['action' => $action, 'patch' => [
            'number' => $patch['number'], 'title' => $patch['title'], 'target' => $patch['target_branch'],
        ]]);
    }

    private static function sha(mixed $v): string
    {
        return is_string($v) && preg_match('/^[0-9a-f]{40}$/', $v) === 1 ? $v : '';
    }
}
