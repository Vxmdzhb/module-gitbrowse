<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Controller;

use AstrX\GitBrowse\Forge\ForgeService;
use AstrX\GitBrowse\Forge\ForgeRepository;
use AstrX\GitBrowse\GitBrowseConfig;
use AstrX\Http\Request;
use AstrX\Kernel\AbstractController;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;

/**
 * /git-auth: gitweb asks whether a push is allowed. A POST with the forge
 * secret in X-Forge-Secret and `repo`, `user`, `token` in the body; 200 with
 * the account's username when the push is allowed (ForgeService::authorizePush),
 * 403 otherwise, 404 when the forge is off. Plain text, no page around it.
 */
final class GitAuthController extends AbstractController
{
    public function __construct(
        DiagnosticsCollector            $collector,
        private readonly Request        $request,
        private readonly GitBrowseConfig $config,
        private readonly ForgeService   $forge,
        private readonly ForgeRepository $repos,
    ) {
        parent::__construct($collector);
    }

    /** @return Result<mixed> */
    public function handle(): Result
    {
        if (!self::secretOk($this->config, $this->request)) {
            self::reply($this->config->forgeEnabled() ? 403 : 404, "no\n");
            exit;
        }
        if (self::bodyStr($this->request, 'op') === 'visibility') {
            $requested = explode(',', self::bodyStr($this->request, 'repos'));
            self::reply(200, implode("\n", array_intersect($requested, $this->repos->publicDirs())));
            exit;
        }
        $who = $this->forge->authorizePush(
            self::bodyStr($this->request, 'repo'),
            self::bodyStr($this->request, 'user'),
            self::bodyStr($this->request, 'token'),
        );
        self::reply($who === null ? 403 : 200, ($who ?? 'no') . "\n");
        exit;
    }

    /** A POST carrying the forge secret, with the forge on. */
    public static function secretOk(GitBrowseConfig $config, Request $request): bool
    {
        $given = $request->headers()->get('X-Forge-Secret') ?? '';
        return $config->forgeEnabled()
            && $request->method()->value === 'POST'
            && $given !== ''
            && hash_equals($config->forgeSecret(), $given);
    }

    public static function reply(int $status, string $body, string $type = 'text/plain; charset=utf-8'): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($status);
        header('Content-Type: ' . $type);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo $body;
    }

    private static function bodyStr(Request $request, string $key): string
    {
        $v = $request->body()->get($key);
        return is_string($v) ? $v : '';
    }
}
