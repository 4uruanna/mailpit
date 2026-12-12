<?php

declare(strict_types=1);

namespace App\Dashboard;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Rendu des pages du Dashboard : un gabarit PHP de templates/, inséré dans templates/layout.php.
 *
 * Variables disponibles dans les gabarits :
 *   $e($valeur)        texte échappé pour le HTML (à utiliser pour TOUT ce qui vient de la base)
 *   $url('/v1/app/…')  URL avec le préfixe base_path
 *   $date($dateTime)   date lisible, dans le fuseau du Dashboard (objet date ou texte ISO 8601)
 *   $bytes($taille)    taille lisible (« 12,4 Ko »)
 *   $asset('x.css')    URL d'un fichier de templates/assets/, avec sa version (?v=…)
 *   $icon('inbox')     icône SVG (App\Dashboard\Icons), décorative
 *   $avatar($label, $key)  pastille ronde avec l'initiale de $label, teinte stable selon $key
 *   $csrf              jeton anti-CSRF, à mettre dans chaque formulaire POST (champ « _csrf »)
 *   $currentUser       identifiant du compte connecté, ou null (aussi sans session démarrée)
 *   $isAdmin           le compte connecté est un super administrateur (menu Administration)
 *   $pendingUsers      inscriptions en attente de validation (administrateurs seulement, sinon 0)
 *   $flash             message à afficher : ['type' => 'success'|'error', 'message' => '…'] ou null
 *   $partial('nom', [...])  HTML d'un gabarit partagé (ex. « mailbox » : liste de mails), avec ces
 *                      variables en plus des aides ci-dessus
 *
 * Et dans layout.php seulement :
 *   $navigation        sections de la barre latérale : les organisations du compte (Navigation)
 *   $breadcrumb        fil d'Ariane de la page, après la racine (Context::crumb()) : [] sur l'Accueil,
 *                      null sur une page qui n'en a pas (connexion, erreur…)
 */
