<?php

declare(strict_types=1);

namespace App\Mailpit;

/**
 * Préfixe d'adresses réservé par une équipe : le début de la partie locale (avant le « @ ») de
 * toutes ses adresses. L'équipe au préfixe « qa- » possède « qa-*@domaine » sur chaque domaine de
 * son organisation.
 *
 * Un préfixe fait 1 à MAX_LENGTH caractères : lettres minuscules sans accent, chiffres, « . », « - »,
 * « _ » et « + », en commençant par une lettre ou un chiffre, sans deux points de suite. Comme les
 * adresses, il est comparé en minuscules.
 */
final class Prefix
{
    public const int MAX_LENGTH = 32;

    /** Règle des préfixes, rappelée dans les messages d'erreur. */
    public const string RULE = 'lettres minuscules, chiffres, « . », « - », « _ » ou « + », en commençant par une lettre ou un chiffre, ' . self::MAX_LENGTH . ' caractères au plus';

    /**
     * Préfixe normalisé, ou null s'il est invalide. Le joker final est accepté et retiré :
     * « qa-* » vaut « qa- ».
     */
    public static function parse(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $prefix = Address::normalize($value);
        if (str_ends_with($prefix, AddressPattern::WILDCARD)) {
            $prefix = substr($prefix, 0, -1);
        }
        if (strlen($prefix) > self::MAX_LENGTH || str_contains($prefix, '..')) {
            return null;
        }

        return preg_match('/^[a-z0-9][a-z0-9._+-]*$/', $prefix) === 1 ? $prefix : null;
    }

    /** Deux préfixes se recouvrent si l'un commence par l'autre : une même adresse aurait deux équipes. */
    public static function overlaps(string $a, string $b): bool
    {
        return str_starts_with($a, $b) || str_starts_with($b, $a);
    }

    /** Motif des adresses du préfixe sur un domaine : « qa-*@acme.mail.amnesic.dev ». */
    public static function pattern(string $prefix, string $domain): string
    {
        return $prefix . AddressPattern::WILDCARD . '@' . $domain;
    }

    /**
     * L'adresse ou le motif (normalisé) reste dans l'espace de l'équipe : sa partie locale commence
     * par le préfixe, et son domaine est l'un de ceux de l'organisation. Pour un motif, c'est son
     * début, avant le premier joker, qui doit commencer par le préfixe : « qa-inscription-*@… » est
     * couvert par « qa- », « q*@… » ne l'est pas.
     *
     * @param list<string> $domains domaines de l'organisation
     */
    public static function covers(string $prefix, array $domains, string $address): bool
    {
        return str_starts_with($address, $prefix) && in_array(Domain::of($address), $domains, true);
    }
}
