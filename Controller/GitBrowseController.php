<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Controller;

use AstrX\Admin\AdminPermission;
use AstrX\Auth\Gate;
use AstrX\GitBrowse\Forge\ForgeRepository;
use AstrX\GitBrowse\Forge\ForgeService;
use AstrX\GitBrowse\Forge\PatchRepository;
use AstrX\GitBrowse\GitBrowseClient;
use AstrX\GitBrowse\GitBrowseConfig;
use AstrX\Http\Request;
use AstrX\I18n\Translator;
use AstrX\Kernel\AbstractController;
use AstrX\Page\PagePermission;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;
use AstrX\Routing\UrlGenerator;
use AstrX\Template\TemplateVars;
use AstrX\User\UserSession;

/**
 * @phpstan-import-type Summary from GitBrowseClient
 * @phpstan-import-type Commit from GitBrowseClient
 * @phpstan-import-type BlameLine from GitBrowseClient
 * @phpstan-import-type Repo from ForgeRepository
 *
 * The site's git browser: the repositories on the git server the admin
 * connected (Admin → Git server), read through gitweb's JSON API and shown in
 * the site's own layout.
 *
 *   ?[q=]                               the repositories (those matching q)
 *   ?repo=R[&ref=][&path=]              a directory: its files and its README
 *   ?repo=R&view=blob&path=P[&ref=]     one file, with line numbers
 *   ?repo=R&view=blame&path=P[&ref=]    one file, with who last changed each line
 *   ?repo=R&view=raw&path=P[&ref=]      one file's bytes, as a download
 *   ?repo=R&view=archive[&ref=]         the files at a ref, as a .tar.gz
 *   ?repo=R&view=log[&ref=][&page=]     the history
 *   ?repo=R&view=releases               the tags, newest first, with their notes
 *   ?repo=R&view=commit&id=SHA          one commit and its diff
 *   ?repo=R&view=atom                   the latest commits as an Atom feed
 *
 * A repository a member owns (the forge) is shown as owner/name, with its
 * Issues tab, a Patches tab and, for its owner, a link to its settings; an unlisted one is
 * left out of the list but opens for anyone with the link.
 *
 * Raw files and archives are read from the git server and passed on as they
 * arrive, so a visitor never needs to reach gitweb itself (which is usually
 * not public). A raw text file is shown as plain text; anything else is a
 * download. Both are sent with a sandboxing Content-Security-Policy and
 * nosniff, so a file in a repository can never run as part of the site.
 *
 * The page is seeded with file_name 'git_browse'; its slug is
 * WORDING_GITBROWSE ('gitbrowse'). Public: gated by page.view, like the other
 * public pages. Every value from the server is printed escaped.
 */
final class GitBrowseController extends AbstractController
{
    /** The most lines a file view shows. */
    private const int MAX_LINES = 5000;

    /** The most bytes passed on for one raw file or archive. */
    private const int MAX_DOWNLOAD = 512 * 1024 * 1024;

    private string $slug = '';

    /** owner/name for a forge repository, once its header is drawn. */
    private string $repoLabel = '';

    public function __construct(
        DiagnosticsCollector             $collector,
        private readonly TemplateVars    $ctx,
        private readonly Request         $request,
        private readonly Gate            $gate,
        private readonly Translator      $t,
        private readonly UrlGenerator    $urlGen,
        private readonly GitBrowseClient $client,
        private readonly GitBrowseConfig $config,
        private readonly ForgeRepository $forgeRepos,
        private readonly PatchRepository $patchRepos,
        private readonly UserSession     $session,
    ) {
        parent::__construct($collector);
    }

