<?php

namespace Argos\Tests\Laravel;

class LegacyEmitterTest extends TestCase
{
    protected array $settings = ['argos.legacy_classes' => [self::class]];

    public function test_stays_off_while_a_hand_copied_emitter_is_present(): void
    {
        report(new \RuntimeException('x'));
        app()->terminate();
        $this->assertSame([], $this->argos->sent);
    }
}
