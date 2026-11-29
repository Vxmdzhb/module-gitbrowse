<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Controller;

use AstrX\Admin\AdminPermission;
use AstrX\Admin\AuditLogger;
use AstrX\Auth\Gate;
use AstrX\Config\ConfigDomain;
use AstrX\Config\ConfigWriter;
use AstrX\Csrf\CsrfHandler;
use AstrX\GitBrowse\GitBrowseClient;
use AstrX\GitBrowse\GitBrowseConfig;
use AstrX\Http\Request;
use AstrX\Http\Response;
use AstrX\I18n\Translator;
use AstrX\Kernel\AbstractController;
use AstrX\Page\Page;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;
use AstrX\Routing\UrlGenerator;
use AstrX\Session\FlashBag;
use AstrX\Session\PrgHandler;
use AstrX\Template\TemplateVars;

/**
 * Admin → Git server: which gitweb server the site's git browser reads, how
 * visitors reach it for `git clone`, and the account when gitweb runs with
 * --auth; and the forge: whether members own repositories there, the secret
 * shared with gitweb, who may create them and how many, mirrors, webhooks.
 * Saved to GitBrowse.config.php; the page then checks the connection by
 * listing the server's repositories.
 *
 * ADMIN-only (AdminPermission::ACCESS, like the engine status page).
 */
#[ConfigDomain('GitBrowseConfig', file: 'GitBrowse')]
final class AdminConfigGitBrowseController extends AbstractController
{
    private const FORM = 'admin_config_gitbrowse';

    public function __construct(
        DiagnosticsCollector             $collector,
        private readonly TemplateVars    $ctx,
        private readonly Request         $request,
        private readonly ConfigWriter    $writer,
        private readonly Gate            $gate,
        private readonly CsrfHandler     $csrf,
        private readonly PrgHandler      $prg,
        private readonly FlashBag        $flash,
        private readonly Page            $page,
        private readonly UrlGenerator    $urlGen,
        private readonly Translator      $t,
        private readonly AuditLogger     $audit,
        private readonly GitBrowseConfig $config,
        private readonly GitBrowseClient $client,
    ) {
        parent::__construct($collector);
    }

    public function handle(): Result
    {
        if ($this->gate->cannot(AdminPermission::ACCESS)) {
            http_response_code(403);
            return $this->ok();
        }
        $this->t->load('GitBrowse');

        $urlId   = $this->page->i18n ? $this->t->t($this->page->urlId, fallback: $this->page->urlId) : $this->page->urlId;
        $selfUrl = $this->urlGen->toPage($urlId);

        $prgToken = $this->request->query()->get($this->prg->tokenQueryKey());
        if (is_string($prgToken) && $prgToken !== '') {
            $this->save($prgToken);
            Response::redirect($selfUrl)->send()->drainTo($this->collector);
            exit;
        }

        $repos = $this->client->repos();
        $this->ctx->set('csrf_token',   $this->csrf->generate(self::FORM));
        $this->ctx->set('prg_id',       $this->prg->createId($selfUrl));
        $this->ctx->set('cfg_api_url',  $this->config->apiUrl());
        $this->ctx->set('cfg_public_url', $this->config->publicUrl());
        $this->ctx->set('cfg_auth_user', $this->config->authUser());
        $this->ctx->set('cfg_has_password', $this->config->authPassword() !== '');
        $this->ctx->set('cfg_timeout',  $this->config->timeoutSeconds());
        $this->ctx->set('cfg_forge_enabled', $this->config->forgeEnabled());
        $this->ctx->set('cfg_has_secret',    $this->config->forgeSecret() !== '');
        $this->ctx->set('cfg_min_trust',     $this->config->forgeMinTrust());
        $this->ctx->set('cfg_max_repos',     $this->config->forgeMaxRepos());
        $this->ctx->set('cfg_mirrors',       $this->config->forgeMirrors());
        $this->ctx->set('cfg_webhooks',      $this->config->webhooksEnabled());
        $this->ctx->set('cfg_webhook_proxy', $this->config->webhookProxy());
        $this->ctx->set('curl_missing',      !function_exists('curl_init'));
        $this->ctx->set('forge_args',        $this->t->t('admin.gitbrowse.forge_args'));
        $this->ctx->set('status_ok',    $repos['ok']);
        $this->ctx->set('status_text',  $repos['ok']
            ? $this->t->t('admin.gitbrowse.connected', ['count' => count($repos['repos'])])
            : $this->t->t('admin.gitbrowse.unreachable', ['url' => $this->config->apiUrl()]));
        foreach ([
            'heading', 'intro', 'api_url', 'api_url_hint', 'public_url', 'public_url_hint', 'auth',
            'auth_hint', 'auth_user', 'auth_password', 'password_keep', 'timeout', 'save', 'status',
            'forge', 'forge_intro', 'forge_enabled', 'forge_secret', 'forge_secret_hint', 'forge_secret_keep',
            'forge_generate', 'forge_min_trust', 'forge_max_repos', 'forge_mirrors', 'webhooks', 'webhook_proxy',
            'webhook_proxy_hint', 'curl_missing',
        ] as $key) {
            $this->ctx->set('lbl_' . $key, $this->t->t('admin.gitbrowse.' . $key));
        }
        return $this->ok();
    }