    public function handle(): Result
    {
        $this->t->load('GitBrowse');

        if ($this->gate->cannot(PagePermission::VIEW)) {
            return $this->notFound();
        }
        $this->slug = $this->t->t('WORDING_GITBROWSE');

        $repo = self::queryStr($this->request, 'repo');
        $view = self::queryStr($this->request, 'view');
        $ref  = self::queryStr($this->request, 'ref');
        $path = trim(self::queryStr($this->request, 'path'), '/');

        $this->ctx->set('home_url', $this->url([]));
        $this->ctx->set('in_repo', false);
        foreach (['list', 'tree', 'blob', 'blame', 'log', 'releases', 'commit', 'unavailable', 'not_found'] as $v) {
            $this->ctx->set('view_' . $v, false);
        }

        if ($repo !== '' && ($view === 'raw' || $view === 'archive')) {
            return $this->download($view, $repo, $ref, $path);
        }
        if ($repo !== '' && $view === 'atom') {
            return $this->atom($repo);
        }
        if ($repo === '') {
            $this->listView(self::queryStr($this->request, 'q'));
        } elseif ($view === 'blame') {
            $this->blameView($repo, $ref, $path);
        } elseif ($view === 'releases') {
            $this->releasesView($repo);
        } elseif ($view === 'log') {
            $this->logView($repo, $ref);
        } elseif ($view === 'commit') {
            $this->commitView($repo, self::queryStr($this->request, 'id'));
        } elseif ($view === 'blob') {
            $this->blobView($repo, $ref, $path);
        } else {
            $this->treeView($repo, $ref, $path);
        }
        $this->setLabels();
        return $this->ok();
    }

    // ── views ────────────────────────────────────────────────────────────────

    private function listView(string $q): void
    {
        $this->ctx->set('list_query', $q);
        $this->ctx->set('list_action', $this->urlGen->toPage($this->slug));
        $r = $this->client->repos();
        if (!$r['ok']) {
            $this->ctx->set('view_unavailable', true);
            return;
        }
        $forge = self::byDir($this->forgeRepos->allRepos());
        $rows = [];
        foreach (GitBrowseClient::filterRepos($r['repos'], $q) as $repo) {
            $owned = $forge[$repo['name']] ?? null;
            if ($owned !== null && $owned['visibility'] === 'unlisted') {
                continue;
            }
            $rows[] = [
                'name'        => $owned !== null ? $owned['owner_name'] . '/' . $owned['name'] : self::display($repo['name']),
                'url'         => $this->url(['repo' => $repo['name']]),
                'description' => $repo['description'],
                'updated'     => self::date($repo['last_commit_ts']),
            ];
        }
        $this->ctx->set('view_list', true);
        $this->ctx->set('repos', $rows);
        $this->ctx->set('has_repos', $rows !== []);
        $this->ctx->set('no_match', $rows === [] && $r['repos'] !== []);
    }

    private function treeView(string $repo, string $ref, string $path): void
    {
        $summary = $this->client->summary($repo);
        if (!$this->repoHeader($repo, $summary, 'code', $ref)) {
            return;
        }
        $tree = $this->client->tree($repo, $ref, $path);
        if (!$tree['ok']) {
            $this->ctx->set('view_unavailable', true);
            return;
        }
        if ($tree['is_file']) {
            $this->blobView($repo, $ref, $path, $summary);
            return;
        }
        if (!$tree['found']) {
            $this->ctx->set('view_not_found', true);
            return;
        }
        $rows = [];
        if ($path !== '') {
            $parent = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/')) : '';
            $rows[] = ['name' => '..', 'cls' => 'dir', 'url' => $this->url(['repo' => $repo, 'ref' => $ref, 'path' => $parent]), 'size' => ''];
        }
        foreach ($tree['entries'] as $e) {
            $isDir = $e['type'] === 'tree';
            $rows[] = [
                'name' => $e['name'] . ($isDir ? '/' : ''),
                'cls'  => $isDir ? 'dir' : ($e['type'] === 'commit' ? 'sub' : 'file'),
                'url'  => $e['type'] === 'commit'
                    ? '#'
                    : $this->url(['repo' => $repo, 'ref' => $ref, 'path' => $e['path']] + ($isDir ? [] : ['view' => 'blob'])),
                'size' => $isDir || $e['type'] === 'commit' ? '' : self::size($e['size']),
            ];
        }
        $this->ctx->set('view_tree', true);
        $this->ctx->set('archive_url', $this->url(['repo' => $repo, 'view' => 'archive', 'ref' => $ref]));
        $this->ctx->set('crumbs', $this->crumbs($repo, $ref, $path));
        $this->ctx->set('entries', $rows);
        $this->ctx->set('tree_truncated', $tree['truncated']);
        $this->ctx->set('has_readme', $tree['readme'] !== '');
        $this->ctx->set('readme_name', $tree['readme_name']);
        $this->ctx->set('readme', $tree['readme']);
    }

