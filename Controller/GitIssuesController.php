<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Controller;

use AstrX\Admin\AdminPermission;
use AstrX\Auth\Gate;
use AstrX\Csrf\CsrfHandler;
use AstrX\GitBrowse\Forge\ForgeRepository;
use AstrX\GitBrowse\Forge\ForgeService;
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
 * A repository's issues, for the repositories members own (the forge).
 *
 *   ?repo=DIR[&state=open|closed][&label=ID][&page=N]   the list
 *   ?repo=DIR&new=1                                     a new issue (members)
 *   ?repo=DIR&n=NUMBER                                  one issue and its comments
 *
 * Anyone may read them; members may open issues and comment (links need the
 * trust level comments need); the repository's owner and staff label, assign,
 * close and reopen; an issue's author may close and reopen it too. Text is
 * shown as written, escaped, with its line breaks. No JavaScript, PRG + CSRF.
 *
 * @phpstan-import-type Repo from ForgeRepository
 * @phpstan-import-type Issue from ForgeRepository
 */
final class GitIssuesController extends AbstractController
{
    private const string FORM = 'git_issues';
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
        private readonly ForgeService    $forge,
        private readonly ForgeRepository $repos,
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
        $this->slug = $this->t->t('WORDING_GIT_ISSUES');
        $repo = $this->repos->repoByDir(self::queryStr($this->request, 'repo'));
        if ($repo === null) {
            return $this->notFound();
        }
        $number = self::queryInt($this->request, 'n');
        $isNew  = self::queryStr($this->request, 'new') === '1';
        $params = ['repo' => $repo['dir']] + ($number > 0 ? ['n' => $number] : []) + ($isNew ? ['new' => '1'] : []);
        $selfUrl = $this->urlGen->toPage($this->slug, $params);

        $prgToken = $this->request->query()->get($this->prg->tokenQueryKey());
        if (is_string($prgToken) && $prgToken !== '') {
            $next = $this->process($repo, $this->prg->pull($prgToken) ?? []);
            Response::redirect($next ?? $selfUrl)->send()->drainTo($this->collector);
            exit;
        }

        $member = $this->session->isLoggedIn();
        $this->ctx->set('member',      $member);
        $this->ctx->set('can_manage',  ForgeService::canManage($repo, $this->session->userId(), $this->staff()));
        $this->ctx->set('repo_name',   $repo['owner_name'] . '/' . $repo['name']);
        $this->ctx->set('repo_url',    $this->urlGen->toPage($this->t->t('WORDING_GITBROWSE'), ['repo' => $repo['dir']]));
        $this->ctx->set('list_url',    $this->urlGen->toPage($this->slug, ['repo' => $repo['dir']]));
        $this->ctx->set('new_url',     $this->urlGen->toPage($this->slug, ['repo' => $repo['dir'], 'new' => '1']));
        $this->ctx->set('login_url',   $this->urlGen->toPage($this->t->t('WORDING_LOGIN')));
        $this->ctx->set('form_action', $selfUrl);
        $this->ctx->set('prg_id',      $this->prg->createId($selfUrl));
        $this->ctx->set('csrf_token',  $this->csrf->generate(self::FORM));
        foreach (['list', 'issue', 'new'] as $v) {
            $this->ctx->set('view_' . $v, false);
        }

