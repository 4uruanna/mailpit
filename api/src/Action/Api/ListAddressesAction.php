<?php

declare(strict_types=1);

namespace App\Action\Api;

use App\Auth\ApiScope;
use App\Http\Json;
use App\Mailpit\AddressPattern;
use App\Persistence\MessageRepository;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /v1/addresses : adresses et motifs associés au jeton, par ordre alphabétique, avec le nombre de
 * mails reçus par chacun. Pour un motif (« pattern »: true), les mails dont au moins un destinataire
 * correspond au motif, chacun compté une fois.
 *
 * Réponse :
 *   200 {"count": 2, "addresses": [{"address": "alice@test.mondomaine.fr", "messages": 3, "pattern": false},
 *                                  {"address": "monapp-*@test.mondomaine.fr", "messages": 12, "pattern": true}]}
 */
final readonly class ListAddressesAction
{
    public function __construct(
        private MessageRepository $repository,
        private ResponseFactoryInterface $responseFactory,
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        /** @var ApiScope $scope */
        $scope = $request->getAttribute(ApiScope::ATTRIBUTE);

        $addresses = [];
        foreach ($this->repository->countByAddressAndPattern($scope->addresses ?? [], $scope->patterns) as $address => $count) {
            $address = (string) $address;
            $addresses[] = ['address' => $address, 'messages' => $count, 'pattern' => AddressPattern::isPattern($address)];
        }

        return Json::response($this->responseFactory, 200, ['count' => count($addresses), 'addresses' => $addresses]);
    }
}
