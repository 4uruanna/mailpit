<?php

declare(strict_types=1);

namespace App\Action\Dashboard;

use App\Auth\Access;
use App\Dashboard\Context;
use App\Dashboard\Session;
use App\Dashboard\View;
use App\Http\HttpsDetector;
use App\Mailpit\AddressPattern;
use App\Mailpit\Prefix;
use App\Middleware\RequireUserMiddleware;
use App\Persistence\MessageRepository;
use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use App\Persistence\TokenRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/**
 * Listes de mails d'une équipe : des adresses (ou des motifs) sous le préfixe de l'équipe, auxquelles
 * ses membres s'abonnent pour voir leurs mails, et pour lesquelles ils créent des jetons.
 *
 * GET  /v1/app/lists/{id}                           page de la liste, en onglets (?tab=) : ses mails [membre de l'équipe]
 *                                                   (mails, par défaut), ses adresses et ses abonnés
 *                                                   (addresses), ses jetons (tokens)
 * GET  /v1/app/lists/{id}/messages/{messageId}      un de ses mails, dans son contexte               [membre de l'équipe]
 * POST /v1/app/lists/{id}/delete                    supprime la liste                                [manager]
 * POST /v1/app/lists/{id}/addresses                 ajoute une adresse ou un motif (address)         [manager]
 * POST /v1/app/lists/{id}/addresses/delete          retire une adresse ou un motif (address)         [manager]
 * POST /v1/app/lists/{id}/subscribe                 s'abonne à la liste                              [membre de l'équipe]
 * POST /v1/app/lists/{id}/unsubscribe               se désabonne                                     [membre de l'équipe]
 * POST /v1/app/lists/{id}/tokens                    crée un jeton pour la liste (name), affiché une
 *                                                   seule fois                                       [membre de l'équipe]
 * POST /v1/app/lists/{id}/tokens/{tokenId}/delete   supprime un jeton de la liste                    [son créateur, ou manager]
 *
 * Chaque rôle vaut aussi pour ceux au-dessus de lui (voir Access) ; l'abonnement, lui, demande d'être
 * vraiment membre de l'équipe. Une liste que le compte ne peut pas voir n'existe pas pour lui (404).
 *
 * Un jeton de liste voit, par l'API, les mails des adresses de la liste telles qu'elles sont au moment
 * de l'appel : une adresse ajoutée ou retirée vaut aussitôt pour tous ses jetons. C'est la seule sorte
 * de jeton développeur. Il suit son créateur : quand celui-ci ne voit plus l'équipe (retiré de l'équipe
 * ou de l'organisation, rétrogradé, compte supprimé), le jeton est supprimé (voir
 * TokenRepository::deleteWhereCreatorLostAccess).
 */
