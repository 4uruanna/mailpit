# Étape 10.2 — README et documentation de référence

> **Jalon** : [Jalon 10 — Documentation, retrait de la V1 et clôture](010-documentation-retrait-v1-et-cloture.md) · **Dépend de** : [10.1](010-01-tutoriel-d-installation-v2.md) (le tutoriel auquel les README renvoient), [6.6](006-06-documentation-de-l-api-phoenix.md) (README de l'API), [9.6](009-06-documentation-de-la-reception.md) (README du relais) ; [1.4](001-04-suite-de-contrat-executable.md), [1.6](001-06-socle-elixir-et-ci.md), [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md) et [8.1](008-01-installation-et-socle-sans-envoi.md) pour les autres README · **Taille** : M

## Objectif

Les README de référence décrivent la V2 dans son état final, sans état de transition ni consigne PHP, et sont prêts à remonter à la racine en [10.4](010-04-retrait-du-code-v1.md) sans casser un seul lien public :
- les README de l'API, du relais, de Postfix, du contrat et de la machine (`v2/server`) sont finalisés ;
- le futur README racine est écrit ;
- les ancres citées hors du dépôt (README npm 0.1.0, document de proposition) sont listées et vérifiées en CI ;
- les requêtes d'exploitation pour PostgreSQL sont complètes, et leurs résultats attendus sont figés avant la disparition de MySQL ;
- `docs/propositions/` est marqué historique.

## Existant V1

- **[`api/README.md`](../../../api/README.md)** (1 111 lignes), titre « API webhook Mailpit ». Sections : Arborescence, Routes, Installation (FTP, phpMyAdmin, « Configurer Mailpit »), Tester, Tests automatisés, Dépannage, Requêtes utiles, Dashboard, Page Statut, Jetons développeurs, Rétention, Logs, HTTPS obligatoire, Derrière un proxy. Depuis [6.6](006-06-documentation-de-l-api-phoenix.md), il porte un bandeau « Version 1 (PHP, OVH), plus en service » et des notes « V1 seulement » ; ses titres n'ont pas changé.
- **Ancres publiques** (SDK-22) :

  | Ancre de `api/README.md` | Citée par |
  |---|---|
  | `#jetons-développeurs` | README npm 0.1.0, section « Le jeton » ([`sdk/README.md`](../../../sdk/README.md) l.55) |
  | `#motifs--monapp-mailamnesicdev` | idem |
  | `#attendre-un-mail--wait-et-since` | README npm 0.1.0, encadré sur `wait` (l.134) |
  | `#organisations-équipes-et-listes` | [`docs/propositions/organisations-equipes-membres.md`](../../../docs/propositions/organisations-equipes-membres.md) l.3 |

  Les trois premières sont des URL absolues `https://github.com/4uruanna/mailpit/blob/main/api/README.md#…`, figées dans le paquet 0.1.0 : elles visent toujours `api/README.md` sur `main`.
- **Requêtes utiles** (l.530-582, inventaire 04 §F) : onze blocs SQL MySQL sur les tables `mailpit_*` : derniers mails, mails d'une adresse (To, Cc ou Bcc), pièces d'un mail avec leur fichier, mails incomplets, valeur d'un en-tête, comptes du Dashboard, connexions bloquées (« pour lever un blocage : supprimez sa ligne »), organisations avec domaines et équipes, listes d'une équipe, jetons développeurs, derniers pings de santé. Elles ont été traduites pour PostgreSQL en [6.6](006-06-documentation-de-l-api-phoenix.md), plus le trafic par heure et la place prise par les pièces, et la CI compare leurs résultats à MySQL.
- **[`relay/README.md`](../../../relay/README.md)**, titre « Relais Mailpit → API » : bandeau V1 depuis [9.6](009-06-documentation-de-la-reception.md). Aucune ancre publique connue (à vérifier par une recherche des liens entrants sur GitHub).
- **Note du Dashboard** : [`api/templates/docs.php`](../../../api/templates/docs.php) l.77, « voir le fichier `api/README.md` du dépôt ». [5.10](005-10-documentation-integree.md) a repris la note et laissé le chemin à fixer ici.
- **[`docs/propositions/organisations-equipes-membres.md`](../../../docs/propositions/organisations-equipes-membres.md)** : bandeau « État : tranché et implémenté ». Le texte cite `mailpit_messages` et `bin/create-admin.php`.
- **README V2 en fin de jalon 9** :
  - `v2/api/README.md` ([6.6](006-06-documentation-de-l-api-phoenix.md), relu en 9.6) ;
  - `v2/relay/README.md` (9.6) ;
  - `v2/postfix/README.md` ([8.1](008-01-installation-et-socle-sans-envoi.md) et suivantes, sections de la transition retirées en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)) ;
  - `v2/server/README.md` ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md) à [2.7](002-07-supervision-et-coupures.md) : état des lieux, socle, box et résolution locale, PostgreSQL, sauvegardes et restauration, préproduction, supervision et coupures, inventaire des secrets) ;
  - `v2/contract/README.md` ([1.4](001-04-suite-de-contrat-executable.md) : lancement local avec MySQL en conteneur) ;
  - `v2/README.md` ([1.6](001-06-socle-elixir-et-ci.md) : prérequis, `mise install`, `mix ci`, conventions).
