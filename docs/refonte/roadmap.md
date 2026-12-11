# Amnesic Mail — Feuille de route de la refonte

> Accompagne [specs.md](specs.md), qui décrit la cible. Ce document donne l'ordre des travaux et,
> pour chaque phase, ce qui permet de dire qu'elle est finie.

## Règles de conduite

- **L'installation actuelle reste en service, inchangée, jusqu'à la bascule de la phase 5.** La
  refonte se construit à côté, dans le nouveau projet.
- **Une phase est finie quand chacun de ses critères est démontré** : par un test automatique
  pour le logiciel, par un essai consigné pour l'exploitation. « Ça devrait marcher » ne compte
  pas.
- **Les points non vérifiés des spécifications** (section 13) sont confirmés par un test dans la
  phase qui les introduit. Si l'un d'eux se révèle faux, corriger les spécifications avant de
  continuer.
- **Les questions ouvertes** (spécifications, section 12) sont posées au porteur au début de la
  phase qui en dépend. Elles sont rappelées dans chaque phase.
- Chaque fusion laisse les tests au vert et la pile de développement en état de marche.
- La documentation (démarrage, exploitation) avance avec le code, pas à la fin.

## Vue d'ensemble

| Phase | Résultat | Poids estimé | Dépend de |
|---|---|---|---|
| 0 — Socle | L'API actuelle en conteneur, configurée par l'environnement, migrations et CI automatisées | Moyen | — |
| 1 — Réception | Postfix et Rspamd remplacent Mailpit et le relais | Moyen | 0 |
| 2 — Comptes, domaines, jetons | Un client apporte son domaine et reçoit des mails dessus | Gros | 1 |
| 3 — Envoi | Envoi par l'API, signé DKIM, avec statut par destinataire | Gros | 2 |
| 4 — Anti-abus | Quotas, suspension automatique, revue, audit | Moyen | 3 |
| 5 — Mise en production | Le nouveau service remplace l'ancien | Gros (exploitation) | 3 ; 4 conseillée |
| 6 — Webhooks et finitions | Webhooks, plaintes, rotation DKIM, domaine de retour personnalisé | Moyen | 5 |
| 7 — Ouverture publique | Inscriptions ouvertes | Petit en code, long en validation | 4, 5, 6 |

Les poids sont des estimations relatives, pas des durées.

**Souplesse sur l'ordre.** Tant que les inscriptions sont validées à la main, la phase 5 peut
passer avant la phase 4 : c'est l'exploitant qui choisit qui envoie. L'intérêt est de commencer
tôt la montée en charge de l'adresse IP, qui prend des semaines quel que soit l'état du code.

---

## Phase 0 — Socle

**But.** L'API actuelle tourne en conteneur et se déploie sans geste manuel, à comportement
identique.

**Travaux**

- Créer le nouveau dépôt à partir de l'historique de l'actuel.
- Image de l'API (FrankenPHP) et fichier Compose de développement : API, MySQL, Valkey, Mailpit
  et, provisoirement, le relais actuel, pour garder une chaîne complète qui fonctionne.
- Configuration par variables d'environnement ; `config.php` disparaît.
- Commande de migration et table `schema_migrations` ; migration qui retire le préfixe
  `mailpit_` des tables.
- `GET /healthz`, `GET /readyz`, journaux JSON sur la sortie standard, identifiant de requête.
- CI : tests existants, construction et publication des images, premier test de bout en bout.
- README à la racine : démarrer le projet en une commande.

**Finie quand**

- Sur une machine vierge, une seule commande donne une pile qui fonctionne.
- Les tests PHP et ceux du SDK passent en CI.
- Un test de bout en bout passe en CI : un mail remis par SMTP est obtenu par `waitForMessage`
  du SDK 0.1.
- Une copie du schéma actuel, avec des données, migre vers le nouveau sans perte (test
  automatique).