final readonly class ListsController
{
    /** Onglets de la page d'une liste (?tab=…). Le premier est celui par défaut. */
    public const array TABS = ['mails', 'addresses', 'tokens'];

    public function __construct(
        private TeamRepository $teams,
        private OrganizationRepository $organizations,
        private TokenRepository $tokens,
        private MessageRepository $messages,
        private Access $access,
        private Session $session,
        private View $view,
        private HttpsDetector $https,
        private MessagesController $messagesPage,
    ) {
    }

    /**
     * Page de la liste : ses mails (ceux de ses adresses que le compte voit : abonné, ou manager),
     * ses adresses et ses abonnés, ses jetons.
     *
     * @param array{id: string} $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        [$list, $team] = $this->list($request, $args);
        $manage = $this->access->canManageTeam($user, $team);
        $query = $request->getQueryParams();
        $tab = in_array($query['tab'] ?? null, self::TABS, true) ? $query['tab'] : self::TABS[0];

        $entries = $this->teams->listAddresses($list['id']);
        $patterns = array_values(array_filter($entries, AddressPattern::isPattern(...)));
        $addresses = [];
        foreach ($this->messages->countByAddressAndPattern(array_values(array_diff($entries, $patterns)), $patterns) as $address => $count) {
            $address = (string) $address;
            $addresses[] = ['address' => $address, 'messages' => $count, 'pattern' => AddressPattern::isPattern($address)];
        }

        $newToken = $this->session->takeFlash('new_token');
        $domains = $this->organizations->domains($team['organization_id']);
        $context = $this->context($user, $team, $list, $entries, $domains);

        return $this->view->render('mailing-list', [
            'list'        => $list,
            'team'        => $team,
            'patterns'    => array_map(static fn (string $domain): string => Prefix::pattern($team['prefix'], $domain), $domains),
            'addresses'   => $addresses,
            'maxAddresses' => TeamRepository::MAX_LIST_ADDRESSES,
            'subscribers' => $this->teams->subscribers($list['id']),
            'tokens'      => $this->tokens->forList($list['id']),
            'plain'       => is_array($newToken) && ($newToken['list_id'] ?? null) === $list['id'] ? (string) $newToken['token'] : null,
            'origin'      => $this->https->origin($request),
            'manage'      => $manage,
            'member'      => $this->teams->role($team['id'], $user['id']) !== null,
            'subscribed'  => $this->teams->isSubscribed($list['id'], $user['id']),
            'me'          => $user['id'],
            'tab'         => $tab,
            'mailbox'     => $tab === 'mails' ? $this->messagesPage->mailbox($request, $context) : null,
        ], title: $list['name'], breadcrumb: $context->crumbs);
    }

    /**
     * Un mail de la liste, ouvert depuis sa page.
     *
     * @param array{id: string, messageId: string} $args
     */
    public function message(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$list, $team] = $this->list($request, $args);
        $context = $this->context(
            $this->user($request),
            $team,
            $list,
            $this->teams->listAddresses($list['id']),
            $this->organizations->domains($team['organization_id']),
        );

        return $this->messagesPage->page($request, $args['messageId'], $context);
    }

    /** @param array{id: string} $args */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        [$list, $team] = $this->managed($request, $args);

        $this->teams->deleteList($list['id']);
        $this->log($user, sprintf('équipe « %s » : liste « %s » supprimée', $team['name'], $list['name']));

        return $this->back(sprintf('/v1/app/teams/%d?tab=lists', $team['id']), 'success', sprintf('Liste « %s » supprimée, avec ses jetons (les mails restent).', $list['name']));
    }

    /** @param array{id: string} $args */
    public function addAddress(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$list, $team] = $this->managed($request, $args);
        $path = self::path($list, 'addresses');

        $value = ((array) $request->getParsedBody())['address'] ?? null;
        $address = AddressPattern::parse($value);
        if ($address === null) {
            return is_string($value) && AddressPattern::isPattern($value)
                ? $this->back($path, 'error', sprintf('Motif invalide (%s).', AddressPattern::RULE))
                : $this->back($path, 'error', 'Adresse e-mail invalide.');
        }
        $pattern = AddressPattern::isPattern($address);

        $domains = $this->organizations->domains($team['organization_id']);
        if (!Prefix::covers($team['prefix'], $domains, $address)) {
            return $this->back($path, 'error', sprintf(
                '%s %s est hors de l\'espace de l\'équipe : %s.',
                $pattern ? 'Le motif' : 'L\'adresse',
                $address,
                $domains === [] ? 'l\'organisation n\'a aucun domaine' : 'attendu sous la forme ' . implode(' ou ', array_map(static fn (string $domain): string => Prefix::pattern($team['prefix'], $domain), $domains)),
            ));
        }

        return match ($this->teams->addListAddress($list['id'], $address)) {
            'added'  => $this->back($path, 'success', sprintf($pattern ? 'Motif %s ajouté à la liste.' : 'Adresse %s ajoutée à la liste.', $address)),
            'exists' => $this->back($path, 'error', sprintf($pattern ? 'Le motif %s est déjà dans la liste.' : 'L\'adresse %s est déjà dans la liste.', $address)),
            default  => $this->back($path, 'error', sprintf('%d adresses au maximum par liste : utilisez un motif, ou retirez-en une d\'abord.', TeamRepository::MAX_LIST_ADDRESSES)),
        };
    }

    /** @param array{id: string} $args */
    public function removeAddress(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$list] = $this->managed($request, $args);
        $address = AddressPattern::normalize((string) (((array) $request->getParsedBody())['address'] ?? ''));
        $pattern = AddressPattern::isPattern($address);

        return $this->teams->removeListAddress($list['id'], $address)
            ? $this->back(self::path($list, 'addresses'), 'success', sprintf($pattern ? 'Motif %s retiré de la liste.' : 'Adresse %s retirée de la liste.', $address))
            : $this->back(self::path($list, 'addresses'), 'error', sprintf($pattern ? 'Le motif %s n\'est pas dans la liste.' : 'L\'adresse %s n\'est pas dans la liste.', $address));
    }

    /** @param array{id: string} $args */
    public function subscribe(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        [$list, $team] = $this->list($request, $args);
        if ($this->teams->role($team['id'], $user['id']) === null) {
            return $this->back(self::path($list), 'error', 'Seuls les membres de l\'équipe s\'abonnent à ses listes.');
        }

        return $this->teams->subscribe($list['id'], $user['id'])
            ? $this->back(self::path($list), 'success', sprintf('Vous êtes abonné à « %s » : ses mails sont ci-dessous, et sur la page de l\'équipe.', $list['name']))
            : $this->back(self::path($list), 'error', sprintf('Vous êtes déjà abonné à « %s ».', $list['name']));
    }

    /** @param array{id: string} $args */
    public function unsubscribe(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        [$list] = $this->list($request, $args);

        return $this->teams->unsubscribe($list['id'], $user['id'])
            ? $this->back(self::path($list), 'success', sprintf('Vous n\'êtes plus abonné à « %s ».', $list['name']))
            : $this->back(self::path($list), 'error', sprintf('Vous n\'étiez pas abonné à « %s ».', $list['name']));
    }

    /** @param array{id: string} $args */
    public function createToken(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        [$list, $team] = $this->list($request, $args);
        $path = self::path($list, 'tokens');

        $name = trim((string) (((array) $request->getParsedBody())['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 255) {
            return $this->back($path, 'error', 'Donnez un nom au jeton (255 caractères au maximum).');
        }

        $created = $this->tokens->create($name, $list['id'], $user['id']);
        $this->log($user, sprintf('équipe « %s » : jeton « %s » créé pour la liste « %s »', $team['name'], $name, $list['name']));
        // Le jeton en clair n'est jamais gardé : il est affiché une seule fois, sur la page suivante.
        $this->session->flash('new_token', ['list_id' => $list['id'], 'token' => $created['token']]);

        return $this->back($path, 'success', sprintf('Jeton « %s » créé : il voit les mails des adresses de cette liste.', $name));
    }

    /** @param array{id: string, tokenId: string} $args */
    public function deleteToken(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        [$list, $team] = $this->list($request, $args);

        $token = ctype_digit($args['tokenId']) && strlen($args['tokenId']) <= 10 ? $this->tokens->find((int) $args['tokenId']) : null;
        if ($token === null || $token['list_id'] !== $list['id']) {
            throw new HttpNotFoundException($request, 'Jeton inconnu.');
        }
        if ($token['created_by'] !== $user['id'] && !$this->access->canManageTeam($user, $team)) {
            throw new HttpForbiddenException($request, 'Seuls son créateur et les managers de l\'équipe suppriment ce jeton.');
        }

        $this->tokens->delete($token['id']);
        $this->log($user, sprintf('équipe « %s » : jeton « %s » de la liste « %s » supprimé', $team['name'], $token['name'], $list['name']));

        return $this->back(self::path($list, 'tokens'), 'success', sprintf('Jeton « %s » supprimé.', $token['name']));
    }

    /**
     * La liste de l'URL et son équipe, si le compte peut les voir.
     *
     * @param array{id: string} $args
     * @return array{0: array{id: int, team_id: int, name: string, created_at: \DateTimeImmutable}, 1: array{id: int, organization_id: int, name: string, prefix: string, created_at: \DateTimeImmutable}}
     */
    private function list(ServerRequestInterface $request, array $args): array
    {
        $list = ctype_digit($args['id']) && strlen($args['id']) <= 10 ? $this->teams->findList((int) $args['id']) : null;
        $team = $list === null ? null : $this->teams->find($list['team_id']);
        if ($list === null || $team === null || !$this->access->canViewTeam($this->user($request), $team)) {
            throw new HttpNotFoundException($request, 'Liste inconnue.');
        }

        return [$list, $team];
    }

    /**
     * La liste de l'URL et son équipe, si le compte peut gérer l'équipe (manager, ou au-dessus).
     *
     * @param array{id: string} $args
     * @return array{0: array{id: int, team_id: int, name: string, created_at: \DateTimeImmutable}, 1: array{id: int, organization_id: int, name: string, prefix: string, created_at: \DateTimeImmutable}}
     */
    private function managed(ServerRequestInterface $request, array $args): array
    {
        [$list, $team] = $this->list($request, $args);
        if (!$this->access->canManageTeam($this->user($request), $team)) {
            throw new HttpForbiddenException($request, 'Action réservée aux managers de l\'équipe.');
        }

        return [$list, $team];
    }

    /** @return array{id: int, username: string, role: string} */
    private function user(ServerRequestInterface $request): array
    {
        return $request->getAttribute(RequireUserMiddleware::USER);
    }

    /**
     * Page de la liste, sur l'un de ses onglets : là où ramènent ses formulaires.
     *
     * @param array{id: int} $list
     */
    private static function path(array $list, ?string $tab = null): string
    {
        return sprintf('/v1/app/lists/%d', $list['id']) . ($tab === null ? '' : '?tab=' . $tab);
    }

    /**
     * Contexte de la liste : fil d'Ariane (organisation, équipe, liste) et ses mails (ses adresses
     * et ses motifs).
     *
     * @param array{id: int, role: string} $user
     * @param array{id: int, organization_id: int, name: string, prefix: string} $team
     * @param array{id: int, name: string} $list
     * @param list<string> $entries adresses et motifs de la liste
     * @param list<string> $domains domaines de l'organisation
     */
    private function context(array $user, array $team, array $list, array $entries, array $domains): Context
    {
        $organization = $this->organizations->find($team['organization_id']) ?? ['id' => $team['organization_id'], 'name' => 'Organisation'];
        $member = $this->organizations->role($team['organization_id'], $user['id']) !== null;

        return Context::mailingList($organization, $domains, $member, $team, $list, $entries);
    }

    /** @param array{username: string} $user */
    private function log(array $user, string $action): void
    {
        error_log(sprintf('[organizations] %s par « %s »', $action, $user['username']));
    }

    private function back(string $path, string $type, string $message): ResponseInterface
    {
        $this->session->flash('message', ['type' => $type, 'message' => $message]);

        return $this->view->redirect($path);
    }
}
