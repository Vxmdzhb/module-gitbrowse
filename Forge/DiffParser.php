<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Forge;

/**
 * A unified diff (`git diff` output) read into files and numbered lines, so a
 * page can show each line with its old and new line numbers, give it an
 * anchor, and hang comments on it.
 *
 * A line is identified by its side and number: `new` and the new line number
 * for an added or unchanged line, `old` and the old number for a removed one.
 * That is what a line comment stores, so it stays on the same line however
 * the page lays the diff out.
 *
 * @phpstan-type DiffLine array{kind:string, old:int, new:int, text:string}
 * @phpstan-type DiffFile array{path:string, old_path:string, status:string, binary:bool,
 *     added:int, removed:int, lines:list<DiffLine>}
 */
final class DiffParser
{
    /** The most lines kept per file; the rest is cut. */
    public const int MAX_LINES_PER_FILE = 5000;

    /**
     * `kind` is `hunk` (the @@ header), `ctx`, `add`, `del` or `note`
     * ("\ No newline at end of file").
     *
     * @return list<DiffFile>
     */
    public static function parse(string $diff): array
    {
        $files = [];
        $cur = null;
        $old = 0;
        $new = 0;
        foreach (explode("\n", str_replace("\r\n", "\n", $diff)) as $line) {
            if (str_starts_with($line, 'diff --git ')) {
                if ($cur !== null) {
                    $files[] = $cur;
                }
                [$a, $b] = self::gitPaths(substr($line, 11));
                $cur = ['path' => $b, 'old_path' => $a, 'status' => 'modified', 'binary' => false,
                        'added' => 0, 'removed' => 0, 'lines' => []];
                continue;
            }
            if ($cur === null) {
                continue;
            }
            if (preg_match('/^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $line, $m) === 1) {
                $old = (int) $m[1];
                $new = (int) $m[2];
                if (count($cur['lines']) < self::MAX_LINES_PER_FILE) {
                    $cur['lines'][] = ['kind' => 'hunk', 'old' => 0, 'new' => 0, 'text' => $line];
                }
                continue;
            }
            if ($cur['lines'] === [] || $old === 0 && $new === 0) {
                // the extended header, before the first hunk
                match (true) {
                    str_starts_with($line, 'new file mode')     => $cur['status'] = 'added',
                    str_starts_with($line, 'deleted file mode') => $cur['status'] = 'deleted',
                    str_starts_with($line, 'rename from ')      => [$cur['status'], $cur['old_path']] = ['renamed', substr($line, 12)],
                    str_starts_with($line, 'rename to ')        => $cur['path'] = substr($line, 10),
                    str_starts_with($line, 'Binary files ')     => $cur['binary'] = true,
                    str_starts_with($line, '+++ b/')            => $cur['path'] = substr($line, 6),
                    str_starts_with($line, '--- a/')            => $cur['old_path'] = substr($line, 6),
                    default                                     => null,
                };
                continue;
            }
            $kind = match ($line[0] ?? '') {
                '+'  => 'add',
                '-'  => 'del',
                ' '  => 'ctx',
                '\\' => 'note',
                default => '',
            };
            if ($kind === '') {
                continue;
            }
            $row = ['kind' => $kind, 'old' => 0, 'new' => 0, 'text' => substr($line, 1)];
            if ($kind === 'add') {
                $row['new'] = $new++;
                $cur['added']++;
            } elseif ($kind === 'del') {
                $row['old'] = $old++;
                $cur['removed']++;
            } elseif ($kind === 'ctx') {
                $row['old'] = $old++;
                $row['new'] = $new++;
            }
            if (count($cur['lines']) < self::MAX_LINES_PER_FILE) {
                $cur['lines'][] = $row;
            }
        }
        if ($cur !== null) {
            $files[] = $cur;
        }
        return $files;
    }

    /**
     * Whether `$side`/`$line` names a line of `$file`.
     *
     * @param DiffFile $file
     */
    public static function hasLine(array $file, string $side, int $line): bool
    {
        if ($line <= 0) {
            return false;
        }
        foreach ($file['lines'] as $l) {
            if ($side === 'new' && $l['new'] === $line && $l['kind'] !== 'del') {
                return true;
            }
            if ($side === 'old' && $l['old'] === $line && $l['kind'] === 'del') {
                return true;
            }
        }
        return false;
    }

    /**
     * The two paths of a `diff --git a/x b/y` header. Unquoted paths with
     * spaces are split where the second half equals the first (the usual
     * case, a file that kept its name).
     *
     * @return array{0:string, 1:string}
     */
    private static function gitPaths(string $rest): array
    {
        if (preg_match('/^"a\/((?:[^"\\\\]|\\\\.)*)" "b\/((?:[^"\\\\]|\\\\.)*)"$/', $rest, $m) === 1) {
            return [stripcslashes($m[1]), stripcslashes($m[2])];
        }
        if (str_starts_with($rest, 'a/')) {
            $half = intdiv(strlen($rest) - 1, 2);
            $a = substr($rest, 2, $half - 2);
            $b = substr($rest, $half + 3);
            if ($a === $b) {
                return [$a, $b];
            }
            $parts = explode(' b/', substr($rest, 2), 2);
            return [$parts[0], $parts[1] ?? $parts[0]];
        }
        return [$rest, $rest];
    }
}
