<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Forge;

use AstrX\GitBrowse\GitBrowseConfig;

/**
 * The site's side of gitweb's admin API (`POST /_forge/<op>`, see gitweb's
 * `forge` module): create, describe, delete and mirror repositories on the
 * git server, and fetch, inspect and merge patches. Every call carries the forge secret in X-Forge-Secret, goes to
 * the configured api_url only, never follows a redirect, and has a short
 * timeout.
 */
class ForgeAdminClient
{
    public function __construct(private readonly GitBrowseConfig $config) {}

    /**
     * Run one operation. `ok` false carries gitweb's error message, or ''
     * when gitweb could not be reached.
     *
     * @param array<string,string> $form
     * @param int $maxBytes the longest answer read (a diff can be long)
     * @param int $timeout  seconds to wait (0: the configured timeout, at least 10)
     * @return array{ok:bool, status:int, error:string, data:array<string,mixed>}
     */
    public function call(string $op, array $form, int $maxBytes = 65536, int $timeout = 0): array
    {
        if (preg_match('/^[a-z]{1,16}$/', $op) !== 1) {
            return ['ok' => false, 'status' => 0, 'error' => '', 'data' => []];
        }
        $body = http_build_query($form, '', '&', PHP_QUERY_RFC3986);
        $context = stream_context_create(['http' => [
            'method'          => 'POST',
            'timeout'         => $timeout > 0 ? $timeout : max(10, $this->config->timeoutSeconds()),
            'ignore_errors'   => true,
            'follow_location' => 0,
            'max_redirects'   => 0,
            'header'          => "Content-Type: application/x-www-form-urlencoded\r\n"
                . $this->config->authorizationHeader()
                . 'X-Forge-Secret: ' . $this->config->forgeSecret() . "\r\n"
                . "Connection: close\r\n",
            'content'         => $body,
        ]]);
        $raw = @file_get_contents($this->config->apiUrl() . '/_forge/' . $op, false, $context, 0, max(1024, $maxBytes));
        $lines = function_exists('http_get_last_response_headers')
            ? http_get_last_response_headers()
            : $http_response_header;
        $first  = is_array($lines) ? ($lines[0] ?? '') : '';
        $status = preg_match('#^HTTP/\S+\s+(\d{3})#', $first, $m) === 1 ? (int) $m[1] : 0;
        /** @var mixed $data */
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $data = is_array($data) ? $data : [];
        /** @var array<string,mixed> $data */
        $error = is_string($data['error'] ?? null) ? $data['error'] : '';
        return ['ok' => $status === 200, 'status' => $status, 'error' => $error, 'data' => $data];
    }
}