- L'image ne contient aucun secret et démarre avec ses seules variables d'environnement ; une
  variable manquante ou invalide arrête le démarrage avec un message clair.

**À demander au porteur.** Question 2, pour le nom du dépôt.

## Phase 1 — Réception par Postfix et Rspamd

**But.** Postfix et Rspamd reçoivent le courrier à la place de Mailpit et du relais, sans
changement visible pour les clients de l'API.

**Travaux**

- Images Postfix et Rspamd, avec Valkey et un résolveur DNS local ; configuration générée à
  partir de variables.
- Routes internes : `/internal/inbound`, `/internal/domains`, `/internal/health`.
- Transport de Postfix vers l'API ; cache local de la liste des domaines.
- Analyse MIME par bibliothèque ; enregistrement du message brut, de l'enveloppe, des résultats
  d'authentification et du score.
- Jeux d'essai MIME (spécifications, section 11).
- Un seul domaine accepté à ce stade : celui du bac à sable actuel.
- Processus de fond minimal pour la rétention, que le relais déclenchait jusque-là.
- Suppression de `relay/` et de ses routes. Mailpit ne reste que comme puits de développement.

**Finie quand**

- Un mail remis à Postfix se lit par `GET /v1/messages` avec les mêmes champs qu'aujourd'hui
  (test de bout en bout, avec le SDK 0.1).
- API arrêtée pendant la réception, puis relancée : le mail est enregistré, une seule fois.
- Réponse de l'API perdue après l'enregistrement (panne simulée) : pas de doublon.
- Rspamd arrêté : Postfix répond par un refus temporaire, aucun mail ne passe sans contrôle.
- La chaîne de test GTUBE est refusée pendant la session SMTP.
- Un mail pour un domaine inconnu est refusé dès l'annonce du destinataire ; une tentative de
  relais vers l'extérieur est refusée.
- Un mail malformé est accepté, conservé brut et marqué en erreur.
- L'adresse IP enregistrée est celle du client SMTP, pas celle d'une passerelle de conteneur.
- Conteneur Postfix recréé avec des mails en file : aucun n'est perdu.

## Phase 2 — Comptes, domaines et jetons en libre-service

**But.** Un client apporte son domaine, prouve qu'il le contrôle, et reçoit des mails dessus avec
ses propres jetons.

**Travaux**

- Domaines : déclaration, preuve par enregistrement TXT, états, revérification quotidienne.
- Résolveur DNS remplaçable dans le code, et serveur DNS de test dans la pile de CI.
- Jetons rattachés à un compte, permissions, création par le membre ; migration des jetons
  existants.
- Rattachement de chaque mail reçu à un domaine ; cloisonnement de toutes les lectures.
- Routes `/v1/domains` ; téléchargement du message brut et des pièces jointes par l'API.
- Pages Domaines et Jetons du Dashboard.
- Adresse de contact vérifiée, état « suspendu », rétention par domaine.
- `/internal/domains` alimenté par la base.

**Finie quand**

- Le parcours complet passe en test : déclaration d'un domaine, publication de la preuve,
  vérification, MX constaté, mail reçu puis lu avec un jeton du compte.
- Un jeton ne peut ni lire, ni lister, ni supprimer les mails d'un autre compte : un test de
  cloisonnement existe pour chaque route.
- Deux comptes déclarent le même domaine : seul celui qui publie la preuve l'obtient.
- Preuve retirée : le domaine est suspendu après le délai prévu, et Postfix cesse d'accepter son
  courrier.
- Les suffixes publics et les domaines de la plateforme sont refusés.
- Les comptes et jetons existants fonctionnent après migration.

**À demander au porteur.** Questions 3 (bac à sable sans domaine) et 7 (rétention).

## Phase 3 — Envoi

**But.** Envoyer par l'API, au nom du domaine du client, avec un statut fiable pour chaque
destinataire.

**Travaux**

