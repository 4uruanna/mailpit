<?php

declare(strict_types=1);

namespace App\Auth;

use App\Mailpit\AddressPattern;

/**
 * Mails qu'un compte du Dashboard a le droit de voir, calculés par ScopeResolver :
 *
 *  - tout (super administrateur) ;
 *  - ou des adresses exactes et des motifs (« *@acme.mail.amnesic.dev », « qa-*@… ») : un mail est
 *    visible si l'un de ses destinataires (To, Cc, Bcc) est l'une de ces adresses ou correspond à
 *    l'un de ces motifs.
 */
final readonly class MailScope
{
    /**
     * @param list<string>|null $addresses adresses visibles (normalisées), null = tous les mails
     * @param list<string>      $patterns  motifs visibles (normalisés)
     */
    private function __construct(
        public ?array $addresses,
        public array $patterns = [],
    ) {
    }

    public static function all(): self
    {
        return new self(null);
    }

    /** @param list<string> $entries adresses et motifs (normalisés) : une valeur avec « * » est un motif */
    public static function of(array $entries): self
    {
        $entries = array_values(array_unique($entries));
        $patterns = array_values(array_filter($entries, AddressPattern::isPattern(...)));

        return new self(array_values(array_diff($entries, $patterns)), $patterns);
    }

    public function isAll(): bool
    {
        return $this->addresses === null;
    }

    /** Rien à voir : ni adresse, ni motif. */
    public function isEmpty(): bool
    {
        return $this->addresses === [] && $this->patterns === [];
    }

    /** L'adresse (normalisée) est visible. */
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
}
