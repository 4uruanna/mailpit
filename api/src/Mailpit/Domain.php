<?php

declare(strict_types=1);

namespace App\Mailpit;

/**
 * Noms de domaine des organisations (« acme.mail.amnesic.dev », « fly.gutilabcloud.com ») : en
 * minuscules, sans « @ » devant ni point final. Comparés à l'identique à la partie d'une adresse
 * qui suit son dernier « @ ».
 */
final class Domain
{
    public const int MAX_LENGTH = 253;

    /** Domaine normalisé, ou null s'il n'a pas la forme d'un nom de domaine (au moins deux labels). */
    public static function parse(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $domain = rtrim(ltrim(Address::normalize($value), '@'), '.');
        if ($domain === '' || strlen($domain) > self::MAX_LENGTH) {
            return null;
        }

        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

        return preg_match('/^' . $label . '(?:\.' . $label . ')+$/', $domain) === 1 ? $domain : null;
    }

    /** Domaine d'une adresse ou d'un motif normalisé : ce qui suit le dernier « @ » ('' s'il n'y en a pas). */
    public static function of(string $address): string
    {
        $at = strrpos($address, '@');

        return $at === false ? '' : substr($address, $at + 1);
    }
}
