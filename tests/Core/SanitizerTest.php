<?php

namespace Argos\Tests\Core;

use Argos\Core\Sanitizer;
use PHPUnit\Framework\TestCase;

class SanitizerTest extends TestCase
{
    public function test_text_hides_credentials_emails_and_long_numbers(): void
    {
        $out = Sanitizer::text('Bearer abc.def ana@example.com password=hunter2 4111111111111111 argos_ing_xyz eyJhbGciOiJI.eyJzdWIiOiIx.sig', 500);

        foreach (['abc.def', 'ana@example.com', 'hunter2', '4111111111111111', 'argos_ing_xyz', 'eyJhbGci'] as $secret) {
            $this->assertStringNotContainsString($secret, $out);
        }
    }

    public function test_exception_message_never_carries_sql_bindings(): void
    {
        $message = "SQLSTATE[23000]: Duplicate entry 'Juan Perez' for key 'users_name' (Connection: mysql, SQL: insert into `users` (`name`) values (Juan Perez))";
        $out = Sanitizer::message($message);

        $this->assertStringNotContainsString('Juan', $out);
        $this->assertStringContainsString('SQLSTATE[23000]', $out);

        $pg = Sanitizer::message("SQLSTATE[23505]: Unique violation: duplicate key DETAIL:  Key (name)=(Juan Perez) already exists.");
        $this->assertStringNotContainsString('Juan', $pg);
    }

    public function test_sql_replaces_literals_and_respects_identifier_quoting(): void
    {
        $this->assertSame(
            'select * from `u` where `a` = ? and b in (?)',
            Sanitizer::sql("select * from `u` where `a` = 'Ana' and b in (1, 2, 3) /* Ana */", 'mysql')
        );
        $this->assertSame('select * from "users" where "name" = ?', Sanitizer::sql('select * from "users" where "name" = \'Ana\'', 'pgsql'));
        $this->assertStringNotContainsString('Ana', Sanitizer::sql('select * from u where n = "Ana"', 'mysql'));
        $this->assertStringNotContainsString('Ana', Sanitizer::sql('select $$Ana$$ -- Ana', 'pgsql'));
    }

    public function test_ip_is_truncated(): void
    {
        $this->assertSame('203.0.113.0', Sanitizer::ip('203.0.113.57'));
        $this->assertSame('2001:db8:1::', Sanitizer::ip('2001:db8:1:2:3::9'));
        $this->assertSame('203.0.113.0', Sanitizer::ip('::ffff:203.0.113.57'));
        $this->assertNull(Sanitizer::ip('nope'));
    }

    public function test_route_template_and_user_id(): void
    {
        $this->assertSame('/facturas/:id/:extra', Sanitizer::route('facturas/{id}/{extra?}'));
        $this->assertSame('/', Sanitizer::route('/'));
        $this->assertSame('7', Sanitizer::userId(7));
        $this->assertNull(Sanitizer::userId('ana@example.com'));
        $this->assertNull(Sanitizer::userId(null));
    }

    public function test_hides_secrets_written_as_json_or_with_local_names(): void
    {
        $clean = Sanitizer::text('respuesta {"access_token":"abc.def","clave": 1} contraseña=hola NIP: 4821 {\"api_key\":\"zz9\"}', 500);

        foreach (['abc.def', 'hola', '4821', 'zz9'] as $secret) {
            $this->assertStringNotContainsString($secret, $clean);
        }
        $this->assertStringContainsString('"clave": 1', $clean);
        $this->assertSame('#1 PersonalAccessToken::findToken()', Sanitizer::text('#1 PersonalAccessToken::findToken()', 100));
    }
}
