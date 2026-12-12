<?php

declare(strict_types=1);

namespace App\Auth;

use App\Mailpit\AddressPattern;

/**
 * Ce qu'un appelant de l'API a le droit de voir, déterminé par son jeton.
 *
 *  - jeton développeur : les mails des adresses de la liste du jeton (créé sur la page de la liste,
 *    dans le Dashboard), et ceux des adresses couvertes par ses motifs
 *    (« qa-inscription-*@acme.mail.amnesic.dev », voir AddressPattern), au moment de l'appel ;
 *  - jeton du relais   : tous les mails (lecture seule, depuis les IP autorisées).
 */
final readonly class ApiScope
{
    public const string ATTRIBUTE = 'api_scope';

    /**
     * @param list<string>|null $addresses adresses autorisées (normalisées), null = toutes
     * @param list<string>      $patterns  motifs autorisés (normalisés), avec au moins un « * »
     */
    private function __construct(
        public ?int $tokenId,
        public ?array $addresses,
        public array $patterns = [],
    ) {
    }

    /**
     * @param list<string> $entries adresses et motifs de la liste du jeton (normalisés) : une valeur
     *                              avec « * » est un motif
     */
    public static function token(int $tokenId, array $entries): self
    {
        $addresses = [];
        $patterns = [];
        foreach ($entries as $entry) {
            if (AddressPattern::isPattern($entry)) {
                $patterns[] = $entry;
            } else {
                $addresses[] = $entry;
            }
        }

        return new self($tokenId, $addresses, $patterns);
    }

    public static function relay(): self
    {
        return new self(null, null);
    }

    public function isRelay(): bool
    {
        return $this->tokenId === null;
    }

    /** L'adresse (normalisée) est l'une de celles du jeton, ou correspond à l'un de ses motifs. */
    public function allows(string $address): bool
    {
        if ($this->addresses === null || in_array($address, $this->addresses, true)) {
            return true;
        }
        foreach ($this->patterns as $pattern) {
            if (AddressPattern::matches($pattern, $address)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le motif (normalisé) est l'un de ceux du jeton, à l'identique : un filtre par motif
     * (?address=monapp-*@…) n'est accepté que pour les motifs associés au jeton. Le relais peut
     * filtrer sur n'importe quel motif.
     */
    public function allowsPattern(string $pattern): bool
    {
        return $this->addresses === null || in_array($pattern, $this->patterns, true);
    }
}
