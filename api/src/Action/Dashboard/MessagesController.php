<?php

declare(strict_types=1);

namespace App\Action\Dashboard;

use App\Auth\MailScope;
use App\Auth\ScopeResolver;
use App\Dashboard\Context;
use App\Dashboard\MessageFilter;
use App\Dashboard\Session;
use App\Dashboard\View;
use App\Mailpit\Message;
use App\Middleware\RequireUserMiddleware;
use App\Persistence\FileStore;
use App\Persistence\MessageRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Stream;

/**
 * GET /v1/app/messages                          « Mails » : tous les mails que voit le compte, 50 par
 *                                               page, filtrables (voir MessageFilter), relus toutes les
 *                                               5 secondes avec ?auto=1 (gabarit mailbox, dashboard.js)
 * GET /v1/app/messages/{id}                     un mail, en onglets (?tab=) : mail (version HTML, ou
 *                                               texte avec ?view=text), attachments, headers
 * GET /v1/app/messages/{id}/html                corps HTML du mail, affiché dans un cadre isolé (iframe)
 * GET /v1/app/messages/{id}/parts/{partId}      téléchargement d'une pièce jointe
 * POST /v1/app/messages/delete                  supprime les mails cochés dans une liste (champ ids[])
 * POST /v1/app/messages/{id}/delete             supprime un mail
 *
 * Les pages d'une organisation, d'une équipe et d'une liste montrent aussi leurs mails (mailbox()),
 * et un mail ouvert depuis elles (« /v1/app/lists/{id}/messages/{messageId} », voir page()) garde
 * leur chemin dans son fil d'Ariane : voir Context.
 *
 * Une suppression efface le mail de la base (pièces et destinataires compris) et ses fichiers.
 * Le mail reste dans Mailpit. La confirmation est demandée dans le navigateur (dashboard.js).
 *
 * Un super administrateur voit tous les mails. Un autre compte ne voit que ceux reçus (To, Cc ou Bcc)
 * par les adresses que lui donnent ses organisations, ses équipes et ses abonnements aux listes
 * (voir ScopeResolver) : pour tout autre mail, page « Mail inconnu » (404), et une suppression est
 * sans effet. Un mail envoyé aussi à d'autres adresses est supprimé pour tous.
 */
