<?php

namespace Argos\Core;

/** Everything that leaves the app goes through here. */
final class Sanitizer
{
    private const SECRETS = [
        '/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i' => 'Bearer [token]',
        '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*/' => '[jwt]',
        '/\bargos_ing_[A-Za-z0-9_-]+/' => '[token]',
        '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/' => '[email]',
        // key=value, key: value, "key":"value" and the same escaped inside another string. `Token::find()` is not one.
        '/([\w-]*(?:password|passwd|pwd|contrase(?:ñ|n)a|token|secret|api[_-]?key|authorization|cookie|signature|firma|llave)[\w-]*)(\\\\?["\']?\s*[:=](?![:>=])\s*)(\\\\"[^"\\\\]*(?:\\\\")?|"(?:[^"\\\\]|\\\\.)*"?|\'[^\']*\'?|[^\s,;&}\]\'"]+)/iu' => '$1$2[hidden]',
        '/(?<![A-Za-z])(pin|nip|otp)(?![A-Za-z])(\\\\?["\']?\s*[:=](?![:>=])\s*)["\']?[^\s,;&}\]\'"]+["\']?/i' => '$1$2[hidden]',
        '/(\b[a-z][a-z0-9+.-]*:\/\/)[^\/\s:@]+:[^\/\s@]+@/i' => '$1[hidden]@',
        '/(\bhttps?:\/\/[^\s?#"\']+)\?[^\s"\']*/i' => '$1',
        '/\b\d{13,19}\b/' => '[number]',
    ];

    public static function text(?string $value, int $max): string
    {
        $value = mb_scrub(str_replace("\0", '', (string) $value), 'UTF-8');
        $value = (string) preg_replace(array_keys(self::SECRETS), array_values(self::SECRETS), $value);

        return mb_substr($value, 0, $max, 'UTF-8');
    }

    /** Exception message without the SQL and values that database errors embed. */
    public static function message(string $message, int $max = 1000): string
    {
        $message = (string) preg_replace('/\s*\((?:Connection: [^,]*, (?:[^()]*, )?)?SQL: .*\)\s*$/s', '', $message);
        if (strpos($message, 'SQLSTATE[') !== false) {
            $message = (string) preg_replace('/\s*DETAIL:.*$/s', '', $message);
            $message = (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'/s", "'?'", $message);
            $message = (string) preg_replace('/(invalid input [^:]*: )"[^"]*"/i', '$1"?"', $message);
        }

        return self::text($message, $max);
    }

    /** Stack without call arguments. */
    public static function trace(\Throwable $e, string $basePath, int $max = 8000): string
    {
        $lines = [];
        foreach (array_slice($e->getTrace(), 0, 40) as $i => $frame) {
            $where = isset($frame['file']) ? self::path($frame['file'], $basePath).'('.($frame['line'] ?? 0).')' : '[internal]';
            $lines[] = '#'.$i.' '.$where.': '.($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? '').'()';
        }

        return self::text(implode("\n", $lines), $max);
    }

    public static function path(string $file, string $basePath): string
    {
        $base = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR;

        return strncmp($file, $base, strlen($base)) === 0 ? substr($file, strlen($base)) : $file;
    }

    /** SQL with every literal replaced by `?`. Outside MySQL, double quotes are identifiers and stay. */
    public static function sql(string $sql, string $driver, int $max = 1500): string
    {
        $quoted = $driver === 'mysql' || $driver === 'mariadb'
            ? "/'(?:[^'\\\\]|\\\\.|'')*'|\"(?:[^\"\\\\]|\\\\.|\"\")*\"/s"
            : "/'(?:[^'\\\\]|\\\\.|'')*'|\\$([A-Za-z_]*)\\$.*?\\$\\1\\$/s";
        // Strings first (they may contain comment markers), then comments.
        $sql = (string) preg_replace($quoted, '?', $sql);
        $sql = (string) preg_replace(['#/\*.*?\*/#s', '/(--|#(?![>-]))[^\n]*/'], ' ', $sql);
        $sql = (string) preg_replace('/\b0x[0-9a-fA-F]+\b/', '?', $sql);
        $sql = (string) preg_replace('/(?<![\w`."$])-?\d+(?:\.\d+)?(?![\w`"])/', '?', $sql);
        $sql = (string) preg_replace('/\bIN\s*\(\s*\?(?:\s*,\s*\?)+\s*\)/i', 'in (?)', $sql);
        $sql = (string) preg_replace('/\s+/', ' ', $sql);

        return mb_substr(trim($sql), 0, $max, 'UTF-8');
    }

    /** IPv4 to /24 and IPv6 to /48: the full address never leaves. */
    public static function ip(?string $ip): ?string
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $bin = (string) inet_pton($ip);
        if (strncmp($bin, str_repeat("\0", 10)."\xff\xff", 12) === 0) {
            $bin = substr($bin, 12);
        }
        $keep = strlen($bin) === 4 ? 3 : 6;

        return inet_ntop(substr($bin, 0, $keep).str_repeat("\0", strlen($bin) - $keep)) ?: null;
    }

    /** `/invoices/{id?}` to `/invoices/:id`. */
    public static function route(string $uri): string
    {
        $uri = '/'.ltrim((string) preg_replace('/\{(\w+)(?::\w+)?\??\}/', ':$1', $uri), '/');

        return mb_substr($uri, 0, 200, 'UTF-8');
    }

    /** Internal ids only: anything that looks like an email is dropped. */
    public static function userId($id): ?string
    {
        if (! is_scalar($id)) {
            return null;
        }
        $id = (string) $id;

        return $id !== '' && strpos($id, '@') === false ? mb_substr($id, 0, 64, 'UTF-8') : null;
    }
}
