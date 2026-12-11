<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Auth\MailScope;
use PHPUnit\Framework\TestCase;

final class MailScopeTest extends TestCase
{
    public function testAllSeesEveryAddress(): void
    {
        $scope = MailScope::all();

        self::assertTrue($scope->isAll());
        self::assertFalse($scope->isEmpty());
        self::assertNull($scope->addresses);
        self::assertSame([], $scope->patterns);
        self::assertTrue($scope->allows('nimporte@qui.fr'));
    }

    public function testEntriesAreSplitIntoAddressesAndPatterns(): void
    {
        $scope = MailScope::of(['alice@test.fr', '*@acme.test.fr', 'qa-*@fly.test.fr', 'alice@test.fr', '*@acme.test.fr']);

        self::assertFalse($scope->isAll());
        self::assertFalse($scope->isEmpty());
        self::assertSame(['alice@test.fr'], $scope->addresses, 'sans doublon');
        self::assertSame(['*@acme.test.fr', 'qa-*@fly.test.fr'], $scope->patterns);

        self::assertTrue($scope->allows('alice@test.fr'));
        self::assertTrue($scope->allows('nimporte@acme.test.fr'));
        self::assertTrue($scope->allows('qa-1@fly.test.fr'));
        self::assertFalse($scope->allows('dev-1@fly.test.fr'));
        self::assertFalse($scope->allows('bob@test.fr'));
        self::assertFalse($scope->allows('alice@autre.acme.test.fr'), 'domaine exact');
    }

    public function testEmptyScopeSeesNothing(): void
    {
        $scope = MailScope::of([]);

        self::assertFalse($scope->isAll());
        self::assertTrue($scope->isEmpty());
        self::assertSame([], $scope->addresses);
        self::assertFalse($scope->allows('alice@test.fr'));
    }
}
