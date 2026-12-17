# Étape 9.2 — README et documentation de référence

> **Jalon** : [Jalon 9 — Documentation, retrait de la V1 et clôture](009-documentation-retrait-v1-et-cloture.md) · **Dépend de** : [9.1](009-01-tutoriel-d-installation-v2.md) (le tutoriel auquel les README renvoient), [6.6](006-06-documentation-de-l-api-phoenix.md) (README de l'API), [8.7](008-07-documentation-du-relais-et-textes.md) (README du relais) ; [1.4](001-04-suite-de-contrat-executable.md), [1.6](001-06-socle-elixir-et-ci.md), [2.1](002-01-installation-et-socle-sans-envoi.md) pour les autres README · **Taille** : M

## Objectif

Les README de référence décrivent la V2 dans son état final, sans état de transition ni consigne PHP, et sont prêts à remonter à la racine en [9.4](009-04-retrait-du-code-v1.md) sans casser un seul lien public :
- les README de l'API, du relais, de Postfix et du contrat sont finalisés ;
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
- **Requêtes utiles** (l.530-582, inventaire 04 §F) : onze blocs SQL MySQL sur les tables `mailpit_*` : derniers mails, mails d'une adresse (To, Cc ou Bcc), pièces d'un mail avec leur fichier, mails incomplets, valeur d'un en-tête, comptes du Dashboard, connexions bloquées (« pour lever un blocage : supprimez sa ligne »), organisations avec domaines et équipes, listes d'une équipe, jetons développeurs, derniers pings de santé. Elles ont été traduites pour PostgreSQL en [6.6](006-06-documentation-de-l-api-phoenix.md), plus le trafic par heure, et la CI compare leurs résultats à MySQL (job `contract-v1`).
- **[`relay/README.md`](../../../relay/README.md)**, titre « Relais Mailpit → API » : bandeau V1 depuis [8.7](008-07-documentation-du-relais-et-textes.md). Aucune ancre publique connue (à vérifier par une recherche des liens entrants sur GitHub).
- **Note du Dashboard** : [`api/templates/docs.php`](../../../api/templates/docs.php) l.77, « voir le fichier `api/README.md` du dépôt ». [5.10](005-10-documentation-integree.md) a repris la note et laissé le chemin à fixer ici.
- **[`docs/propositions/organisations-equipes-membres.md`](../../../docs/propositions/organisations-equipes-membres.md)** : bandeau « État : tranché et implémenté ». Le texte cite `mailpit_messages` et `bin/create-admin.php`.
- **README V2 en fin de jalon 8** :
  - `v2/api/README.md` ([6.6](006-06-documentation-de-l-api-phoenix.md), corrigé en 8.7) ;
  - `v2/relay/README.md` (8.7) ;
  - `v2/postfix/README.md` ([2.1](002-01-installation-et-socle-sans-envoi.md) et suivantes, sections Mailpit retirées en 8.7) ;
  - `v2/contract/README.md` ([1.4](001-04-suite-de-contrat-executable.md) : lancement local avec MySQL en conteneur) ;
  - `v2/README.md` ([1.6](001-06-socle-elixir-et-ci.md) : prérequis, `mise install`, `mix ci`, conventions).
- Le dépôt n'a **pas de README racine** aujourd'hui.

## Travail à réaliser

1. **Liste des liens publics** : fichier `docs/liens-publics.txt` (nom proposé), une ligne par cible `chemin#ancre`, avec qui la cite. Elle contient les quatre ancres ci-dessus. On n'en retire jamais une ligne : un lien publié sur npm vit aussi longtemps que la version. Le job de documentation (point 8) et le contrôle du SDK ([9.3](009-03-sdk-et-utilisateurs.md)) la lisent.
2. **Marques de transition.** Un passage qui n'est vrai que tant que la V1 est dans le dépôt (chemins `v2/…`, adaptateur PHP, comparaison avec MySQL) est encadré par `<!-- v1:début -->` et `<!-- v1:fin -->`. [9.4](009-04-retrait-du-code-v1.md) retire ces blocs et vérifie qu'il n'en reste aucun. Le reste du texte est déjà dans sa forme finale.
3. **`v2/api/README.md` finalisé** :
   - titre « API amnesic » (l'ancre du titre de niveau 1 n'est citée nulle part) ;
   - **retirer l'état de transition** : relais PHP, fenêtre de retour vers OVH, « jusqu'au jalon 8 », renvois vers les bandeaux de la V1 ;
   - **Présentation** : schéma final `Postfix → relais → API ◄─ Dashboard, SDK`. Le parcours d'installation renvoie au tutoriel `docs/installation.md` ([9.1](009-01-tutoriel-d-installation-v2.md)) ; le README garde la référence (variables, commandes, journal) ;
   - **titres repris à l'identique** : « Jetons développeurs », « Motifs : `monapp-*@mail.amnesic.dev` », « Attendre un mail : `wait` et `since` », « Organisations, équipes et listes », avec le même niveau de titre qu'en V1. Le titre « Motifs » garde `mail.amnesic.dev` même si les exemples du corps utilisent d'autres valeurs : c'est lui qui fait l'ancre ;
   - **« Brancher un domaine »** : MX, puis ajout dans le Dashboard ; accepté automatiquement en quelques minutes ([8.6](008-06-domaines-synchronises.md)) ;
   - **Dépannage final** : les lignes propres à la transition partent (relais PHP, reprise, retour vers OVH) ; les autres restent ;
   - **« Pour les habitués de la V1 »** passe en annexe, à la fin. C'est l'aide-mémoire de correspondance de [6.6](006-06-documentation-de-l-api-phoenix.md), plus une phrase : « le code de la V1 reste lisible à l'étiquette `v1-final` » ;
   - les liens relatifs sont peu nombreux et vérifiés. Ils perdent un `../` en 9.4.
4. **Requêtes d'exploitation** (section « Requêtes utiles », connexion en lecture seule de [6.6](006-06-documentation-de-l-api-phoenix.md)) :
   - **gardées** de 6.6 : les onze questions de la V1 et le trafic par heure. « Derniers pings de santé » devient « dernier ping de chaque relais », regroupé par `coalesce(label, source_ip)` comme la page Statut ([5.9](005-09-utilisateurs-et-page-statut.md)). Lever un blocage ou un bannissement reste une commande (`amnesic-api unban`, `unblock`, [3.7](003-07-commandes-de-release.md)), jamais un `DELETE` ;
   - **nouvelles** (cinq) :
     - mails par libellé de relais sur 24 h ;
     - mails incomplets depuis plus de 15 minutes, avec le nombre de pièces encore `pending` ;
     - pièces `too_large` sur 7 jours ;
     - jetons de liste jamais utilisés, ou pas depuis 90 jours ;
     - volume par domaine de destinataire ;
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

   - **résultats figés** : la dernière comparaison avec MySQL (`contract-v1`) tourne sur la PR. Le résultat de chaque bloc sur la base `amnesic_contract` amorcée par `mix contract.seed` ([4.11](004-11-compatibilite-sdk-et-parite.md)) est enregistré dans un fichier de résultat attendu, à côté des tests de l'API. Après 9.4, le test compare à ces fichiers, sans MySQL. Les requêtes nouvelles n'ont pas d'équivalent V1 : leur résultat est relu à la main une fois, puis figé.
5. **`v2/relay/README.md` finalisé** :
   - la section « Import depuis Mailpit » ([8.4](008-04-import-depuis-mailpit.md)) est retirée, ou réduite à une ligne historique si la commande reste jusqu'à 9.4 (bloc de transition) ;
   - « Pour les habitués de la V1 » passe en annexe, comme pour l'API ;
   - le texte de la suppression définitive (copie brute gardée 7 jours) reste aligné sur la décision de 8.7.
6. **`v2/postfix/README.md` et `v2/contract/README.md`** :
   - Postfix : retirer les procédures devenues caduques :
     - transport vers Mailpit et retour arrière de [2.11](002-11-procedure-de-retour-arriere.md) ;
     - bascule par domaine de [8.2](008-02-bascule-progressive-par-domaine.md) ;
     - relevés des capacités et des limites de Mailpit ;
     - ajout manuel d'un domaine d'organisation, remplacé par [8.6](008-06-domaines-synchronises.md).

     Le reste est gardé : socle, TLS, limites, préproduction, supervision de la file, journal ;
   - contrat : une seule implémentation. Le lancement local contre Phoenix est décrit hors bloc de transition. L'adaptateur `php`, MySQL et les profils de comparaison vont dans des blocs de transition. Le registre `ecarts.md` n'est pas touché ici : il est finalisé en [9.5](009-05-bilan-et-suites.md).
7. **Futur README racine**, écrit dans `v2/README.md`, remonté par `git mv` en 9.4 :
   - **présentation** en quelques lignes : recevoir les mails de test d'un domaine, les lire par API, par Dashboard ou par le SDK ; rien ne sort du serveur ([D8](001-01-decisions-architecture.md)) ;
   - **composants** : `postfix/`, `relay/`, `api/`, `contract/`, `sdk/`, `docs/`, avec un lien vers le README de chacun ;
   - **commencer** : le tutoriel pour installer, le README de l'API pour exploiter, le SDK sur npm pour tester ;
   - **développer** : contenu de [1.6](001-06-socle-elixir-et-ci.md), inchangé ;
   - **historique** : la V1 (Mailpit, PHP, MySQL) est à l'étiquette `v1-final`. La roadmap de la V2 est dans `roadmap/v2/roadmap.md`. C'est la seule mention de Mailpit dans ce README.
8. **`docs/propositions/`** : sous le titre, un bandeau « > ℹ️ **Document historique.** Les noms de tables (`mailpit_*`) et de commandes (`bin/*.php`) sont ceux de la V1 ; voir l'annexe « Pour les habitués de la V1 » du README de l'API. » Le lien existant vers `../../api/README.md#organisations-équipes-et-listes` ne change pas : le chemin reste juste après 9.4.
9. **Note du Dashboard** : [5.10](005-10-documentation-integree.md) a écrit « voir le README de l'API dans le dépôt », sans chemin. Le chemin retenu est `api/README.md`, faux pour la V2 jusqu'à 9.4 (il mène au README V1 et à son bandeau de renvoi), juste ensuite. Si le gabarit cite déjà ce chemin, ou aucun, rien ne change. Sinon, il est corrigé et livré avec la release 2.0.0 de 9.4.
   - Même contrôle pour le texte SIGNIN-NOADMIN de [5.4](005-04-connexion-inscription-et-mots-de-passe.md) (EC-19), qui renvoie au « README de l'API » pour `amnesic-api create-admin` : la section citée existe dans le README final.
10. **Contrôles en CI** (job de documentation de [6.6](006-06-documentation-de-l-api-phoenix.md), étendu en [8.7](008-07-documentation-du-relais-et-textes.md)) :
    - chaque ligne de `docs/liens-publics.txt` existe dans `api/README.md` **et** dans `v2/api/README.md`, son successeur, jusqu'à 9.4 ; ensuite dans le seul `api/README.md` ;
    - blocs `sql` exécutés en lecture seule et comparés aux résultats figés, plus la comparaison avec MySQL jusqu'à 9.4 ;
    - liens et ancres de tous les README et de `docs/` ;
    - `grep -niw mailpit` sur les README V2 : seules répondent les annexes « habitués de la V1 », la ligne historique du README racine, les blocs de transition et les URL du dépôt GitHub (`github.com/4uruanna/mailpit`), dont le nom ne change pas ([9.5](009-05-bilan-et-suites.md)) ;
    - marques `v1:début` et `v1:fin` appariées.
11. **Lecture à froid** : une personne qui ne connaît pas le dépôt part du futur README racine. Elle doit trouver comment installer, exploiter l'API, lever un bannissement, retrouver un mail et lancer les tests. Chaque manque est corrigé avant la fusion.

## Comportements à préserver

| Contrat documentaire V1 | V2 | Écart |
|---|---|---|
| Quatre ancres publiques de `api/README.md` | Mêmes titres, même niveau ; vérifiées en CI | — |
| Requêtes utiles : onze questions, mêmes résultats | Mêmes questions, résultats figés avant la disparition de MySQL ; pings regroupés par relais ; cinq requêtes nouvelles | — |
| Débannir et débloquer en SQL | Commandes `amnesic-api unban` et `unblock` | Exploitation (README), décidé en [6.6](006-06-documentation-de-l-api-phoenix.md) |
| Note du Dashboard « `api/README.md` du dépôt » | Même chemin, juste après 9.4 | — |
| Titre « API webhook Mailpit » | « API amnesic » | Voulu ([D18](001-01-decisions-architecture.md)) ; ancre non citée |
| Lien de `docs/propositions/` vers le README | Inchangé ; bandeau « historique » ajouté | — |

Aucun écart du contrat `/v1` : rien à ajouter au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Tests

- **Portés** : contrôles de liens, d'ancres, de requêtes SQL et de catalogue du journal de [6.6](006-06-documentation-de-l-api-phoenix.md) et [8.7](008-07-documentation-du-relais-et-textes.md), tous verts sur la PR ; CI V1 verte. La PR ne touche pas au code PHP : [9.4](009-04-retrait-du-code-v1.md) pose `v1-final` sur `v2-jalon-8`.
- **Nouveaux** :
  - contrôle de `docs/liens-publics.txt` sur les deux README ;
  - un test qui fait échouer la CI si on retire une ligne de cette liste (nombre de lignes et contenu comparés à une empreinte, à vérifier) ;
  - comparaison aux résultats figés ;
  - appariement des marques de transition ;
  - lecture à froid du point 11, notée au journal de [1.7](001-07-strategie-de-bascule-et-communication.md).

## Critères d'acceptation

- [ ] `docs/liens-publics.txt` existe ; ses quatre ancres sont trouvées dans `api/README.md` et dans `v2/api/README.md`.
- [ ] Les README de `v2/api`, `v2/relay`, `v2/postfix` et `v2/contract` ne décrivent plus de transition hors des blocs marqués ; « Brancher un domaine » décrit MX puis Dashboard.
- [ ] La section « Requêtes utiles » contient les onze questions de la V1, le trafic par heure et les cinq nouvelles ; tous les blocs passent en CI contre leurs résultats figés.
- [ ] `v2/README.md` est prêt à servir de README racine, et la lecture à froid est faite.
- [ ] `docs/propositions/organisations-equipes-membres.md` porte le bandeau « historique » ; son lien d'ancre est valide.
- [ ] Chemin de la note du Dashboard décidé et écrit ; la section citée par SIGNIN-NOADMIN existe.
- [ ] `grep -niw mailpit` sur les README V2 ne répond qu'aux lignes autorisées.

## Points d'attention

- **Ancres et accents.** GitHub garde les lettres accentuées dans les ancres et retire la ponctuation : le titre ``Motifs : `monapp-*@mail.amnesic.dev` `` donne `motifs--monapp-mailamnesicdev`. Le vérificateur doit calculer les ancres comme GitHub (même algorithme que [9.3](009-03-sdk-et-utilisateurs.md)). Une retouche « cosmétique » d'un de ces titres casse un lien publié.
- **Ne pas scinder `api/README.md`.** Il est long, mais les liens publics visent ce fichier précis. Toute découpe éventuelle garde les quatre titres dans `api/README.md`.
- **Entre 9.2 et 9.4**, `api/README.md` reste le README V1 avec son bandeau : le lecteur qui arrive par le lien npm lit encore un contrat juste. Il n'y a rien à changer dans ce fichier ici.
- **Requêtes nouvelles** : leur intérêt vient de l'exploitation réelle (journal R11 des jalons 6 et 8). Une requête que personne n'a jamais utilisée ne mérite pas d'être figée ; elle est retirée de la liste.
- **Numéros de ligne** cités dans cette étape : ils datent de l'inventaire et sont à relire au moment de la PR.
