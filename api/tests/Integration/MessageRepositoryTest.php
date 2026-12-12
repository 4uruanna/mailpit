<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Persistence\Database;
use App\Persistence\MessageRepository;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\TestDatabase;
use DateTimeImmutable;

final class MessageRepositoryTest extends DatabaseTestCase
{
    private const int MAX_PART_SIZE = 1000;

    private MessageRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new MessageRepository($this->database);
    }

    /** @return array{status: string, complete: bool, missing: list<string>, too_large: list<string>} */
    private function save(array $payload, ?string $label = null): array
    {
        return $this->repository->save(self::message($payload), $label, '203.0.113.10', '{}', self::MAX_PART_SIZE);
    }

    private function pk(string $mailpitId): int
    {
        return (int) $this->scalar('SELECT id FROM mailpit_messages WHERE mailpit_id = ?', [$mailpitId]);
    }

    public function testSaveCreatesMessageWithoutParts(): void
    {
        $result = $this->save(self::payload('m1', ['Alice@Test.fr ', 'bob@test.fr']), 'mailpit-prod');

        self::assertSame(['status' => 'created', 'complete' => true, 'missing' => [], 'too_large' => []], $result);

        $row = $this->pdo->query("SELECT * FROM mailpit_messages WHERE mailpit_id = 'm1'")->fetch();
        self::assertSame('Sujet m1', $row['subject']);
        self::assertSame('Texte de m1', $row['text_body']);
        self::assertSame('mailpit-prod', $row['mailpit_label']);
        self::assertSame('203.0.113.10', $row['source_ip']);
        self::assertSame('2026-11-08 21:15:03.000000', $row['created_at']);
        self::assertNotNull($row['completed_at']);

        // Destinataires normalisés : c'est par eux que les jetons développeurs trouvent leurs mails.
        $recipients = $this->pdo->query('SELECT address FROM mailpit_message_recipients ORDER BY address')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['alice@test.fr', 'bob@test.fr'], $recipients);
    }

    public function testSameMessageTwiceIsDuplicate(): void
    {
        $this->save(self::payload('m1'));
        $result = $this->save(self::payload('m1'));

        self::assertSame('duplicate', $result['status']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_messages'));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_message_recipients'));
    }

    public function testSummaryThenFullMessageIsUpdated(): void
    {
        // Résumé seul (ancien webhook direct de Mailpit) : le relais complète ensuite.
        $summary = array_diff_key(self::payload('m1'), ['Text' => 0, 'HTML' => 0, 'Headers' => 0]);
        self::assertSame('created', $this->save($summary)['status']);
        self::assertNull($this->scalar("SELECT text_body FROM mailpit_messages WHERE mailpit_id = 'm1'"));

        self::assertSame('updated', $this->save(self::payload('m1'))['status']);
        self::assertSame('Texte de m1', $this->scalar("SELECT text_body FROM mailpit_messages WHERE mailpit_id = 'm1'"));

        // Un résumé reçu après le mail complet n'efface rien.
        self::assertSame('duplicate', $this->save($summary)['status']);
        $message = $this->repository->find('m1');
        self::assertSame('Texte de m1', $message['text'] ?? null);
        self::assertSame(['Subject' => ['Sujet m1']], $message['headers'] ?? null);
    }

    public function testTruncatedThenFullMessageReplacesTheBody(): void
    {
        $truncated = ['Text' => 'Texte cou', 'HTML' => '<p>cou</p>', 'Headers' => ['Subject' => ['Suj…']], 'Truncated' => true] + self::payload('m1');
        self::assertSame('created', $this->save($truncated)['status']);
        self::assertTrue($this->repository->find('m1')['truncated'] ?? null);

        // Le même mail tronqué une seconde fois : rien ne change.
        self::assertSame('duplicate', $this->save($truncated)['status']);

        // La version complète (ex. max_body_size augmenté, mail relayé à nouveau) remplace tout.
        self::assertSame('updated', $this->save(self::payload('m1'))['status']);
        $message = $this->repository->find('m1');
        self::assertFalse($message['truncated'] ?? null);
        self::assertSame('Texte de m1', $message['text'] ?? null);
        self::assertSame('<p>HTML de m1</p>', $message['html'] ?? null);
        self::assertSame(['Subject' => ['Sujet m1']], $message['headers'] ?? null);
    }

    public function testTruncatedVersionNeverReplacesTheFullBody(): void
    {
        $this->save(self::payload('m1'));

        $result = $this->save(['Text' => 'Texte cou', 'HTML' => '<p>cou</p>', 'Truncated' => true] + self::payload('m1'));

        self::assertSame('duplicate', $result['status']);
        $message = $this->repository->find('m1');
        self::assertFalse($message['truncated'] ?? null);
        self::assertSame('Texte de m1', $message['text'] ?? null);
        self::assertSame('<p>HTML de m1</p>', $message['html'] ?? null);
    }

    public function testSummaryThenTruncatedMessageIsTruncated(): void
    {
        // Résumé seul (ancien webhook direct), sans corps : la version tronquée apporte le corps.
        $this->save(array_diff_key(self::payload('m1'), ['Text' => 0, 'HTML' => 0, 'Headers' => 0]));

        $result = $this->save(['Text' => 'Texte cou', 'Truncated' => true] + self::payload('m1'));

        self::assertSame('updated', $result['status']);
        $message = $this->repository->find('m1');
        self::assertTrue($message['truncated'] ?? null);
        self::assertSame('Texte cou', $message['text'] ?? null);
        self::assertSame([true], array_column($this->repository->list(10, 0)['messages'], 'truncated'));
    }

    public function testSummaryAfterTruncatedMessageKeepsTheFlag(): void
    {
        $this->save(['Text' => 'Texte cou', 'Truncated' => true] + self::payload('m1'));

        // Résumé seul, sans corps ni « Truncated » : le corps tronqué reste, le drapeau aussi.
        $result = $this->save(array_diff_key(self::payload('m1'), ['Text' => 0, 'HTML' => 0, 'Headers' => 0]));

        self::assertSame('duplicate', $result['status']);
        $message = $this->repository->find('m1');
        self::assertTrue($message['truncated'] ?? null);
        self::assertSame('Texte cou', $message['text'] ?? null);
    }

    public function testPartsPendingAndTooLarge(): void
    {
        $result = $this->save(self::payload('m1', parts: [['2', 10], ['3', self::MAX_PART_SIZE + 1], ['1.2', self::MAX_PART_SIZE]]));

        self::assertSame('created', $result['status']);
        self::assertFalse($result['complete']);
        self::assertSame(['2', '1.2'], $result['missing']);
        self::assertSame(['3'], $result['too_large']);
        self::assertNull($this->scalar("SELECT completed_at FROM mailpit_messages WHERE mailpit_id = 'm1'"));

        self::assertSame(['message_pk' => $this->pk('m1'), 'kind' => 'attachment', 'status' => 'too_large', 'sha256' => null], $this->repository->findPart('m1', '3'));
        self::assertNull($this->repository->findPart('m1', '9'));
        self::assertNull($this->repository->findPart('inconnu', '2'));
    }

    public function testMarkPartStoredCompletesTheMessage(): void
    {
        $this->save(self::payload('m1', parts: [['2', 10], ['3', 20], ['4', self::MAX_PART_SIZE + 1]]));
        $pk = $this->pk('m1');
        $sha = hash('sha256', 'contenu');

        $state = $this->repository->markPartStored($pk, '2', 7, $sha, 'm1/part-2');
        self::assertSame(['complete' => false, 'missing' => ['3'], 'too_large' => ['4']], $state);

        $state = $this->repository->markPartStored($pk, '3', 20, $sha, 'm1/part-3');
        self::assertSame(['complete' => true, 'missing' => [], 'too_large' => ['4']], $state);
        self::assertNotNull($this->scalar('SELECT completed_at FROM mailpit_messages WHERE id = ?', [$pk]));

        $part = $this->repository->findPart('m1', '2');
        self::assertSame('stored', $part['status'] ?? null);
        self::assertSame($sha, $part['sha256'] ?? null);
        self::assertSame(7, (int) $this->scalar("SELECT size FROM mailpit_parts WHERE part_id = '2'"));

        self::assertSame(['complete' => true, 'missing' => [], 'too_large' => ['4']], $this->repository->completion($pk));
    }

    public function testResendKeepsStoredParts(): void
    {
        $this->save(self::payload('m1', parts: [['2', 10]]));
        $this->repository->markPartStored($this->pk('m1'), '2', 7, hash('sha256', 'contenu'), 'm1/part-2');

        // Le relais renvoie le mail (redémarrage…) : la pièce reste enregistrée, avec sa taille réelle.
        $result = $this->save(self::payload('m1', parts: [['2', 10]]));

        self::assertSame(['status' => 'duplicate', 'complete' => true, 'missing' => [], 'too_large' => []], $result);
        self::assertSame(7, (int) $this->scalar("SELECT size FROM mailpit_parts WHERE part_id = '2'"));
    }

    public function testCompletionIsResetWhenANewPartIsAnnounced(): void
    {
        $this->save(self::payload('m1'));
        $result = $this->save(self::payload('m1', parts: [['2', 10]]));

        self::assertFalse($result['complete']);
        self::assertSame(['2'], $result['missing']);
        self::assertNull($this->scalar("SELECT completed_at FROM mailpit_messages WHERE mailpit_id = 'm1'"));
    }

    public function testPruneKeepsTheMostRecent(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->save(self::payload("m$i", parts: [['2', 10]]));
        }

        self::assertSame(['m1', 'm2'], $this->repository->prune(3));
        self::assertSame(['m3', 'm4', 'm5'], $this->pdo->query('SELECT mailpit_id FROM mailpit_messages ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
        // Pièces et destinataires supprimés avec leur mail (ON DELETE CASCADE).
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_parts'));
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_message_recipients'));

        self::assertSame([], $this->repository->prune(3));
        self::assertSame([], $this->repository->prune(10));
        self::assertSame([], $this->repository->prune(0), '0 = sans limite');
    }

    public function testPruneByBatches(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->save(self::payload("m$i"));
        }

        self::assertSame(['m1', 'm2'], $this->repository->prune(1, batch: 2));
        self::assertSame(['m3', 'm4'], $this->repository->prune(1, batch: 2));
        self::assertSame([], $this->repository->prune(1, batch: 2));
    }

    public function testMarkPartStoredAfterDeletionReturnsNull(): void
    {
        $this->save(self::payload('m1', parts: [['2', 10]]));
        $pk = $this->pk('m1');
        // Mail supprimé (purge, Dashboard, API) pendant l'envoi de sa pièce.
        self::assertTrue($this->repository->delete('m1'));

        self::assertNull($this->repository->markPartStored($pk, '2', 7, hash('sha256', 'contenu'), 'm1/part-2'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_parts'));

        // Mail toujours là, mais pièce inconnue.
        $this->save(self::payload('m2'));
        self::assertNull($this->repository->markPartStored($this->pk('m2'), '9', 7, hash('sha256', 'contenu'), 'm2/part-9'));
    }

    public function testDeleteReceivedBefore(): void
    {
        // Ordre d'arrivée différent de l'ordre de réception par Mailpit (relais en retard).
        $this->save(self::payload('recent', parts: [['2', 10]], created: '2026-11-08T10:00:00Z'));
        $this->save(self::payload('ancien2', created: '2026-11-01T10:00:00+02:00'));
        $this->save(self::payload('ancien1', parts: [['2', 10]], created: '2026-10-31T23:59:59Z'));
        $this->save(self::payload('limite', created: '2026-11-02T00:00:00Z'));

        $before = new \DateTimeImmutable('2026-11-02 01:00:00', new \DateTimeZone('Europe/Paris'));
        // Les plus anciens d'abord, par paquets ; « limite » (2 novembre 00:00 UTC) n'est pas avant.
        self::assertSame(['ancien1'], $this->repository->deleteReceivedBefore($before, batch: 1));
        self::assertSame(['ancien2'], $this->repository->deleteReceivedBefore($before, batch: 1));
        self::assertSame([], $this->repository->deleteReceivedBefore($before));

        self::assertSame(['recent', 'limite'], $this->pdo->query('SELECT mailpit_id FROM mailpit_messages ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_parts'));
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_message_recipients'));
    }

    public function testStoredPaths(): void
    {
        $this->save(self::payload('m1', parts: [['2', 10], ['3', 10], ['4', self::MAX_PART_SIZE + 1]]));
        $this->repository->markPartStored($this->pk('m1'), '2', 7, hash('sha256', 'contenu'), 'm1/part-2');
        $this->save(self::payload('m2'));

        self::assertSame(
            ['m1' => ['m1/part-2'], 'm2' => []],
            $this->repository->storedPaths(['m1', 'm2', 'inconnu']),
            'mail inconnu : pas d\'entrée ; mail sans fichier : liste vide',
        );
        self::assertSame([], $this->repository->storedPaths([]));
    }

    public function testListWithAddressFilter(): void
    {
        $this->save(self::payload('a1', ['alice@test.fr'], [['2', 10]], '2026-11-08T10:00:00Z'));
        $this->save(self::payload('b1', ['bob@test.fr'], created: '2026-11-08T11:00:00Z'));
        $this->save(self::payload('ab', ['alice@test.fr', 'bob@test.fr'], created: '2026-11-08T12:00:00Z'));
        $this->save(self::payload('a2', ['alice@test.fr'], created: '2026-11-08T09:00:00Z'));

        $all = $this->repository->list(10, 0);
        self::assertSame(4, $all['total']);
        // Du plus récent au plus ancien (date de réception par Mailpit, pas ordre d'arrivée).
        self::assertSame(['ab', 'b1', 'a1', 'a2'], array_column($all['messages'], 'id'));
        // Résumés seulement : ni corps ni en-têtes.
        self::assertArrayNotHasKey('text', $all['messages'][0]);
        self::assertArrayNotHasKey('html', $all['messages'][0]);
        self::assertArrayNotHasKey('headers', $all['messages'][0]);
        self::assertSame('Début du texte', $all['messages'][0]['snippet']);

        $alice = $this->repository->list(10, 0, ['alice@test.fr']);
        self::assertSame(3, $alice['total']);
        self::assertSame(['ab', 'a1', 'a2'], array_column($alice['messages'], 'id'));

        $page = $this->repository->list(1, 1, ['alice@test.fr'], oldestFirst: true);
        self::assertSame(3, $page['total']);
        self::assertCount(1, $page['messages']);
        $message = $page['messages'][0];
        self::assertSame('a1', $message['id']);
        self::assertArrayNotHasKey('text', $message);
        self::assertSame(['name' => 'Expéditeur', 'address' => 'sender@example.com'], $message['from']);
        self::assertSame([['name' => '', 'address' => 'alice@test.fr']], $message['to']);
        self::assertSame('2026-11-08T10:00:00.000Z', $message['created_at']);
        self::assertFalse($message['complete']);
        self::assertSame('2', $message['parts'][0]['part_id']);
        self::assertSame('pending', $message['parts'][0]['status']);
        self::assertArrayNotHasKey('storage_path', $message['parts'][0]);

        self::assertSame(['total' => 0, 'messages' => []], $this->repository->list(10, 0, []));
        self::assertSame(0, $this->repository->list(10, 0, ['inconnu@test.fr'])['total']);
    }

    public function testListAndExistsWithSinceAndCompleteOnly(): void
    {
        $this->save(self::payload('ancien', ['alice@test.fr'], created: '2026-11-09T09:00:00Z'));
        // Reçu à 14:03:00.123456, affiché « 14:03:00.123Z » par l'API ; une pièce encore attendue.
        $this->save(self::payload('piece', ['alice@test.fr'], [['2', 10]], '2026-11-09T14:03:00.123456Z'));
        $this->save(self::payload('bob', ['bob@test.fr'], created: '2026-11-09T15:00:00Z'));

        $since = new DateTimeImmutable('2026-11-09T14:00:00Z');
        self::assertSame(['bob', 'piece'], array_column($this->repository->list(10, 0, since: $since)['messages'], 'id'));
        self::assertSame(['bob'], array_column($this->repository->list(10, 0, since: $since, completeOnly: true)['messages'], 'id'));
        self::assertSame(1, $this->repository->list(10, 0, since: $since, completeOnly: true)['total']);
        self::assertSame(['piece'], array_column($this->repository->list(10, 0, ['alice@test.fr'], since: $since)['messages'], 'id'));

        // Strictement après, à la milliseconde près : la date affichée d'un mail ne le contient pas.
        self::assertTrue($this->repository->exists(['alice@test.fr'], new DateTimeImmutable('2026-11-09T14:03:00.122999Z')));
        self::assertFalse($this->repository->exists(['alice@test.fr'], new DateTimeImmutable('2026-11-09T14:03:00.123Z')));
        // Même instant, autre fuseau.
        self::assertFalse($this->repository->exists(['alice@test.fr'], new DateTimeImmutable('2026-11-09T15:03:00.123+01:00')));

        self::assertTrue($this->repository->exists(['alice@test.fr'], $since));
        self::assertFalse($this->repository->exists(['alice@test.fr'], $since, completeOnly: true));
        self::assertTrue($this->repository->exists(null, $since, completeOnly: true));
        self::assertTrue($this->repository->exists(['alice@test.fr'], completeOnly: true), 'sans since : « ancien »');
        self::assertFalse($this->repository->exists([]));
        self::assertFalse($this->repository->exists(['inconnu@test.fr']));

        // La pièce arrive : le mail devient complet.
        $this->repository->markPartStored($this->pk('piece'), '2', 10, hash('sha256', 'x'), 'piece/part-2');
        self::assertTrue($this->repository->exists(['alice@test.fr'], $since, completeOnly: true));
    }

    public function testExistsSeesMessagesSavedByAnotherConnection(): void
    {
        // GET /v1/messages?wait=… répète exists() sur sa connexion, pendant que le relais enregistre
        // le mail sur une autre : aucune transaction (instantané) ne doit masquer le nouveau mail.
        $since = new DateTimeImmutable('2026-11-09T14:00:00Z');
        self::assertFalse($this->repository->exists(['alice@test.fr'], $since, completeOnly: true));

        $relay = new MessageRepository(new Database(TestDatabase::config()));
        $relay->save(self::message(self::payload('nouveau', ['alice@test.fr'], [['2', 10]], '2026-11-09T14:03:01Z')), null, '203.0.113.10', '{}', self::MAX_PART_SIZE);
        self::assertFalse($this->repository->exists(['alice@test.fr'], $since, completeOnly: true), 'pièce encore attendue');
        self::assertTrue($this->repository->exists(['alice@test.fr'], $since));

        $relay->markPartStored($this->pk('nouveau'), '2', 10, hash('sha256', 'x'), 'nouveau/part-2');
        self::assertTrue($this->repository->exists(['alice@test.fr'], $since, completeOnly: true));
    }

    public function testRecipientsAndCountByAddress(): void
    {
        $this->save(self::payload('a1', ['alice@test.fr']));
        $this->save(self::payload('ab', ['alice@test.fr', 'bob@test.fr']));

        self::assertSame(['alice@test.fr' => 2, 'bob@test.fr' => 1], $this->repository->recipients());
        self::assertSame(
            ['bob@test.fr' => 1, 'carol@test.fr' => 0],
            $this->repository->countByAddress(['bob@test.fr', 'carol@test.fr']),
        );
        self::assertSame([], $this->repository->countByAddress([]));
    }

    public function testDeleteWithScope(): void
    {
        $this->save(self::payload('m1', ['alice@test.fr'], [['2', 10]]));

        self::assertFalse($this->repository->delete('m1', ['bob@test.fr']), 'hors des adresses autorisées');
        self::assertFalse($this->repository->delete('m1', []), 'aucune adresse autorisée');
        self::assertFalse($this->repository->delete('inconnu'));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_messages'));

        self::assertTrue($this->repository->delete('m1', ['bob@test.fr', 'alice@test.fr']));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_messages'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_parts'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_message_recipients'));

        $this->save(self::payload('m2', ['carol@test.fr']));
        self::assertTrue($this->repository->delete('m2'), 'sans condition (Dashboard)');
    }

    public function testDeleteByAddress(): void
    {
        $this->save(self::payload('a1', ['alice@test.fr']));
        $this->save(self::payload('ab', ['alice@test.fr', 'bob@test.fr']));
        $this->save(self::payload('b1', ['bob@test.fr']));

        $deleted = $this->repository->deleteByAddress('alice@test.fr');
        sort($deleted);

        self::assertSame(['a1', 'ab'], $deleted);
        self::assertSame(['b1'], $this->pdo->query('SELECT mailpit_id FROM mailpit_messages')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame([], $this->repository->deleteByAddress('alice@test.fr'));
    }

    public function testListExistsFindAndDeleteWithPatterns(): void
    {
        $this->save(self::payload('p1', ['monapp-1@test.fr'], created: '2026-11-08T10:00:00Z'));
        $this->save(self::payload('p2', ['MonApp-2@Test.fr', 'monapp-3@test.fr'], created: '2026-11-08T11:00:00Z'));
        $this->save(self::payload('a1', ['alice@test.fr'], created: '2026-11-08T12:00:00Z'));
        $this->save(self::payload('x1', ['autre-1@test.fr', 'monapp-1@test.fr.evil.com'], created: '2026-11-08T13:00:00Z'));

        $list = $this->repository->list(10, 0, [], patterns: ['monapp-*@test.fr']);
        self::assertSame(2, $list['total'], 'p2 compté une fois, même avec deux destinataires du motif');
        self::assertSame(['p2', 'p1'], array_column($list['messages'], 'id'));

        // Adresses et motifs réunis.
        $list = $this->repository->list(10, 0, ['alice@test.fr'], patterns: ['monapp-*@test.fr']);
        self::assertSame(['a1', 'p2', 'p1'], array_column($list['messages'], 'id'));

        // Plusieurs motifs ; sans effet quand $addresses est null (tous les mails).
        self::assertSame(3, $this->repository->list(10, 0, [], patterns: ['monapp-*@test.fr', '*-1@test.fr'])['total']);
        self::assertSame(4, $this->repository->list(10, 0, null, patterns: ['monapp-*@test.fr'])['total']);
        self::assertSame(0, $this->repository->list(10, 0, [], patterns: ['inconnu-*@test.fr'])['total']);

        self::assertTrue($this->repository->exists([], patterns: ['monapp-*@test.fr']));
        self::assertTrue($this->repository->exists([], new DateTimeImmutable('2026-11-08T10:30:00Z'), patterns: ['monapp-*@test.fr']));
        self::assertFalse($this->repository->exists([], new DateTimeImmutable('2026-11-08T11:30:00Z'), patterns: ['monapp-*@test.fr']));
        self::assertFalse($this->repository->exists([], patterns: ['inconnu-*@test.fr']));

        self::assertSame('p1', $this->repository->find('p1', [], patterns: ['monapp-*@test.fr'])['id'] ?? null);
        self::assertNull($this->repository->find('a1', [], patterns: ['monapp-*@test.fr']));
        self::assertNull($this->repository->find('x1', [], patterns: ['monapp-*@test.fr']), 'autre domaine');

        self::assertFalse($this->repository->delete('a1', [], ['monapp-*@test.fr']));
        self::assertTrue($this->repository->delete('p1', [], ['monapp-*@test.fr']));
        self::assertSame(1, $this->repository->list(10, 0, [], patterns: ['monapp-*@test.fr'])['total']);
    }

    public function testWithinRestrictsTheMailsOfAPageToItsAddressesAndPatterns(): void
    {
        $this->save(self::payload('l1', ['qa-inscription@acme.fr'], created: '2026-11-08T10:00:00Z'));
        $this->save(self::payload('l2', ['qa-inscription-42@acme.fr'], created: '2026-11-08T11:00:00Z'));
        $this->save(self::payload('t1', ['qa-facture@acme.fr'], created: '2026-11-08T12:00:00Z'));
        $this->save(self::payload('d1', ['dev-1@acme.fr'], created: '2026-11-08T13:00:00Z'));
        $this->save(self::payload('g1', ['qa-inscription@globex.fr'], created: '2026-11-08T14:00:00Z'));
        $list = ['qa-inscription@acme.fr', 'qa-inscription-*@acme.fr'];

        // Sans restriction de portée (super administrateur) : la page seule décide.
        self::assertSame(['l2', 'l1'], array_column($this->repository->list(10, 0, null, within: $list)['messages'], 'id'));
        self::assertSame(['d1', 't1', 'l2', 'l1'], array_column($this->repository->list(10, 0, null, within: ['*@acme.fr'])['messages'], 'id'));
        self::assertSame(5, $this->repository->list(10, 0, null, within: null)['total']);
        self::assertSame(['total' => 0, 'messages' => []], $this->repository->list(10, 0, null, within: []), 'page sans adresse : aucun mail');

        // Croisée avec la portée du compte : seulement ce qu'il voit, et seulement dans la page.
        $team = ['qa-*@acme.fr'];
        self::assertSame(['t1', 'l2', 'l1'], array_column($this->repository->list(10, 0, [], patterns: $team, within: ['*@acme.fr'])['messages'], 'id'));
        self::assertSame(['l2', 'l1'], array_column($this->repository->list(10, 0, [], patterns: $team, within: $list)['messages'], 'id'));
        self::assertSame(['l1'], array_column($this->repository->list(10, 0, ['qa-inscription@acme.fr'], within: ['*@acme.fr'])['messages'], 'id'));
        self::assertSame(0, $this->repository->list(10, 0, [], patterns: $team, within: ['dev-*@acme.fr'])['total']);
        // Filtre d'adresse de la page, en plus.
        self::assertSame(['l2'], array_column($this->repository->list(10, 0, ['qa-inscription-42@acme.fr'], within: $list)['messages'], 'id'));

        self::assertSame('l2', $this->repository->find('l2', [], patterns: $team, within: $list)['id'] ?? null);
        self::assertNull($this->repository->find('t1', [], patterns: $team, within: $list), 'vu par le compte, hors de la page');
        self::assertNull($this->repository->find('d1', [], patterns: $team, within: ['*@acme.fr']), 'dans la page, pas vu par le compte');
        self::assertSame('g1', $this->repository->find('g1', null, within: ['*@globex.fr'])['id'] ?? null);
        self::assertNull($this->repository->find('g1', null, within: []));
    }

    public function testPatternsAreExact(): void
    {
        // « _ » et « % » sont des caractères ordinaires d'une adresse, pas des jokers de LIKE.
        $this->save(self::payload('u1', ['mon_app-1@test.fr']));
        $this->save(self::payload('u2', ['monxapp-1@test.fr']));
        $this->save(self::payload('pc', ['100%-1@test.fr']));
        $this->save(self::payload('pz', ['1000-1@test.fr']));
        $this->save(self::payload('ex', ['ex!-1@test.fr']));
        // Comparés octet par octet : « ö » ne vaut pas « o » (la collation de la colonne les confondrait).
        $this->save(self::payload('ac', ['mönapp-1@test.fr']));

        self::assertSame(['u1'], array_column($this->repository->list(10, 0, [], patterns: ['mon_app-*@test.fr'])['messages'], 'id'));
        self::assertSame(['pc'], array_column($this->repository->list(10, 0, [], patterns: ['100%-*@test.fr'])['messages'], 'id'));
        self::assertSame(['ex'], array_column($this->repository->list(10, 0, [], patterns: ['ex!-*@test.fr'])['messages'], 'id'));
        self::assertSame(0, $this->repository->list(10, 0, [], patterns: ['monapp-*@test.fr'])['total']);
        self::assertSame(['ac'], array_column($this->repository->list(10, 0, [], patterns: ['mönapp-*@test.fr'])['messages'], 'id'));
    }

    public function testCountByPattern(): void
    {
        $this->save(self::payload('p1', ['monapp-1@test.fr']));
        $this->save(self::payload('p2', ['monapp-2@test.fr', 'monapp-3@test.fr']));
        $this->save(self::payload('a1', ['alice@test.fr']));

        self::assertSame(
            ['monapp-*@test.fr' => 2, '*@test.fr' => 3, 'inconnu-*@test.fr' => 0],
            $this->repository->countByPattern(['monapp-*@test.fr', '*@test.fr', 'inconnu-*@test.fr']),
        );
        self::assertSame([], $this->repository->countByPattern([]));

        // Adresses et motifs réunis, par ordre alphabétique.
        self::assertSame(
            ['alice@test.fr' => 1, 'carol@test.fr' => 0, 'monapp-*@test.fr' => 2],
            $this->repository->countByAddressAndPattern(['carol@test.fr', 'alice@test.fr'], ['monapp-*@test.fr']),
        );
    }

    public function testDeleteByPattern(): void
    {
        $this->save(self::payload('p1', ['monapp-1@test.fr']));
        $this->save(self::payload('p2', ['monapp-2@test.fr', 'monapp-3@test.fr', 'alice@test.fr']));
        $this->save(self::payload('a1', ['alice@test.fr']));

        $deleted = $this->repository->deleteByPattern('monapp-*@test.fr');
        sort($deleted);

        self::assertSame(['p1', 'p2'], $deleted, 'chaque mail une seule fois');
        self::assertSame(['a1'], $this->pdo->query('SELECT mailpit_id FROM mailpit_messages')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame([], $this->repository->deleteByPattern('monapp-*@test.fr'));
    }

    public function testFindIncludesStoragePath(): void
    {
        $this->save(self::payload('m1', parts: [['2', 10]]));
        $this->repository->markPartStored($this->pk('m1'), '2', 10, hash('sha256', 'x'), 'm1/part-2');

        $message = $this->repository->find('m1');

        self::assertNotNull($message);
        self::assertTrue($message['complete']);
        self::assertSame('m1/part-2', $message['parts'][0]['storage_path']);
        self::assertSame('Texte de m1', $message['text']);
        self::assertSame('<p>HTML de m1</p>', $message['html']);
        self::assertSame(['Subject' => ['Sujet m1']], $message['headers']);
        self::assertNull($this->repository->find('inconnu'));
    }

    public function testFindWithScope(): void
    {
        $payload = self::payload('m1', ['alice@test.fr'], [['2', 10]]);
        $payload['Bcc'] = [['Name' => '', 'Address' => 'carol@test.fr']];
        $this->save($payload);
        $this->repository->markPartStored($this->pk('m1'), '2', 10, hash('sha256', 'x'), 'm1/part-2');

        self::assertNull($this->repository->find('m1', ['bob@test.fr']), 'hors des adresses autorisées');
        self::assertNull($this->repository->find('m1', []), 'aucune adresse autorisée');
        self::assertNull($this->repository->find('inconnu', ['alice@test.fr']));

        $message = $this->repository->find('m1', ['bob@test.fr', 'carol@test.fr'], withPath: false);
        self::assertNotNull($message, 'destinataire en Bcc');
        self::assertSame('m1', $message['id']);
        self::assertSame('Texte de m1', $message['text']);
        self::assertArrayNotHasKey('storage_path', $message['parts'][0]);
        self::assertSame('stored', $message['parts'][0]['status']);
    }
}
