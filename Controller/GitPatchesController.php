<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Controller;

use AstrX\Admin\AdminPermission;
use AstrX\Auth\Gate;
use AstrX\Csrf\CsrfHandler;
use AstrX\GitBrowse\Forge\DiffParser;
use AstrX\GitBrowse\Forge\ForgeRepository;
use AstrX\GitBrowse\Forge\ForgeService;
use AstrX\GitBrowse\Forge\PatchRepository;
use AstrX\GitBrowse\Forge\PatchService;
use AstrX\GitBrowse\GitBrowseClient;
use AstrX\GitBrowse\GitBrowseConfig;
use AstrX\Http\Request;
use AstrX\Http\Response;
use AstrX\I18n\Translator;
use AstrX\Kernel\AbstractController;
use AstrX\Page\PagePermission;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;
use AstrX\Routing\UrlGenerator;
use AstrX\Session\FlashBag;
use AstrX\Session\PrgHandler;
use AstrX\Template\TemplateVars;
use AstrX\User\UserSession;

/**
 * A forge repository's patches: proposed changes, reviewed and merged here.
 *
 *   ?repo=DIR[&state=open|merged|closed][&page=N]   the list
 *   ?repo=DIR&new=1                                  propose a patch (members)
 *   ?repo=DIR&n=N[&rev=K]                            one patch: its conversation
 *   ?repo=DIR&n=N&tab=commits[&rev=K]                the commits revision K adds
 *   ?repo=DIR&n=N&tab=files[&rev=K][&since=J]        revision K's diff, or what
 *                                                    changed since revision J
 *
 * In the files view every diff line has an anchor, and its "+" link opens a
 * comment form under that line (cpath, cside, cline in the address: no
 * JavaScript). Comments on a line show under it, with their replies, on the
 * revision they were made on; the conversation lists them all.
 * See {@see PatchService} for who may do what. PRG + CSRF.
 *
 * @phpstan-import-type Repo from ForgeRepository
 * @phpstan-import-type Patch from PatchRepository
 * @phpstan-import-type PatchComment from PatchRepository
 * @phpstan-import-type DiffFile from DiffParser
 */
final class GitPatchesController extends AbstractController
{
    private const string FORM = 'git_patches';
    private const int PAGE_SIZE = 25;

    private string $slug = '';

    public function __construct(
        DiagnosticsCollector             $collector,
        private readonly TemplateVars    $ctx,
        private readonly Request         $request,
        private readonly UserSession     $session,
        private readonly Gate            $gate,
        private readonly Translator      $t,
        private readonly UrlGenerator    $urlGen,
        private readonly CsrfHandler     $csrf,
        private readonly PrgHandler      $prg,
        private readonly FlashBag        $flash,
        private readonly ForgeRepository $repos,
        private readonly PatchRepository $patches,
        private readonly PatchService    $service,
        private readonly GitBrowseClient $git,
        private readonly GitBrowseConfig $config,
    ) {
        parent::__construct($collector);
    }