final readonly class MessagesController
{
    public const int PER_PAGE = 50;

    /** Onglets de la page d'un mail (?tab=…). Le premier est celui par défaut. */
    public const array TABS = ['mail', 'attachments', 'headers'];

    /** Nombre maximal de mails supprimés en une fois. */
    public const int MAX_DELETE = 500;

    public function __construct(
        private MessageRepository $messages,
        private FileStore $files,
        private ScopeResolver $scopes,
        private Session $session,
        private View $view,
    ) {
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = Context::mails();

        return $this->view->render('messages', [
            'mailbox' => $this->mailbox($request, $context),
            'scope'   => $this->scope($request),
        ], title: 'Mails', breadcrumb: $context->crumbs);
    }

    /**
     * Mails d'un contexte (page « Mails », organisation, équipe ou liste) que le compte a le droit de
     * voir, filtrés et paginés d'après l'URL : variables du gabarit partagé « mailbox ».
     *
     * Les adresses proposées par le filtre sont celles du contexte que le compte voit : toutes (super
     * administrateur, page « Mails ») ; sinon les adresses exactes (même sans mail) et celles, ayant
     * reçu un mail, des motifs. Une adresse sélectionnée qui n'a plus de mail reste proposée (cochée,
     * à 0). Un compte ne peut filtrer que sur ces adresses : une autre ne donne aucun mail.
     *
     * @return array{messages: list<array<string, mixed>>, total: int, pages: int, perPage: int, filter: MessageFilter, recipients: array<string, int>, context: Context}
     */
    public function mailbox(ServerRequestInterface $request, Context $context): array
    {
        $filter = MessageFilter::fromQuery($request->getQueryParams());
        $scope = $this->scope($request);
        $within = $context->within === null ? null : MailScope::of($context->within);
        $visible = static fn (string $address): bool => $scope->allows($address) && ($within === null || $within->allows($address));
        $selected = array_values(array_filter($filter->addresses, $visible));
        $offset = ($filter->page - 1) * self::PER_PAGE;

        $result = $filter->addresses === []
            ? $this->messages->list(self::PER_PAGE, $offset, $scope->addresses, oldestFirst: $filter->oldestFirst, patterns: $scope->patterns, within: $context->within)
            : $this->messages->list(self::PER_PAGE, $offset, $selected, oldestFirst: $filter->oldestFirst, within: $context->within);

        if ($scope->isAll()) {
            $recipients = $within === null
                ? $this->messages->recipients()
                : $this->messages->countByAddress($within->addresses ?? []) + $this->messages->recipientsMatching($within->patterns);
        } else {
            $recipients = $this->messages->countByAddress($scope->addresses ?? []) + $this->messages->recipientsMatching($scope->patterns);
            if ($within !== null) {
                $recipients = array_filter($recipients, static fn (int|string $address): bool => $within->allows((string) $address), ARRAY_FILTER_USE_KEY);
            }
        }
        $recipients += array_fill_keys($selected, 0);
        ksort($recipients, SORT_STRING);

        return [
            'messages'   => $result['messages'],
            'total'      => $result['total'],
            'pages'      => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'perPage'    => self::PER_PAGE,
            'filter'     => $filter,
            'recipients' => $recipients,
            'context'    => $context,
        ];
    }

    /**
     * Les derniers mails que voit le compte (page d'accueil), et leur nombre total.
     *
     * @return array{total: int, messages: list<array<string, mixed>>}
     */
    public function latest(ServerRequestInterface $request, int $limit): array
    {
        $scope = $this->scope($request);

        return $this->messages->list($limit, 0, $scope->addresses, patterns: $scope->patterns);
    }

    /** @param array{id: string} $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->page($request, $args['id'], Context::mails());
    }

    /**
     * Page d'un mail ouvert depuis un contexte : le mail doit en faire partie (sinon « Mail
     * inconnu », 404), et son fil d'Ariane, ses onglets et son lien de retour restent dans ce contexte.
     */
    public function page(ServerRequestInterface $request, string $id, Context $context): ResponseInterface
    {
        $message = $this->message($request, $id, $context);
        $query = $request->getQueryParams();

        $tab = in_array($query['tab'] ?? null, self::TABS, true) ? $query['tab'] : self::TABS[0];

        // Onglet Mail : version HTML par défaut ; la version texte reste accessible (?view=text).
        $hasText = is_string($message['text']) && $message['text'] !== '';
        $hasHtml = is_string($message['html']) && $message['html'] !== '';
        $view = match (true) {
            $hasText && (($query['view'] ?? '') === 'text' || !$hasHtml) => 'text',
            $hasHtml                                                     => 'html',
            default                                                      => 'none',
        };
        $subject = $message['subject'] !== '' ? $message['subject'] : '(sans sujet)';
        $filter = MessageFilter::fromQuery($query);

        return $this->view->render('message', [
            'message'      => $message,
            'filter'       => $filter,
            'context'      => $context,
            'tab'          => $tab,
            'content'      => $view,
            'hasText'      => $hasText,
            'hasHtml'      => $hasHtml,
            'remoteImages' => ($query['images'] ?? '') === '1',
        ], title: $subject, breadcrumb: $context->crumbsWith(self::shorten($subject), query: $filter->query()));
    }

    /**
     * Corps HTML, servi à part pour être affiché dans une iframe : la politique de sécurité
     * (CSP « sandbox ») y interdit tout script, formulaire et contenu externe. Les images
     * intégrées (cid:…) y sont incluses directement ; les images distantes ne sont chargées
     * qu'avec ?images=1 (elles permettent à l'expéditeur de savoir que le mail a été ouvert).
     *
     * @param array{id: string} $args
     */
    public function html(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $message = $this->message($request, $args['id']);
        if (!is_string($message['html']) || $message['html'] === '') {
            throw new HttpNotFoundException($request, 'Ce mail n\'a pas de version HTML.');
        }

        $html = $this->embedInlineImages($message['html'], $message['parts']);
        // Les liens s'ouvrent dans un nouvel onglet, hors du cadre isolé.
        $base = '<base target="_blank">';
        $html = preg_match('/<head\b[^>]*>/i', $html) === 1
            ? (string) preg_replace('/<head\b[^>]*>/i', '$0' . $base, $html, 1)
            : $base . $html;

        $images = ($request->getQueryParams()['images'] ?? '') === '1' ? 'data: https: http:' : 'data:';
        $response->getBody()->write($html);

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Content-Security-Policy', implode('; ', [
                'sandbox allow-popups allow-popups-to-escape-sandbox',
                "default-src 'none'",
                "img-src $images",
                "style-src 'unsafe-inline'" . ($images !== 'data:' ? ' https:' : ''),
                'font-src data:' . ($images !== 'data:' ? ' https:' : ''),
                "base-uri 'none'",
                "form-action 'none'",
                "frame-ancestors 'self'",
            ]))
            ->withHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** @param array{id: string, partId: string} $args */
    public function download(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $message = $this->message($request, $args['id']);

        $part = null;
        foreach ($message['parts'] as $candidate) {
            if ($candidate['part_id'] === $args['partId'] && $candidate['status'] === 'stored') {
                $part = $candidate;
            }
        }
        $file = $part === null ? null : $this->files->open($part['storage_path']);
        if ($file === null) {
            throw new HttpNotFoundException($request, 'Pièce jointe indisponible.');
        }

        $name = $part['file_name'] !== '' ? $part['file_name'] : 'piece-' . $part['part_id'];
        // Repli ASCII pour les vieux navigateurs, nom complet en UTF-8 (RFC 6266).
        $ascii = (string) preg_replace('/[^A-Za-z0-9._ -]/u', '_', $name);
        $type = preg_match('#^[A-Za-z0-9!\#$&^_.+-]+/[A-Za-z0-9!\#$&^_.+-]+$#', $part['content_type']) === 1
            ? strtolower($part['content_type'])
            : 'application/octet-stream';

        return $response
            ->withBody(new Stream($file['handle']))
            ->withHeader('Content-Type', $type)
            ->withHeader('Content-Length', (string) $file['size'])
            ->withHeader('Content-Disposition', sprintf('attachment; filename="%s"; filename*=UTF-8\'\'%s', $ascii, rawurlencode($name)))
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    public function deleteSelected(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $back = $this->backTo($body);

        $ids = $body['ids'] ?? [];
        $ids = array_values(array_unique(array_filter(
            is_array($ids) ? $ids : [],
            static fn (mixed $id): bool => is_string($id) && preg_match(Message::ID_PATTERN, $id) === 1,
        )));
        if ($ids === []) {
            return $this->back($back, 'error', 'Aucun mail sélectionné.');
        }
        if (count($ids) > self::MAX_DELETE) {
            return $this->back($back, 'error', sprintf('%d mails au maximum par suppression.', self::MAX_DELETE));
        }

        $scope = $this->scope($request);
        $deleted = 0;
        foreach ($ids as $id) {
            if ($this->deleteMessage($id, $scope)) {
                $deleted++;
            }
        }

        return $this->back($back, 'success', match ($deleted) {
            0       => 'Aucun mail supprimé : ils l\'avaient déjà été.',
            1       => '1 mail supprimé.',
            default => sprintf('%d mails supprimés.', $deleted),
        });
    }

    /** @param array{id: string} $args */
    public function deleteOne(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $back = $this->backTo((array) $request->getParsedBody());
        if (preg_match(Message::ID_PATTERN, $args['id']) !== 1 || !$this->deleteMessage($args['id'], $this->scope($request))) {
            return $this->back($back, 'error', 'Ce mail n\'existe plus.');
        }

        return $this->back($back, 'success', '1 mail supprimé.');
    }

    /** Supprime un mail de la base, puis ses fichiers. false s'il n'existait pas (ou hors de ce que voit le compte). */
    private function deleteMessage(string $id, MailScope $scope): bool
    {
        if (!$this->messages->delete($id, $scope->addresses, $scope->patterns)) {
            return false;
        }
        if (!$this->files->deleteMessage($id)) {
            error_log(sprintf('[delete] fichiers de %s pas tous effacés', $id));
        }

        return true;
    }

    /**
     * Liste à retrouver après la suppression, lue dans le champ « back » : le chemin d'une page qui
     * liste des mails (Context::PATH_PATTERN : « Mails », une organisation, une équipe, une liste),
     * puis ses filtres. Les filtres sont relus puis réécrits, et un autre chemin ramène à « Mails » :
     * rien d'autre ne peut passer dans l'URL de redirection.
     *
     * @param array<string, mixed> $body
     */
    private function backTo(array $body): string
    {
        $back = is_string($body['back'] ?? null) ? substr($body['back'], 0, 8192) : '';
        [$path, $queryString] = str_contains($back, '?') ? explode('?', $back, 2) : [$back, ''];
        parse_str($queryString, $query);

        return (preg_match(Context::PATH_PATTERN, $path) === 1 ? $path : Context::MAILS) . MessageFilter::fromQuery($query)->query();
    }

    private function back(string $path, string $type, string $message): ResponseInterface
    {
        $this->session->flash('message', ['type' => $type, 'message' => $message]);

        return $this->view->redirect($path);
    }

    /**
     * Le mail, si le compte a le droit de le voir (et s'il fait partie du contexte donné).
     *
     * @return array<string, mixed>
     */
    private function message(ServerRequestInterface $request, string $id, ?Context $context = null): array
    {
        $scope = $this->scope($request);
        $message = preg_match(Message::ID_PATTERN, $id) === 1
            ? $this->messages->find($id, $scope->addresses, patterns: $scope->patterns, within: $context?->within)
            : null;
        if ($message === null) {
            throw new HttpNotFoundException($request, 'Mail inconnu.');
        }

        return $message;
    }

    /** Sujet raccourci pour le fil d'Ariane (le titre de la page le donne en entier). */
    private static function shorten(string $subject): string
    {
        return mb_strlen($subject) > 60 ? rtrim(mb_substr($subject, 0, 59)) . '…' : $subject;
    }

    /** Mails que le compte connecté a le droit de voir (voir ScopeResolver). */
    private function scope(ServerRequestInterface $request): MailScope
    {
        return $this->scopes->forUser($request->getAttribute(RequireUserMiddleware::USER));
    }

    /**
     * Remplace les références « cid:… » du HTML par le contenu des images intégrées (data:…).
     *
     * @param list<array<string, mixed>> $parts
     */
    private function embedInlineImages(string $html, array $parts): string
    {
        $replacements = [];
        foreach ($parts as $part) {
            $contentId = trim((string) $part['content_id'], '<> ');
            if ($contentId === '' || $part['status'] !== 'stored' || !str_starts_with(strtolower((string) $part['content_type']), 'image/')) {
                continue;
            }
            $file = $this->files->open($part['storage_path']);
            if ($file === null) {
                continue;
            }
            $data = stream_get_contents($file['handle']);
            fclose($file['handle']);
            if ($data === false) {
                continue;
            }
            $type = preg_match('#^image/[A-Za-z0-9.+-]+$#', strtolower((string) $part['content_type'])) === 1 ? strtolower((string) $part['content_type']) : 'image/png';
            $replacements['cid:' . $contentId] = 'data:' . $type . ';base64,' . base64_encode($data);
        }

        if ($replacements === []) {
            return $html;
        }

        return (string) preg_replace_callback(
            '/cid:([^"\'\s)>]+)/i',
            static fn (array $m): string => $replacements['cid:' . rawurldecode($m[1])] ?? $replacements['cid:' . $m[1]] ?? $m[0],
            $html,
        );
    }
}