- Clés DKIM par domaine : génération, chiffrement au repos, affichage de l'enregistrement à
  publier, contrôle dans le DNS.
- `POST /v1/emails` : validation, idempotence, composition, signature, dépôt par SMTP interne
  avec adresse de retour unique et demande de notifications de remise.
- Écoute interne de Postfix et relais de sortie configurable. En développement et en CI, tout
  sort vers Mailpit.
- Traitement des retours : rapports de remise, statuts, événements, liste de suppression.
- Routes `/v1/emails` et `/v1/suppressions` ; pages Envois et Suppressions.
- Contrôle des mails sortants par Rspamd.
- SDK : envoi, lecture du statut, attente d'un statut final.
- Garde-fous minimaux dès cette phase : plafond quotidien par domaine, nombre de destinataires,
  taille. Le reste de l'anti-abus vient en phase 4.

**Finie quand**

- Un mail envoyé par l'API arrive dans Mailpit, et sa signature DKIM est validée par un
  vérificateur indépendant de la bibliothèque qui a signé.
- La signature reste valide après le passage par Postfix, y compris avec des caractères
  accentués, un corps HTML et une pièce jointe.
- Même clé d'idempotence envoyée deux fois : un seul mail. Même clé avec un corps différent :
  `409`.
- Postfix arrêté : `503` ; un nouvel essai avec la même clé aboutit à un seul envoi.
- Destinataire refusé par le serveur de test : statut `bounced`, événement enregistré, adresse
  ajoutée aux suppressions. L'envoi suivant vers cette adresse est `suppressed`.
- Refus temporaire puis acceptation : `delayed`, puis `delivered`.
- Envoi au nom d'un domaine non possédé, non vérifié ou suspendu : `403`.
- Un rapport de remise non reconnu apparaît dans le Dashboard de l'administrateur.
- Les en-têtes réservés et les tentatives d'injection d'en-têtes sont rejetés.

## Phase 4 — Anti-abus et quotas

**But.** Qu'un compte malveillant ou compromis ne puisse pas dégrader la réputation commune.

**Travaux**

- Quotas par domaine avec montée progressive, plafond global de la plateforme.
- Limitation de débit par jeton et par IP.
- Agrégats quotidiens de consommation ; page Consommation.
- Suspension automatique sur taux de refus ou de plaintes ; notification du titulaire.
- File de revue pour les mails retenus ; interrupteur par compte et par domaine.
- Journal d'audit ; double authentification des administrateurs.

**Finie quand**

- Quota dépassé : `429` avec `Retry-After`, et la consommation est visible dans le Dashboard.
- Taux de refus simulé au-dessus du seuil : l'envoi du domaine est suspendu automatiquement, le
  titulaire et l'administrateur sont prévenus.
- Interrupteur actionné : plus aucun envoi du compte n'est accepté dans la minute. Le retrait des
  mails déjà en file est une procédure d'exploitation écrite et essayée.
- Un mail sortant au score élevé est retenu et apparaît dans la file de revue.
- Chaque action sensible (suspension, création de jeton, changement de rôle, suppression de
  domaine) laisse une ligne dans le journal d'audit.
- Un administrateur ne peut pas se connecter sans second facteur.

**À demander au porteur.** Question 5 (valeurs des quotas et des seuils).

## Phase 5 — Mise en production

**But.** Le nouveau service remplace l'ancien, sur son infrastructure définitive.

**Travaux**

- Choix et installation de la machine d'envoi, tunnel privé, pare-feu.
- DNS de la plateforme, reverse DNS, certificats.
- Unités systemd (Quadlet), secrets, déploiement automatisé depuis la CI.
- Sauvegardes chiffrées hors du domicile, et test de restauration.
- Surveillance, alertes, sonde externe.
- Procédures d'incident (spécifications, section 10).
- Reprise des données, bascule du MX, arrêt de l'ancienne installation.
- Montée en charge progressive de l'IP ; inscription aux outils de suivi des grands fournisseurs
  (Google Postmaster Tools, Microsoft SNDS) ; contrôle régulier des listes noires.