    /** @return Result<mixed> */
    public function handle(): Result
    {
        $this->t->load('GitBrowse');
        if ($this->gate->cannot(PagePermission::VIEW)) {
            return $this->notFound();
        }
        $this->slug = $this->t->t('WORDING_GIT_PATCHES');
        $repo = $this->repos->repoByDir(self::queryStr($this->request, 'repo'));
        if ($repo === null) {
            return $this->notFound();
        }
        $number = self::queryInt($this->request, 'n');
        $isNew  = self::queryStr($this->request, 'new') === '1';
        $params = $this->currentParams($repo, $number, $isNew);
        $selfUrl = $this->urlGen->toPage($this->slug, $params);

        $prgToken = $this->request->query()->get($this->prg->tokenQueryKey());
        if (is_string($prgToken) && $prgToken !== '') {
            $next = $this->process($repo, $this->prg->pull($prgToken) ?? []);
            Response::redirect($next ?? $selfUrl)->send()->drainTo($this->collector);
            exit;
        }

        $member = $this->session->isLoggedIn();
        $this->ctx->set('member',      $member);
        $this->ctx->set('repo_name',   $repo['owner_name'] . '/' . $repo['name']);
        $this->ctx->set('repo_url',    $this->urlGen->toPage($this->t->t('WORDING_GITBROWSE'), ['repo' => $repo['dir']]));
        $this->ctx->set('list_url',    $this->urlGen->toPage($this->slug, ['repo' => $repo['dir']]));
        $this->ctx->set('new_url',     $this->urlGen->toPage($this->slug, ['repo' => $repo['dir'], 'new' => '1']));
        $this->ctx->set('login_url',   $this->urlGen->toPage($this->t->t('WORDING_LOGIN')));
        $this->ctx->set('form_action', $selfUrl);
        $this->ctx->set('prg_id',      $this->prg->createId($selfUrl));
        $this->ctx->set('csrf_token',  $this->csrf->generate(self::FORM));
        foreach (['list', 'patch', 'new'] as $v) {
            $this->ctx->set('view_' . $v, false);
        }

        if ($number > 0) {
            $patch = $this->patches->patch($repo['id'], $number);
            if ($patch === null || $patch['revisions'] < 1) {
                return $this->notFound();
            }
            $this->patchView($repo, $patch);
        } elseif ($isNew && $member) {
            $this->newView($repo);
        } else {
            $this->listView($repo);
        }
        $this->labelsText();
        return $this->ok();
    }

    /**
     * The query this page was opened with, as far as the page uses it.
     *
     * @param Repo $repo
     * @return array<string,string|int>
     */
    private function currentParams(array $repo, int $number, bool $isNew): array
    {
        $p = ['repo' => $repo['dir']];
        if ($number > 0) {
            $p['n'] = $number;
            foreach (['rev', 'since', 'cline'] as $k) {
                $v = self::queryInt($this->request, $k);
                if ($v > 0) {
                    $p[$k] = $v;
                }
            }
            foreach (['tab', 'cpath', 'cside'] as $k) {
                $v = self::queryStr($this->request, $k);
                if ($v !== '') {
                    $p[$k] = $v;
                }
            }
        } elseif ($isNew) {
            $p['new'] = '1';
        }
        return $p;
    }

    private function staff(): bool
    {
        return $this->gate->can(AdminPermission::ACCESS);
    }

    /** @param Repo $repo */
    private function listView(array $repo): void
    {
        $state = self::queryStr($this->request, 'state');
        $state = in_array($state, ['merged', 'closed'], true) ? $state : 'open';
        $page  = max(1, self::queryInt($this->request, 'page'));
        $total = $this->patches->count($repo['id'], $state);
        $pages = max(1, intdiv($total + self::PAGE_SIZE - 1, self::PAGE_SIZE));
        $page  = min($page, $pages);
        $rows = [];
        foreach ($this->patches->patches($repo['id'], $state, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE) as $p) {
            $rows[] = [
                'number'   => $p['number'],
                'title'    => $p['title'],
                'url'      => $this->patchUrl($repo, $p['number']),
                'author'   => $this->who($p['author_name']),
                'updated'  => $p['updated_at'],
                'comments' => $p['comments'],
                'route'    => $this->route($p),
                'revisions' => $p['revisions'],
            ];
        }
        $tabs = [];
        foreach (['open', 'merged', 'closed'] as $s) {
            $tabs[] = ['label' => $this->t->t('gitpatches.state.' . $s) . ' (' . $this->patches->count($repo['id'], $s) . ')',
                       'url' => $this->urlGen->toPage($this->slug, ['repo' => $repo['dir']] + ($s === 'open' ? [] : ['state' => $s])),
                       'current' => $s === $state];
        }
        $base = ['repo' => $repo['dir']] + ($state === 'open' ? [] : ['state' => $state]);
        $this->ctx->set('view_list',   true);
        $this->ctx->set('state_tabs',  $tabs);
        $this->ctx->set('patches',     $rows);
        $this->ctx->set('has_patches', $rows !== []);
        $this->ctx->set('can_open',    $this->session->isLoggedIn() && $this->service->cannotOpen($repo, $this->session->userId()) === '');
        $this->ctx->set('prev_url',    $page > 1 ? $this->urlGen->toPage($this->slug, $base + ['page' => $page - 1]) : '');
        $this->ctx->set('next_url',    $page < $pages ? $this->urlGen->toPage($this->slug, $base + ['page' => $page + 1]) : '');
        $this->ctx->set('page_text',   $this->t->t('gitissues.page', ['page' => $page, 'pages' => $pages]));
    }

