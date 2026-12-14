<?php

declare(strict_types=1);

namespace App\Dashboard;

use InvalidArgumentException;

/**
 * Icônes du Dashboard : SVG en ligne, trait de 1,75 sur une grille de 24, couleur du texte
 * (currentColor). Dans les gabarits : <?= $icon('inbox') ?>. Décoratives (aria-hidden) : le texte
 * à côté, ou l'aria-label du bouton, dit ce qu'elles représentent.
 */
final class Icons
{
    /** @var array<string, string> nom => contenu du <svg> */
    private const array PATHS = [
        'inbox'         => '<rect x="3" y="4" width="18" height="16" rx="3"/><path d="M3 13h4.5l1.5 2.5h6l1.5-2.5H21"/>',
        'at'            => '<circle cx="12" cy="12" r="3.5"/><path d="M15.5 8.5v4.75a2.75 2.75 0 0 0 5.5 0V12a9 9 0 1 0-3.6 7.2"/>',
        'key'           => '<circle cx="8" cy="15" r="4"/><path d="M10.9 12.1 19 4M16 7l2.5 2.5M13.5 9.5l2 2"/>',
        'users'         => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.2a6.5 6.5 0 0 1 3.5 5.8"/>',
        'user'          => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'user-plus'     => '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0M19 8v6M16 11h6"/>',
        'activity'      => '<path d="M3 12h4l2.5-6 5 12 2.5-6h4"/>',
        'logout'        => '<path d="M9 21H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h3M16 17l5-5-5-5M21 12H9"/>',
        'sun'           => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2.5M12 19.5V22M2 12h2.5M19.5 12H22M4.9 4.9l1.8 1.8M17.3 17.3l1.8 1.8M4.9 19.1l1.8-1.8M17.3 6.7l1.8-1.8"/>',
        'moon'          => '<path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z"/>',
        'menu'          => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'close'         => '<path d="M6 6l12 12M18 6 6 18"/>',
        'paperclip'     => '<path d="m20.5 11.5-8.4 8.4a5.5 5.5 0 0 1-7.8-7.8l8.5-8.5a3.7 3.7 0 0 1 5.2 5.2l-8.5 8.5a1.8 1.8 0 0 1-2.6-2.6l7.9-7.9"/>',
        'trash'         => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/>',
        'copy'          => '<rect x="9" y="9" width="12" height="12" rx="2.5"/><path d="M15 9V5.5A2.5 2.5 0 0 0 12.5 3h-7A2.5 2.5 0 0 0 3 5.5v7A2.5 2.5 0 0 0 5.5 15H9"/>',
        'check'         => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
        'arrow-left'    => '<path d="M19 12H5m6-6-6 6 6 6"/>',
        'arrow-up'      => '<path d="M12 19V5m-6 6 6-6 6 6"/>',
        'arrow-down'    => '<path d="M12 5v14m6-6-6 6-6-6"/>',
        'chevron-left'  => '<path d="m15 6-6 6 6 6"/>',
        'chevron-right' => '<path d="m9 6 6 6-6 6"/>',
        'plus'          => '<path d="M12 5v14M5 12h14"/>',
        'download'      => '<path d="M12 4v11m-5-5 5 5 5-5M5 20h14"/>',
        'external'      => '<path d="M14 4h6v6M20 4l-9 9M18 14v4a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4"/>',
        'image'         => '<rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="1.75"/><path d="m21 16-5-5-9 9"/>',
        'file'          => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/>',
        'mail'          => '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="m3.5 7.5 8.5 6 8.5-6"/>',
        'filter'        => '<path d="M4 5h16l-6 7.5V19l-4 1.5v-8z"/>',
        'search'        => '<circle cx="11" cy="11" r="6.5"/><path d="m20 20-4.4-4.4"/>',
        'shield'        => '<path d="M12 3 4.5 6v5.5c0 4.5 3.2 8.2 7.5 9.5 4.3-1.3 7.5-5 7.5-9.5V6z"/><path d="m9 12 2 2 4-4"/>',
        'clock'         => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'lock'          => '<rect x="4.5" y="10.5" width="15" height="10.5" rx="2.5"/><path d="M8 10.5v-3a4 4 0 0 1 8 0v3"/>',
        'alert'         => '<path d="M10.3 4.3 2.6 17.7a2 2 0 0 0 1.7 3h15.4a2 2 0 0 0 1.7-3L13.7 4.3a2 2 0 0 0-3.4 0z"/><path d="M12 9.5v4M12 17h.01"/>',
        'info'          => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
        'terminal'      => '<rect x="3" y="4" width="18" height="16" rx="3"/><path d="m7.5 9.5 3 2.5-3 2.5M13 15h4"/>',
        'building'      => '<path d="M4 21V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16M16 9h2a2 2 0 0 1 2 2v10M2.5 21h19M8 7.5h4M8 11.5h4M8 15.5h4"/>',
        'bell'          => '<path d="M6 9a6 6 0 0 1 12 0c0 5 2 6.5 2 6.5H4S6 14 6 9zM10 19.5a2.2 2.2 0 0 0 4 0"/>',
        'list'          => '<path d="M9 6h11M9 12h11M9 18h11M4.5 6h.01M4.5 12h.01M4.5 18h.01"/>',
        'home'          => '<path d="M4 10.5 12 4l8 6.5V19a2 2 0 0 1-2 2h-3.5v-6h-5v6H6a2 2 0 0 1-2-2z"/>',
        'settings'      => '<circle cx="12" cy="12" r="3"/><path d="M12 2.5v2.2M12 19.3v2.2M4.6 4.6l1.6 1.6M17.8 17.8l1.6 1.6M2.5 12h2.2M19.3 12h2.2M4.6 19.4l1.6-1.6M17.8 6.2l1.6-1.6"/><circle cx="12" cy="12" r="6.5"/>',
        'book'          => '<path d="M5 5a2 2 0 0 1 2-2h12v14H7a2 2 0 0 0-2 2zM5 19a2 2 0 0 0 2 2h12v-4M9 7h6M9 10.5h4"/>',
        'team'          => '<circle cx="8" cy="9" r="3"/><circle cx="16.5" cy="9.5" r="2.5"/><path d="M2.5 19.5a5.5 5.5 0 0 1 11 0M14 14.2a4.5 4.5 0 0 1 7.5 3.3"/>',
        'pencil'        => '<path d="M4 20h4L19 9a2.1 2.1 0 0 0-3-3L5 17v3zM14 8l3 3"/>',
        'code'          => '<path d="m8 7-5 5 5 5M16 7l5 5-5 5M13.5 4l-3 16"/>',
    ];

