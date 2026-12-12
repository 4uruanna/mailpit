<?php

declare(strict_types=1);

namespace App\Dashboard;

use App\Mailpit\Prefix;

/**
 * Endroit du Dashboard d'où l'on consulte des mails : la page « Mails » (tous ceux que voit le
 * compte), une organisation, une équipe ou une liste. Il donne :
 *
 *  - le fil d'Ariane de sa page, après la racine « / » (l'Accueil) : « Organisation A › Équipe B ›
 *    Liste A ». Un super administrateur qui n'est pas membre de l'organisation y arrive par
 *    « Administration › Organisations » ;
 *  - l'URL de sa page, où sont listés ses mails, et celle d'un mail ouvert depuis elle
 *    (« /v1/app/lists/3/messages/{id} ») : le fil d'Ariane du mail garde ce chemin ;
 *  - les mails qu'il regroupe ($within), parmi ceux que le compte a le droit de voir : les domaines
 *    de l'organisation (« *@acme.fr »), le préfixe de l'équipe sur chacun d'eux (« qa-*@acme.fr »),
 *    ou les adresses et motifs de la liste. null : aucune restriction (page « Mails »).
 *
 * Un maillon du fil d'Ariane (Crumb) : son libellé, le chemin de sa page (null : pas de page, comme
 * « Administration »), et, au besoin, son lien quand il diffère du chemin (href : la page avec ses
 * filtres). Le chemin seul sert à trouver l'entrée active de la barre latérale.
 *
 * @phpstan-type Crumb array{label: string, path: ?string, href?: string}
 */
final readonly class Context
{
    public const string HOME = '/v1/app';
    public const string MAILS = '/v1/app/messages';

    /**
     * Pages qui listent des mails : celles où ramène la suppression d'un mail (champ « back »).
     * D : « $ » ne tolère pas de saut de ligne final.
     */
    public const string PATH_PATTERN = '#^/v1/app/(?:messages|(?:organizations|teams|lists)/[0-9]{1,10})$#D';

    /**
     * @param list<Crumb> $crumbs fil d'Ariane de la page, après la racine ; le dernier est la page
     * @param list<string>|null $within adresses et motifs mêlés (normalisés) ; null = sans restriction
     */
    private function __construct(
        public string $path,
        public array $crumbs,
        public ?array $within,
    ) {
    }

    /** Page « Mails » : tous les mails que voit le compte. */
    public static function mails(): self
    {
        return new self(self::MAILS, [self::crumb('Mails', self::MAILS)], null);
    }

    /**
     * @param array{id: int, name: string} $organization
     * @param list<string> $domains domaines de l'organisation
     * @param bool $member le compte est membre de l'organisation ; sinon (super administrateur), le
     *                     fil d'Ariane passe par « Administration › Organisations »
     */
    public static function organization(array $organization, array $domains, bool $member): self
    {
        $path = sprintf('/v1/app/organizations/%d', $organization['id']);
        $crumbs = $member ? [] : [self::crumb('Administration'), self::crumb('Organisations', '/v1/app/organizations')];
        $crumbs[] = self::crumb($organization['name'], $path);

        return new self($path, $crumbs, array_map(static fn (string $domain): string => '*@' . $domain, $domains));
    }

    /**
     * @param array{id: int, name: string} $organization
     * @param list<string> $domains domaines de l'organisation
     * @param array{id: int, name: string, prefix: string} $team
     */
    public static function team(array $organization, array $domains, bool $member, array $team): self
    {
        $path = sprintf('/v1/app/teams/%d', $team['id']);

        return new self(
            $path,
            [...self::organization($organization, $domains, $member)->crumbs, self::crumb($team['name'], $path)],
            array_map(static fn (string $domain): string => Prefix::pattern($team['prefix'], $domain), $domains),
        );
    }

    /**
     * @param array{id: int, name: string} $organization
     * @param list<string> $domains domaines de l'organisation
     * @param array{id: int, name: string, prefix: string} $team
     * @param array{id: int, name: string} $list
     * @param list<string> $entries adresses et motifs de la liste
     */
    public static function mailingList(array $organization, array $domains, bool $member, array $team, array $list, array $entries): self
    {
        $path = sprintf('/v1/app/lists/%d', $list['id']);

        return new self(
            $path,
            [...self::team($organization, $domains, $member, $team)->crumbs, self::crumb($list['name'], $path)],
            array_values($entries),
        );
    }

    /**
     * URL de la page d'un mail ouvert depuis ce contexte : « /v1/app/lists/3/messages/{id} », ou
     * « /v1/app/messages/{id} » depuis la page « Mails ».
     */
    public function messagePath(string $id): string
    {
        return ($this->path === self::MAILS ? self::MAILS : $this->path . '/messages') . '/' . rawurlencode($id);
    }

    /**
     * Fil d'Ariane d'une page sous ce contexte (un mail, les paramètres d'une organisation…).
     *
     * @param string $query filtres de la page du contexte (« ?sort=asc&page=3 », MessageFilter::query()) :
     *                      son lien les garde, pour revenir d'un mail à la même liste
     * @return list<Crumb>
     */
    public function crumbsWith(string $label, ?string $path = null, string $query = ''): array
    {
        $crumbs = $this->crumbs;
        $last = array_key_last($crumbs);
        if ($query !== '' && $last !== null && $crumbs[$last]['path'] === $this->path) {
            $crumbs[$last]['href'] = $this->path . $query;
        }

        return [...$crumbs, self::crumb($label, $path)];
    }

    /** @return Crumb */
    public static function crumb(string $label, ?string $path = null): array
    {
        return ['label' => $label, 'path' => $path];
    }
}
