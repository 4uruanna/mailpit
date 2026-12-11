<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Psr\Http\Message\ResponseInterface;

/**
 * Navigateurs du Dashboard dans un test HTTP (AppTestCase) : chacun est une session PHP, reprise par
 * son identifiant (browser()). À utiliser avec #[RunTestsInSeparateProcesses], et
 * ini_set('session.save_path', $this->storageDir) dans setUp().
 */
trait DashboardBrowser
{
    private const string PASSWORD = 'mot-de-passe-solide';
    private const string BROWSER_IP = '192.0.2.20';

    /** Compte créé directement en base (coût bcrypt minimal : tests rapides). */
    private function createUser(string $username, string $role = 'member', string $status = 'active'): int
    {
        $this->pdo->prepare('INSERT INTO mailpit_users (username, password, role, status) VALUES (?, ?, ?, ?)')
            ->execute([$username, password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]), $role, $status]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Passe à un autre navigateur : la session en cours est fermée, puis celle de $id sera reprise à la
     * requête suivante (comme avec son cookie). '' : nouveau navigateur, sans session.
     */
    private function browser(string $id = ''): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_id($id);
        $_SESSION = [];
    }

    /** Ouvre un nouveau navigateur et s'y connecte ; renvoie l'identifiant de sa session. */
    private function signIn(string $username): string
    {
        $this->browser();
        $response = $this->post('/v1/app/signin', ['username' => $username, 'password' => self::PASSWORD], '/v1/app/signin');

        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('/v1/app/messages', $response->getHeaderLine('Location'));

        return (string) session_id();
    }

    private function get(string $path): ResponseInterface
    {
        return $this->request('GET', $path, ip: self::BROWSER_IP);
    }

    /** Corps de la page, qui doit répondre 200. */
    private function page(string $path): string
    {
        $response = $this->get($path);
        self::assertSame(200, $response->getStatusCode(), $path);

        return (string) $response->getBody();
    }

    /**
     * Envoie un formulaire, avec le jeton anti-CSRF lu sur la page $from (« Mon compte » par défaut).
     *
     * @param array<string, mixed> $form
     */
    private function post(string $path, array $form = [], string $from = '/v1/app/account'): ResponseInterface
    {
        $page = $this->request('GET', $from, ip: self::BROWSER_IP);
        self::assertSame(1, preg_match('/name="_csrf" value="([0-9a-f]{64})"/', (string) $page->getBody(), $match), 'jeton anti-CSRF sur ' . $from);

        return $this->request('POST', $path, ip: self::BROWSER_IP, form: ['_csrf' => $match[1]] + $form);
    }

    /** Message flash affiché par la page suivante (suivie de la redirection). */
    private function flash(ResponseInterface $redirect): string
    {
        self::assertSame(303, $redirect->getStatusCode(), (string) $redirect->getBody());
        $body = (string) $this->get($redirect->getHeaderLine('Location'))->getBody();
        self::assertSame(1, preg_match('#<div class="flash (?:success|error)" role="(?:status|alert)">(.*?)</div>#s', $body, $match), 'message flash attendu');

        return html_entity_decode($match[1], ENT_QUOTES);
    }
}
