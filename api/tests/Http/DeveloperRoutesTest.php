<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Persistence\TeamRepository;
use App\Tests\Support\AppTestCase;
use App\Tests\Support\TempDir;
use Psr\Http\Message\ResponseInterface;

/**
 * Routes des développeurs (jeton « mpt_… ») : GET /v1/messages, GET /v1/messages/{id},
 * GET /v1/addresses, DELETE. Chaque jeton est celui d'une liste (createListToken) : il voit les
 * adresses et les motifs de sa liste.
 */
final class DeveloperRoutesTest extends AppTestCase
{
    /** Jeton d'une liste avec alice@test.fr et carol@test.fr. */
    private string $token;
    /** Jeton d'une liste sans adresse. */
    private string $emptyToken;
    /** Liste de $token. */
    private int $listId;

    protected function setUp(): void
    {
        parent::setUp();

        $created = $this->createListToken(['alice@test.fr', 'carol@test.fr']);
        $this->token = $created['token'];
        $this->listId = $created['list_id'];
        $this->emptyToken = $this->createListToken([], 'Vide')['token'];

        // Mails reçus par Mailpit dans l'ordre a1, b1, ab, a2 (a2 le plus récent).
        $this->postMessage(self::payload('a1', ['Alice@Test.fr'], [['2', 1]], '2026-11-08T10:00:00Z'));
        $this->postPart('a1', '2', 'x');
        $this->postMessage(self::payload('b1', ['bob@test.fr'], created: '2026-11-08T11:00:00Z'));
        $this->postMessage(self::payload('ab', ['alice@test.fr', 'bob@test.fr'], created: '2026-11-08T12:00:00Z'));
        $this->postMessage(self::payload('a2', ['alice@test.fr'], created: '2026-11-08T13:00:00Z'));
    }

    private function get(string $path, ?string $token = null, string $ip = self::OTHER_IP): ResponseInterface
    {
        return $this->request('GET', $path, ['Authorization' => 'Bearer ' . ($token ?? $this->token)], ip: $ip);
    }

    private function delete(string $path, ?string $token = null): ResponseInterface
    {
        return $this->request('DELETE', $path, ['Authorization' => 'Bearer ' . ($token ?? $this->token)], ip: self::OTHER_IP);
    }

    public function testListOnlyShowsTheTokenAddresses(): void
    {
        $response = $this->get('/v1/messages');

        self::assertSame(200, $response->getStatusCode());
        $data = self::json($response);
        self::assertSame(3, $data['total']);
        self::assertSame(3, $data['count']);
        self::assertSame(5, $data['limit']);
        self::assertSame(0, $data['offset']);
        self::assertSame(1, $data['page']);
        self::assertSame(['a2', 'ab', 'a1'], array_column($data['messages'], 'id'));
        // Résumés : ni corps ni en-têtes ; les pièces sont décrites, jamais le chemin des fichiers.
        $a1 = $data['messages'][2];
        self::assertSame('Sujet a1', $a1['subject']);
        self::assertSame('Début du texte', $a1['snippet']);
        self::assertTrue($a1['complete']);
        foreach (['text', 'html', 'headers'] as $key) {
            self::assertArrayNotHasKey($key, $a1);
        }
        self::assertSame('stored', $a1['parts'][0]['status']);
        self::assertArrayNotHasKey('storage_path', $a1['parts'][0]);
    }

    public function testShowMessage(): void
    {
        $list = self::json($this->get('/v1/messages?limit=25'));
        $response = $this->get('/v1/messages/a1');

        self::assertSame(200, $response->getStatusCode());
        $data = self::json($response);
        // Les champs de la liste, plus le corps et les en-têtes.
        $summary = $list['messages'][array_search('a1', array_column($list['messages'], 'id'), true)];
        self::assertSame($summary, array_diff_key($data, array_flip(['text', 'html', 'headers'])));
        self::assertSame('Texte de a1', $data['text']);
        self::assertSame('<p>HTML de a1</p>', $data['html']);
        self::assertSame(['Subject' => ['Sujet a1']], $data['headers']);
        self::assertSame('fichier-2.txt', $data['parts'][0]['file_name']);
        self::assertArrayNotHasKey('storage_path', $data['parts'][0]);
        self::assertStringNotContainsString('part-2', (string) $response->getBody(), 'aucun chemin de fichier');

        // Reçu aussi par une autre adresse : visible.
        self::assertSame('ab', self::json($this->get('/v1/messages/ab'))['id']);
    }

