<?php

declare(strict_types=1);

namespace App\Action\Api;

use App\Auth\ApiScope;
use App\Http\Json;
use App\Mailpit\AddressPattern;
use App\Persistence\FileStore;
use App\Persistence\MessageRepository;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * DELETE /v1/addresses?address=… : supprime tous les mails reçus par cette adresse
 * (en base et leurs pièces jointes sur le disque). L'adresse reste associée au jeton.
 *
 * « address » est une adresse associée au jeton ou couverte par l'un de ses motifs, ou l'un de ses
 * motifs tel qu'associé (« monapp-*@… ») : tous les mails des adresses qu'il couvre sont supprimés.
 *
 * Un mail envoyé à plusieurs adresses est supprimé pour toutes. Les mails restent dans Mailpit.
 *
 * Réponses :
 *   200 {"address": "alice@test.mondomaine.fr", "deleted": 3}
 *   400 « address » absent, ou motif invalide · 403 adresse (ou motif) non associée au jeton
 */
final readonly class DeleteAddressMessagesAction
{
    public function __construct(
        private MessageRepository $repository,
        private FileStore $files,
        private ResponseFactoryInterface $responseFactory,
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        /** @var ApiScope $scope */
        $scope = $request->getAttribute(ApiScope::ATTRIBUTE);

        $value = $request->getQueryParams()['address'] ?? null;
        $address = is_string($value) ? AddressPattern::normalize($value) : '';
        if ($address === '') {
            return Json::response($this->responseFactory, 400, ['error' => 'paramètre « address » obligatoire']);
        }

        if (AddressPattern::isPattern($address)) {
            // Seulement l'un des motifs du jeton, tel quel (même un ancien motif à plusieurs jokers).
            if (!in_array($address, $scope->patterns, true) && AddressPattern::parse($address) === null) {
                return Json::response($this->responseFactory, 400, [
                    'error' => sprintf('« address » : motif « %s » invalide (%s)', $address, AddressPattern::RULE),
                ]);
            }
            if (!$scope->allowsPattern($address)) {
                return Json::response($this->responseFactory, 403, ['error' => sprintf('le motif « %s » n\'est pas associé à ce jeton', $address)]);
            }
            $deleted = $this->repository->deleteByPattern($address);
        } else {
            if (!$scope->allows($address)) {
                return Json::response($this->responseFactory, 403, ['error' => sprintf('l\'adresse « %s » n\'est pas associée à ce jeton', $address)]);
            }
            $deleted = $this->repository->deleteByAddress($address);
        }

        foreach ($deleted as $mailpitId) {
            if (!$this->files->deleteMessage($mailpitId)) {
                error_log(sprintf('[delete] fichiers de %s pas tous effacés', $mailpitId));
            }
        }

        return Json::response($this->responseFactory, 200, ['address' => $address, 'deleted' => count($deleted)]);
    }
}
