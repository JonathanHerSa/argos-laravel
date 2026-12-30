<?php

namespace Argos\Core;

/**
 * Recognises a hostile request: a scanner looking for files the app does not have, or an evident injection attempt.
 * Deliberately narrow: Argos suspends networks that send these, so an ordinary 404 or a validation error never match.
 */
final class Suspicious
{
    /** Longer paths and queries are only inspected up to here. */
    private const LIMIT = 4096;

    /** Only looked at when no route of the app matched. The key is what travels as `route`. */
    private const PROBES = [
        '/.env' => '#(?:^|/)\.env(?:[._~-][\w.~-]*)?(?:/|$)#i',
        '/.git' => '#(?:^|/)\.git(?:/|-credentials$|config$)#i',
        '/.aws' => '#(?:^|/)\.aws(?:/|$)#i',
        '/.ssh' => '#(?:^|/)\.ssh(?:/|$)#i',
        '/.svn' => '#(?:^|/)\.(?:svn|hg)(?:/|$)#i',
        '/wp-admin' => '#(?:^|/)wp-(?:admin|includes|content)(?:/|$)#i',
        '/wp-login.php' => '#(?:^|/)wp-login\.php(?:/|$)#i',
        '/xmlrpc.php' => '#(?:^|/)xmlrpc\.php(?:/|$)#i',
        '/phpunit' => '#(?:^|/)(?:vendor/phpunit|eval-stdin\.php)(?:/|$)#i',
        '/phpmyadmin' => '#(?:^|/)phpmyadmin[\w.-]*(?:/|$)#i',
    ];

    private const INJECTIONS = [
        '#\$\{jndi:#i',
        '#<script(?=[\s/>])#i',
        // "union select" followed by what an injection puts there, so that a plain phrase does not count.
        '#\bunion(?:\s|/\*[^*]*\*/)+(?:all(?:\s|/\*[^*]*\*/)+)?select\b[\s(]*(?:null\b|\d|@|\*|char\s*\(|concat\s*\(|[\w`.,\s]{0,100}?\bfrom\b)#i',
    ];

    /** A `..` segment in the path: clients resolve them before sending, so one that arrives was written on purpose. */
    private const PATH_TRAVERSAL = '#(?:^|[/\\\\])\.\.(?:[/\\\\]|$)#';

    /** In a query a relative path can be legitimate: only a long climb or one towards system files counts. */
    private const QUERY_TRAVERSAL = '#(?:\.\.[/\\\\]){3}|\.\.[/\\\\](?:etc|proc|windows|winnt)[/\\\\]#i';

    /**
     * @param  string  $path  path as received, still encoded, without the query
     * @param  string  $query  raw query string
     * @param  bool  $routed  whether a route of the app matched
     * @return array{route: ?string}|null  null when the request is not hostile
     */
    public static function match(string $path, string $query, bool $routed): ?array
    {
        $path = rawurldecode(substr($path, 0, self::LIMIT));
        $query = urldecode(substr($query, 0, self::LIMIT));

        if (! $routed) {
            foreach (self::PROBES as $label => $pattern) {
                if (preg_match($pattern, $path) === 1) {
                    return ['route' => $label];
                }
            }
            // Any PHP script the app does not have. Only its file name travels.
            if (preg_match('#([^/]{1,60})\.(php\d?|phtml|phar)(?:/|$)#i', $path, $m) === 1) {
                return ['route' => '/'.preg_replace('/[^A-Za-z0-9_.-]/', '_', $m[1].'.'.$m[2])];
            }
        }

        $hostile = preg_match(self::PATH_TRAVERSAL, $path) === 1 || preg_match(self::QUERY_TRAVERSAL, $query) === 1;
        foreach (self::INJECTIONS as $pattern) {
            $hostile = $hostile || preg_match($pattern, $path) === 1 || preg_match($pattern, $query) === 1;
        }

        // Without a route template there is nothing safe to name: the path is the payload.
        return $hostile ? ['route' => null] : null;
    }
}
