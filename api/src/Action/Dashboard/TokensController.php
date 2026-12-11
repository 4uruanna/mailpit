<?php

declare(strict_types=1);

namespace App\Action\Dashboard;

use App\Dashboard\Session;
use App\Dashboard\View;
use App\Http\HttpsDetector;
use App\Mailpit\AddressPattern;
use App\Persistence\MessageRepository;
use App\Persistence\TokenRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

/**
 * Jetons d'instance, pour les super administrateurs (les jetons des listes sont gérés par leurs
 * équipes : voir ListsController) :
 *
 * GET  /v1/app/tokens                          liste des jetons + formulaire de création
 * POST /v1/app/tokens                          crée un jeton (affiché une seule fois)
 * POST /v1/app/tokens/{id}/delete              supprime un jeton
 * GET  /v1/app/tokens/{id}                     détail : adresses associées
 * POST /v1/app/tokens/{id}/addresses           associe une adresse, ou un motif (« monapp-*@… »)
 * POST /v1/app/tokens/{id}/addresses/delete    retire une adresse (ou un motif)
 */
final readonly class TokensController
{
    public function __construct(
        private TokenRepository $tokens,
        private MessageRepository $messages,
        private Session $session,
        private View $view,
        private HttpsDetector $https,
    ) {
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return $this->view->render('tokens', ['tokens' => $this->tokens->all()], title: 'Tokens');
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $name = trim((string) (((array) $request->getParsedBody())['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 255) {
            return $this->back('/v1/app/tokens', 'error', 'Donnez un nom au jeton (255 caractères au maximum).');
        }

        $created = $this->tokens->create($name);
        // Le jeton en clair n'est jamais gardé : il est affiché une seule fois, sur la page suivante.
        $this->session->flash('new_token', $created);

        return $this->back(sprintf('/v1/app/tokens/%d', $created['id']), 'success', 'Jeton créé. Associez-lui maintenant des adresses.');
    }

    /** @param array{id: string} $args */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $token = $this->token($request, $args);
        $this->tokens->delete($token['id']);

        return $this->back('/v1/app/tokens', 'success', sprintf('Jeton « %s » supprimé.', $token['name']));
    }

    /** @param array{id: string} $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $token = $this->token($request, $args);
        $newToken = $this->session->takeFlash('new_token');
        $entries = $this->tokens->addresses($token['id']);
        $patterns = array_values(array_filter($entries, AddressPattern::isPattern(...)));
        $counts = $this->messages->countByAddressAndPattern(array_values(array_diff($entries, $patterns)), $patterns);

        $addresses = [];
        foreach ($counts as $address => $count) {
            $address = (string) $address;
            $addresses[] = ['address' => $address, 'messages' => $count, 'pattern' => AddressPattern::isPattern($address)];
        }

        return $this->view->render('token', [
            'token'     => $token,
            'addresses' => $addresses,
            'plain'     => is_array($newToken) && ($newToken['id'] ?? null) === $token['id'] ? (string) $newToken['token'] : null,
            'origin'    => $this->origin($request),
        ], title: $token['name']);
    }

    /** @param array{id: string} $args */
    public function addAddress(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $token = $this->token($request, $args);
        $path = sprintf('/v1/app/tokens/%d', $token['id']);

        $value = ((array) $request->getParsedBody())['address'] ?? null;
        $address = AddressPattern::parse($value);
        if ($address === null) {
            return is_string($value) && AddressPattern::isPattern($value)
                ? $this->back($path, 'error', sprintf('Motif invalide (%s).', AddressPattern::RULE))
                : $this->back($path, 'error', 'Adresse e-mail invalide.');
        }

        $pattern = AddressPattern::isPattern($address);
        if (!$this->tokens->addAddress($token['id'], $address)) {
            return $this->back($path, 'error', sprintf($pattern ? 'Le motif %s est déjà associé à ce jeton.' : 'L\'adresse %s est déjà associée à ce jeton.', $address));
        }

        return $this->back($path, 'success', sprintf($pattern ? 'Motif %s associé.' : 'Adresse %s associée.', $address));
    }

    /** @param array{id: string} $args */
    public function removeAddress(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $token = $this->token($request, $args);
        $address = AddressPattern::normalize((string) (((array) $request->getParsedBody())['address'] ?? ''));
        $this->tokens->removeAddress($token['id'], $address);

        $message = AddressPattern::isPattern($address) ? 'Motif %s retiré.' : 'Adresse %s retirée.';

        return $this->back(sprintf('/v1/app/tokens/%d', $token['id']), 'success', sprintf($message, $address));
    }

    /**
     * @param array{id: string} $args
     * @return array{id: int, name: string, hint: string, created_at: \DateTimeImmutable, last_used_at: ?\DateTimeImmutable, list_id: ?int, created_by: ?int}
     */
    private function token(ServerRequestInterface $request, array $args): array
    {
        $token = ctype_digit($args['id']) && strlen($args['id']) <= 10 ? $this->tokens->find((int) $args['id']) : null;
        // Le jeton d'une liste se gère sur la page de sa liste : ici, il n'existe pas.
        if ($token === null || $token['list_id'] !== null) {
            throw new HttpNotFoundException($request, 'Jeton inconnu.');
        }

        return $token;
    }

    /**
     * Début de l'URL de l'exemple curl. Même détection du HTTPS que force_https : derrière le
     * frontal OVH (port 443 sans HTTPS=on) ou un proxy de confiance, l'URL vue par PHP est en
     * http:// (avec « :443 ») alors que le client est en HTTPS. L'exemple ne doit jamais faire
     * circuler le jeton en clair.
     */
    private function origin(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        if ($uri->getScheme() !== 'https' && $this->https->isHttps($request)) {
            // Le port reçu est celui de l'hébergement, pas celui du client : on le retire.
            return 'https://' . $uri->getHost();
        }

        return sprintf('%s://%s', $uri->getScheme(), $uri->getAuthority());
    }

    private function back(string $path, string $type, string $message): ResponseInterface
    {
        $this->session->flash('message', ['type' => $type, 'message' => $message]);

        return $this->view->redirect($path);
    }
}
