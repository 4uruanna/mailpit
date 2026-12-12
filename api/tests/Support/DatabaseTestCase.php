<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Mailpit\Message;
use App\Persistence\Database;
use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use App\Persistence\TokenRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Test qui a besoin de la base MySQL de test (voir TestDatabase) : tables vidées avant chaque test,
 * test marqué « skipped » si la base est injoignable.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected PDO $pdo;
    protected Database $database;

    /**
     * Organisation, équipe et développeur des jetons de createListToken(), créés à son premier appel.
     *
     * @var array{organization_id: int, team_id: int, user_id: int}|null
     */
    private ?array $tokenFixture = null;

    protected function setUp(): void
    {
        $pdo = TestDatabase::pdo();
        if ($pdo === null) {
            self::markTestSkipped((string) TestDatabase::unavailable());
        }

        TestDatabase::truncate();
        $this->pdo = $pdo;
        $this->database = new Database(TestDatabase::config());
        $this->tokenFixture = null;
    }

    /**
     * Jeton développeur, tel qu'un membre d'équipe le crée sur la page d'une liste : une nouvelle liste
     * avec ces adresses et ces motifs, dans l'équipe « Développeurs » (préfixe dev-) de l'organisation
     * « Test » (domaine test.fr), et le jeton créé par « developpeur », membre de l'équipe.
     * L'organisation, l'équipe et le compte sont créés au premier appel du test, puis partagés.
     *
     * Les dépôts ne vérifient pas que les adresses d'une liste sont sous le préfixe de l'équipe (c'est
     * le Dashboard qui le fait : ListsController::addAddress) : les tests de l'API y mettent les
     * adresses qu'ils veulent (« alice@test.fr », « monapp-*@test.fr »…). Le jeton, lui, ne voit que
     * les adresses de sa liste, comme en production.
     *
     * @param list<string> $addresses adresses et motifs de la liste (normalisés) ; [] : jeton qui ne voit rien
     * @return array{id: int, token: string, list_id: int, team_id: int, organization_id: int, user_id: int}
     */
    protected function createListToken(array $addresses = [], string $name = 'Projet A'): array
    {
        $organizations = new OrganizationRepository($this->database);
        $teams = new TeamRepository($this->database);
        if ($this->tokenFixture === null) {
            $organizationId = $organizations->create('Test', 'test.fr');
            $teamId = is_int($organizationId) ? $teams->create($organizationId, 'Développeurs', 'dev-') : null;
            if (!is_int($organizationId) || !is_int($teamId)) {
                throw new RuntimeException('organisation ou équipe de test déjà créée');
            }
            $this->pdo->exec("INSERT INTO mailpit_users (username, password, role, status) VALUES ('developpeur', 'haché', 'member', 'active')");
            $userId = (int) $this->pdo->lastInsertId();
            $organizations->addMember($organizationId, $userId, OrganizationRepository::ROLE_MEMBER);
            $teams->addMember($teamId, $userId, TeamRepository::ROLE_MEMBER);
            $this->tokenFixture = ['organization_id' => $organizationId, 'team_id' => $teamId, 'user_id' => $userId];
        }

        $listId = $teams->createList($this->tokenFixture['team_id'], sprintf('Liste %d', (int) $this->scalar('SELECT COUNT(*) FROM mailpit_lists') + 1));
        if ($listId === null) {
            throw new RuntimeException('liste de test déjà créée');
        }
        foreach ($addresses as $address) {
            $teams->addListAddress($listId, $address);
        }
        $created = new TokenRepository($this->database)->create($name, $listId, $this->tokenFixture['user_id']);

        return $created + ['list_id' => $listId] + $this->tokenFixture;
    }

    /**
     * Mail tel qu'envoyé par le relais.
     *
     * @param list<string> $to destinataires
     * @param list<array{0: string, 1: int}> $parts [PartID, taille] des pièces jointes annoncées
     * @return array<string, mixed>
     */
    protected static function payload(string $id, array $to = ['alice@test.fr'], array $parts = [], string $created = '2026-11-08T21:15:03Z'): array
    {
        return [
            'ID'          => $id,
            'MessageID'   => $id . '@example.com',
            'From'        => ['Name' => 'Expéditeur', 'Address' => 'sender@example.com'],
            'To'          => array_map(static fn (string $address): array => ['Name' => '', 'Address' => $address], $to),
            'Cc'          => [],
            'Bcc'         => [],
            'ReplyTo'     => [],
            'Subject'     => 'Sujet ' . $id,
            'Created'     => $created,
            'Tags'        => [],
            'Size'        => 1234,
            'Attachments' => count($parts),
            'Snippet'     => 'Début du texte',
            'Text'        => 'Texte de ' . $id,
            'HTML'        => '<p>HTML de ' . $id . '</p>',
            'Headers'     => ['Subject' => ['Sujet ' . $id]],
            'Parts'       => array_map(static fn (array $part): array => [
                'PartID'      => $part[0],
                'Kind'        => 'attachment',
                'FileName'    => 'fichier-' . $part[0] . '.txt',
                'ContentType' => 'text/plain',
                'ContentID'   => '',
                'Size'        => $part[1],
            ], $parts),
        ];
    }

    /** @param array<string, mixed> $payload */
    protected static function message(array $payload): Message
    {
        return Message::fromArray($payload);
    }

    /** Valeur d'une colonne de la première ligne renvoyée. */
    protected function scalar(string $sql, array $params = []): mixed
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement->fetchColumn();
    }
}
