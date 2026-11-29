<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Controller;

use AstrX\Admin\AdminPermission;
use AstrX\Auth\Gate;
use AstrX\Csrf\CsrfHandler;
use AstrX\GitBrowse\Forge\ForgeRepository;
use AstrX\GitBrowse\Forge\ForgeService;
use AstrX\GitBrowse\GitBrowseConfig;
use AstrX\Http\Request;
use AstrX\Http\Response;
use AstrX\I18n\Translator;
use AstrX\Kernel\AbstractController;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;
use AstrX\Routing\UrlGenerator;
use AstrX\Session\FlashBag;
use AstrX\Session\PrgHandler;
use AstrX\Template\TemplateVars;
use AstrX\User\Community\TrustService;
use AstrX\User\UserSession;

/**
 * Your repositories (the user menu's "Repositories"): the ones you own on the
 * git server, a form to create one or a pull mirror, and your push tokens.
 * `?repo=<id>` opens one repository's settings: its description and
 * visibility, its labels, its webhooks, a mirror's last fetch, and deleting
 * it. Members only; staff can open anyone's settings. No JavaScript, PRG +
 * CSRF.
 *
 * @phpstan-import-type Repo from ForgeRepository
 */
final class GitForgeController extends AbstractController
{
    private const string FORM = 'git_forge';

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
        private readonly GitBrowseConfig $config,
    ) {
        parent::__construct($collector);
    }

    /** @return Result<mixed> */
    public function handle(): Result
    {
        $this->t->load('GitBrowse');
        if (!$this->session->isLoggedIn()) {
            Response::redirect($this->urlGen->toPage($this->t->t('WORDING_LOGIN')))->send()->drainTo($this->collector);
            exit;
        }
        $this->slug = $this->t->t('WORDING_GIT_FORGE');
        $repoId  = self::queryInt($this->request, 'repo');
        $selfUrl = $this->urlGen->toPage($this->slug, $repoId > 0 ? ['repo' => $repoId] : []);

        $prgToken = $this->request->query()->get($this->prg->tokenQueryKey());
        if (is_string($prgToken) && $prgToken !== '') {
            $next = $this->process($this->prg->pull($prgToken) ?? []);
            Response::redirect($next ?? $selfUrl)->send()->drainTo($this->collector);
            exit;
        }

        $this->ctx->set('form_action', $selfUrl);
        $this->ctx->set('prg_id',      $this->prg->createId($selfUrl));
        $this->ctx->set('csrf_token',  $this->csrf->generate(self::FORM));
        $this->ctx->set('home_url',    $this->urlGen->toPage($this->slug));
        $this->ctx->set('forge_on',    $this->forge->enabled());

        $repo = $repoId > 0 ? $this->repos->repoById($repoId) : null;
        if ($repo !== null && ForgeService::canManage($repo, $this->session->userId(), $this->staff())) {
            $this->settingsView($repo);
        } else {
            if ($repoId > 0) {
                http_response_code(404);
            }
            $this->homeView();
        }
        $this->labels();
        return $this->ok();
    }

    private function staff(): bool
    {
        return $this->gate->can(AdminPermission::ACCESS);
    }

    private function username(): string
    {
        return $this->session->username();
    }

    // ── views ────────────────────────────────────────────────────────────────

    private function homeView(): void
    {
        $uid  = $this->session->userId();
        $rows = [];
        foreach ($this->repos->reposOf($uid) as $r) {
            $rows[] = $this->repoRow($r);
        }
        $this->ctx->set('view_home', true);
        $this->ctx->set('repos', $rows);
        $this->ctx->set('has_repos', $rows !== []);

        $why = $this->forge->cannotCreate($uid, $this->username());
        $this->ctx->set('can_create', $why === '');
        if ($why !== '') {
            $this->t->load('User');
            $this->ctx->set('cannot_create', $this->t->t('gitforge.cannot.' . $why, [
                'level' => $this->t->t(TrustService::NAME_KEYS[$this->config->forgeMinTrust()] ?? ''),
                'count' => $this->config->forgeMaxRepos(),
            ]));
        }
        $this->ctx->set('mirrors_on', $this->config->forgeMirrors());

        $tokens = [];
        foreach ($this->repos->tokensOf($uid) as $tk) {
            $tokens[] = $tk + ['never' => $tk['last_used_at'] === ''];
        }
        $this->ctx->set('tokens', $tokens);
        $this->ctx->set('has_tokens', $tokens !== []);
        $this->ctx->set('push_help', $this->t->t('gitforge.push_help', [
            'url'  => $this->cloneUrl($this->username() . '.NAME'),
            'user' => $this->username(),
        ]));
    }

    /** @param Repo $repo */
    private function settingsView(array $repo): void
    {
        $this->ctx->set('view_settings', true);
        $this->ctx->set('repo', [$this->repoRow($repo)]);   // a one-item list for the section
        $this->ctx->set('repo_id', $repo['id']);
        $this->ctx->set('repo_description', $repo['description']);
        $this->ctx->set('is_public', $repo['visibility'] === 'public');
        $this->ctx->set('is_mirror', $repo['mirror_url'] !== '');
        if ($repo['mirror_url'] !== '') {
            $status = $this->forge->mirrorStatus($repo);
            [$when, $what] = array_pad(explode(' ', $status, 2), 2, '');
            $this->ctx->set('mirror_status', $status === '' ? $this->t->t('gitforge.mirror.never')
                : (ctype_digit($when) ? gmdate('Y-m-d H:i', (int) $when) . ' UTC — ' . $what : $status));
        }
        $this->ctx->set('labels', $this->repos->labels($repo['id']));
        $hooks = [];
        foreach ($this->repos->webhooks($repo['id']) as $h) {
            $hooks[] = [
                'id'      => $h['id'],
                'url'     => $h['url'],
                'secret'  => $h['secret'],
                'events'  => implode(', ', $h['events']),
                'last'    => $h['last_at'] === '' ? $this->t->t('gitforge.hooks.never')
                    : $h['last_at'] . ' — ' . ($h['last_error'] === '' ? (string) $h['last_status'] : $h['last_error']),
            ];
        }
        $this->ctx->set('hooks', $hooks);
        $this->ctx->set('has_hooks', $hooks !== []);
        $this->ctx->set('hooks_on', $this->config->webhooksEnabled());
        $this->ctx->set('delete_hint', $this->t->t('gitforge.delete.hint', ['name' => $repo['name']]));
    }

    /**
     * @param Repo $r
     * @return array<string,mixed>
     */
    private function repoRow(array $r): array
    {
        return [
            'id'          => $r['id'],
            'name'        => $r['name'],
            'full_name'   => $r['owner_name'] . '/' . $r['name'],
            'description' => $r['description'],
            'unlisted'    => $r['visibility'] === 'unlisted',
            'mirror'      => $r['mirror_url'],
            'browse_url'  => $this->urlGen->toPage($this->t->t('WORDING_GITBROWSE'), ['repo' => $r['dir']]),
            'issues_url'  => $this->urlGen->toPage($this->t->t('WORDING_GIT_ISSUES'), ['repo' => $r['dir']]),
            'settings_url'=> $this->urlGen->toPage($this->slug, ['repo' => $r['id']]),
            'open_issues' => $r['open_issues'],
            'clone_url'   => $this->cloneUrl($r['dir']),
        ];
    }

    private function cloneUrl(string $dir): string
    {
        $base = $this->config->publicUrl();
        return $base === '' ? '' : $base . '/' . $dir;
    }

    // ── actions ──────────────────────────────────────────────────────────────

    /**
     * Run the posted action; where to go next (null: back where we were).
     *
     * @param array<string,mixed> $posted
     */
    private function process(array $posted): ?string
    {
        $csrf = $this->csrf->verify(self::FORM, self::mStr($posted, '_csrf', ''));
        if (!$csrf->isOk()) {
            $csrf->drainTo($this->collector);
            $this->flash->set('error', $this->t->t('gitforge.error.csrf'));
            return null;
        }
        $uid    = $this->session->userId();
        $action = self::mStr($posted, 'action', '');

        if ($action === 'create') {
            [$err, $detail] = $this->forge->create(
                $uid, $this->username(), self::mStr($posted, 'name', ''), self::mStr($posted, 'description', ''),
                self::mStr($posted, 'visibility', 'public'), self::mStr($posted, 'mirror_url', ''),
            );
            $this->report($err, 'gitforge.created', $detail);
            return null;
        }
        if ($action === 'token_new') {
            [$err, $token] = $this->forge->newToken($uid, self::mStr($posted, 'token_name', ''));
            if ($err === '') {
                $this->flash->set('success', $this->t->t('gitforge.token.created', ['token' => $token]));
            } else {
                $this->flash->set('error', $this->t->t('gitforge.error.' . $err));
            }
            return null;
        }
        if ($action === 'token_delete') {
            $ok = $this->repos->deleteToken(self::mInt($posted, 'token_id', 0), $uid);
            $this->flash->set($ok ? 'success' : 'error', $this->t->t($ok ? 'gitforge.token.deleted' : 'gitforge.error.error'));
            return null;
        }

        // The rest act on one repository you manage.
        $repo = $this->repos->repoById(self::mInt($posted, 'repo_id', 0));
        if ($repo === null || !ForgeService::canManage($repo, $uid, $this->staff())) {
            $this->flash->set('error', $this->t->t('gitforge.error.forbidden'));
            return $this->urlGen->toPage($this->slug);
        }
        switch ($action) {
            case 'update':
                $this->report($this->forge->update($repo, self::mStr($posted, 'description', ''), self::mStr($posted, 'visibility', 'public')), 'gitforge.saved');
                return null;
            case 'fetch':
                $this->report($this->forge->fetchMirror($repo), 'gitforge.mirror.fetching');
                return null;
            case 'label_add':
                $this->report($this->forge->addLabel($repo, self::mStr($posted, 'label', '')), 'gitforge.saved');
                return null;
            case 'label_delete':
                $this->report($this->repos->deleteLabel(self::mInt($posted, 'label_id', 0), $repo['id']) ? '' : 'error', 'gitforge.saved');
                return null;
            case 'hook_add':
                $events = array_values(array_filter(ForgeService::EVENTS, static fn (string $e): bool => self::mBool($posted, 'event_' . $e)));
                $err = $this->forge->addWebhook($repo, self::mStr($posted, 'hook_url', ''), $events);
                $this->report(str_starts_with($err, 'url:') ? 'hook_url' : $err, 'gitforge.saved', substr($err, 4));
                return null;
            case 'hook_delete':
                $this->report($this->repos->deleteWebhook(self::mInt($posted, 'hook_id', 0), $repo['id']) ? '' : 'error', 'gitforge.saved');
                return null;
            case 'delete':
                if (self::mStr($posted, 'confirm_name', '') !== $repo['name']) {
                    $this->flash->set('error', $this->t->t('gitforge.delete.unconfirmed'));
                    return null;
                }
                $err = $this->forge->delete($repo);
                $this->report($err, 'gitforge.deleted');
                return $err === '' ? $this->urlGen->toPage($this->slug) : null;
        }
        return null;
    }

    private function report(string $err, string $okKey, string $detail = ''): void
    {
        if ($err === '') {
            $this->flash->set('success', $this->t->t($okKey, ['name' => $detail]));
            return;
        }
        $msg = $this->t->t('gitforge.error.' . $err, [
            'level' => '', 'count' => $this->config->forgeMaxRepos(), 'detail' => $detail,
        ]);
        $this->flash->set('error', $msg);
    }

    private function labels(): void
    {
        foreach ([
            'heading', 'intro', 'off', 'yours', 'none', 'create', 'name', 'name_hint', 'description', 'visibility',
            'public', 'unlisted', 'unlisted_hint', 'mirror_url', 'mirror_hint', 'create_go', 'issues', 'settings',
            'browse', 'clone', 'tokens', 'tokens_intro', 'token_name', 'token_new', 'token_delete', 'token_created_at',
            'token_used', 'token_never', 'no_tokens', 'back', 'save', 'mirror_status', 'fetch_now', 'labels_heading',
            'label_add', 'label_delete', 'hooks_heading', 'hooks_intro', 'hook_url', 'hook_events', 'hook_add',
            'hook_delete', 'hook_secret', 'hook_last', 'hooks_off', 'delete_heading', 'delete_go', 'mirror_badge',
            'unlisted_badge',
        ] as $k) {
            $this->ctx->set('lbl_' . $k, $this->t->t('gitforge.' . $k));
        }
    }

}