- Le dépôt n'a **pas de README racine** aujourd'hui.

## Travail à réaliser

1. **Liste des liens publics** : fichier `docs/liens-publics.txt` (nom proposé), une ligne par cible `chemin#ancre`, avec qui la cite. Elle contient les quatre ancres ci-dessus. On n'en retire jamais une ligne : un lien publié sur npm vit aussi longtemps que la version. Le job de documentation (point 11) et le contrôle du SDK ([10.3](010-03-sdk-et-utilisateurs.md)) la lisent.
2. **Marques de transition.** Un passage qui n'est vrai que tant que la V1 est dans le dépôt (chemins `v2/…`, adaptateur PHP, comparaison avec MySQL) est encadré par `<!-- v1:début -->` et `<!-- v1:fin -->`. [10.4](010-04-retrait-du-code-v1.md) retire ces blocs et vérifie qu'il n'en reste aucun. Le reste du texte est déjà dans sa forme finale.
3. **`v2/api/README.md` finalisé** :
   - titre « API amnesic » (l'ancre du titre de niveau 1 n'est citée nulle part) ;
   - **retirer l'état de transition** : relais PHP, Mailpit, fenêtre de retour vers OVH Perso, « jusqu'au jalon 9 », renvois vers les bandeaux de la V1 ;
   - **Présentation** : schéma final `Postfix → relais → API ◄─ Dashboard, SDK`, tout sur une machine. Le parcours d'installation renvoie au tutoriel `docs/installation.md` ([10.1](010-01-tutoriel-d-installation-v2.md)), et ce qui appartient à la machine au README de `server/` ; le README garde la référence (variables, commandes, journal) ;
   - **titres repris à l'identique** : « Jetons développeurs », « Motifs : `monapp-*@mail.amnesic.dev` », « Attendre un mail : `wait` et `since` », « Organisations, équipes et listes », avec le même niveau de titre qu'en V1. Le titre « Motifs » garde `mail.amnesic.dev` même si les exemples du corps utilisent d'autres valeurs : c'est lui qui fait l'ancre ;
   - **« Brancher un domaine »** : MX, puis ajout dans le Dashboard ; le domaine est accepté par Postfix dès la requête SMTP suivante ([D20](001-01-decisions-architecture.md), [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)), sans demande à l'exploitant ;
   - **Dépannage final** : les lignes propres à la transition partent (relais PHP, reprise, retour vers OVH Perso) ; les autres restent ;
   - **« Pour les habitués de la V1 »** passe en annexe, à la fin. C'est l'aide-mémoire de correspondance de [6.6](006-06-documentation-de-l-api-phoenix.md), plus une phrase : « le code de la V1 reste lisible à l'étiquette `v1-final` » ;
   - les liens relatifs sont peu nombreux et vérifiés. Ils perdent un `../` en 10.4.
