<?php

declare(strict_types=1);

namespace App\Action\Dashboard;

use App\Dashboard\Session;
use App\Dashboard\View;
use App\Mailpit\Address;
use App\Mailpit\Domain;
use App\Middleware\RequireUserMiddleware;
use App\Persistence\FileStore;
use App\Persistence\MessageRepository;
use App\Persistence\OrganizationRepository;
use App\Persistence\UserRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * « Mes adresses », pour chaque compte (administrateur ou membre) :
 *
 * GET  /v1/app/addresses                   adresses réservées, avec leur nombre de mails
 * POST /v1/app/addresses                   réserve une adresse (champ address)
 * POST /v1/app/addresses/delete            libère une de ses adresses (les mails restent)
 * POST /v1/app/addresses/messages/delete   supprime tous les mails reçus par une de ses adresses
 *
 * Une adresse n'est réservée que par un seul compte. Un membre voit, dans Messages, les mails reçus
 * par ses adresses (To, Cc ou Bcc), y compris ceux arrivés avant la réservation.
 *
 * Les adresses du domaine d'une organisation ne se réservent pas : elles appartiennent à ses équipes
 * (préfixes) et se suivent par leurs listes (voir ListsController).
 */
final readonly class AddressesController
{
    public function __construct(
        private UserRepository $users,
        private OrganizationRepository $organizations,
        private MessageRepository $messages,
        private FileStore $files,
        private Session $session,
        private View $view,
    ) {
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $addresses = $this->users->addresses($this->userId($request));

        return $this->view->render('addresses', [
            'addresses' => $this->messages->countByAddress($addresses),
            'max'       => UserRepository::MAX_ADDRESSES,
        ], title: 'Mes adresses');
    }

    public function reserve(ServerRequestInterface $request): ResponseInterface
    {
        $address = Address::parse(((array) $request->getParsedBody())['address'] ?? null);
        if ($address === null) {
            return $this->back('error', 'Adresse e-mail invalide.');
        }
        // Les adresses du domaine d'une organisation ne se réservent pas : elles passent par les listes de ses équipes.
        if ($this->organizations->domainOwner(Domain::of($address)) !== null) {
            return $this->back('error', sprintf(
                'Le domaine %s appartient à une organisation : ses adresses ne se réservent pas, abonnez-vous à une liste de votre équipe.',
                Domain::of($address),
            ));
        }

        return match ($this->users->reserve($this->userId($request), $address)) {
            'reserved' => $this->back('success', sprintf('Adresse %s réservée : ses mails sont dans Messages.', $address)),
            'mine'     => $this->back('error', sprintf('Vous avez déjà réservé l\'adresse %s.', $address)),
            'taken'    => $this->back('error', sprintf('L\'adresse %s est déjà réservée par un autre compte.', $address)),
            default    => $this->back('error', sprintf('%d adresses au maximum par compte : libérez-en une d\'abord.', UserRepository::MAX_ADDRESSES)),
        };
    }

    public function release(ServerRequestInterface $request): ResponseInterface
    {
        $address = Address::normalize((string) (((array) $request->getParsedBody())['address'] ?? ''));

        return $this->users->release($this->userId($request), $address)
            ? $this->back('success', sprintf('Adresse %s libérée.', $address))
            : $this->back('error', sprintf('L\'adresse %s n\'est pas dans vos adresses.', $address));
    }

    public function deleteMessages(ServerRequestInterface $request): ResponseInterface
    {
        $address = Address::normalize((string) (((array) $request->getParsedBody())['address'] ?? ''));
        if (!in_array($address, $this->users->addresses($this->userId($request)), true)) {
            return $this->back('error', sprintf('L\'adresse %s n\'est pas dans vos adresses.', $address));
        }

        $deleted = $this->messages->deleteByAddress($address);
        foreach ($deleted as $mailpitId) {
            if (!$this->files->deleteMessage($mailpitId)) {
                error_log(sprintf('[delete] fichiers de %s pas tous effacés', $mailpitId));
            }
        }

        return $this->back('success', match (count($deleted)) {
            0       => sprintf('Aucun mail à supprimer pour %s.', $address),
            1       => sprintf('1 mail de %s supprimé.', $address),
            default => sprintf('%d mails de %s supprimés.', count($deleted), $address),
        });
    }

    private function userId(ServerRequestInterface $request): int
    {
        return (int) $request->getAttribute(RequireUserMiddleware::USER)['id'];
    }

    private function back(string $type, string $message): ResponseInterface
    {
        $this->session->flash('message', ['type' => $type, 'message' => $message]);

        return $this->view->redirect('/v1/app/addresses');
    }
}