    /** @param Repo $repo */
    private function newView(array $repo): void
    {
        $uid = $this->session->userId();
        $why = $this->service->cannotOpen($repo, $uid);
        $this->ctx->set('view_new', true);
        $this->ctx->set('cannot_open', $why === '' ? '' : $this->t->t('gitpatches.error.' . $why, ['max' => PatchService::MAX_OPEN]));
        // the likely source: the member's repository of the same name, else
        // the first that isn't the target
        $sources = [];
        $guess = '';
        foreach ($this->repos->reposOf($uid) as $r) {
            $sources[] = ['dir' => $r['dir'], 'name' => $r['owner_name'] . '/' . $r['name'], 'selected' => false];
            if ($r['id'] !== $repo['id'] && ($guess === '' || $r['name'] === $repo['name'])) {
                $guess = $r['name'] === $repo['name'] || $guess === '' ? $r['dir'] : $guess;
            }
        }
        foreach ($sources as $i => $src) {
            $sources[$i]['selected'] = $src['dir'] === $guess;
        }
        $this->ctx->set('sources', $sources);
        $this->ctx->set('has_sources', $sources !== []);
        $this->ctx->set('urls_on', $this->config->forgeMirrors());
        $summary = $this->git->summary($repo['dir']);
        $this->ctx->set('target_default', $summary['default_branch'] !== '' ? $summary['default_branch'] : 'main');
    }