    private function save(string $prgToken): void
    {
        $posted = $this->prg->pull($prgToken) ?? [];
        $csrf = $this->csrf->verify(self::FORM, self::mStr($posted, '_csrf', ''));
        if (!$csrf->isOk()) {
            $csrf->drainTo($this->collector);
            return;
        }
        $api    = GitBrowseConfig::httpUrl(self::mStr($posted, 'api_url'));
        $proxy  = trim(self::mStr($posted, 'webhook_proxy'));
        if ($proxy !== '' && GitBrowseConfig::proxyUrl($proxy) === null) {
            $this->flash->set('error', $this->t->t('admin.gitbrowse.bad_proxy'));
            return;
        }
        $public = trim(self::mStr($posted, 'public_url'));
        if ($api === null || ($public !== '' && GitBrowseConfig::httpUrl($public) === null)) {
            $this->flash->set('error', $this->t->t('admin.gitbrowse.bad_url'));
            return;
        }
        $values = [
            'api_url'         => $api,
            'public_url'      => $public === '' ? '' : (string) GitBrowseConfig::httpUrl($public),
            'auth_user'       => trim(self::mStr($posted, 'auth_user')),
            'timeout_seconds' => max(1, min(10, self::mInt($posted, 'timeout_seconds', GitBrowseConfig::DEFAULT_TIMEOUT))),
            'forge_enabled'    => self::mBool($posted, 'forge_enabled'),
            'forge_min_trust'  => max(0, min(3, self::mInt($posted, 'forge_min_trust', 1))),
            'forge_max_repos'  => max(0, min(1000, self::mInt($posted, 'forge_max_repos', 10))),
            'forge_mirrors'    => self::mBool($posted, 'forge_mirrors'),
            'webhooks_enabled' => self::mBool($posted, 'webhooks_enabled'),
            'webhook_proxy'    => $proxy === '' ? '' : (string) GitBrowseConfig::proxyUrl($proxy),
        ];
        // The secret: a new one when asked to generate, the typed one when
        // given, otherwise the saved one stays.
        $secret = trim(self::mStr($posted, 'forge_secret'));
        if (self::mBool($posted, 'forge_generate')) {
            $values['forge_secret'] = bin2hex(random_bytes(24));
        } elseif ($secret !== '') {
            if (strlen($secret) < 16 || preg_match('/^[\x21-\x7e]+$/', $secret) !== 1) {
                $this->flash->set('error', $this->t->t('admin.gitbrowse.bad_secret'));
                return;
            }
            $values['forge_secret'] = $secret;
        }
        if ($values['forge_enabled'] && ($values['forge_secret'] ?? $this->config->forgeSecret()) === '') {
            $this->flash->set('error', $this->t->t('admin.gitbrowse.need_secret'));
            return;
        }
        // An empty password field keeps the saved one; clearing the user clears both.
        $password = self::mStr($posted, 'auth_password');
        if ($values['auth_user'] === '') {
            $values['auth_password'] = '';
        } elseif ($password !== '') {
            $values['auth_password'] = $password;
        }
        $r = $this->writer->write('GitBrowse', ['GitBrowseConfig' => $values]);
        $r->drainTo($this->collector);
        if ($r->isOk()) {
            $this->flash->set('success', $this->t->t('admin.config.saved'));
            $this->audit->log('config.save', 'GitBrowse.config.php')->drainTo($this->collector);
        }
    }
}
