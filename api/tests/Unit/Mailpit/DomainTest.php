<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mailpit;

use App\Mailpit\Domain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DomainTest extends TestCase
{
    /** @return iterable<string, array{mixed, ?string}> */
    public static function parseCases(): iterable
    {
        yield 'sous-domaine'             => ['acme.mail.amnesic.dev', 'acme.mail.amnesic.dev'];
        yield 'autre domaine'            => ['fly.gutilabcloud.com', 'fly.gutilabcloud.com'];
        yield 'majuscules et espaces'    => ['  Acme.Mail.Amnesic.DEV ', 'acme.mail.amnesic.dev'];
        yield 'arobase devant'           => ['@fly.gutilabcloud.com', 'fly.gutilabcloud.com'];
        yield 'point final'              => ['fly.gutilabcloud.com.', 'fly.gutilabcloud.com'];
        yield 'chiffres et tirets'       => ['equipe-2.test1.fr', 'equipe-2.test1.fr'];
        yield 'un seul label'            => ['localhost', null];
        yield 'vide'                     => ['', null];
        yield 'arobase seule'            => ['@', null];
        yield 'adresse entière'          => ['alice@acme.fr', null];
        yield 'joker'                    => ['*.mail.amnesic.dev', null];
        yield 'tiret en tête de label'   => ['-acme.fr', null];
        yield 'tiret en fin de label'    => ['acme-.fr', null];
        yield 'label vide'               => ['acme..fr', null];
        yield 'souligné'                 => ['ac_me.fr', null];
        yield 'accent'                   => ['équipe.fr', null];
        yield 'espace au milieu'         => ['acme .fr', null];
        yield 'label de 64 caractères'   => [str_repeat('a', 64) . '.fr', null];
        yield 'label de 63 caractères'   => [str_repeat('a', 63) . '.fr', str_repeat('a', 63) . '.fr'];
        yield 'plus de 253 caractères'   => [implode('.', array_fill(0, 51, 'abcd')) . '.fr', null];
        yield 'pas une chaîne'           => [['acme.fr'], null];
        yield 'null'                     => [null, null];
    }

    #[DataProvider('parseCases')]
    public function testParse(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, Domain::parse($value));
    }

    public function testDomainOfAnAddressOrPattern(): void
    {
        self::assertSame('acme.mail.amnesic.dev', Domain::of('qa-1@acme.mail.amnesic.dev'));
        self::assertSame('acme.mail.amnesic.dev', Domain::of('qa-*@acme.mail.amnesic.dev'));
        self::assertSame('test.fr', Domain::of('"a@b"@test.fr'), 'dernier @');
        self::assertSame('', Domain::of('pas-une-adresse'));
    }
}