        if ($number > 0) {
            $issue = $this->repos->issue($repo['id'], $number);
            if ($issue === null) {
                return $this->notFound();
            }
            $this->issueView($repo, $issue);
        } elseif ($isNew && $member) {
            $this->ctx->set('view_new', true);
        } else {
            $this->listView($repo);
        }
        $this->labelsText();
        return $this->ok();
    }

    private function staff(): bool
    {
        return $this->gate->can(AdminPermission::ACCESS);
    }

    /** @param Repo $repo */
    private function listView(array $repo): void
    {
        $state = self::queryStr($this->request, 'state') === 'closed' ? 'closed' : 'open';
        $label = self::queryInt($this->request, 'label');
        $page  = max(1, self::queryInt($this->request, 'page'));
        $total = $this->repos->issueCount($repo['id'], $state, $label);
        $pages = max(1, intdiv($total + self::PAGE_SIZE - 1, self::PAGE_SIZE));
        $page  = min($page, $pages);
        $rows  = [];
        foreach ($this->repos->issues($repo['id'], $state, $label, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE) as $i) {
            $rows[] = [
                'number'   => $i['number'],
                'title'    => $i['title'],
                'url'      => $this->urlGen->toPage($this->slug, ['repo' => $repo['dir'], 'n' => $i['number']]),
                'author'   => $i['author_name'] !== '' ? $i['author_name'] : $this->t->t('gitissues.deleted_account'),
                'updated'  => $i['updated_at'],
                'comments' => $i['comments'],
                'labels'   => array_map(static fn (string $l): array => ['name' => $l], $i['labels']),
                'assignee' => $i['assignee_name'],
            ];
        }
        $base = ['repo' => $repo['dir']] + ($label > 0 ? ['label' => $label] : []);
        $filters = [];
        foreach ($this->repos->labels($repo['id']) as $l) {
            $filters[] = ['name' => $l['name'], 'current' => $l['id'] === $label,
                          'url' => $this->urlGen->toPage($this->slug, ['repo' => $repo['dir'], 'label' => $l['id']] + ($state === 'closed' ? ['state' => 'closed'] : []))];
        }
        $this->ctx->set('view_list',   true);
        $this->ctx->set('issues',      $rows);
        $this->ctx->set('has_issues',  $rows !== []);
        $this->ctx->set('state_open',  $state === 'open');
        $this->ctx->set('open_url',    $this->urlGen->toPage($this->slug, $base));
        $this->ctx->set('closed_url',  $this->urlGen->toPage($this->slug, $base + ['state' => 'closed']));
        $this->ctx->set('open_count',  $this->repos->issueCount($repo['id'], 'open', $label));
        $this->ctx->set('closed_count',$this->repos->issueCount($repo['id'], 'closed', $label));
        $this->ctx->set('label_filters', $filters);
        $this->ctx->set('has_label_filters', $filters !== []);
        $this->ctx->set('has_filter',  $label > 0);
        $this->ctx->set('prev_url',    $page > 1 ? $this->urlGen->toPage($this->slug, $base + ($state === 'closed' ? ['state' => 'closed'] : []) + ['page' => $page - 1]) : '');
        $this->ctx->set('next_url',    $page < $pages ? $this->urlGen->toPage($this->slug, $base + ($state === 'closed' ? ['state' => 'closed'] : []) + ['page' => $page + 1]) : '');
        $this->ctx->set('page_text',   $this->t->t('gitissues.page', ['page' => $page, 'pages' => $pages]));
    }

    /**
     * @param Repo  $repo
     * @param Issue $issue
     */
    private function issueView(array $repo, array $issue): void
    {
        $uid = $this->session->userId();
        $this->ctx->set('view_issue', true);
        // A one-item list: a section over an associative array would repeat
        // once per key.
        $this->ctx->set('issue', [[
            'number'   => $issue['number'],
            'title'    => $issue['title'],
            'body'     => $issue['body'],
            'open'     => $issue['state'] === 'open',
            'author'   => $issue['author_name'] !== '' ? $issue['author_name'] : $this->t->t('gitissues.deleted_account'),
            'created'  => $issue['created_at'],
            'closed'   => $issue['closed_at'],
            'assignee' => $issue['assignee_name'],
            'labels'   => array_map(static fn (string $l): array => ['name' => $l], $issue['labels']),
            'has_labels' => $issue['labels'] !== [],
        ]]);
        $comments = [];
        foreach ($this->repos->comments($issue['id']) as $c) {
            $comments[] = ['author' => $c['author_name'] !== '' ? $c['author_name'] : $this->t->t('gitissues.deleted_account'),
                           'created' => $c['created_at'], 'body' => $c['body']];
        }
        $this->ctx->set('comments', $comments);
        $own = $uid !== '' && $issue['author'] !== '' && hash_equals($issue['author'], $uid);
        $this->ctx->set('can_toggle', ForgeService::canManage($repo, $uid, $this->staff()) || $own);
        $chosen = $this->repos->issueLabelIds($issue['id']);
        $choices = [];
        foreach ($this->repos->labels($repo['id']) as $l) {
            $choices[] = ['id' => $l['id'], 'name' => $l['name'], 'checked' => in_array($l['id'], $chosen, true)];
        }
        $this->ctx->set('label_choices', $choices);
        $this->ctx->set('assignee_value', $issue['assignee_name']);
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
        $action = self::mStr($posted, 'action', '');
        if ($action === 'open') {
            [$err, $number] = $this->forge->openIssue($repo, $uid, self::mStr($posted, 'title', ''), self::mStr($posted, 'body', ''));
            if ($err !== '') {
                $this->flash->set('error', $this->t->t('gitissues.error.' . $err));
                return null;
            }
            $this->flash->set('success', $this->t->t('gitissues.opened', ['number' => $number]));
            return $this->urlGen->toPage($this->slug, ['repo' => $repo['dir'], 'n' => $number]);
        }
        $issue = $this->repos->issue($repo['id'], self::mInt($posted, 'number', 0));
        if ($issue === null) {
            return null;
        }
        $err = match ($action) {
            'comment' => $this->forge->comment($repo, $issue, $uid, self::mStr($posted, 'body', '')),
            'close'   => $this->forge->setState($repo, $issue, $uid, $this->staff(), 'closed'),
            'reopen'  => $this->forge->setState($repo, $issue, $uid, $this->staff(), 'open'),
            'triage'  => $this->forge->triage($repo, $issue, $uid, $this->staff(), self::ids($posted), self::mStr($posted, 'assignee', '')),
            default   => 'error',
        };
        $this->flash->set($err === '' ? 'success' : 'error', $this->t->t($err === '' ? 'gitissues.saved' : 'gitissues.error.' . $err));
        return null;
    }

    /**
     * The label ids ticked in the triage form (`label_<id>` = 1).
     *
     * @param array<string,mixed> $posted
     * @return list<int>
     */
    private static function ids(array $posted): array
    {
        $out = [];
        foreach ($posted as $k => $v) {
            if (preg_match('/^label_(\d{1,9})$/', $k, $m) === 1 && $v === '1') {
                $out[] = (int) $m[1];
            }
        }
        return $out;
    }

    private function labelsText(): void
    {
        foreach ([
            'heading', 'open', 'closed', 'new', 'none', 'by', 'updated', 'comments', 'assignee', 'labels',
            'title', 'body', 'body_hint', 'submit', 'comment', 'comment_go', 'close', 'reopen', 'triage',
            'triage_go', 'login_to', 'opened_by', 'closed_on', 'prev', 'next', 'all_labels', 'back_repo', 'back_list',
            'nobody',
        ] as $k) {
            $this->ctx->set('lbl_' . $k, $this->t->t('gitissues.' . $k));
        }
    }

}