    /** @param Summary|null $summary */
    private function blobView(string $repo, string $ref, string $path, ?array $summary = null): void
    {
        if ($summary === null) {
            $summary = $this->client->summary($repo);
            if (!$this->repoHeader($repo, $summary, 'code', $ref)) {
                return;
            }
        }
        $b = $this->client->blob($repo, $ref, $path);
        if (!$b['ok']) {
            $this->ctx->set('view_unavailable', true);
            return;
        }
        if (!$b['found']) {
            $this->ctx->set('view_not_found', true);
            return;
        }
        $lines = [];
        if (!$b['binary']) {
            $text = rtrim($b['text'], "\n");
            $all  = $text === '' ? [] : explode("\n", $text);
            foreach (array_slice($all, 0, self::MAX_LINES) as $i => $line) {
                $lines[] = ['n' => $i + 1, 'text' => $line];
            }
        }
        $this->ctx->set('view_blob', true);
        $this->ctx->set('raw_url', $this->url(['repo' => $repo, 'view' => 'raw', 'ref' => $ref, 'path' => $path]));
        $this->ctx->set('blame_url', $this->url(['repo' => $repo, 'view' => 'blame', 'ref' => $ref, 'path' => $path]));
        $this->ctx->set('crumbs', $this->crumbs($repo, $ref, $path));
        $this->ctx->set('file_size', self::size($b['size']));
        $this->ctx->set('file_lines', count($lines));
        $this->ctx->set('is_binary', $b['binary']);
        $this->ctx->set('lines', $lines);
        $this->ctx->set('file_truncated', $b['truncated'] || count($lines) >= self::MAX_LINES);
    }

    private function blameView(string $repo, string $ref, string $path): void
    {
        $summary = $this->client->summary($repo);
        if (!$this->repoHeader($repo, $summary, 'code', $ref)) {
            return;
        }
        $b = $this->client->blame($repo, $ref, $path);
        if (!$b['ok']) {
            $this->ctx->set('view_unavailable', true);
            return;
        }
        if (!$b['found']) {
            $this->ctx->set('view_not_found', true);
            return;
        }
        $this->ctx->set('view_blame', true);
        $this->ctx->set('crumbs', $this->crumbs($repo, $ref, $path));
        $this->ctx->set('blob_url', $this->url(['repo' => $repo, 'view' => 'blob', 'ref' => $ref, 'path' => $path]));
        $this->ctx->set('raw_url', $this->url(['repo' => $repo, 'view' => 'raw', 'ref' => $ref, 'path' => $path]));
        $this->ctx->set('blame_rows', $this->blameRows($repo, $b['lines']));
        $this->ctx->set('blame_truncated', $b['truncated']);
    }

    /**
     * The blame as rows: the commit is shown on the first line of each run of
     * lines from the same commit.
     *
     * @param list<BlameLine> $lines
     * @return list<array<string,mixed>>
     */
    private function blameRows(string $repo, array $lines): array
    {
        $rows = [];
        $prev = '';
        foreach ($lines as $l) {
            $first = $l['sha'] !== $prev;
            $prev  = $l['sha'];
            $rows[] = [
                'n'     => $l['n'],
                'text'  => $l['text'],
                'cls'   => $first ? 'gb-run' : '',
                'first' => $first ? [[
                    'short'  => $l['short'],
                    'url'    => $this->url(['repo' => $repo, 'view' => 'commit', 'id' => $l['sha']]),
                    'author' => $l['author'],
                    'date'   => $l['ts'] > 0 ? gmdate('Y-m-d', $l['ts']) : '',
                ]] : [],
            ];
        }
        return $rows;
    }