    /**
     * @param Repo  $repo
     * @param Patch $patch
     */
    private function patchView(array $repo, array $patch): void
    {
        $uid   = $this->session->userId();
        $staff = $this->staff();
        $rev   = self::queryInt($this->request, 'rev');
        $rev   = $rev >= 1 && $rev <= $patch['revisions'] ? $rev : $patch['revisions'];
        $tab   = self::queryStr($this->request, 'tab');
        $tab   = in_array($tab, ['commits', 'files'], true) ? $tab : 'conversation';
        $revisions = $this->patches->revisions($patch['id']);
        $head = '';
        foreach ($revisions as $r) {
            if ($r['revision'] === $rev) {
                $head = $r['head'];
            }
        }

        $this->ctx->set('view_patch', true);
        $this->ctx->set('patch_number', $patch['number']);
        $this->ctx->set('patch', [[
            'number'  => $patch['number'],
            'title'   => $patch['title'],
            'body'    => $patch['body'],
            'has_body' => trim($patch['body']) !== '',
            'state'   => $this->t->t('gitpatches.state.' . $patch['state']),
            'author'  => $this->who($patch['author_name']),
            'created' => $patch['created_at'],
            'route'   => $this->route($patch),
            'merged'  => $patch['state'] === 'merged',
            'merged_by' => $this->who($patch['merged_by_name']),
            'merged_commit' => $patch['merged_commit'],
            'merged_commit_short' => substr($patch['merged_commit'], 0, 10),
            'merged_url' => $patch['merged_commit'] !== ''
                ? $this->urlGen->toPage($this->t->t('WORDING_GITBROWSE'), ['repo' => $repo['dir'], 'view' => 'commit', 'id' => $patch['merged_commit']])
                : '',
        ]]);
        $revLinks = [];
        foreach ($revisions as $r) {
            $revLinks[] = ['label' => $r['revision'], 'current' => $r['revision'] === $rev,
                           'url' => $this->patchUrl($repo, $patch['number'], ['rev' => $r['revision']] + ($tab === 'conversation' ? [] : ['tab' => $tab]))];
        }
        $this->ctx->set('revisions', $revLinks);
        $this->ctx->set('rev', $rev);
        $this->ctx->set('rev_head', substr($head, 0, 10));
        $this->ctx->set('is_latest', $rev === $patch['revisions']);
        $this->ctx->set('rev_note', $this->t->t('gitpatches.rev_note', ['rev' => $rev, 'count' => $patch['revisions']]));
        $tabs = [];
        foreach (['conversation', 'commits', 'files'] as $tb) {
            $tabs[] = ['label' => $this->t->t('gitpatches.tab.' . $tb), 'current' => $tb === $tab,
                       'url' => $this->patchUrl($repo, $patch['number'], ($tb === 'conversation' ? [] : ['tab' => $tb]) + ($rev !== $patch['revisions'] ? ['rev' => $rev] : []))];
        }
        $this->ctx->set('tabs', $tabs);
        foreach (['conversation', 'commits', 'files'] as $tb) {
            $this->ctx->set('tab_' . $tb, $tb === $tab);
        }

        $comments = $this->patches->comments($patch['id']);
        $open = $patch['state'] === 'open';
        $this->ctx->set('is_open', $open);
        $this->ctx->set('can_update', $open && ($this->service->isAuthor($patch, $uid) || ForgeService::canManage($repo, $uid, $staff)));
        $this->ctx->set('can_toggle', $patch['state'] !== 'merged' && ($this->service->isAuthor($patch, $uid) || ForgeService::canManage($repo, $uid, $staff)));


        match ($tab) {
            'commits' => $this->commitsTab($repo, $patch, $rev),
            'files'   => $this->filesTab($repo, $patch, $rev, $comments),
            default   => $this->conversationTab($repo, $patch, $rev, $comments),
        };
    }