4. **Requêtes d'exploitation** (section « Requêtes utiles », connexion en lecture seule de [6.6](006-06-documentation-de-l-api-phoenix.md)) :
   - **gardées** de 6.6 : les onze questions de la V1, le trafic par heure et la place des pièces. « Derniers pings de santé » devient « dernier ping de chaque relais », regroupé par `coalesce(label, source_ip)` comme la page Statut ([5.9](005-09-utilisateurs-et-page-statut.md)). Lever un blocage ou un bannissement reste une commande (`amnesic-api unban`, `unblock`, [3.7](003-07-commandes-de-release.md)), jamais un `DELETE` ;
   - **nouvelles** (six) :
     - mails selon le libellé du relais sur 24 h ;
     - mails incomplets depuis plus de 15 minutes, avec le nombre de pièces encore `pending` ;
     - pièces `too_large` sur 7 jours ;
     - jetons de liste jamais utilisés, ou pas depuis 90 jours ;
     - volume selon le domaine du destinataire ;
     - domaines que Postfix accepte en plus de la base statique : lecture de la vue `postfix_accepted_domains` ([4.10](004-10-vue-des-domaines-acceptes.md)) ;
   - les noms de colonnes viennent de [3.4](003-04-schema-postgresql.md) (à vérifier à l'écriture, contre les migrations). Exemple :

     ```sql
     -- Mails incomplets depuis plus de 15 minutes
     SELECT m.public_id, m.received_at, count(*) FILTER (WHERE p.status = 'pending') AS pieces_attendues
     FROM messages m JOIN parts p ON p.message_id = m.id
     WHERE m.completed_at IS NULL AND m.received_at < now() - interval '15 minutes'
     GROUP BY m.id ORDER BY m.received_at;
     -- Dernier ping de chaque relais
     SELECT DISTINCT ON (coalesce(label, source_ip)) coalesce(label, source_ip) AS relais,
            received_at, pending, failed, latency_ms
     FROM health_pings ORDER BY coalesce(label, source_ip), received_at DESC;
     ```

   - **résultats figés** : la dernière comparaison avec MySQL tourne sur la PR. Le résultat de chaque bloc sur la base `amnesic_contract` amorcée par `mix contract.seed` ([4.11](004-11-compatibilite-sdk-et-parite.md)) est enregistré dans un fichier de résultat attendu, à côté des tests de l'API. Après 10.4, le test compare à ces fichiers, sans MySQL. Les requêtes nouvelles n'ont pas d'équivalent V1 : leur résultat est relu à la main une fois, puis figé.
5. **`v2/relay/README.md` finalisé** :
   - ce qui ne valait que pendant la bascule de la réception part : Mailpit gardé en lecture seule comme source de rejeu, vidange de l'ancienne chaîne, deux relais sur la page Statut ([9.4](009-04-observation-et-vidange.md)) ;
   - l'en-tête de libellé est décrit tel qu'il est envoyé après le point 1 de [10.4](010-04-retrait-du-code-v1.md) : `Relay-Label` ;
   - « Pour les habitués de la V1 » passe en annexe, comme pour l'API ;
   - le texte de la suppression définitive (copie brute gardée au plus 7 jours après réception, [7.8](007-08-refus-archive-et-commandes.md)) reste aligné sur la formule figée en 9.6 : « Une copie brute reste au plus 7 jours sur le serveur de réception ».
6. **`v2/postfix/README.md` et `v2/contract/README.md`** :
   - Postfix : retirer ce que [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) aurait laissé de la transition :
     - port d'essai `2525` et sa redirection sur la box ;
     - retour arrière vers Mailpit et transport de vidange ([9.2](009-02-procedure-de-retour-arriere.md)) ;
     - crochet de certificat sous son ancien nom et TLS de Mailpit ([8.4](008-04-tls-et-certbot.md)) ;
     - relevés des capacités et des limites de Mailpit.

     Le reste est gardé : socle, domaines lus dans PostgreSQL, transport LMTP, TLS, limites, préproduction, supervision de la file, journal ;
   - contrat : une seule implémentation. Le lancement local contre Phoenix est décrit hors bloc de transition. L'adaptateur `php`, MySQL et les profils de comparaison vont dans des blocs de transition. Le registre `ecarts.md` n'est pas touché ici : il est finalisé en [10.5](010-05-bilan-et-suites.md).
7. **`v2/server/README.md` finalisé** :
   - l'état des lieux devient la description de la machine : matériel, disques, accès à Internet, versions de Debian, Podman et PostgreSQL ;
   - ce que [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) aurait laissé de la réception V1 part : déménagement de [2.2](002-02-reception-v1-sur-la-machine.md), Quadlets `mailpit*`, fragment de sauvegarde de la réception V1, chaîne V1 de préproduction ([2.6](002-06-preproduction-sur-la-machine.md)) ;
   - restent : socle, box et résolution locale, PostgreSQL (rôles, ICU, montée de version), sauvegardes et restauration complète, préproduction, supervision et coupures, calendrier d'exploitation courante ([2.7](002-07-supervision-et-coupures.md) point 10, sans la ligne `status.php` du relais PHP), source de la Partie 9 de [10.1](010-01-tutoriel-d-installation-v2.md) ; l'inventaire des secrets ne donne que des noms et des emplacements, jamais une valeur ;
   - le parcours d'installation renvoie aux Parties 1, 2, 4 et 9 du tutoriel ; le README garde les commandes et les scripts.
8. **Futur README racine**, écrit dans `v2/README.md`, remonté par `git mv` en 10.4 :
   - **présentation** en quelques lignes : recevoir les mails de test d'un domaine, les lire par API, par Dashboard ou par le SDK ; une seule machine ([D4](001-01-decisions-architecture.md)) ; rien ne sort du serveur ([D8](001-01-decisions-architecture.md)) ;
   - **composants** : `postfix/`, `relay/`, `api/`, `server/`, `contract/`, `sdk/`, `docs/`, avec un lien vers le README de chacun ;
   - **commencer** : le tutoriel pour installer, le README de l'API pour exploiter, le SDK sur npm pour tester ;
   - **développer** : contenu de [1.6](001-06-socle-elixir-et-ci.md), inchangé ;
   - **historique** : la V1 (Mailpit, PHP, MySQL) est à l'étiquette `v1-final`. La roadmap de la V2 est dans `roadmap/v2/roadmap.md`. C'est la seule mention de Mailpit dans ce README.
9. **`docs/propositions/`** : sous le titre, un bandeau « > ℹ️ **Document historique.** Les noms de tables (`mailpit_*`) et de commandes (`bin/*.php`) sont ceux de la V1 ; voir l'annexe « Pour les habitués de la V1 » du README de l'API. » Le lien existant vers `../../api/README.md#organisations-équipes-et-listes` ne change pas : le chemin reste juste après 10.4.
10. **Note du Dashboard** : [5.10](005-10-documentation-integree.md) a écrit « voir le README de l'API dans le dépôt », sans chemin. Le chemin retenu est `api/README.md`, faux pour la V2 jusqu'à 10.4 (il mène au README V1 et à son bandeau de renvoi), juste ensuite. Si le gabarit cite déjà ce chemin, ou aucun, rien ne change. Sinon, il est corrigé et livré avec la release 2.0.0 de 10.4.
    - Même contrôle pour le texte SIGNIN-NOADMIN de [5.4](005-04-connexion-inscription-et-mots-de-passe.md) ([EC-19](001-03-specification-du-contrat-v1.md)), qui renvoie au « README de l'API » pour `amnesic-api create-admin` : la section citée existe dans le README final.
11. **Contrôles en CI** (job de documentation de [6.6](006-06-documentation-de-l-api-phoenix.md), étendu en [9.6](009-06-documentation-de-la-reception.md)) :
    - chaque ligne de `docs/liens-publics.txt` existe dans `api/README.md` **et** dans `v2/api/README.md`, son successeur, jusqu'à 10.4 ; ensuite dans le seul `api/README.md` ;
    - blocs `sql` exécutés en lecture seule et comparés aux résultats figés, plus la comparaison avec MySQL jusqu'à 10.4 ;
    - liens et ancres de tous les README (dont `v2/server/README.md`) et de `docs/` ;
    - `grep -niw mailpit` sur les README V2 : seules répondent les annexes « habitués de la V1 », la ligne historique du README racine, les blocs de transition et les URL du dépôt GitHub (`github.com/4uruanna/mailpit`), dont le nom ne change pas ([10.5](010-05-bilan-et-suites.md)) ;
    - marques `v1:début` et `v1:fin` appariées.
12. **Lecture à froid** ([R12](001-07-strategie-de-bascule-et-communication.md)) : au moins 7 jours après l'écriture, sur un clone neuf, l'exploitant part du futur README racine. Il doit y trouver, sans autre source, comment installer, exploiter l'API, lever un bannissement, retrouver un mail, restaurer la machine et lancer les tests. Chaque manque est corrigé avant la fusion.

## Comportements à préserver

| Contrat documentaire V1 | V2 | Écart |
|---|---|---|
| Quatre ancres publiques de `api/README.md` | Mêmes titres, même niveau ; vérifiées en CI | — |
| Requêtes utiles : onze questions, mêmes résultats | Mêmes questions, résultats figés avant la disparition de MySQL ; pings regroupés par relais ; six requêtes nouvelles | — |
| Débannir et débloquer en SQL | Commandes `amnesic-api unban` et `unblock` | Exploitation (README), décidé en [6.6](006-06-documentation-de-l-api-phoenix.md) |
| Note du Dashboard « `api/README.md` du dépôt » | Même chemin, juste après 10.4 | — |
| Titre « API webhook Mailpit » | « API amnesic » | Voulu ([D18](001-01-decisions-architecture.md)) ; ancre non citée |
| Lien de `docs/propositions/` vers le README | Inchangé ; bandeau « historique » ajouté | — |

Aucun écart du contrat `/v1` : rien à ajouter au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Tests

- **Portés** : contrôles de liens, d'ancres, de requêtes SQL et de catalogue du journal de [6.6](006-06-documentation-de-l-api-phoenix.md) et [9.6](009-06-documentation-de-la-reception.md), tous verts sur la PR ; CI V1 verte. La PR ne touche pas au code PHP : [10.4](010-04-retrait-du-code-v1.md) pose `v1-final` sur `v2-jalon-9`.
- **Nouveaux** :
  - contrôle de `docs/liens-publics.txt` sur les deux README ;
  - un test qui fait échouer la CI si on retire une ligne de cette liste (nombre de lignes et contenu comparés à une empreinte, à vérifier) ;
  - comparaison aux résultats figés ;
  - appariement des marques de transition ;
  - recherche de valeurs sensibles dans `v2/server/README.md` (IP publique, adresse de destination des sauvegardes, identifiants) : aucune ;
  - lecture à froid du point 12, notée au journal de [1.7](001-07-strategie-de-bascule-et-communication.md).

## Critères d'acceptation

- [ ] `docs/liens-publics.txt` existe ; ses quatre ancres sont trouvées dans `api/README.md` et dans `v2/api/README.md`.
- [ ] Les README de `v2/api`, `v2/relay`, `v2/postfix`, `v2/contract` et `v2/server` ne décrivent plus de transition hors des blocs marqués ; « Brancher un domaine » décrit MX puis Dashboard.
- [ ] La section « Requêtes utiles » contient les onze questions de la V1, le trafic par heure, la place des pièces et les six nouvelles ; tous les blocs passent en CI contre leurs résultats figés.
- [ ] `v2/README.md` est prêt à servir de README racine, cite `server/`, et la lecture à froid est faite.
- [ ] `docs/propositions/organisations-equipes-membres.md` porte le bandeau « historique » ; son lien d'ancre est valide.
- [ ] Chemin de la note du Dashboard décidé et écrit ; la section citée par SIGNIN-NOADMIN existe.
- [ ] `grep -niw mailpit` sur les README V2 ne répond qu'aux lignes autorisées.

## Points d'attention

- **Ancres et accents.** GitHub garde les lettres accentuées dans les ancres et retire la ponctuation : le titre ``Motifs : `monapp-*@mail.amnesic.dev` `` donne `motifs--monapp-mailamnesicdev`. Le vérificateur doit calculer les ancres comme GitHub (même algorithme que [10.3](010-03-sdk-et-utilisateurs.md)). Une retouche « cosmétique » d'un de ces titres casse un lien publié.
- **Ne pas scinder `api/README.md`.** Il est long, mais les liens publics visent ce fichier précis. Toute découpe éventuelle garde les quatre titres dans `api/README.md`.
- **Entre 10.2 et 10.4**, `api/README.md` reste le README V1 avec son bandeau : le lecteur qui arrive par le lien npm lit encore un contrat juste. Il n'y a rien à changer dans ce fichier ici.
- **Requêtes nouvelles** : leur intérêt vient de l'exploitation réelle (journal [R11](001-07-strategie-de-bascule-et-communication.md) des jalons 6 et 9). Une requête que personne n'a jamais utilisée ne mérite pas d'être figée ; elle est retirée de la liste.
- **README de la machine** : il décrit une machine précise à la maison. Il ne doit pas devenir un second tutoriel, ni contenir de quoi l'attaquer (IP publique, réglages d'accès de la box, destination des sauvegardes) : ces valeurs restent chez l'exploitant, hors du dépôt.
- **Numéros de ligne** cités dans cette étape : ils datent de l'inventaire et sont à relire au moment de la PR.
