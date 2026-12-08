<?php

declare(strict_types=1);

namespace App\Tests\Unit\Dashboard;

use App\Dashboard\Icons;
use App\Dashboard\View;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class IconsTest extends TestCase
{
    public function testIconIsDecorativeInlineSvg(): void
    {
        $svg = Icons::svg('inbox', 'moon');

        self::assertStringStartsWith('<svg class="icon moon" viewBox="0 0 24 24"', $svg);
        self::assertStringContainsString('stroke="currentColor"', $svg);
        self::assertStringContainsString('aria-hidden="true" focusable="false"', $svg);
        self::assertStringNotContainsString('style=', $svg, 'la CSP du Dashboard refuse les styles en ligne');
    }

    public function testUnknownIconIsRefused(): void
    {
        self::assertFalse(Icons::has('inconnue'));
        $this->expectException(InvalidArgumentException::class);
        Icons::svg('inconnue');
    }

    public function testFaviconIsAnSvgDataUri(): void
    {
        $favicon = Icons::favicon();

        self::assertStringStartsWith('data:image/svg+xml,', $favicon);
        self::assertStringContainsString('%23f2c041', $favicon, 'tuile dorée');
        self::assertStringNotContainsString('"', $favicon);
    }

    public function testAvatarShowsAnEscapedInitialWithAStableTone(): void
    {
        self::assertSame(1, preg_match('#^<span class="avatar tone-([0-5])" aria-hidden="true">É</span>$#u', View::avatar('équipe produit', 'produit@acme.dev'), $tone));
        self::assertStringContainsString('tone-' . $tone[1], View::avatar('Autre nom', 'PRODUIT@acme.dev'), 'même adresse, même teinte');

        self::assertSame('<span class="avatar me lg" aria-hidden="true">A</span>', View::avatar('admin', null, 'me lg'));
        self::assertStringContainsString('>&amp;</span>', View::avatar('& co'), 'initiale échappée');
        self::assertStringContainsString('>?</span>', View::avatar('<<<'), 'que des guillemets ou chevrons');
        self::assertStringContainsString('>?</span>', View::avatar('  '));
        self::assertStringContainsString('>J</span>', View::avatar('"Jean" <jean@test.fr>'));
    }
}