    public function testShowMessageWithoutHeaders(): void
    {
        $payload = self::payload('nh', ['alice@test.fr']);
        unset($payload['Headers'], $payload['HTML']);
        $this->postMessage($payload);

        $response = $this->get('/v1/messages/nh');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"headers":{}', (string) $response->getBody(), 'toujours un objet JSON');
        self::assertNull(self::json($response)['html']);
    }

    public function testShowMessageOutsideTheTokenAddresses(): void
    {
        // Même réponse pour un mail d'une autre adresse et un mail inconnu : son existence n'est pas révélée.
        foreach (['b1', 'inconnu', 'id.invalide', str_repeat('a', 65)] as $id) {
            $response = $this->get('/v1/messages/' . $id);
            self::assertSame(404, $response->getStatusCode(), $id);
            self::assertSame(['error' => 'mail inconnu'], self::json($response), $id);
        }
        self::assertSame(404, $this->get('/v1/messages/a1', $this->emptyToken)->getStatusCode(), 'jeton sans adresse');
        self::assertSame(404, $this->get('/v1/messages/')->getStatusCode(), 'sans ID');

        // Destinataire en Bcc seulement : visible.
        $payload = self::payload('bcc', ['bob@test.fr']);
        $payload['Bcc'] = [['Name' => '', 'Address' => 'carol@test.fr']];
        $this->postMessage($payload);
        self::assertSame(200, $this->get('/v1/messages/bcc')->getStatusCode());
    }

    public function testListPagination(): void
    {
        $data = self::json($this->get('/v1/messages?limit=2&page=2'));
        self::assertSame(['a1'], array_column($data['messages'], 'id'));
        self::assertSame(2, $data['offset']);
        self::assertSame(2, $data['page']);

        $data = self::json($this->get('/v1/messages?limit=1&offset=1'));
        self::assertSame(['ab'], array_column($data['messages'], 'id'));
        self::assertSame(2, $data['page']);
    }

