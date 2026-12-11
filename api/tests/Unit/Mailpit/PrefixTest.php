<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mailpit;

use App\Mailpit\AddressPattern;
use App\Mailpit\Prefix;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PrefixTest extends TestCase
{
    /** @return iterable<string, array{mixed, ?string}> */
    public static function parseCases(): iterable
    {
        yield 'avec tiret'               => ['qa-', 'qa-'];
        yield 'avec point'               => ['qa.', 'qa.'];
        yield 'sans séparateur'          => ['qa', 'qa'];
        yield 'majuscules et espaces'    => ['  QA-Mobile- ', 'qa-mobile-'];
        yield 'joker final retiré'       => ['qa-*', 'qa-'];
        yield 'plus et souligné'         => ['qa_1+', 'qa_1+'];
        yield '32 caractères'            => [str_repeat('a', 32), str_repeat('a', 32)];
        yield '33 caractères'            => [str_repeat('a', 33), null];
        yield 'vide'                     => ['', null];
        yield 'joker seul'               => ['*', null];
        yield 'joker au milieu'          => ['qa-*-x', null];
        yield 'point en tête'            => ['.qa', null];
        yield 'tiret en tête'            => ['-qa', null];
        yield 'deux points de suite'     => ['qa..', null];
        yield 'arobase'                  => ['qa@', null];
        yield 'accent'                   => ['équipe-', null];
        yield 'espace au milieu'         => ['qa -', null];
        yield 'pas une chaîne'           => [12, null];
    }

    #[DataProvider('parseCases')]
    public function testParse(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, Prefix::parse($value));
    }

    public function testOverlapsWhenOneStartsWithTheOther(): void
    {
        self::assertTrue(Prefix::overlaps('qa-', 'qa-'));
        self::assertTrue(Prefix::overlaps('qa-', 'qa-mobile-'));
        self::assertTrue(Prefix::overlaps('qa-mobile-', 'qa-'));
        self::assertTrue(Prefix::overlaps('qa', 'qa-'), '« qa » couvre déjà « qa-… »');
        self::assertFalse(Prefix::overlaps('qa-', 'dev-'));
        self::assertFalse(Prefix::overlaps('qa-', 'qa.'));
    }

    public function testPatternIsAValidAddressPattern(): void
    {
        $pattern = Prefix::pattern('qa-', 'acme.mail.amnesic.dev');

        self::assertSame('qa-*@acme.mail.amnesic.dev', $pattern);
        self::assertSame($pattern, AddressPattern::parse($pattern));
        self::assertTrue(AddressPattern::matches($pattern, 'qa-inscription-42@acme.mail.amnesic.dev'));
        self::assertFalse(AddressPattern::matches($pattern, 'dev-1@acme.mail.amnesic.dev'));
        self::assertFalse(AddressPattern::matches($pattern, 'qa-1@mail.amnesic.dev'), 'domaine exact');
    }

    public function testCoversOnlyAddressesAndPatternsOfTheTeamSpace(): void
    {
        $domains = ['acme.mail.amnesic.dev', 'fly.gutilabcloud.com'];

        self::assertTrue(Prefix::covers('qa-', $domains, 'qa-inscription@acme.mail.amnesic.dev'));
        self::assertTrue(Prefix::covers('qa-', $domains, 'qa-1@fly.gutilabcloud.com'), 'tous les domaines de l\'organisation');
        self::assertTrue(Prefix::covers('qa-', $domains, 'qa-@acme.mail.amnesic.dev'));
        self::assertTrue(Prefix::covers('qa-', $domains, 'qa-inscription-*@acme.mail.amnesic.dev'), 'motif plus étroit');
        self::assertTrue(Prefix::covers('qa-', $domains, 'qa-*@acme.mail.amnesic.dev'), 'tout l\'espace de l\'équipe');

        self::assertFalse(Prefix::covers('qa-', $domains, 'dev-1@acme.mail.amnesic.dev'), 'autre préfixe');
        self::assertFalse(Prefix::covers('qa-', $domains, 'qa@acme.mail.amnesic.dev'), 'plus court que le préfixe');
        self::assertFalse(Prefix::covers('qa-', $domains, 'qa-1@mail.amnesic.dev'), 'domaine hors de l\'organisation');
        self::assertFalse(Prefix::covers('qa-', $domains, 'q*@acme.mail.amnesic.dev'), 'motif plus large que le préfixe');
        self::assertFalse(Prefix::covers('qa-', $domains, '*@acme.mail.amnesic.dev'));
        self::assertFalse(Prefix::covers('qa-', $domains, '*qa-1@acme.mail.amnesic.dev'));
        self::assertFalse(Prefix::covers('qa-', [], 'qa-1@acme.mail.amnesic.dev'), 'organisation sans domaine');
    }
}
