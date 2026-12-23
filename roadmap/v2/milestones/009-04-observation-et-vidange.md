# Étape 9.4 — Observation et vidange de l'ancienne chaîne

> **Jalon** : [Jalon 9 — Bascule de la réception : Postfix et relais Elixir remplacent Mailpit](009-bascule-de-la-reception.md) · **Dépend de** : [9.3](009-03-bascule-de-production.md), [8.8](008-08-supervision-de-la-file.md), [7.8](007-08-refus-archive-et-commandes.md), [6.1](006-01-preparation-de-la-v1.md) (`replay.php`), [9.1](009-01-recette-de-bout-en-bout.md) (script de comptage), [1.7](001-07-strategie-de-bascule-et-communication.md), [2.7 — Supervision et coupures](002-07-supervision-et-coupures.md) · **Taille** : M

## Objectif

Pendant les 7 jours qui suivent le J0 de [9.3](009-03-bascule-de-production.md) (R4), des contrôles quotidiens mesurent les critères de sortie du jalon 9 fixés en [1.7](001-07-strategie-de-bascule-et-communication.md). L'ancienne chaîne est vidée : Mailpit ne reçoit plus rien, le relais PHP a relayé tout ce qu'il avait, ses refus sont expliqués, puis il est arrêté. Mailpit reste en lecture seule, source de rejeu des mails d'avant la bascule, jusqu'à [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md). À la clôture, les tests anti-relais et anti-rebond sont verts sur le port 25, l'étiquette `v2-jalon-9` est posée et le bilan est envoyé.

## Existant V1

