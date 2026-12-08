<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Auth\PasswordPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PasswordPolicyTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function acceptedPasswords(): iterable
    {
        yield '12 caractères' => ['abcdefghijkl'];
        yield 'espaces et ponctuation' => ['une phrase de passe !'];
        yield '12 caractères accentués (24 octets)' => ['éééééééééééé'];
        yield '72 octets' => [str_repeat('a', 72)];
    }

    #[DataProvider('acceptedPasswords')]
    public function testAccepted(string $password): void
    {
        self::assertNull(PasswordPolicy::check($password));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedPasswords(): iterable
    {
        yield 'vide' => ['', 'trop court'];
        yield '11 caractères' => ['abcdefghijk', 'trop court'];
        // bcrypt ignorerait les octets au-delà du 72e.
        yield '73 octets' => [str_repeat('a', 73), 'trop long'];
        yield '37 caractères accentués (74 octets)' => [str_repeat('é', 37), 'trop long'];
        // bcrypt refuse le caractère nul (ValueError).
        yield 'caractère nul' => ["abcdef\0ghijkl", 'non autorisé'];
        yield 'retour à la ligne' => ["abcdefghijkl\n", 'non autorisé'];
        yield 'UTF-8 invalide' => ["abcdefghijkl\xC3", 'non autorisé'];
    }

    #[DataProvider('refusedPasswords')]
    public function testRefused(string $password, string $reason): void
    {
        self::assertStringContainsString($reason, (string) PasswordPolicy::check($password));
    }

    public function testProvisionalPasswordsAreRandomAndValid(): void
    {
        $first = PasswordPolicy::provisional();
        $second = PasswordPolicy::provisional();

        self::assertNotSame($first, $second);
        self::assertMatchesRegularExpression('/^[a-km-np-zA-HJ-NP-Z2-9]{20}$/', $first);
        self::assertNull(PasswordPolicy::check($first));
    }

    public function testHashIsVerifiable(): void
    {
        $hash = PasswordPolicy::hash('mot-de-passe-solide');

        self::assertTrue(password_verify('mot-de-passe-solide', $hash));
        self::assertFalse(password_needs_rehash($hash, PASSWORD_DEFAULT));
    }
}
