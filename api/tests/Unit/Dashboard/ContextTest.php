<?php

declare(strict_types=1);

namespace App\Tests\Unit\Dashboard;

use App\Dashboard\Context;
use PHPUnit\Framework\TestCase;

final class ContextTest extends TestCase
{
    private const array ACME = ['id' => 4, 'name' => 'Acme'];
    private const array DOMAINS = ['acme.test.fr', 'fly.autre.com'];
    private const array QA = ['id' => 7, 'name' => 'QA', 'prefix' => 'qa-'];
    private const array LIST = ['id' => 12, 'name' => 'Inscriptions'];

    public function testMailsPageSeesEverythingTheAccountSees(): void
    {
        $context = Context::mails();

        self::assertSame('/v1/app/messages', $context->path);
        self::assertSame([['label' => 'Mails', 'path' => '/v1/app/messages']], $context->crumbs);
        self::assertNull($context->within);
        self::assertSame('/v1/app/messages/abc_D-9', $context->messagePath('abc_D-9'));
    }

    public function testOrganizationGroupsTheMailsOfItsDomains(): void
    {
        $context = Context::organization(self::ACME, self::DOMAINS, true);

        self::assertSame('/v1/app/organizations/4', $context->path);
        self::assertSame([['label' => 'Acme', 'path' => '/v1/app/organizations/4']], $context->crumbs);
        self::assertSame(['*@acme.test.fr', '*@fly.autre.com'], $context->within);
        self::assertSame([], Context::organization(self::ACME, [], true)->within, 'sans domaine : aucun mail');
    }

    public function testSuperAdministratorOutsideTheOrganizationComesThroughAdministration(): void
    {
        $context = Context::organization(self::ACME, self::DOMAINS, false);

        self::assertSame([
            ['label' => 'Administration', 'path' => null],
            ['label' => 'Organisations', 'path' => '/v1/app/organizations'],
            ['label' => 'Acme', 'path' => '/v1/app/organizations/4'],
        ], $context->crumbs);
        self::assertSame('Administration', Context::mailingList(self::ACME, self::DOMAINS, false, self::QA, self::LIST, [])->crumbs[0]['label']);
    }

    public function testTeamGroupsItsPrefixOnEachDomain(): void
    {
        $context = Context::team(self::ACME, self::DOMAINS, true, self::QA);

        self::assertSame('/v1/app/teams/7', $context->path);
        self::assertSame(['Acme', 'QA'], array_column($context->crumbs, 'label'));
        self::assertSame(['/v1/app/organizations/4', '/v1/app/teams/7'], array_column($context->crumbs, 'path'));
        self::assertSame(['qa-*@acme.test.fr', 'qa-*@fly.autre.com'], $context->within);
    }

    public function testListGroupsItsAddressesAndPatterns(): void
    {
        $entries = [2 => 'qa-inscription@acme.test.fr', 5 => 'qa-inscription-*@acme.test.fr'];
        $context = Context::mailingList(self::ACME, self::DOMAINS, true, self::QA, self::LIST, $entries);

        self::assertSame('/v1/app/lists/12', $context->path);
        self::assertSame(['Acme', 'QA', 'Inscriptions'], array_column($context->crumbs, 'label'));
        self::assertSame(['qa-inscription@acme.test.fr', 'qa-inscription-*@acme.test.fr'], $context->within, 'liste réindexée');
        self::assertSame([], Context::mailingList(self::ACME, self::DOMAINS, true, self::QA, self::LIST, [])->within);
    }

    public function testAMailKeepsThePathOfItsContext(): void
    {
        $context = Context::mailingList(self::ACME, self::DOMAINS, true, self::QA, self::LIST, ['qa-1@acme.test.fr']);

        self::assertSame('/v1/app/lists/12/messages/m%2F1', $context->messagePath('m/1'));
        self::assertSame(
            ['Acme', 'QA', 'Inscriptions', 'Message #1'],
            array_column($context->crumbsWith('Message #1'), 'label'),
        );
        self::assertSame(['label' => 'Message #1', 'path' => null], $context->crumbsWith('Message #1')[3]);
        self::assertSame(['label' => 'Paramètres', 'path' => '/x'], Context::crumb('Paramètres', '/x'));
    }

    public function testTheLinkBackToTheContextKeepsItsFilters(): void
    {
        $context = Context::team(self::ACME, self::DOMAINS, true, self::QA);

        $crumbs = $context->crumbsWith('Sujet', query: '?sort=asc&page=2');
        self::assertSame(['label' => 'QA', 'path' => '/v1/app/teams/7', 'href' => '/v1/app/teams/7?sort=asc&page=2'], $crumbs[1]);
        self::assertArrayNotHasKey('href', $crumbs[0], 'seul le lien de la page du contexte');
        self::assertSame($context->crumbs, array_slice($context->crumbsWith('Sujet'), 0, 2), 'sans filtre : liens nus');
        self::assertSame(
            ['label' => 'Mails', 'path' => '/v1/app/messages', 'href' => '/v1/app/messages?sort=asc'],
            Context::mails()->crumbsWith('Sujet', query: '?sort=asc')[0],
        );
    }

    public function testPagesWhereADeletedMailLeadsBack(): void
    {
        foreach (['/v1/app/messages', '/v1/app/organizations/4', '/v1/app/teams/7', '/v1/app/lists/1234567890'] as $path) {
            self::assertMatchesRegularExpression(Context::PATH_PATTERN, $path);
        }
        foreach ([
            '/v1/app', '/v1/app/messages/m1', '/v1/app/lists/12345678901', '/v1/app/teams/x', '/v1/app/users/1',
            '//evil.example/v1/app/messages', 'https://evil.example/v1/app/messages', '/v1/app/messages/../users',
            "/v1/app/messages\n", '/v1/app/organizations/4/settings',
        ] as $path) {
            self::assertDoesNotMatchRegularExpression(Context::PATH_PATTERN, $path, $path);
        }
    }
}
