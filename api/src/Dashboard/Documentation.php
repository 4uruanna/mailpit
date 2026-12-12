<?php

declare(strict_types=1);

namespace App\Dashboard;

/**
 * Chapitres de la Documentation du Dashboard : une page par chapitre (/v1/app/docs/{chapitre}),
 * un sommaire (/v1/app/docs), et un lien par chapitre dans la barre latérale, sous « Documentation ».
 *
 * Chaque chapitre a son gabarit, templates/docs-{chapitre}.php, dont les sections portent les
 * identifiants listés ici (ancres du sommaire et du bloc « Sur cette page »).
 *
 * @phpstan-type Chapter array{title: string, summary: string, icon: string, part: string, sections: array<string, string>}
 */
final class Documentation
{
    public const string PATH = '/v1/app/docs';

    /** Parties du sommaire : identifiant => [titre, description]. */
    public const array PARTS = [
        'dashboard' => ['Le Dashboard', 'Où sont vos mails, qui voit quoi, et comment organiser les adresses de test.'],
        'api'       => ['L\'API et les tests automatisés', 'Lire vos mails depuis un script ou un test de bout en bout, avec un jeton de liste.'],
    ];

    /**
     * Chapitres, dans l'ordre de lecture : slug (URL) => titre, résumé, icône (App\Dashboard\Icons),
     * partie (PARTS), sections (identifiant => titre).
     *
     * @var array<string, Chapter>
     */
    public const array CHAPTERS = [
        'prise-en-main' => [
            'title'    => 'Prise en main',
            'summary'  => 'Organisations, équipes et listes : où arrivent vos mails, et comment les retrouver.',
            'icon'     => 'home',
            'part'     => 'dashboard',
            'sections' => [
                'principe'   => 'Le principe',
                'navigation' => 'Se repérer',
                'abonnement' => 'S\'abonner à une liste',
                'lire'       => 'Lire et supprimer un mail',
            ],
        ],
        'roles' => [
            'title'    => 'Rôles et droits',
            'summary'  => 'Les quatre rôles, ce que chacun voit, et qui peut faire quoi.',
            'icon'     => 'shield',
            'part'     => 'dashboard',
            'sections' => [
                'roles'   => 'Les quatre rôles',
                'actions' => 'Qui fait quoi',
                'fermees' => 'Pages fermées',
            ],
        ],
        'organisations' => [
            'title'    => 'Organisations et équipes',
            'summary'  => 'Paramètres d\'une organisation, équipes et préfixes, listes, adresses et motifs.',
            'icon'     => 'building',
            'part'     => 'dashboard',
            'sections' => [
                'parametres' => 'Paramètres d\'une organisation',
                'membres'    => 'Ajouter des membres',
                'equipes'    => 'Créer une équipe',
                'renommer'   => 'Renommer ou supprimer une équipe',
                'listes'     => 'Listes, adresses et motifs',
            ],
        ],
        'jetons' => [
            'title'    => 'Jetons d\'API',
            'summary'  => 'Créer un jeton pour une liste, l\'envoyer à l\'API, sa limite de requêtes, et quand il disparaît.',
            'icon'     => 'key',
            'part'     => 'api',
            'sections' => [
                'creer'    => 'Créer un jeton',
                'utiliser' => 'L\'envoyer à l\'API',
                'limite'   => 'Limite de requêtes',
                'duree'    => 'Durée de vie',
            ],
        ],
        'api' => [
            'title'    => 'Routes de l\'API',
            'summary'  => 'Lister, lire et supprimer les mails d\'une liste, avec des exemples curl.',
            'icon'     => 'terminal',
            'part'     => 'api',
            'sections' => [
                'routes'    => 'Les routes',
                'lister'    => 'Lister les mails',
                'lire'      => 'Lire un mail',
                'supprimer' => 'Supprimer des mails',
                'erreurs'   => 'Erreurs',
            ],
        ],
        'attendre' => [
            'title'    => 'Attendre un mail',
            'summary'  => 'Attendre le mail que votre application vient d\'envoyer, sans boucle ni pause.',
            'icon'     => 'clock',
            'part'     => 'api',
            'sections' => [
                'wait'      => 'Les paramètres wait et since',
                'exemple'   => 'Exemple complet',
                'conseils'  => 'Conseils',
            ],
        ],
        'sdk' => [
            'title'    => 'SDK Node.js',
            'summary'  => 'Le client TypeScript pour vos tests de bout en bout : attendre un mail, en extraire un code ou un lien.',
            'icon'     => 'code',
            'part'     => 'api',
            'sections' => [
                'installation' => 'Installation',
                'attendre'     => 'Attendre un mail',
                'extraire'     => 'Extraire un code ou un lien',
                'methodes'     => 'Les méthodes',
            ],
        ],
    ];

    /** @return Chapter|null */
    public static function chapter(string $slug): ?array
    {
        return self::CHAPTERS[$slug] ?? null;
    }

    /** Numéro du chapitre dans le sommaire (à partir de 1), ou null s'il n'existe pas. */
    public static function number(string $slug): ?int
    {
        $index = array_search($slug, array_keys(self::CHAPTERS), true);

        return $index === false ? null : $index + 1;
    }

    /** URL du sommaire, d'un chapitre, ou d'une de ses sections. */
    public static function path(?string $slug = null, ?string $section = null): string
    {
        return self::PATH . ($slug === null ? '' : '/' . $slug) . ($section === null ? '' : '#' . $section);
    }

    /**
     * Chapitres précédent et suivant, dans l'ordre du sommaire (null au début et à la fin).
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function neighbours(string $slug): array
    {
        $slugs = array_keys(self::CHAPTERS);
        $index = array_search($slug, $slugs, true);
        if ($index === false) {
            return [null, null];
        }

        return [$slugs[$index - 1] ?? null, $slugs[$index + 1] ?? null];
    }

    /**
     * Chapitres d'une partie du sommaire, dans l'ordre.
     *
     * @return array<string, Chapter>
     */
    public static function inPart(string $part): array
    {
        return array_filter(self::CHAPTERS, static fn (array $chapter): bool => $chapter['part'] === $part);
    }
}