    public function testListOneAddress(): void
    {
        $data = self::json($this->get('/v1/messages?address=' . rawurlencode(' ALICE@test.fr')));
        self::assertSame(3, $data['total']);

        $data = self::json($this->get('/v1/messages?address=carol@test.fr'));
        self::assertSame(0, $data['total']);
        self::assertSame([], $data['messages']);

        $response = $this->get('/v1/messages?address=bob@test.fr');
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['error' => 'l\'adresse « bob@test.fr » n\'est pas associée à ce jeton'], self::json($response));
    }

    public function testListInvalidParameters(): void
    {
        foreach (['limit=0', 'limit=26', 'limit=abc', 'page=0', 'offset=-1', 'offset=1&page=2', 'address='] as $query) {
            $response = $this->get('/v1/messages?' . $query);
            self::assertSame(400, $response->getStatusCode(), $query);
            self::assertArrayHasKey('error', self::json($response));
        }
    }

    public function testTokenWithoutAddressSeesNothing(): void
    {
        $data = self::json($this->get('/v1/messages', $this->emptyToken));

        self::assertSame(0, $data['total']);
        self::assertSame([], $data['messages']);
    }

    public function testMissingOrUnknownToken(): void
    {
        $response = $this->request('GET', '/v1/messages', ip: self::OTHER_IP);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer', $response->getHeaderLine('WWW-Authenticate'));

        self::assertSame(401, $this->get('/v1/messages', 'mpt_inconnu')->getStatusCode());
        self::assertSame(401, $this->get('/v1/messages/a1', 'mpt_inconnu')->getStatusCode());
        self::assertSame(401, $this->request('GET', '/v1/messages/a1', ip: self::OTHER_IP)->getStatusCode());
        self::assertSame(401, $this->get('/v1/addresses', 'mpt_inconnu')->getStatusCode());
        self::assertSame(401, $this->delete('/v1/messages/a1', 'mpt_inconnu')->getStatusCode());
        self::assertSame(401, $this->delete('/v1/addresses?address=alice@test.fr', 'mpt_inconnu')->getStatusCode());
    }

    public function testEachListTokenIsLimitedTo120RequestsEvery2Minutes(): void
    {
        // Seau du jeton vide, dernière recharge il y a 75 s : la prochaine dans 45 s (le détail du seau
        // et des recharges est vérifié dans TokenRepositoryTest).
        $this->refilledSecondsAgo(75);
        $this->setRemaining($this->token, 0);

        $refused = [
            $this->get('/v1/messages'),
            $this->get('/v1/messages?address=alice@test.fr&wait=5'),
            $this->get('/v1/messages/a1'),
            $this->get('/v1/addresses'),
            $this->delete('/v1/messages/a1'),
            $this->delete('/v1/addresses?address=alice@test.fr'),
        ];
        foreach ($refused as $response) {
            self::assertSame(429, $response->getStatusCode());
            self::assertSame('45', $response->getHeaderLine('Retry-After'));
            self::assertSame(['error' => 'trop de requêtes : 120 toutes les 2 minutes au plus pour un jeton, réessayez dans 45 s'], self::json($response));
        }
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM mailpit_messages WHERE mailpit_id = 'a1'"), 'rien de supprimé');
        self::assertSame(0, $this->remaining($this->token), 'les refus ne prennent rien');

        // Les autres jetons ont leur propre seau ; celui du relais n'est pas limité.
        self::assertSame(200, $this->get('/v1/messages', $this->emptyToken)->getStatusCode());
        self::assertSame(119, $this->remaining($this->emptyToken));
        self::assertSame(200, $this->get('/v1/messages', self::RELAY_TOKEN, self::RELAY_IP)->getStatusCode());
        // Un jeton inconnu reste un 401.
        self::assertSame(401, $this->get('/v1/messages', 'mpt_inconnu')->getStatusCode());

        // 2 minutes après la recharge, la requête suivante remplit les seaux de tous les jetons.
        $this->refilledSecondsAgo(120);
        self::assertSame(200, $this->get('/v1/messages')->getStatusCode());
        self::assertSame(119, $this->remaining($this->token));
        self::assertNull($this->scalar('SELECT rate_remaining FROM mailpit_tokens WHERE token_hash = ?', [hash('sha256', $this->emptyToken)]), 'seau de l\'autre jeton rempli aussi');
    }

    public function testRateLimitIsConfigurable(): void
    {
        $this->useConfig(['tokens' => ['rate_limit' => 6]] + $this->config());
        for ($i = 0; $i < 6; $i++) {
            self::assertSame(200, $this->get('/v1/messages')->getStatusCode());
        }
        $this->refilledSecondsAgo(75);
        $response = $this->get('/v1/messages');
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('45', $response->getHeaderLine('Retry-After'));
        self::assertSame(['error' => 'trop de requêtes : 6 toutes les 2 minutes au plus pour un jeton, réessayez dans 45 s'], self::json($response));

        // 0 : sans limite, même seau vide ; rien n'est écrit.
        $this->useConfig(['tokens' => ['rate_limit' => 0]] + $this->config());
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(200, $this->get('/v1/messages')->getStatusCode());
        }
        self::assertSame(0, $this->remaining($this->token));
    }

    /** Dernière recharge des seaux (heure de MySQL) il y a $seconds secondes. */
    private function refilledSecondsAgo(int $seconds): void
    {
        $this->pdo->prepare('REPLACE INTO mailpit_token_refill (id, refilled_at) VALUES (1, NOW(6) - INTERVAL ? SECOND)')->execute([$seconds]);
    }

    private function setRemaining(string $token, int $remaining): void
    {
        $this->pdo->prepare('UPDATE mailpit_tokens SET rate_remaining = ? WHERE token_hash = ?')->execute([$remaining, hash('sha256', $token)]);
    }

    private function remaining(string $token): int
    {
        return (int) $this->scalar('SELECT rate_remaining FROM mailpit_tokens WHERE token_hash = ?', [hash('sha256', $token)]);
    }

    public function testRelayTokenListsEverythingFromAllowedIpsOnly(): void
    {
        $data = self::json($this->get('/v1/messages?limit=25', self::RELAY_TOKEN, self::RELAY_IP));
        self::assertSame(4, $data['total']);

        $data = self::json($this->get('/v1/messages?address=bob@test.fr', self::RELAY_TOKEN, self::RELAY_IP));
        self::assertSame(['ab', 'b1'], array_column($data['messages'], 'id'));

        // Un mail complet, quelles que soient ses adresses.
        $response = $this->get('/v1/messages/b1', self::RELAY_TOKEN, self::RELAY_IP);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Texte de b1', self::json($response)['text']);
        self::assertSame(404, $this->get('/v1/messages/inconnu', self::RELAY_TOKEN, self::RELAY_IP)->getStatusCode());

        $response = $this->get('/v1/messages', self::RELAY_TOKEN, self::OTHER_IP);
        self::assertSame(403, $response->getStatusCode());
        $response = $this->get('/v1/messages/b1', self::RELAY_TOKEN, self::OTHER_IP);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['error' => 'Forbidden'], self::json($response));

        // Le jeton du relais ne sert qu'à la lecture des mails : pas aux autres routes des développeurs.
        self::assertSame(401, $this->get('/v1/addresses', self::RELAY_TOKEN, self::RELAY_IP)->getStatusCode());
        self::assertSame(401, $this->delete('/v1/messages/b1', self::RELAY_TOKEN)->getStatusCode());
    }

    public function testAddresses(): void
    {
        $response = $this->get('/v1/addresses');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'count'     => 2,
            'addresses' => [
                ['address' => 'alice@test.fr', 'messages' => 3, 'pattern' => false],
                ['address' => 'carol@test.fr', 'messages' => 0, 'pattern' => false],
            ],
        ], self::json($response));

        self::assertSame(['count' => 0, 'addresses' => []], self::json($this->get('/v1/addresses', $this->emptyToken)));
    }

    /**
     * Jeton d'une liste avec le motif monapp-*@test.fr et alice@test.fr, et trois mails de plus :
     * p1 (monapp-1), p2 (monapp-2 et bob), x1 (hors du motif : autre domaine, autre préfixe).
     */
    private function patternToken(): string
    {
        $created = $this->createListToken(['monapp-*@test.fr', 'alice@test.fr'], 'Projet M');

        $this->postMessage(self::payload('p1', ['MonApp-1@Test.fr'], [['2', 1]], '2026-11-08T14:00:00Z'));
        $this->postPart('p1', '2', 'x');
        $this->postMessage(self::payload('p2', ['monapp-2@test.fr', 'bob@test.fr'], created: '2026-11-08T15:00:00Z'));
        $this->postMessage(self::payload('x1', ['monapp-1@test.fr.evil.com', 'autre-1@test.fr'], created: '2026-11-08T16:00:00Z'));

        return $created['token'];
    }

    public function testPatternListsEveryAddressItCovers(): void
    {
        $token = $this->patternToken();

        $data = self::json($this->get('/v1/messages?limit=25', $token));
        self::assertSame(['p2', 'p1', 'a2', 'ab', 'a1'], array_column($data['messages'], 'id'), 'le motif, plus alice');

        // Une adresse couverte par le motif, jamais associée telle quelle.
        $data = self::json($this->get('/v1/messages?address=' . rawurlencode('MONAPP-1@test.fr'), $token));
        self::assertSame(['p1'], array_column($data['messages'], 'id'));
        self::assertSame(0, self::json($this->get('/v1/messages?address=monapp-inconnue@test.fr', $token))['total']);

        // Le motif lui-même : tous les mails qu'il couvre.
        $data = self::json($this->get('/v1/messages?address=' . rawurlencode('monapp-*@test.fr'), $token));
        self::assertSame(['p2', 'p1'], array_column($data['messages'], 'id'));
        self::assertSame(2, self::json($this->get('/v1/messages?address=monapp-**@test.fr', $token))['total'], '« ** » vaut « * »');

        $response = $this->get('/v1/messages?address=' . rawurlencode('monapp-1*@test.fr'), $token);
        self::assertSame(403, $response->getStatusCode(), 'motif plus étroit que celui du jeton');
        self::assertSame(['error' => 'le motif « monapp-1*@test.fr » n\'est pas associé à ce jeton'], self::json($response));
        self::assertSame(403, $this->get('/v1/messages?address=*@test.fr', $token)->getStatusCode(), 'motif plus large');
        self::assertSame(403, $this->get('/v1/messages?address=monapp-*@test.fr')->getStatusCode(), 'jeton sans ce motif');

        $response = $this->get('/v1/messages?address=' . rawurlencode('monapp@*.fr'), $token);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => '« address » : motif « monapp@*.fr » invalide (un seul joker « * », avant le @)'], self::json($response));
        $response = $this->get('/v1/messages?address=' . rawurlencode('monapp-*-*@test.fr'), $token);
        self::assertSame(400, $response->getStatusCode(), 'un seul joker par motif');

        foreach (['bob@test.fr', 'monapp-1@test.fr.evil.com', 'autre-1@test.fr'] as $address) {
            self::assertSame(403, $this->get('/v1/messages?address=' . rawurlencode($address), $token)->getStatusCode(), $address);
        }

        // Le jeton du relais filtre sur n'importe quel motif.
        $data = self::json($this->get('/v1/messages?address=' . rawurlencode('*-1@test.fr'), self::RELAY_TOKEN, self::RELAY_IP));
        self::assertSame(['x1', 'p1'], array_column($data['messages'], 'id'));
    }

    public function testPatternShowsAndDeletesTheMessagesItCovers(): void
    {
        $token = $this->patternToken();

        self::assertSame(200, $this->get('/v1/messages/p1', $token)->getStatusCode());
        self::assertSame(404, $this->get('/v1/messages/x1', $token)->getStatusCode(), 'hors du motif');
        self::assertSame(404, $this->get('/v1/messages/b1', $token)->getStatusCode());

        self::assertSame(404, $this->delete('/v1/messages/x1', $token)->getStatusCode());
        self::assertSame(['a1/part-2', 'p1/part-2'], TempDir::files($this->storageDir));
        self::assertSame(['id' => 'p1', 'deleted' => true], self::json($this->delete('/v1/messages/p1', $token)));
        self::assertSame(['a1/part-2'], TempDir::files($this->storageDir), 'pièces de p1 effacées du disque');
    }

    public function testLegacyPatternWithSeveralWildcardsStillWorks(): void
    {
        // Motif enregistré quand plusieurs jokers étaient permis : il ne peut plus être ajouté, mais
        // il continue de couvrir ses adresses, et s'utilise tel quel jusqu'à son retrait.
        $token = $this->patternToken();
        $this->pdo->exec("UPDATE mailpit_list_addresses SET address = 'mon*-*@test.fr' WHERE address = 'monapp-*@test.fr'");

        $data = self::json($this->get('/v1/messages?address=' . rawurlencode('monapp-2@test.fr'), $token));
        self::assertSame(['p2'], array_column($data['messages'], 'id'));
        $data = self::json($this->get('/v1/messages?address=' . rawurlencode('mon*-*@test.fr'), $token));
        self::assertSame(['p2', 'p1'], array_column($data['messages'], 'id'));
        self::assertSame(400, $this->get('/v1/messages?address=' . rawurlencode('mon*-*-*@test.fr'), $token)->getStatusCode(), 'pas celui du jeton, et invalide');

        $response = $this->delete('/v1/addresses?address=' . rawurlencode('mon*-*@test.fr'), $token);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, self::json($response)['deleted']);
    }

    public function testPatternInAddresses(): void
    {
        $token = $this->patternToken();

        self::assertSame([
            'count'     => 2,
            'addresses' => [
                ['address' => 'alice@test.fr', 'messages' => 3, 'pattern' => false],
                ['address' => 'monapp-*@test.fr', 'messages' => 2, 'pattern' => true],
            ],
        ], self::json($this->get('/v1/addresses', $token)));
    }

    public function testDeleteAddressMessagesWithAPattern(): void
    {
        $token = $this->patternToken();

        // Une adresse couverte par le motif.
        self::assertSame(['address' => 'monapp-2@test.fr', 'deleted' => 1], self::json($this->delete('/v1/addresses?address=monapp-2@test.fr', $token)));
        self::assertSame(403, $this->delete('/v1/addresses?address=autre-1@test.fr', $token)->getStatusCode());

        // Le motif entier : tous les mails qu'il couvre.
        $this->postMessage(self::payload('p3', ['monapp-3@test.fr']));
        self::assertSame(403, $this->delete('/v1/addresses?address=' . rawurlencode('monapp-3*@test.fr'), $token)->getStatusCode());
        self::assertSame(400, $this->delete('/v1/addresses?address=' . rawurlencode('*@*'), $token)->getStatusCode());
        $response = $this->delete('/v1/addresses?address=' . rawurlencode('MonApp-*@test.fr'), $token);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['address' => 'monapp-*@test.fr', 'deleted' => 2], self::json($response));
        self::assertSame(['a1/part-2'], TempDir::files($this->storageDir), 'pièces de p1 effacées');
        self::assertSame(
            ['a1', 'a2', 'ab', 'b1', 'x1'],
            $this->pdo->query('SELECT mailpit_id FROM mailpit_messages ORDER BY mailpit_id')->fetchAll(\PDO::FETCH_COLUMN),
        );
    }

    public function testDeleteMessage(): void
    {
        self::assertSame(['a1/part-2'], TempDir::files($this->storageDir));

        $response = $this->delete('/v1/messages/b1');
        self::assertSame(404, $response->getStatusCode(), 'mail d\'une autre adresse');
        self::assertSame(['error' => 'mail inconnu'], self::json($response));
        self::assertSame(404, $this->delete('/v1/messages/inconnu')->getStatusCode());
        self::assertSame(404, $this->delete('/v1/messages/a1', $this->emptyToken)->getStatusCode());

        $response = $this->delete('/v1/messages/a1');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id' => 'a1', 'deleted' => true], self::json($response));
        self::assertSame([], TempDir::files($this->storageDir), 'pièces effacées du disque');
        self::assertFalse(is_dir($this->storageDir . '/a1'));
        self::assertSame(404, $this->delete('/v1/messages/a1')->getStatusCode());

        // Un mail reçu aussi par une autre adresse peut être supprimé.
        self::assertSame(200, $this->delete('/v1/messages/ab')->getStatusCode());
        self::assertSame(['a2', 'b1'], $this->pdo->query('SELECT mailpit_id FROM mailpit_messages ORDER BY mailpit_id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testDeleteAddressMessages(): void
    {
        $response = $this->delete('/v1/addresses?address=' . rawurlencode('Alice@test.fr'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['address' => 'alice@test.fr', 'deleted' => 3], self::json($response));
        self::assertSame(['b1'], $this->pdo->query('SELECT mailpit_id FROM mailpit_messages')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame([], TempDir::files($this->storageDir));
        // L'adresse reste dans la liste du jeton.
        self::assertSame(2, self::json($this->get('/v1/addresses'))['count']);
        self::assertSame(['alice@test.fr', 'carol@test.fr'], new TeamRepository($this->database)->listAddresses($this->listId));

        self::assertSame(['address' => 'carol@test.fr', 'deleted' => 0], self::json($this->delete('/v1/addresses?address=carol@test.fr')));

        $response = $this->delete('/v1/addresses?address=bob@test.fr');
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_messages'));

        $response = $this->delete('/v1/addresses');
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'paramètre « address » obligatoire'], self::json($response));
    }
}