    /**
     * @param Repo                $repo
     * @param Patch               $patch
     * @param list<PatchComment>  $comments
     */
    private function conversationTab(array $repo, array $patch, int $rev, array $comments): void
    {
        $uid = $this->session->userId();
        // the timeline: revisions, reviews and comment threads, by time
        $events = [];
        foreach ($this->patches->revisions($patch['id']) as $r) {
            $events[] = ['at' => $r['created_at'], 'order' => 0, 'is_revision' => true,
                         'text' => $this->t->t('gitpatches.event.revision', ['rev' => $r['revision'], 'head' => substr($r['head'], 0, 10)]),
                         'url' => $this->patchUrl($repo, $patch['number'], ['tab' => 'files', 'rev' => $r['revision']]),
                         'since_url' => $r['revision'] > 1
                             ? $this->patchUrl($repo, $patch['number'], ['tab' => 'files', 'rev' => $r['revision'], 'since' => $r['revision'] - 1])
                             : ''];
        }
        foreach ($this->patches->reviews($patch['id']) as $v) {
            $events[] = ['at' => $v['created_at'], 'order' => 1, 'is_review' => true,
                         'approve' => $v['verdict'] === 'approve',
                         'author' => $this->who($v['author_name']), 'body' => $v['body'], 'has_body' => trim($v['body']) !== '',
                         'text' => $this->t->t($v['verdict'] === 'approve' ? 'gitpatches.event.approved' : 'gitpatches.event.changes',
                                               ['rev' => $v['revision']])];
        }
        foreach ($this->threads($comments) as $th) {
            $root = $th['root'];
            $events[] = ['at' => $root['created_at'], 'order' => 2, 'is_thread' => true,
                         'thread' => [$this->threadView($repo, $patch, $th['root'], $th['replies'], true)]];
        }
        usort($events, static fn (array $a, array $b): int => [$a['at'], $a['order']] <=> [$b['at'], $b['order']]);
        // every row carries every key, so a missing one never falls through
        // to the page's own variables
        $blank = ['is_revision' => false, 'is_review' => false, 'is_thread' => false, 'approve' => false,
                  'author' => '', 'body' => '', 'has_body' => false, 'text' => '', 'url' => '', 'since_url' => '',
                  'thread' => []];
        $this->ctx->set('events', array_map(static fn (array $e): array => $e + $blank, $events));

        // where the newest revision stands, and the merge form
        $state = $this->service->state($repo, $patch, $patch['revisions']);
        $why = $this->service->cannotMerge($repo, $patch, $uid, $this->staff());
        $this->ctx->set('state_ok', $state['ok']);
        $this->ctx->set('state_unavailable', !$state['ok'] && $patch['state'] === 'open');
        $this->ctx->set('state_note', match (true) {
            !$state['ok']               => '',
            $state['mergeable'] === null => $this->t->t('gitpatches.state_note.nothing'),
            $state['mergeable']          => $this->t->t('gitpatches.state_note.clean', ['ahead' => $state['ahead'], 'behind' => $state['behind'], 'target' => $patch['target_branch']]),
            default                      => $this->t->t('gitpatches.state_note.conflicts', ['ahead' => $state['ahead'], 'behind' => $state['behind'], 'target' => $patch['target_branch']]),
        });
        $this->ctx->set('conflicts', array_map(static fn (string $c): array => ['path' => $c], $state['conflicts']));
        $this->ctx->set('has_conflicts', $state['conflicts'] !== []);
        $this->ctx->set('can_review', $state['ok'] && $patch['state'] === 'open' && $rev === $patch['revisions'] && ForgeService::canManage($repo, $this->session->userId(), $this->staff()) && !$this->service->isAuthor($patch, $this->session->userId()));
        $this->ctx->set('approved', $state['ok'] && $this->service->approved($patch));
        $this->ctx->set('show_merge', $patch['state'] === 'open' && $state['ok'] && ForgeService::canManage($repo, $uid, $this->staff()));
        $this->ctx->set('can_merge', $why === '' && $state['mergeable'] === true);
        $this->ctx->set('merge_blocked', $why !== '' && $why !== 'forbidden' ? $this->t->t('gitpatches.error.' . $why) : '');
        $this->ctx->set('can_ff', $state['ok'] && $state['behind'] === 0 && $state['ahead'] > 0);
        $this->ctx->set('expected_head', $state['head']);
        $this->ctx->set('expected_target', $state['target']);
        $this->ctx->set('latest_rev', $patch['revisions']);
        $this->ctx->set('review_rev', $rev);
    }

    /**
     * @param Repo  $repo
     * @param Patch $patch
     */
    private function commitsTab(array $repo, array $patch, int $rev): void
    {
        $rows = [];
        foreach ($this->service->commits($repo, $patch, $rev) as $c) {
            $rows[] = ['short' => $c['short'], 'subject' => $c['subject'], 'author' => $c['author'],
                       'date' => $c['ts'] > 0 ? gmdate('Y-m-d H:i', $c['ts']) : '',
                       'url' => $this->urlGen->toPage($this->t->t('WORDING_GITBROWSE'), ['repo' => $repo['dir'], 'view' => 'commit', 'id' => $c['sha']])];
        }
        $this->ctx->set('commits', $rows);
        $this->ctx->set('has_commits', $rows !== []);
    }

