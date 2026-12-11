<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mailpit;

use App\Mailpit\AddressPattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddressPatternTest extends TestCase
{
    public function testIsPattern(): void
    {
        self::assertTrue(AddressPattern::isPattern('monapp-*@test.fr'));
        self::assertTrue(AddressPattern::isPattern('*@test.fr'));
        self::assertFalse(AddressPattern::isPattern('alice@test.fr'));
    }

    public function testNormalize(): void
    {
        self::assertSame('monapp-*@test.fr', AddressPattern::normalize('  MonApp-*@Test.FR '));
        self::assertSame('monapp-*@test.fr', AddressPattern::normalize('monapp-***@test.fr'), 'jokers consécutifs fusionnés');
        self::assertSame('a*b*@test.fr', AddressPattern::normalize('a**b**@test.fr'));
        self::assertSame('alice@test.fr', AddressPattern::normalize('Alice@test.fr'));
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function parseCases(): iterable
    {
        yield 'adresse simple'               => ['Alice@Test.fr', 'alice@test.fr'];
        yield 'adresse invalide'             => ['alice.test.fr', null];
        yield 'préfixe'                      => ['MonApp-*@mail.amnesic.dev', 'monapp-*@mail.amnesic.dev'];
        yield 'suffixe'                      => ['*-monapp@test.fr', '*-monapp@test.fr'];
        yield 'tout le domaine'              => ['*@test.fr', '*@test.fr'];
        yield 'joker au milieu'              => ['monapp-*-test@test.fr', 'monapp-*-test@test.fr'];
        yield 'jokers consécutifs fusionnés' => ['monapp-**@test.fr', 'monapp-*@test.fr'];
        yield 'deux jokers'                  => ['monapp-*-*@test.fr', null];
        yield 'deux jokers, début et fin'    => ['*-monapp-*@test.fr', null];
        yield 'cinq jokers'                  => ['*a*b*c*d*@test.fr', null];
        yield 'joker dans le domaine'        => ['monapp@*.test.fr', null];
        yield 'joker des deux côtés'         => ['*@*', null];
        yield 'joker seul'                   => ['*', null];
        yield 'sans domaine'                 => ['monapp-*@', null];
        yield 'point en tête'                => ['.*@test.fr', null];
        yield 'vide'                         => ['', null];
        yield 'pas un texte'                 => [['monapp-*@test.fr'], null];
    }

    #[DataProvider('parseCases')]
    public function testParse(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, AddressPattern::parse($value));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function matchCases(): iterable
    {
        yield 'préfixe'                   => ['monapp-*@test.fr', 'monapp-42@test.fr', true];
        yield 'joker vide'                => ['monapp-*@test.fr', 'monapp-@test.fr', true];
        yield 'autre préfixe'             => ['monapp-*@test.fr', 'autre-42@test.fr', false];
        yield 'autre domaine'             => ['monapp-*@test.fr', 'monapp-42@test.fr.evil.com', false];
        yield 'sous-domaine'              => ['monapp-*@test.fr', 'monapp-42@sous.test.fr', false];
        yield 'préfixe sans tiret'        => ['monapp-*@test.fr', 'monapp42@test.fr', false];
        yield 'tout le domaine'           => ['*@test.fr', 'qui.que.ce.soit@test.fr', true];
        yield 'tout le domaine, autre'    => ['*@test.fr', 'alice@test.com', false];
        yield 'milieu'                    => ['a*b*c@test.fr', 'a-b-b-c@test.fr', true];
        yield 'milieu, ordre'             => ['a*b*c@test.fr', 'a-c-b@test.fr', false];
        yield 'morceaux qui se chevauchent' => ['ab*ba@test.fr', 'aba@test.fr', false];
        yield 'suffixe répété'            => ['*-x@test.fr', 'a-x-x@test.fr', true];
        yield 'sans joker, égal'          => ['alice@test.fr', 'alice@test.fr', true];
        yield 'sans joker, préfixe'       => ['alice@test.fr', 'alice@test.fr.evil.com', false];
        yield 'caractères LIKE'           => ['mon_app-*@test.fr', 'mon_app-1@test.fr', true];
        yield '« _ » littéral'            => ['mon_app-*@test.fr', 'monxapp-1@test.fr', false];
        yield 'accent'                    => ['monapp-*@test.fr', 'mönapp-1@test.fr', false];
    }

    #[DataProvider('matchCases')]
    public function testMatches(string $pattern, string $address, bool $expected): void
    {
        self::assertSame($expected, AddressPattern::matches($pattern, $address));
    }

    public function testToLike(): void
    {
        self::assertSame('monapp-%@test.fr', AddressPattern::toLike('monapp-*@test.fr'));
        self::assertSame('%@test.fr', AddressPattern::toLike('*@test.fr'));
        // « % », « _ » et « ! » sont permis dans une adresse : ils restent des caractères ordinaires.
        self::assertSame('mon!_app!%!!-%@test.fr', AddressPattern::toLike('mon_app%!-*@test.fr'));
        self::assertSame('alice@test.fr', AddressPattern::toLike('alice@test.fr'));
    }
}