    private function releasesView(string $repo): void
    {
        $summary = $this->client->summary($repo);
        if (!$this->repoHeader($repo, $summary, 'releases', '')) {
            return;
        }
        $r = $this->client->releases($repo);
        if (!$r['ok']) {
            $this->ctx->set('view_unavailable', true);
            return;
        }
        $rows = [];
        foreach ($r['releases'] as $rel) {
            $rows[] = [
                'name'        => $rel['name'],
                'subject'     => $rel['subject'],
                'author'      => $rel['author'],
                'date'        => self::date($rel['ts']),
                'notes'       => $rel['notes'] !== '' ? [['text' => $rel['notes']]] : [],
                'tree_url'    => $this->url(['repo' => $repo, 'ref' => $rel['name']]),
                'archive_url' => $this->url(['repo' => $repo, 'view' => 'archive', 'ref' => $rel['name']]),
                'commit'      => $rel['target'] !== '' ? [[
                    'short' => substr($rel['target'], 0, 7),
                    'url'   => $this->url(['repo' => $repo, 'view' => 'commit', 'id' => $rel['target']]),
                ]] : [],
            ];
        }
        $this->ctx->set('view_releases', true);
        $this->ctx->set('releases', $rows);
        $this->ctx->set('has_releases', $rows !== []);
    }