    /**
     * @param Repo               $repo
     * @param Patch              $patch
     * @param list<PatchComment> $comments
     */
    private function filesTab(array $repo, array $patch, int $rev, array $comments): void
    {
        $since = self::queryInt($this->request, 'since');
        $since = $since >= 1 && $since < $rev ? $since : 0;
        $diff = $this->service->diff($repo, $patch, $rev, $since);
        $member = $this->session->isLoggedIn();
        $commenting = $member && $since === 0;
        $cpath = self::queryStr($this->request, 'cpath');
        $cside = self::queryStr($this->request, 'cside') === 'old' ? 'old' : 'new';
        $cline = self::queryInt($this->request, 'cline');

        // this revision's line threads, keyed by path, side and line
        $byLine = [];
        foreach ($this->threads($comments) as $th) {
            $c = $th['root'];
            if ($c['path'] !== '' && $c['revision'] === $rev && $since === 0) {
                $byLine[$c['path'] . "\0" . $c['side'] . "\0" . $c['line']][] = $th;
            }
        }

        $files = [];
        $added = 0;
        $removed = 0;
        foreach ($diff['files'] as $fi => $f) {
            $rows = [];
            foreach ($f['lines'] as $l) {
                $side = $l['kind'] === 'del' ? 'old' : 'new';
                $num  = $side === 'old' ? $l['old'] : $l['new'];
                $anchor = 'f' . $fi . '-' . ($side === 'old' ? 'o' : 'n') . $num;
                $key = $f['path'] . "\0" . $side . "\0" . $num;
                $threads = [];
                foreach ($byLine[$key] ?? [] as $th) {
                    $threads[] = $this->threadView($repo, $patch, $th['root'], $th['replies'], false);
                }
                $lineable = in_array($l['kind'], ['add', 'del', 'ctx'], true);
                $rows[] = [
                    'kind'    => 'd-' . $l['kind'],
                    'is_hunk' => $l['kind'] === 'hunk',
                    'old'     => $l['old'] > 0 ? $l['old'] : '',
                    'new'     => $l['new'] > 0 ? $l['new'] : '',
                    'sign'    => match ($l['kind']) { 'add' => '+', 'del' => '-', default => ' ' },
                    'text'    => $l['text'],
                    'anchor'  => $lineable ? $anchor : '',
                    'comment_url' => $commenting && $lineable
                        ? $this->patchUrl($repo, $patch['number'], ['tab' => 'files', 'rev' => $rev, 'cpath' => $f['path'], 'cside' => $side, 'cline' => $num]) . '#cform'
                        : '',
                    'threads' => $threads,
                    'has_threads' => $threads !== [],
                    'form_here' => $commenting && $lineable && $cpath === $f['path'] && $cside === $side && $cline === $num,
                    'path'    => $f['path'],
                    'side'    => $side,
                    'line'    => $num,
                ];
            }
            $added += $f['added'];
            $removed += $f['removed'];
            $files[] = [
                'path'     => $f['path'],
                'renamed'  => $f['status'] === 'renamed' ? $f['old_path'] : '',
                'status'   => $this->t->t('gitpatches.file.' . $f['status']),
                'added'    => $f['added'],
                'removed'  => $f['removed'],
                'binary'   => $f['binary'],
                'rows'     => $rows,
                'anchor'   => 'f' . $fi,
            ];
        }
        $this->ctx->set('files', $files);
        $this->ctx->set('has_files', $files !== []);
        $this->ctx->set('diff_unavailable', !$diff['ok']);
        $this->ctx->set('diff_truncated', $diff['truncated']);
        $this->ctx->set('diff_stat', $this->t->t('gitpatches.diff_stat', ['files' => count($files), 'added' => $added, 'removed' => $removed]));
        $this->ctx->set('since', $since);
        $this->ctx->set('since_note', $since > 0 ? $this->t->t('gitpatches.since_note', ['since' => $since, 'rev' => $rev]) : '');
        $this->ctx->set('full_url', $this->patchUrl($repo, $patch['number'], ['tab' => 'files', 'rev' => $rev]));
        $this->ctx->set('since_url', $rev > 1 && $since === 0
            ? $this->patchUrl($repo, $patch['number'], ['tab' => 'files', 'rev' => $rev, 'since' => $rev - 1]) : '');
        $this->ctx->set('line_hint', $commenting ? $this->t->t('gitpatches.line_hint') : '');
    }

