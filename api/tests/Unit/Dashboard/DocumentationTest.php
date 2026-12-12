<?php

declare(strict_types=1);

namespace App\Tests\Unit\Dashboard;

use App\Dashboard\Documentation;
use App\Dashboard\Icons;
use PHPUnit\Framework\TestCase;

final class DocumentationTest extends TestCase
{
    public function testEveryChapterHasATemplateAnIconAndAPart(): void
    {
        $templates = dirname(__DIR__, 3) . '/templates';
        foreach (Documentation::CHAPTERS as $slug => $chapter) {
            self::assertMatchesRegularExpression('/^[a-z]+(?:-[a-z]+)*$/', $slug, 'slug accepté par la route /docs/{chapter:[a-z-]+}');
            self::assertFileExists($templates . '/docs-' . $slug . '.php', $slug);
            self::assertTrue(Icons::has($chapter['icon']), $slug . ' : icône ' . $chapter['icon']);
            self::assertArrayHasKey($chapter['part'], Documentation::PARTS, $slug);
            self::assertNotSame([], $chapter['sections'], $slug);
            foreach (array_keys($chapter['sections']) as $section) {
                self::assertMatchesRegularExpression('/^[a-z]+(?:-[a-z]+)*$/', $section, $slug . '#' . $section);
            }
        }
        foreach (array_keys(Documentation::PARTS) as $part) {
            self::assertNotSame([], Documentation::inPart($part), 'partie sans chapitre : ' . $part);
        }
    }

    public function testChaptersAreNumberedAndChainedInTheirOrder(): void
    {
        $slugs = array_keys(Documentation::CHAPTERS);
        $first = $slugs[0];
        $last = $slugs[array_key_last($slugs)];

        self::assertSame(1, Documentation::number($first));
        self::assertSame(count($slugs), Documentation::number($last));
        self::assertNull(Documentation::number('inconnu'));
        self::assertNull(Documentation::chapter('inconnu'));

        self::assertSame([null, $slugs[1]], Documentation::neighbours($first));
        self::assertSame([$slugs[count($slugs) - 2], null], Documentation::neighbours($last));
        self::assertSame([null, null], Documentation::neighbours('inconnu'));

        // Les parties découpent les chapitres sans en perdre ni en changer l'ordre.
        $parts = [];
        foreach (array_keys(Documentation::PARTS) as $part) {
            $parts = [...$parts, ...array_keys(Documentation::inPart($part))];
        }
        self::assertSame($slugs, $parts);
    }

    public function testPaths(): void
    {
        self::assertSame('/v1/app/docs', Documentation::path());
        self::assertSame('/v1/app/docs/jetons', Documentation::path('jetons'));
        self::assertSame('/v1/app/docs/jetons#creer', Documentation::path('jetons', 'creer'));
    }
}
