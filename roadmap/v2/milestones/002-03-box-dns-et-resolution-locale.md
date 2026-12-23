# Étape 2.3 — Box, DNS et résolution locale

> **Jalon** : [Jalon 2 — Machine à la maison](002-machine-a-la-maison.md) · **Dépend de** : [2.1 — État des lieux et socle du serveur](002-01-etat-des-lieux-et-socle-du-serveur.md) · **Taille** : M

## Objectif

La machine est joignable depuis Internet comme [D4](001-01-decisions-architecture.md) le prévoit, et seulement ainsi : IP publique fixe vérifiée, port 25 entrant ouvert chez le fournisseur d'accès, redirections TCP 25 et 443 sur la box, aucun autre port. La zone DNS OVH contient `api-preprod.mondomaine.fr` pour [3.9](003-09-release-proxy-tls-et-preproduction.md). Comme la box ne fait pas de hairpin NAT, les services de la machine joignent ses noms publics par une résolution locale écrite ici et appliquée par chaque étape qui en a besoin. La conduite après un reset de box ou un changement d'IP publique est écrite.

## Existant V1

- **Serveur à la maison** ([Partie 1](../../../docs/mailpit/01-podman.md#serveur-à-la-maison-derrière-une-box)) : vérifier que l'opérateur ne bloque pas le port 25 entrant ; bail DHCP statique pour l'adresse `192.168.x.x` de la machine (`ip -4 addr show`, pas `10.88.x.x`) ; redirection TCP 25 → 25 ; ne pas ouvrir le 8025 ; `IP_DU_SERVEUR` est l'IP publique de la box (`curl -4 -s https://ifconfig.me`). Note : depuis le réseau local, une connexion vers sa propre IP publique échoue souvent (pas de *hairpin NAT*) ; tester depuis l'extérieur ou par un vrai mail.
- **Zone DNS OVH** ([Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md)) : A `mail` vers `IP_DU_SERVEUR`, MX de `test` vers `mail.mondomaine.fr.` (priorité 10), MX joker `*.test` possible, aucun AAAA ; piège du CNAME `mail` vers `ssl0.ovh.net.` à supprimer ; vérification par `dig +short`. Domaines des organisations : [Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md#plusieurs-domaines--organisations).
- **Certificats** ([Partie 4](../../../docs/mailpit/04-tls.md)) : DNS-01 par l'API OVH ; ni le port 80 ni le 443 ne sont nécessaires.
- **Changements** ([Partie 5](../../../docs/mailpit/05-maintenance.md#serveur-à-la-maison)) : après un reset ou un changement de box, recréer la redirection et le bail ; si l'IP publique change, mettre à jour le A et vérifier par `dig +short A mail.mondomaine.fr @1.1.1.1`.
- **API PHP** : `api.mondomaine.fr` mène à OVH Perso ; son `webhook.allowed_ips` contient l'IPv4 du serveur de Mailpit ([api/README.md](../../../api/README.md)).

## Travail à réaliser

Tout est écrit dans la section « Box et DNS » du README de `v2/server`. Dans cette étape, `IP_LOCALE` désigne l'adresse `192.168.x.x` du bail fixe de la machine.

1. **Accès à Internet** : les trois contrôles bloquants faits en [1.1](001-01-decisions-architecture.md) (point 2) sont rejoués ici. Si l'un échoue, D4 est revue avec l'utilisateur avant la suite :
   - IP publique fixe : option du contrat notée ; `curl -4 -s https://ifconfig.me` donne la même valeur après un redémarrage de la box ;
   - pas de double NAT ni de NAT partagé chez le fournisseur : l'adresse WAN affichée par la box est `IP_DU_SERVEUR` ;
   - port 25 entrant ouvert chez le fournisseur d'accès (à vérifier dans l'espace client) : prouvé par le test extérieur du point 6.
2. **Box** :
   - bail DHCP fixe pour la machine, comme en V1 ;
   - redirections : TCP 25 → `IP_LOCALE:25` (existante en V1) ; TCP 443 → `IP_LOCALE:443` (ajoutée ici, servie par nginx à partir de [3.9](003-09-release-proxy-tls-et-preproduction.md), qui ouvre aussi `ufw allow 443/tcp`) ;
   - `2525` : jamais redirigé ici. Ouvert seulement pour les recettes de [8.6](008-06-chaine-de-preproduction.md) et [9.1](009-01-recette-de-bout-en-bout.md), refermé en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) au plus tard ;
   - aucun 80, 22, 8025, 8026, 4000, 4100 ou 5432 ; DMZ désactivée ; UPnP désactivé si la box le permet, pour qu'aucun service ne s'ouvre seul un port ;
   - options « SMTP », « protection » ou ALG de la box désactivées : certaines masquent STARTTLS ou réécrivent la session SMTP (à vérifier selon le modèle) ;
   - IPv6 entrant fermé sur la box pour la machine : la V2.0 est en IPv4 seulement, sans AAAA.
3. **Zone DNS OVH** (l'état cible est tenu dans un tableau du README, une ligne par nom) :
   - `mail` : A vers `IP_DU_SERVEUR`, inchangé, sauf déménagement de [2.2](002-02-reception-v1-sur-la-machine.md) ; MX de `test` et des domaines d'organisations inchangés ;
   - `api-preprod` : A vers `IP_DU_SERVEUR`, créé ici, TTL par défaut. Il ne sert qu'à partir de [3.9](003-09-release-proxy-tls-et-preproduction.md) ; d'ici là, une connexion sur 443 est refusée ;
   - `api` : vers OVH Perso, inchangé ici. Il passe sur `IP_DU_SERVEUR` en [6.5](006-05-bascule-de-production.md), TTL abaissé à 300 s dès J-2 ;
   - aucun AAAA pour `mail` ni `api-preprod` ; aucun enregistrement autre que MX sous `test` (un A ou un TXT sous `*.test` priverait ce nom du MX joker, [Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md#plusieurs-domaines--organisations)).
4. **Résolution locale** (pas de hairpin NAT) :
   - **règle** : sur la machine, un nom public servi par la machine se résout vers `IP_LOCALE`, jamais vers `IP_DU_SERVEUR` (la box ne renvoie pas la connexion) ni vers `127.0.0.1` (dans un conteneur, c'est le conteneur lui-même) ;
   - **hôte** : une ligne `IP_LOCALE <nom>` dans `/etc/hosts`. Podman peut recopier ce fichier dans les conteneurs (`base_hosts_file`, à vérifier) : la règle vaut alors pour eux aussi ;
   - **conteneurs** : `AddHost=<nom>:host-gateway` dans le Quadlet de chaque client (version de Podman à vérifier ; repli : `AddHost=<nom>:IP_LOCALE`) ;
   - **qui ajoute quoi** : `api-preprod.mondomaine.fr` dans `/etc/hosts` et dans le Quadlet du relais PHP de préproduction en [3.9](003-09-release-proxy-tls-et-preproduction.md) ; dans ceux des relais Elixir en [7.11](007-11-installation-et-mise-en-service.md) ; `api.mondomaine.fr` seulement en [6.5](006-05-bascule-de-production.md) (préparé en [6.1](006-01-preparation-de-la-v1.md)) : avant, ce nom doit encore mener à OVH Perso, y compris depuis le relais PHP de production ;
   - les certificats restent valides : le nom demandé ne change pas, seule l'adresse jointe change ;
   - essai ici, avant tout service réel, avec un nom d'essai `essai-local.mondomaine.fr` ajouté à `/etc/hosts` :
     - sur l'hôte, `getent hosts essai-local.mondomaine.fr` rend `IP_LOCALE` ;
     - `podman run --rm --add-host essai-local.mondomaine.fr:host-gateway localhost/mailpit-relay:latest php -r 'echo gethostbyname("essai-local.mondomaine.fr"), PHP_EOL;'` rend une adresse de l'hôte, notée au README ;
     - la même commande sans `--add-host` montre si Podman recopie le `/etc/hosts` de l'hôte ;
     - ligne retirée ensuite. La connexion réelle d'un conteneur à nginx est essayée en [3.9](003-09-release-proxy-tls-et-preproduction.md).
5. **IPv4 seulement** : `curl -4` dans tous les contrôles ; aucun AAAA publié. Un client IPv6 seul ne joint pas la machine, comme en V1.
6. **Tests depuis l'extérieur** (téléphone en partage de connexion sur le réseau mobile, Wi-Fi de la maison coupé) :
   - port 25 : un vrai mail depuis une messagerie publique arrive dans Mailpit ([Partie 3](../../../docs/mailpit/03-test.md)). Un `telnet` direct sur le 25 depuis le réseau mobile est souvent bloqué par l'opérateur mobile (à vérifier) : un test SMTP en ligne peut le remplacer ;
   - port 443 : redirection prouvée avec un écouteur temporaire (`sudo ufw allow 443/tcp`, `sudo python3 -m http.server 443`), `curl -sI http://IP_DU_SERVEUR:443/` depuis le réseau mobile, puis écouteur arrêté et règle ufw retirée jusqu'à [3.9](003-09-release-proxy-tls-et-preproduction.md) ;
   - balayage : `nmap -Pn -p 1-10000 IP_DU_SERVEUR` depuis l'extérieur ne montre que le 25 ouvert (et le 443 pendant l'essai) ; le 80 en particulier est fermé (EC-31) ;
   - DNS : `dig +short A api-preprod.mondomaine.fr @1.1.1.1` rend `IP_DU_SERVEUR` ; `dig +short AAAA` ne rend rien.
7. **Changement d'IP publique** (procédure du README, reprise et étendue de la [Partie 5](../../../docs/mailpit/05-maintenance.md#serveur-à-la-maison)) :
   - mettre à jour les A de `mail`, `api-preprod`, et `api` après [6.5](006-05-bascule-de-production.md) ;
   - tant que l'API PHP sert ([6.7](006-07-retrait-d-ovh.md)), remplacer l'IP dans `webhook.allowed_ips`, sinon le relais PHP reçoit `403` ;
   - vérifier par `dig … @1.1.1.1`, puis par la sonde extérieure de [2.7](002-07-supervision-et-coupures.md) ;
   - prévenir les utilisateurs par le canal de [1.7](001-07-strategie-de-bascule-et-communication.md) : pendant le TTL, les clients du SDK et les expéditeurs visent l'ancienne adresse.
8. **Reset ou changement de box** : recréer le bail fixe avec la même `IP_LOCALE` (sinon `/etc/hosts` et les `AddHost=` de repli mentent), les redirections 25 et 443 (et 2525 si une recette est en cours), puis désactiver de nouveau ALG, UPnP et IPv6 entrant. Les réglages de la box sont notés au README, captures comprises, sans mot de passe.

## Comportements à préserver

| V1 | Après 2.3 |
|---|---|
| Port 25 public, redirigé par la box | Inchangé |
| Interface de Mailpit jamais exposée | Aucun port d'administration redirigé |
| `mail.mondomaine.fr` et MX inchangés | Inchangés |
| `api.mondomaine.fr` sur OVH Perso | Inchangé jusqu'à [6.5](006-05-bascule-de-production.md) |
| IPv4 seulement côté réception | IPv4 seulement pour toute la machine |
| `http://api.mondomaine.fr` : `301` ou `403` (OVH Perso) | Inchangé jusqu'à [6.5](006-05-bascule-de-production.md) ; ensuite, aucune réponse depuis Internet (EC-31) |

Un seul écart du registre de [1.3](001-03-specification-du-contrat-v1.md) touche cette étape, EC-31 : le port 80 n'est jamais redirigé par la box ([D4](001-01-decisions-architecture.md)), donc une URL `http://` venue d'Internet n'aboutit plus après [6.5](006-05-bascule-de-production.md) (visible au jalon 6). Le balayage du point 6 le vérifie ; les `301` et `403` restent servis par Phoenix, vérifiés depuis la machine en [3.9](003-09-release-proxy-tls-et-preproduction.md).

## Tests

- Depuis l'extérieur : les quatre contrôles du point 6, notés au README avec le réseau utilisé.
- Depuis la machine : `curl -4 -s https://ifconfig.me` rend `IP_DU_SERVEUR` ; `ip -4 addr show` montre `IP_LOCALE` ; l'essai de résolution locale du point 4 passe depuis l'hôte et depuis un conteneur.
- Redémarrage de la box : bail, redirections et IP publique inchangés ; un mail réel arrive ensuite.

## Critères d'acceptation

- [ ] IP publique fixe, absence de double NAT et port 25 entrant vérifiés de nouveau et notés, avec le même résultat qu'en [1.1](001-01-decisions-architecture.md).
- [ ] Box : bail fixe, redirections 25 et 443 seulement, ALG, UPnP et IPv6 entrant désactivés ; réglages notés au README.
- [ ] `api-preprod.mondomaine.fr` rend `IP_DU_SERVEUR` depuis `1.1.1.1`, sans AAAA.
- [ ] Règle de résolution locale écrite, avec la table « qui ajoute quoi », et essayée depuis l'hôte et un conteneur.
- [ ] Balayage extérieur : seul le 25 est ouvert hors essai.
- [ ] Procédures « changement d'IP publique » et « reset de box » écrites.

## Points d'attention

- Le blocage du port 25 entrant, une IP non fixe ou un NAT partagé arrêtent tout le jalon : contrôlés dès [1.1](001-01-decisions-architecture.md), et de nouveau ici avant [2.2](002-02-reception-v1-sur-la-machine.md).
- `host-gateway` vise une adresse de l'hôte choisie par Podman (à vérifier) ; nginx écoute sur toutes les adresses, donc toute adresse de l'hôte convient. L'adresse vue par l'API reste celle du conteneur ([3.9](003-09-release-proxy-tls-et-preproduction.md), [7.11](007-11-installation-et-mise-en-service.md)).
- Un portable de l'exploitant à la maison ne joint pas non plus `api-preprod.mondomaine.fr` par l'IP publique : il passe par une ligne `/etc/hosts` provisoire, ou par le réseau mobile.
- Port 80 : jamais redirigé ([D4](001-01-decisions-architecture.md)) ; une URL `http://api.mondomaine.fr` n'aboutit plus après [6.5](006-05-bascule-de-production.md) (EC-31, annoncé au jalon 6 par [1.7](001-07-strategie-de-bascule-et-communication.md)). Le SDK et les relais utilisent déjà `https://`.
- Pendant une coupure de la box, ni les expéditeurs ni les clients du SDK ne joignent la machine ([2.7](002-07-supervision-et-coupures.md)).