    /**
     * Comments grouped into threads: each first comment with its replies.
     *
     * @param list<PatchComment> $comments
     * @return list<array{root:PatchComment, replies:list<PatchComment>}>
     */
    private function threads(array $comments): array
    {
        $roots = [];
        $replies = [];
        foreach ($comments as $c) {
            if ($c['parent_id'] > 0) {
                $replies[$c['parent_id']][] = $c;
            } else {
                $roots[] = $c;
            }
        }
        return array_map(static fn (array $r): array => ['root' => $r, 'replies' => $replies[$r['id']] ?? []], $roots);
    }

    /**
     * @param Repo               $repo
     * @param Patch              $patch
     * @param PatchComment       $root
     * @param list<PatchComment> $replies
     * @return array<string,mixed>
     */
    private function threadView(array $repo, array $patch, array $root, array $replies, bool $withPlace): array
    {
        $list = [];
        foreach (array_merge([$root], $replies) as $c) {
            $list[] = ['author' => $this->who($c['author_name']), 'created' => $c['created_at'], 'body' => $c['body'], 'id' => $c['id']];
        }
        $place = '';
        $placeUrl = '';
        if ($withPlace && $root['path'] !== '') {
            $place = $this->t->t('gitpatches.on_line', ['path' => $root['path'], 'line' => $root['line'],
                                                         'side' => $this->t->t('gitpatches.side.' . $root['side']), 'rev' => $root['revision']]);
            $placeUrl = $this->patchUrl($repo, $patch['number'], ['tab' => 'files', 'rev' => $root['revision']]) . '#c' . $root['id'];
        }
        return ['root_id' => $root['id'], 'comments' => $list, 'place' => $place, 'place_url' => $placeUrl,
                'has_place' => $place !== '', 'can_reply' => $this->session->isLoggedIn()];
    }

    /**
     * @param Repo                $repo
     * @param array<string,mixed> $posted
     */
    private function process(array $repo, array $posted): ?string
    {
        $csrf = $this->csrf->verify(self::FORM, self::mStr($posted, '_csrf', ''));
        if (!$csrf->isOk() || !$this->session->isLoggedIn()) {
            $csrf->drainTo($this->collector);
            $this->flash->set('error', $this->t->t('gitissues.error.csrf'));
            return null;
        }
        $uid    = $this->session->userId();
        $staff  = $this->staff();
        $action = self::mStr($posted, 'action', '');
        if ($action === 'open') {
            $useUrl = self::mStr($posted, 'source_kind') === 'url';
            [$err, $number] = $this->service->open(
                $repo, $uid, self::mStr($posted, 'title'), self::mStr($posted, 'body'),
                $useUrl ? '' : self::mStr($posted, 'from'), $useUrl ? self::mStr($posted, 'url') : '',
                self::mStr($posted, 'branch'), self::mStr($posted, 'target'),
            );
            if ($err !== '') {
                $this->flash->set('error', $this->message($err));
                return null;
            }
            $this->flash->set('success', $this->t->t('gitpatches.opened', ['number' => $number]));
            return $this->patchUrl($repo, $number);
        }
        $patch = $this->patches->patch($repo['id'], self::mInt($posted, 'number', 0));
        if ($patch === null) {
            return null;
        }
        $back = null;
        $err = match ($action) {
            'update'  => $this->service->update($repo, $patch, $uid, $staff),
            'close'   => $this->service->setState($repo, $patch, $uid, $staff, 'closed'),
            'reopen'  => $this->service->setState($repo, $patch, $uid, $staff, 'open'),
            'review'  => $this->service->review($repo, $patch, $uid, $staff, self::mInt($posted, 'revision', 0),
                                                self::mStr($posted, 'verdict'), self::mStr($posted, 'body')),
            'merge'   => $this->service->merge($repo, $patch, $uid, $this->session->username(), $staff,
                                               self::mStr($posted, 'method') === 'ff', self::mInt($posted, 'revision', 0),
                                               self::mStr($posted, 'expected_head'), self::mStr($posted, 'expected_target')),
            'comment' => $this->service->comment($repo, $patch, $uid, self::mStr($posted, 'body'),
                                                 self::mInt($posted, 'revision', 0), self::mStr($posted, 'path'),
                                                 self::mStr($posted, 'side'), self::mInt($posted, 'line', 0),
                                                 self::mInt($posted, 'parent', 0)),
            default   => 'error',
        };
        if ($action === 'comment' && $err === '' && self::mStr($posted, 'path') !== '') {
            // back to the line, without the open form
            $back = $this->patchUrl($repo, $patch['number'], ['tab' => 'files', 'rev' => self::mInt($posted, 'revision', 0)]);
        }
        if ($err === 'unchanged') {
            $this->flash->set('notice', $this->t->t('gitpatches.error.unchanged'));
            return null;
        }
        $this->flash->set($err === '' ? 'success' : 'error', $err === '' ? $this->t->t('gitpatches.saved.' . $action) : $this->message($err));
        return $back;
    }