final readonly class View
{
    /** Types des fichiers statiques servis depuis templates/assets/. */
    private const array ASSET_TYPES = [
        'css'   => 'text/css; charset=utf-8',
        'js'    => 'text/javascript; charset=utf-8',
        'woff2' => 'font/woff2',
    ];

    public function __construct(
        private string $templateDir,
        private string $basePath,
        private DateTimeZone $timezone,
        private Session $session,
        private ResponseFactoryInterface $responseFactory,
        private ?Navigation $navigation = null,
    ) {
    }

    public function url(string $path): string
    {
        return $this->basePath . $path;
    }

    /**
     * @param array<string, mixed> $vars
     * @param list<array{label: string, path: ?string, href?: string}>|null $breadcrumb fil d'Ariane après la racine
     *        « / » (l'Accueil) : [] pour l'Accueil lui-même ; null : page sans fil d'Ariane
     * @param bool $organizations sections des organisations dans la barre latérale (relues en base) :
     *        false pour une page d'erreur serveur, qui ne doit pas dépendre de la base
     */
    public function render(string $template, array $vars = [], int $status = 200, ?string $title = null, ?array $breadcrumb = null, bool $organizations = true): ResponseInterface
    {
        // Sans session démarrée (page d'erreur d'une URL inconnue, par ex.) : ni menu, ni formulaire,
        // ni message flash, et rien n'est écrit dans $_SESSION.
        $session = $this->session->isActive();
        $helpers = [
            'e'            => static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'url'          => $this->url(...),
            'date'         => $this->date(...),
            'bytes'        => self::bytes(...),
            'asset'        => $this->assetUrl(...),
            'icon'         => Icons::svg(...),
            'avatar'       => self::avatar(...),
            'csrf'         => $session ? $this->session->csrfToken() : '',
            'currentUser'  => $session ? $this->session->username() : null,
            'isAdmin'      => $session && $this->session->isAdmin(),
            'pendingUsers' => $session ? $this->session->pendingUsers() : 0,
            // 'flash' => null dans $vars : aucun message, et celui en attente reste pour la page suivante.
            'flash'        => array_key_exists('flash', $vars) ? $vars['flash'] : ($session ? $this->session->takeFlash('message') : null),
        ];
        $helpers['partial'] = fn (string $partial, array $partialVars = []): string => $this->include($partial, $partialVars + $helpers);

        $content = $this->include($template, $vars + $helpers);
        $html = $this->include('layout', [
            'content'    => $content,
            'title'      => $title,
            'page'       => $template,
            'breadcrumb' => $breadcrumb,
            'navigation' => $organizations && $helpers['currentUser'] !== null ? $this->navigation() : [],
        ] + $helpers);

        $response = $this->responseFactory->createResponse($status)->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);

        return $response;
    }

    /**
     * URL d'un fichier statique de templates/assets/ (feuille de style, script, police), suivie de
     * sa version : les premiers caractères de l'empreinte de son contenu. Le navigateur le garde en
     * cache un an, et le recharge dès que le fichier change.
     */
    public function assetUrl(string $name): string
    {
        return $this->url('/v1/app/assets/' . $name) . '?v=' . self::version($this->assetContent($name));
    }

    /**
     * Fichier statique de templates/assets/ (route GET /v1/app/assets/{name}). Avec la version
     * courante (?v=…, celle de assetUrl()), mis en cache un an sans revalidation ; sans version ou
     * avec une ancienne, 5 minutes seulement.
     */
    public function asset(string $name, ?string $version = null): ResponseInterface
    {
        $content = $this->assetContent($name);
        $current = $version !== null && hash_equals(self::version($content), $version);

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::ASSET_TYPES[pathinfo($name, PATHINFO_EXTENSION)])
            ->withHeader('Cache-Control', $current ? 'public, max-age=31536000, immutable' : 'private, max-age=300');
        $response->getBody()->write($content);

        return $response;
    }

    /** Redirection après un formulaire (303 : le navigateur refait un GET). */
    public function redirect(string $path): ResponseInterface
    {
        return $this->responseFactory->createResponse(303)->withHeader('Location', $this->url($path));
    }

    /** @param DateTimeInterface|string|null $date objet date, ou date ISO 8601 (« 2026-11-09T08:31:20.474Z ») */
    public function date(DateTimeInterface|string|null $date): string
    {
        if ($date === null || $date === '') {
            return '—';
        }

        $date = is_string($date) ? new DateTimeImmutable($date) : DateTimeImmutable::createFromInterface($date);

        return $date->setTimezone($this->timezone)->format('d/m/Y H:i:s');
    }

    /** Taille lisible : « 512 o », « 12,4 Ko », « 3,1 Mo ». */
    public static function bytes(int $size): string
    {
        return match (true) {
            $size < 1024        => $size . ' o',
            $size < 1024 ** 2   => number_format($size / 1024, 1, ',', ' ') . ' Ko',
            default             => number_format($size / 1024 ** 2, 1, ',', ' ') . ' Mo',
        };
    }

    /** Le fichier existe dans templates/assets/ et peut être servi (nom simple, type connu). */
    public function hasAsset(string $name): bool
    {
        return preg_match('/^[a-z0-9-]+\.(?:css|js|woff2)$/', $name) === 1 && is_file($this->templateDir . '/assets/' . $name);
    }

    /**
     * Contenu servi d'un fichier statique. Dans une feuille de style, url(police.woff2) devient
     * l'URL versionnée de la police : quand elle change, la version de la feuille change aussi.
     */
    private function assetContent(string $name): string
    {
        if (!$this->hasAsset($name)) {
            throw new RuntimeException(sprintf('fichier statique introuvable : %s', $name));
        }

        $content = (string) file_get_contents($this->templateDir . '/assets/' . $name);
        if (str_ends_with($name, '.css')) {
            $content = (string) preg_replace_callback(
                '/url\(([a-z0-9-]+\.woff2)\)/',
                fn (array $match): string => $this->hasAsset($match[1]) ? 'url("' . $this->assetUrl($match[1]) . '")' : $match[0],
                $content,
            );
        }

        return $content;
    }

    private static function version(string $content): string
    {
        return substr(hash('xxh3', $content), 0, 10);
    }

    /**
     * Sections de la barre latérale du compte connecté. Une erreur (base injoignable…) ne doit pas
     * empêcher d'afficher la page, souvent la page d'erreur elle-même : la barre reste alors sans
     * organisation, et l'erreur est écrite dans le log.
     *
     * @return list<array<string, mixed>>
     */
    private function navigation(): array
    {
        $userId = $this->session->userId();
        if ($this->navigation === null || $userId === null) {
            return [];
        }
        try {
            return $this->navigation->sections($userId, $this->session->isAdmin());
        } catch (\Throwable $e) {
            error_log(sprintf('[dashboard] barre latérale indisponible : %s', $e->getMessage()));

            return [];
        }
    }

    /**
     * Pastille ronde avec l'initiale de $label (expéditeur, compte…) ; sa teinte (tone-0 à tone-5
     * de dashboard.css) dépend de $key, toujours la même pour une même adresse. $class ajoute des
     * classes : « lg » (plus grande), « me » (compte connecté, dorée, sans teinte).
     */
    public static function avatar(string $label, ?string $key = null, string $class = ''): string
    {
        $letters = ltrim(trim($label), '"\'<([');
        $initial = $letters === '' ? '?' : mb_strtoupper(mb_substr($letters, 0, 1));
        $classes = preg_split('/\s+/', trim($class), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!in_array('me', $classes, true)) {
            $classes[] = 'tone-' . (crc32(mb_strtolower($key ?? $label)) % 6);
        }

        return sprintf(
            '<span class="avatar %s" aria-hidden="true">%s</span>',
            htmlspecialchars(implode(' ', $classes), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($initial, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );
    }

    /** @param array<string, mixed> $vars */
    private function include(string $template, array $vars): string
    {
        $file = $this->templateDir . '/' . $template . '.php';
        if (!preg_match('/^[a-z-]+$/', $template) || !is_file($file)) {
            throw new RuntimeException(sprintf('gabarit introuvable : %s', $template));
        }

        ob_start();
        try {
            (static function (string $__file, array $__vars): void {
                extract($__vars, EXTR_SKIP);
                require $__file;
            })($file, $vars);
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        return (string) ob_get_clean();
    }
}