**Finie quand**

- Un mail envoyé vers Gmail et un autre vers Outlook arrivent en boîte de réception, avec SPF,
  DKIM et DMARC en `pass` dans leurs en-têtes.
- Le reverse DNS, le nom annoncé par Postfix et le MX concordent ; un test de relais ouvert mené
  depuis l'extérieur est négatif.
- Les routes `/internal/*` et l'interface de Rspamd ne répondent pas depuis Internet.
- Une restauration complète a été faite sur une machine vierge, et sa durée est consignée.
- Chaque alerte a été déclenchée volontairement une fois, et reçue.
- Serveur de la maison coupé volontairement : le courrier entrant attend sur la machine d'envoi
  et arrive au retour ; la sonde externe a signalé la coupure. (Topologie A.)
- Un déploiement et un retour arrière ont été faits par la procédure automatisée.
- Les comptes et jetons repris fonctionnent ; l'ancienne installation est arrêtée.

**À demander au porteur.** Questions 1 (machine d'envoi : à trancher avant tout achat), 2 (noms)
et 6 (données à reprendre).

## Phase 6 — Webhooks, plaintes et finitions de délivrabilité

**But.** Prévenir les clients en temps réel, et compléter ce que les grands destinataires
attendent d'un expéditeur sérieux.

**Travaux**

- Webhooks : signature, nouveaux essais, journal, protection contre les appels vers le réseau
  interne ; fonction de vérification dans le SDK ; page Webhooks.
- Boucles de rétroaction : rapports ARF, statut `complained`, ajout aux suppressions.
- Domaine de retour personnalisé par CNAME (alignement SPF).
- Rotation des clés DKIM.
- MTA-STS et rapports TLS pour la plateforme.

**Finie quand**

- Un webhook reçoit `message.received` et les événements d'envoi, signés ; la vérification du
  SDK les accepte, et refuse un corps modifié ou rejoué.
- Point d'appel en panne : essais espacés, puis désactivation, visibles dans le journal.
- Une URL qui pointe vers une adresse privée, ou qui y redirige, est refusée.
- Un rapport ARF de test passe le destinataire en `complained` et l'ajoute aux suppressions.
- Une clé DKIM est remplacée sans qu'aucun mail émis pendant la transition soit invalide.
- Avec un domaine de retour personnalisé, SPF est aligné dans les en-têtes d'un mail reçu.

## Phase 7 — Ouverture publique

**But.** Ouvrir les inscriptions à tous.

**Travaux**

- Conditions d'utilisation, politique d'usage acceptable, mentions légales, documents RGPD.
- Documentation publique : démarrage, référence de l'API, guide DNS par étapes.
- Page d'état du service.
- Revue de sécurité et essai de charge.
- Fin de la validation manuelle des inscriptions ; canal de support et de signalement d'abus.

**Finie quand**

- Une personne extérieure crée un compte, vérifie un domaine, envoie et reçoit un mail en suivant
  uniquement la documentation publique.
- La revue de sécurité est faite et ses constats critiques sont corrigés.
- L'essai de charge a donné des limites mesurées ; les quotas sont ajustés en conséquence.
- Les textes légaux sont validés et publiés ; `abuse@` et `postmaster@` sont lus.
- Un exercice d'abus (compte de test qui envoie du spam) est arrêté par les garde-fous sans
  intervention humaine.

**À demander au porteur.** Questions 4 (fin de la validation manuelle) et 8 (cadre légal).

---

## Après la feuille de route

Non planifié, et rendu possible par l'architecture : envoi par SMTP authentifié (port 587),
équipes et organisations, plusieurs adresses IP d'envoi, antivirus, règles de routage du courrier
entrant, modèles de mails, redondance sur plusieurs serveurs.
