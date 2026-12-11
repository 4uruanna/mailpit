<?php

declare(strict_types=1);

namespace App\Mailpit;

/**
 * Motifs d'adresses des jetons développeurs et des listes de mails : « monapp-*@mail.amnesic.dev »
 * couvre toutes les adresses de mail.amnesic.dev qui commencent par « monapp- ».
 *
 * Le joker « * » remplace n'importe quelle suite de caractères, même vide. Il n'est permis
 * qu'avant le « @ » (le domaine est toujours exact), et une seule fois par motif (MAX_WILDCARDS).
 * Comme les adresses, les motifs sont comparés en minuscules (voir Address::normalize()).
 *
 * Un motif à plusieurs jokers, enregistré quand ils étaient permis, n'est plus accepté par parse()
 * mais reste compris par matches() et toLike() : il continue de fonctionner jusqu'à son retrait.
 *
 * Une valeur sans « * » est une adresse ordinaire, comparée telle quelle.
 */
final class AddressPattern
{
    public const string WILDCARD = '*';

    /** Nombre maximal de jokers dans un motif (après fusion des « ** » en « * ») : un seul. */
    public const int MAX_WILDCARDS = 1;

    /** Règle des motifs, rappelée dans les messages d'erreur. */
    public const string RULE = 'un seul joker « * », avant le @';

    /** Caractère d'échappement des motifs LIKE de MySQL (voir toLike()). */
    public const string LIKE_ESCAPE = '!';

    public static function isPattern(string $value): bool
    {
        return str_contains($value, self::WILDCARD);
    }

    /** Comme Address::normalize(), en fusionnant les jokers consécutifs (« ** » équivaut à « * »). */
    public static function normalize(string $value): string
    {
        return (string) preg_replace('/\*{2,}/', self::WILDCARD, Address::normalize($value));
    }

    /**
     * Adresse ou motif normalisé, ou null si invalide : une adresse doit avoir la forme d'une adresse
     * e-mail (Address::parse()) ; un motif aussi, avec un seul joker (MAX_WILDCARDS), placé avant le
     * dernier « @ ». « * » étant permis dans une adresse e-mail, « *@test.fr » est valide.
     */
    public static function parse(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $pattern = self::normalize($value);
        if (!self::isPattern($pattern)) {
            return Address::parse($pattern);
        }

        $at = strrpos($pattern, '@');
        if (
            $at === false
            || self::isPattern(substr($pattern, $at + 1))
            || substr_count($pattern, self::WILDCARD) > self::MAX_WILDCARDS
        ) {
            return null;
        }

        return Address::parse($pattern);
    }

    /**
     * L'adresse correspond au motif (tous deux déjà normalisés). Sans joker : égalité stricte.
     * Comparaison octet par octet, comme la colonne en utf8mb4_bin de MessageRepository.
     */
    public static function matches(string $pattern, string $address): bool
    {
        $segments = explode(self::WILDCARD, $pattern);
        $first = array_shift($segments);
        if ($segments === []) {
            return $address === $first;
        }
        if (!str_starts_with($address, $first)) {
            return false;
        }

        // Les morceaux du milieu, dans l'ordre, au plus tôt ; le dernier doit finir l'adresse, après eux.
        $last = (string) array_pop($segments);
        $position = strlen($first);
        foreach ($segments as $segment) {
            $found = strpos($address, $segment, $position);
            if ($found === false) {
                return false;
            }
            $position = $found + strlen($segment);
        }

        return strlen($address) - strlen($last) >= $position && str_ends_with($address, $last);
    }

    /**
     * Motif pour « LIKE ? ESCAPE '!' » de MySQL : « * » devient « % » ; « % », « _ » et « ! »,
     * permis dans une adresse e-mail, sont échappés pour rester des caractères ordinaires.
     */
    public static function toLike(string $pattern): string
    {
        $escape = self::LIKE_ESCAPE;
        $escaped = strtr($pattern, [$escape => $escape . $escape, '%' => $escape . '%', '_' => $escape . '_']);

        return str_replace(self::WILDCARD, '%', $escaped);
    }
}
