<?php

namespace Argos\Tests\Core;

use Argos\Core\Suspicious;
use PHPUnit\Framework\TestCase;

class SuspiciousTest extends TestCase
{
    public function test_recognises_probes_only_when_no_route_matched(): void
    {
        $probes = [
            '/.env' => '/.env', '/api/.env.production' => '/.env', '/%2eenv' => '/.env', '/.git/config' => '/.git',
            '/.aws/credentials' => '/.aws', '/blog/wp-admin/' => '/wp-admin', '/wp-login.php' => '/wp-login.php',
            '/xmlrpc.php' => '/xmlrpc.php', '/vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php' => '/phpunit',
            '/phpMyAdmin/index.php' => '/phpmyadmin', '/shell.php' => '/shell.php',
        ];
        foreach ($probes as $path => $label) {
            $this->assertSame(['route' => $label], Suspicious::match($path, '', false), $path);
            $this->assertNull(Suspicious::match($path, '', true), $path);
        }
    }

    public function test_recognises_injections_in_path_or_query(): void
    {
        $queries = [
            'q=1%20UNION%20SELECT%20null,null', 'q=1+union+all+select+1,2', 'q=x+union/**/select+password+from+users',
            'q=%3Cscript%3Ealert(1)', 'x=%24%7Bjndi:ldap://a/b%7D', 'f=../../../x', 'f=..%2Fetc%2Fpasswd',
        ];
        foreach ($queries as $query) {
            $this->assertSame(['route' => null], Suspicious::match('/buscar', $query, true), $query);
        }
        foreach (['/a/../../etc/passwd', '/a/%2e%2e/b', '/%3Cscript%3E'] as $path) {
            $this->assertSame(['route' => null], Suspicious::match($path, '', false), $path);
        }
    }

    public function test_ordinary_requests_do_not_count(): void
    {
        foreach (['/', '/facturas/99999', '/favicon.ico', '/apple-touch-icon.png', '/environment', '/.well-known/security.txt',
            '/gitignore', '/scripts', '/a..b', '/informe.pdf', '/index.html'] as $path) {
            $this->assertNull(Suspicious::match($path, '', false), $path);
        }
        foreach (['q=union+select', 'q=Union+de+Selectos', 'q=The+union+selected+from+a+list', 'back=../lista', 'q=javascript',
            'q=%3Cscripts', 'q=seleccion..', 'q=%24100'] as $query) {
            $this->assertNull(Suspicious::match('/buscar', $query, true), $query);
        }
    }
}