- **Tags** : `relayed` en cas de succès, `relay-failed` en cas de refus définitif (R-TAG-01). Les autres tags du mail sont transmis à l'API (R-TAG-03).
- **Raison d'un refus** : elle n'est que dans journald, pas dans Mailpit. La ligne a la forme `[relay] ERROR mail <ID> refusé par l'API (<message>) : tag « relay-failed » posé dans Mailpit` (R-DLV-12).
- **Commandes** : [`status.php`](../../../relay/bin/status.php) affiche « En attente (pas encore enregistrés par l'API) : N » et « Refusés par l'API (tag « relay-failed ») : N » (R-CLI-01) ; [`retry-failed.php`](../../../relay/bin/retry-failed.php) affiche « N mail(s) remis en attente. » (R-CLI-02).
- **Rejeu** : `relay/bin/replay.php` de [6.1](006-01-preparation-de-la-v1.md) retire le seul tag `relayed` des mails choisis (`--since`, `--ids-from-stdin`, `--dry-run`), puis envoie `SIGUSR1` au relais, qui doit tourner. Un mail expiré de Mailpit est compté « introuvable » (Q-05).
- **Rétention de Mailpit** : 7 jours et 4096 mails (`MP_MAX_AGE`, `MP_MAX_MESSAGES`, Q-02).
- **Page Statut** : « Déconnecté » après 90 s sans ping ; pings gardés 48 h (R-HB-09).

## Travail à réaliser

1. **Fenêtre de 7 jours** (R4). Aucun autre changement de production, sauf un correctif de sécurité. Un tel correctif est noté au journal, et la fenêtre repart de zéro s'il touche Postfix, le relais ou l'API. Contrôles faits chaque soir et notés au journal de bascule :

   | Contrôle | Mesure | Seuil |
   |---|---|---|
   | Rebonds et expirations | `sudo /usr/local/lib/amnesic/comptage --since "<T0>"` ([8.8](008-08-supervision-de-la-file.md), point 7) | 0 `status=bounced` ou `status=expired` ; le nombre de `status=sent` a monté depuis la veille, sinon le contrôle est nul : envoyer un mail d'essai et le refaire |
   | Courrier local refusé | même sortie, lignes `relay=none` | chaque ligne expliquée ([8.8](008-08-supervision-de-la-file.md)) |
   | Mails absents | même sortie, partie ajoutée en [9.1](009-01-recette-de-bout-en-bout.md) | aucun mail accepté absent de l'API après 15 minutes, hors suppression (`DELETE`) ou rétention |
   | File de Postfix | `/run/amnesic/postfix-queue.json` ; `journalctl -u amnesic-queue-check --since "<T0>" -p warning` | `pending` à 0 pour `amnesic` et `amnesic_preprod`, hors rafale ; aucun `deferred` de plus d'1 h sans cause comprise |
   | Livraison hors transports internes | sortie de `comptage` | vide |
   | File du relais pleine | lignes `452 4.3.1` du journal de Postfix | aucune série |
   | Refus de l'API | `sudo amnesic-relay status` (refusés), détail par `amnesic-relay show <ID>` | 0, ou chacun expliqué |
   | Refus légitimes | lignes `NOQUEUE: reject` relues | aucun domaine attendu refusé |
   | Relais | page Statut ; `journalctl -u amnesic-api --since "<fin des contrôles du J0>" \| grep -E '\[(ip-filter\|auth)\]' \| grep -v 'jetons du relais acceptés'` | `elixir-prod` « Connecté » ; aucune ligne |
   | Ancienne chaîne | `total` de Mailpit comparé au repère du J0 ; `bin/status.php` | `total` qui ne monte plus ; 0 en attente |
   | Anti-relais externe | `swaks` depuis l'extérieur vers `essai@example.org` | refusé |
   | Base et sauvegarde | `journalctl -u amnesic-db-check --since "<T0>" \| grep WARN` ; témoin `last-success` de `amnesic-backup` | aucune ligne ; sauvegarde du jour envoyée hors de la maison |
   | Coupures | alertes de [2.7](002-07-supervision-et-coupures.md) | chacune notée et expliquée ; services repartis seuls ; contrôles du jour refaits au retour |

   Un déclencheur de [1.7](001-07-strategie-de-bascule-et-communication.md) mène au retour arrière de [9.2](009-02-procedure-de-retour-arriere.md), sur décision du décideur.
2. **Vidange de l'ancienne chaîne**. Critères notés au journal :
   - Mailpit ne reçoit plus rien depuis le J0 : son `total` ne monte plus ;
   - `sudo podman exec mailpit-relay php /app/bin/status.php` donne « En attente … : 0 ». Le nombre de refusés est noté ;
   - raisons des refus relevées dans un fichier protégé :

     ```bash
     sudo journalctl -u mailpit-relay --since "<T0 moins 8 jours>" -o cat | grep "refusé par l'API" \
       | sudo tee /root/retour-jalon-9/raisons.txt > /dev/null
     sudo chmod 600 /root/retour-jalon-9/raisons.txt
     ```

     Le fichier ne contient pas de jeton, mais le début du corps de la réponse de l'API peut citer un champ du mail : il reste en `0600` et disparaît avec le kit en 9.5. Pour un ID présent plusieurs fois (refus, `retry-failed.php`, nouveau refus), la dernière ligne fait foi ;
   - chaque refusé est expliqué au journal. `retry-failed.php` n'est lancé que si la cause du refus a disparu ;
   - même relevé pour `mailpit-relay-preprod`, dans `raisons-preprod.txt`.

   Les critères remplis, le relais PHP est arrêté : `sudo systemctl stop mailpit-relay mailpit-relay-preprod`. Leurs Quadlets et le drop-in de [6.5](006-05-bascule-de-production.md) sont déplacés dans le kit de [9.2](009-02-procedure-de-retour-arriere.md), puis `sudo systemctl daemon-reload` : ils ne repartent pas au redémarrage. `php-prod` passe « Déconnecté » après 90 s et quitte la page Statut quand ses pings sont purgés. Son jeton reste valide jusqu'à 9.5, pour un retour arrière.
3. **Mailpit en lecture seule**. Il garde son SMTP sur `127.0.0.1:1025` et son interface sur `127.0.0.1:8025`. Personne n'y envoie. Il expire les mails d'avant la bascule au fil de sa rétention.
4. **Rejeu pendant la fenêtre** :
   - mail reçu depuis le J0 : `sudo amnesic-relay resend <ID>` (ou `--since`) depuis l'archive du relais ([7.8](007-08-refus-archive-et-commandes.md)) ; l'API répond `duplicate` si elle a déjà le mail ;
   - mail reçu avant le J0, tant que Mailpit le garde : `replay.php --ids-from-stdin` de [6.1](006-01-preparation-de-la-v1.md). Si le relais PHP est déjà arrêté, il est relancé depuis le kit le temps du rejeu, puis arrêté de nouveau quand `status.php` revient à 0 en attente.

   L'import des mails de Mailpit dans la file du relais est une option supprimée : Mailpit garde les mails d'avant la bascule pendant leurs 7 jours de rétention, soit toute la fenêtre, et l'archive du relais ne couvre que les mails reçus depuis le J0.
5. **Page Statut pendant la vidange** (EC-27) : deux sections, lues séparément. « Mails en attente » de `php-prod` compte les mails de Mailpit sans tag ; celui de `elixir-prod` compte la file du relais et la file de Postfix (EC-23, [5.9](005-09-page-statut.md)).
6. **Clôture**, après 7 jours et tous les critères remplis :
   - rejouer depuis l'extérieur l'anti-relais (SEC-1 de [9.1](009-01-recette-de-bout-en-bout.md)) et l'anti-rebond (SEC-3, sur la chaîne de préproduction), cette fois sur le port 25 ;
   - cocher les critères de sortie du [jalon 9](009-bascule-de-la-reception.md), sauf ceux de 9.5 et de la partie 2 de [9.6](009-06-documentation-de-la-reception.md) ;
   - lever la retenue des paquets posée en [9.3](009-03-bascule-de-production.md) (`sudo apt-mark unhold postgresql postgresql-17 nginx postfix postfix-pgsql`), puis `apt-mark showhold` noté au journal (liste vide) ; après chaque mise à jour de `postfix` ou `postfix-pgsql`, `postconf -n` est comparé à l'attendu ;
   - retirer `API_DASHBOARD_BANNER` et le jeton `contrat` en un seul redémarrage de `amnesic-api` ([4.1](004-01-authentification-du-relais.md)), fichier du jeton effacé. Ce redémarrage déploie aussi la release des textes « à partir du jalon 9 » de [9.6](009-06-documentation-de-la-reception.md) (point 6) ;
   - poser l'étiquette `v2-jalon-9` sur le commit déployé, avec les notes de version (R6) ;
   - envoyer le bilan de la fenêtre ([1.7](001-07-strategie-de-bascule-et-communication.md)), qui dit si des utilisateurs ont été surpris, et confirme ou reporte la date du retrait de 9.5 annoncée au J0 de [9.3](009-03-bascule-de-production.md) (R9) ;
   - archiver le journal de bascule. Le kit de retour est gardé jusqu'à 9.5.

## Comportements à préserver

| Comportement | V1 | Pendant et après la fenêtre | Décision |
|---|---|---|---|
| Copie de 7 jours permettant le renvoi (Q-02) | Mailpit, retrait du tag `relayed` | mails d'avant le J0 : Mailpit jusqu'à 9.5 ; mails suivants : archive du relais, `resend` | changement d'outil, documenté en [9.6](009-06-documentation-de-la-reception.md) |
| Raison d'un refus | journald seulement (R-DLV-12) | ancienne chaîne : relevée dans `raisons.txt` ; relais Elixir : gardée dans la file, `show <ID>` | plus sûr |
| `status.php` à 0/0 | oui | jusqu'à l'arrêt du relais PHP ; ensuite `amnesic-relay status` | à préserver |
| Un relais sur la page Statut | oui | deux pendant la vidange, puis `elixir-prod` seul | EC-27 |
| Aucun mail perdu | — | relais PHP arrêté seulement à 0 en attente | obligatoire |

## Tests

- **Contrôles quotidiens** du point 1, sur la machine et depuis l'extérieur.
- **Rejeu** essayé une fois pendant la fenêtre : `replay.php --dry-run --since "<T0 moins 1 jour>"` compte les mails attendus ; `amnesic-relay resend` d'un mail de l'organisation de test donne `duplicate`.
- **Clôture** : anti-relais et anti-rebond sur le port 25, depuis l'extérieur.

## Critères d'acceptation

- [ ] 7 jours de contrôles notés, chacun dans son seuil, ou expliqué.
- [ ] Zéro `status=bounced` ou `status=expired` hors `relay=none` sur la fenêtre, avec un nombre de `status=sent` qui monte chaque jour ; aucune livraison hors des transports internes ; aucun mail absent selon le script de comptage.
- [ ] Vidange constatée et notée : `total` de Mailpit stable, `status.php` à 0 en attente, refus expliqués, relais PHP de production et de préproduction arrêtés et hors de `/etc/containers/systemd`.
- [ ] Tests anti-relais et anti-rebond verts à la clôture.
- [ ] `apt-mark showhold` vide ; `contrat` absent de la ligne `[auth] jetons du relais acceptés` ; bannière retirée.
- [ ] Étiquette `v2-jalon-9` posée ; bilan envoyé, date de 9.5 confirmée ou reportée ; journal archivé.

## Points d'attention

- **Mailpit expire ses mails** : une demande de rejeu tardive peut trouver le mail expiré (« introuvable »). Le bilan le rappelle.
- **Relancer le relais PHP pour un rejeu** relaie aussi tout mail de Mailpit sans tag. Après la vidange, il n'y en a pas : `status.php` le vérifie avant.
- **`apt-mark hold`** bloque aussi les mises à jour de sécurité des paquets retenus (PostgreSQL, nginx, `postfix`, `postfix-pgsql`). Une telle mise à jour se décide selon R6 ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)), est appliquée à la main et notée ; pour `postfix` et `postfix-pgsql`, elle est suivie d'une comparaison de `postconf -n` (R4).
- **Deux relais** : ne pas additionner les « Mails en attente » des deux sections.
- **Coupure pendant la fenêtre** (règle de [2.7](002-07-supervision-et-coupures.md), point 9) : notée au journal de bascule avec début, fin et cause ; les contrôles quotidiens du point 1 sont refaits au retour. Elle ne déclenche pas de retour arrière si tout repart. La fenêtre n'est pas prolongée, sauf si un critère de sortie n'a pas pu être mesuré : elle l'est alors de la durée de la coupure, sur décision de la personne nommée par R2. Une coupure causée par Postfix ou le relais Elixir n'en est pas une : c'est un incident, jugé par les déclencheurs de retour arrière.