    /**
     * Pass a raw file or an archive on from the git server, then end the
     * request. 404 when the server has no such file or ref.
     *
     * @return Result<mixed>
     */
    private function download(string $kind, string $repo, string $ref, string $path): Result
    {
        $o = $this->client->open($kind, $repo, $ref, $path);
        if ($o === null) {
            return $this->notFound();
        }
        $safe = static fn(string $v): string => trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $v), '-.') ?: 'file';
        if ($kind === 'archive') {
            $type = 'application/gzip';
            $disposition = 'attachment; filename="' . $safe(self::display($repo) . '-' . ($ref !== '' ? $ref : 'HEAD')) . '.tar.gz"';
        } elseif (str_starts_with($o['type'], 'text/plain')) {
            // Plain text only: never text/html or an image a browser would render.
            $type = 'text/plain; charset=utf-8';
            $disposition = 'inline; filename="' . $safe(basename($path)) . '"';
        } else {
            $type = 'application/octet-stream';
            $disposition = 'attachment; filename="' . $safe(basename($path)) . '"';
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $type);
        header('Content-Disposition: ' . $disposition);
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: private, max-age=300');
        $sent = 0;
        while ($sent < self::MAX_DOWNLOAD && !feof($o['stream'])) {
            $chunk = fread($o['stream'], 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            flush();
            $sent += strlen($chunk);
        }
        fclose($o['stream']);
        exit;
    }

    /**
     * The latest commits of the default branch as an Atom feed, linking to
     * this site's commit pages, then end the request.
     *
     * @return Result<mixed>
     */
    private function atom(string $repo): Result
    {
        $summary = $this->client->summary($repo);
        if (!$summary['ok'] || !$summary['found']) {
            return $this->notFound();
        }
        $log = $this->client->log($repo, '', 1);
        $owned = $this->forgeRepos->repoByDir($repo);
        $title = $owned !== null ? $owned['owner_name'] . '/' . $owned['name'] : self::display($repo);
        $base  = $this->absolute('');
        $x = static fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $updated = ($log['commits'][0]['ts'] ?? 0) > 0 ? gmdate('Y-m-d\TH:i:s\Z', $log['commits'][0]['ts']) : gmdate('Y-m-d\TH:i:s\Z', 0);
        $out = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<feed xmlns="http://www.w3.org/2005/Atom">' . "\n"
            . '<title>' . $x($title) . '</title>' . "\n"
            . '<id>' . $x($base . $this->url(['repo' => $repo])) . '</id>' . "\n"
            . '<link href="' . $x($base . $this->url(['repo' => $repo])) . '"/>' . "\n"
            . '<updated>' . $updated . '</updated>' . "\n";
        foreach (array_slice($log['commits'], 0, 20) as $c) {
            $link = $base . $this->url(['repo' => $repo, 'view' => 'commit', 'id' => $c['sha']]);
            $out .= '<entry><title>' . $x($c['subject']) . '</title>'
                . '<id>' . $x($link) . '</id><link href="' . $x($link) . '"/>'
                . '<author><name>' . $x($c['author']) . '</name></author>'
                . '<updated>' . gmdate('Y-m-d\TH:i:s\Z', $c['ts']) . '</updated></entry>' . "\n";
        }
        $out .= '</feed>' . "\n";
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/atom+xml; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=300');
        echo $out;
        exit;
    }

    /** scheme://host of this request, for absolute links in a feed. */
    private function absolute(string $path): string
    {
        $host = $this->request->headers()->get('Host') ?? $this->request->host();
        if ($host === '' || preg_match('/^[A-Za-z0-9.\-\[\]:]+$/', $host) !== 1) {
            return $path;
        }
        return $this->request->scheme() . '://' . $host . $path;
    }

    /**
     * @param list<Repo> $repos
     * @return array<string, Repo>
     */
    private static function byDir(array $repos): array
    {
        $out = [];
        foreach ($repos as $r) {
            $out[$r['dir']] = $r;
        }
        return $out;
    }

    private function logView(string $repo, string $ref): void
    {
        $summary = $this->client->summary($repo);
        if (!$this->repoHeader($repo, $summary, 'log', $ref)) {
            return;
        }
        $page = max(1, self::queryInt($this->request, 'page', 1));
        $log  = $this->client->log($repo, $ref, $page);
        if (!$log['ok']) {
            $this->ctx->set('view_unavailable', true);
            return;
        }
        $rows = [];
        foreach ($log['commits'] as $c) {
            $rows[] = $this->commitRow($repo, $c);
        }
        $this->ctx->set('view_log', true);
        $this->ctx->set('commits', $rows);
        $this->ctx->set('has_prev', $page > 1);
        $this->ctx->set('prev_url', $this->url(['repo' => $repo, 'view' => 'log', 'ref' => $ref, 'page' => $page - 1]));
        $this->ctx->set('has_next', $log['has_more']);
        $this->ctx->set('next_url', $this->url(['repo' => $repo, 'view' => 'log', 'ref' => $ref, 'page' => $page + 1]));
    }

    private function commitView(string $repo, string $id): void
    {
        $summary = $this->client->summary($repo);
        if (!$this->repoHeader($repo, $summary, 'log', '')) {
            return;
        }
        $c = $this->client->commit($repo, $id);
        if (!$c['ok']) {
            $this->ctx->set('view_unavailable', true);
            return;
        }
        if (!$c['found']) {
            $this->ctx->set('view_not_found', true);
            return;
        }
        $diff = [];
        foreach (explode("\n", rtrim($c['diff'], "\n")) as $line) {
            $diff[] = ['cls' => self::diffClass($line), 'text' => $line];
        }
        $parents = [];
        foreach ($c['parents'] as $p) {
            $parents[] = ['short' => substr($p, 0, 7), 'url' => $this->url(['repo' => $repo, 'view' => 'commit', 'id' => $p])];
        }
        $this->ctx->set('view_commit', true);
        $this->ctx->set('c_subject', $c['subject']);
        $this->ctx->set('c_body', $c['body']);
        $this->ctx->set('c_has_body', $c['body'] !== '');
        $this->ctx->set('c_author', $c['author']);
        $this->ctx->set('c_date', $c['date']);
        $this->ctx->set('c_sha', $c['sha']);
        $this->ctx->set('c_signed', $c['verified']);
        $this->ctx->set('c_parents', $parents);
        $this->ctx->set('c_tree_url', $this->url(['repo' => $repo, 'ref' => $c['sha']]));
        $this->ctx->set('diff_lines', $diff);
        $this->ctx->set('diff_truncated', $c['diff_truncated']);
    }

    // ── shared parts ─────────────────────────────────────────────────────────

    /**
     * The repository header shared by every view: name, description, the
     * Code/History tabs, branches and the clone command. False when the
     * repository isn't there (the right message is already set).
     *
     * @param Summary $summary
     */
    private function repoHeader(string $repo, array $summary, string $tab, string $ref): bool
    {
        if (!$summary['ok']) {
            $this->ctx->set('view_unavailable', true);
            return false;
        }
        if (!$summary['found']) {
            $this->ctx->set('view_not_found', true);
            return false;
        }
        $branches = [];
        foreach ($summary['branches'] as $b) {
            $branches[] = [
                'name'   => $b,
                'url'    => $this->url(['repo' => $repo, 'ref' => $b] + ($tab === 'log' ? ['view' => 'log'] : [])),
                'active' => $b === ($ref !== '' ? $ref : $summary['default_branch']),
            ];
        }
        $public = $this->config->publicUrl();
        $owned  = $this->forgeRepos->repoByDir($repo);
        $this->ctx->set('in_repo', true);
        $this->repoLabel = $owned !== null ? $owned['owner_name'] . '/' . $owned['name'] : '';
        $this->ctx->set('repo_name', $owned !== null ? $this->repoLabel : self::display($repo));
        $this->ctx->set('is_forge', $owned !== null);
        $this->ctx->set('tab_issues', false);
        $this->ctx->set('feed_url', $this->url(['repo' => $repo, 'view' => 'atom']));
        if ($owned !== null) {
            $this->ctx->set('issues_url', $this->urlGen->toPage($this->t->t('WORDING_GIT_ISSUES'), ['repo' => $repo]));
            $this->ctx->set('open_issues', $owned['open_issues']);
            // mirrors take no patches
            $this->ctx->set('patches_url', $owned['mirror_url'] === ''
                ? $this->urlGen->toPage($this->t->t('WORDING_GIT_PATCHES'), ['repo' => $repo]) : '');
            $this->ctx->set('open_patches', $this->patchRepos->count($owned['id'], 'open'));
            $this->ctx->set('mirror_of', $owned['mirror_url']);
            $this->ctx->set('owner_url', $this->urlGen->toPage($this->t->t('WORDING_PROFILE', fallback: 'WORDING_PROFILE'), ['uid' => $owned['owner']]));
            $this->ctx->set('owner_name', $owned['owner_name']);
            $manage = ForgeService::canManage($owned, $this->session->userId(), $this->gate->can(AdminPermission::ACCESS));
            $this->ctx->set('settings_url', $manage ? $this->urlGen->toPage($this->t->t('WORDING_GIT_FORGE'), ['repo' => $owned['id']]) : '');
        }
        $this->ctx->set('repo_url', $this->url(['repo' => $repo]));
        $this->ctx->set('repo_description', $summary['description']);
        $this->ctx->set('tab_code', $tab === 'code');
        $this->ctx->set('tab_log', $tab === 'log');
        $this->ctx->set('tab_releases', $tab === 'releases');
        $this->ctx->set('releases_url', $this->url(['repo' => $repo, 'view' => 'releases']));
        $this->ctx->set('code_url', $this->url(['repo' => $repo, 'ref' => $ref]));
        $this->ctx->set('log_url', $this->url(['repo' => $repo, 'view' => 'log', 'ref' => $ref]));
        $this->ctx->set('branches', $branches);
        $this->ctx->set('commit_count', $summary['commit_count']);
        $this->ctx->set('branch_count', count($summary['branches']));
        $this->ctx->set('tag_count', count($summary['tags']));
        $this->ctx->set('has_clone', $public !== '');
        $this->ctx->set('clone_cmd', $public !== '' ? 'git clone ' . $public . '/' . $repo : '');
        $latest = $summary['commits'][0] ?? null;
        $this->ctx->set('latest', $latest === null ? [] : [$this->commitRow($repo, $latest)]);
        return true;
    }

    /**
     * @param Commit $c
     * @return array<string,mixed>
     */
    private function commitRow(string $repo, array $c): array
    {
        return [
            'short'   => $c['short'],
            'subject' => $c['subject'],
            'author'  => $c['author'],
            'date'    => self::date($c['ts']),
            'url'     => $this->url(['repo' => $repo, 'view' => 'commit', 'id' => $c['sha']]),
        ];
    }

    /** @return list<array{name:string, url:string}> */
    private function crumbs(string $repo, string $ref, string $path): array
    {
        $out = [['name' => $this->repoLabel !== '' ? $this->repoLabel : self::display($repo), 'url' => $this->url(['repo' => $repo, 'ref' => $ref])]];
        if ($path === '') {
            return $out;
        }
        $acc = '';
        foreach (explode('/', $path) as $seg) {
            $acc = $acc === '' ? $seg : $acc . '/' . $seg;
            $out[] = ['name' => $seg, 'url' => $this->url(['repo' => $repo, 'ref' => $ref, 'path' => $acc])];
        }
        return $out;
    }

    /** @param array<string, string|int> $params */
    private function url(array $params): string
    {
        return $this->urlGen->toPage($this->slug, array_filter($params, static fn($v) => $v !== '' && $v !== 0));
    }

    private static function diffClass(string $line): string
    {
        return match (true) {
            str_starts_with($line, 'diff --git') => 'd-file',
            str_starts_with($line, '+++'), str_starts_with($line, '---') => 'd-meta',
            str_starts_with($line, '@@') => 'd-hunk',
            str_starts_with($line, '+') => 'd-add',
            str_starts_with($line, '-') => 'd-del',
            default => '',
        };
    }

    /** "astrx" for "astrx.git". */
    private static function display(string $repo): string
    {
        return str_ends_with($repo, '.git') && strlen($repo) > 4 ? substr($repo, 0, -4) : $repo;
    }

    private static function date(int $ts): string
    {
        return $ts > 0 ? gmdate('Y-m-d H:i', $ts) : '';
    }

    private static function size(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB'];
        $n = (float) $bytes;
        foreach ($units as $i => $u) {
            if ($n < 1024 || $i === count($units) - 1) {
                return $u === 'B' ? $bytes . ' B' : sprintf('%.1f %s', $n, $u);
            }
            $n /= 1024;
        }
        return $bytes . ' B';
    }

    private function setLabels(): void
    {
        foreach ([
            'lbl_heading', 'lbl_intro', 'lbl_unavailable', 'lbl_not_found', 'lbl_no_repos',
            'lbl_repository', 'lbl_description', 'lbl_updated', 'lbl_code', 'lbl_log',
            'lbl_commits', 'lbl_branches', 'lbl_branch_count', 'lbl_tags', 'lbl_clone', 'lbl_latest', 'lbl_size',
            'lbl_lines', 'lbl_binary', 'lbl_truncated', 'lbl_prev', 'lbl_next', 'lbl_author',
            'lbl_date', 'lbl_parents', 'lbl_browse_tree', 'lbl_signed', 'lbl_tree_truncated',
            'lbl_releases', 'lbl_no_releases', 'lbl_raw', 'lbl_blame', 'lbl_view_file', 'lbl_download',
            'lbl_download_tree', 'lbl_search', 'lbl_search_submit', 'lbl_no_match', 'lbl_commit',
            'lbl_issues', 'lbl_patches', 'lbl_feed', 'lbl_owner', 'lbl_settings', 'lbl_mirror_of',
        ] as $key) {
            $this->ctx->set($key, $this->t->t('gitbrowse.' . substr($key, 4)));
        }
    }
}