    public static function has(string $name): bool
    {
        return isset(self::PATHS[$name]);
    }

    /** <svg class="icon …"> de l'icône ; $class ajoute des classes CSS (« icon » est toujours là). */
    public static function svg(string $name, string $class = ''): string
    {
        if (!isset(self::PATHS[$name])) {
            throw new InvalidArgumentException(sprintf('icône inconnue : %s', $name));
        }

        return sprintf(
            '<svg class="%s" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%s</svg>',
            htmlspecialchars(trim('icon ' . $class), ENT_QUOTES, 'UTF-8'),
            self::PATHS[$name],
        );
    }

    /**
     * Logo d'Amnesic Mail : une enveloppe sur une tuile dorée, suivie d'une traînée qui s'efface
     * (les mails ne sont gardés que quelques jours). Couleurs des classes .logo de dashboard.css.
     */
    public static function logo(string $class = ''): string
    {
        return '<svg class="' . htmlspecialchars(trim('logo ' . $class), ENT_QUOTES, 'UTF-8') . '" viewBox="0 0 32 32" aria-hidden="true" focusable="false">'
            . '<rect class="tile" width="32" height="32" rx="8"/>'
            . '<rect class="glyph" x="6.5" y="10" width="14" height="12" rx="2.5"/>'
            . '<path class="glyph" d="m7.5 11.5 6 4.5 6-4.5"/>'
            . '<circle class="trail" cx="23.75" cy="16" r="1.35" opacity=".75"/>'
            . '<circle class="trail" cx="27" cy="16" r="1" opacity=".4"/>'
            . '</svg>';
    }

    /** Le logo en favicon (data: URI, autorisé par la CSP img-src), couleurs fixes. */
    public static function favicon(): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">'
            . '<rect width="32" height="32" rx="8" fill="#f2c041"/>'
            . '<g fill="none" stroke="#08080b" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
            . '<rect x="6.5" y="10" width="14" height="12" rx="2.5"/><path d="m7.5 11.5 6 4.5 6-4.5"/></g>'
            . '<circle cx="23.75" cy="16" r="1.35" fill="#08080b" opacity=".75"/><circle cx="27" cy="16" r="1" fill="#08080b" opacity=".4"/>'
            . '</svg>';

        return 'data:image/svg+xml,' . rawurlencode($svg);
    }
}
