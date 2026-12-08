<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * Règles des mots de passe choisis dans le Dashboard (inscription, changement de mot de passe), et
 * mots de passe provisoires (réinitialisation par un administrateur).
 *
 * 12 caractères au moins, comme bin/create-admin.php. 72 octets au plus : bcrypt (password_hash par
 * défaut) ignorerait la suite sans le dire. Aucun caractère de contrôle : bcrypt refuse le caractère nul.
 */
final class PasswordPolicy
{
    public const int MIN_LENGTH = 12;
    public const int MAX_BYTES = 72;

    /** Caractères des mots de passe provisoires : sans 0/O, 1/l/I, faciles à recopier. */
    private const string ALPHABET = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const int PROVISIONAL_LENGTH = 20;

    /** Message d'erreur, ou null si le mot de passe convient. */
    public static function check(string $password): ?string
    {
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return sprintf('Mot de passe trop court : %d caractères minimum.', self::MIN_LENGTH);
        }
        if (strlen($password) > self::MAX_BYTES) {
            return sprintf('Mot de passe trop long : %d octets maximum (un caractère accentué en compte 2).', self::MAX_BYTES);
        }
        if (!mb_check_encoding($password, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
            return 'Le mot de passe contient un caractère non autorisé.';
        }

        return null;
    }

    /** Mot de passe provisoire aléatoire (20 caractères, environ 115 bits). */
    public static function provisional(): string
    {
        $password = '';
        for ($i = 0; $i < self::PROVISIONAL_LENGTH; $i++) {
            $password .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $password;
    }

    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }
}