    /** A service error as a message; 'fetch:…' and 'merge:…' carry gitweb's words. */
    private function message(string $err): string
    {
        if (str_starts_with($err, 'fetch:') || str_starts_with($err, 'merge:')) {
            [$kind, $detail] = explode(':', $err, 2);
            return $this->t->t('gitpatches.error.' . $kind, ['detail' => mb_substr($detail, 0, 200)]);
        }
        return $this->t->t('gitpatches.error.' . $err, ['max' => PatchService::MAX_OPEN]);
    }

    /** @param Patch $patch */
    private function route(array $patch): string
    {
        $from = $patch['source_url'] !== '' ? $patch['source_url'] : ($patch['source_dir'] !== '' ? $patch['source_dir'] : '?');
        return $from . ' ' . $patch['source_branch'] . ' → ' . $patch['target_branch'];
    }

    private function who(string $name): string
    {
        return $name !== '' ? $name : $this->t->t('gitissues.deleted_account');
    }

    /**
     * @param Repo                      $repo
     * @param array<string,string|int>  $extra
     */
    private function patchUrl(array $repo, int $number, array $extra = []): string
    {
        return $this->urlGen->toPage($this->slug, ['repo' => $repo['dir'], 'n' => $number] + $extra);
    }

    private function labelsText(): void
    {
        foreach ([
            'heading', 'new', 'none', 'by', 'updated', 'comments', 'revisions', 'login_to', 'back_list', 'back_repo',
            'title', 'body', 'body_hint', 'source', 'source_repo', 'source_url', 'source_url_hint', 'no_sources',
            'branch', 'target', 'submit', 'opened_by', 'revision', 'update', 'update_hint', 'close', 'reopen',
            'merged_as', 'state_unavailable', 'conflicting', 'approved', 'not_approved', 'merge', 'merge_go',
            'method_merge', 'method_ff', 'review', 'review_hint', 'approve', 'request_changes', 'review_go',
            'comment', 'comment_go', 'reply', 'reply_go', 'line_comment', 'cancel', 'no_commits', 'no_files',
            'diff_unavailable', 'diff_truncated', 'binary', 'renamed_from', 'show_full', 'show_since', 'prev', 'next',
            'latest_only', 'old_line', 'new_line', 'jump',
        ] as $k) {
            $this->ctx->set('lbl_' . $k, $this->t->t('gitpatches.' . $k));
        }
    }
}
