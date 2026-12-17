# Inventaire de la V1

[← Sommaire de la V2](../roadmap.md)

Ces six documents décrivent le comportement de la V1 tel que le code et la documentation du dépôt le montrent. Ils ont été écrits pour préparer la roadmap, sans modifier la V1. Les étapes de la roadmap y renvoient sous deux formes : « inventaire 04 » désigne un fichier, et un identifiant comme `MSG-14`, `DAT-CNX-01`, `R-HB-03` ou `DOM-04` désigne une ligne d'un tableau. Pour retrouver un identifiant :

```bash
grep -rn 'DAT-CNX-01' roadmap/v2/inventaire
```

| Inventaire | Périmètre | Sert surtout aux jalons |
|---|---|---|
| [01 — API : réception et socle](01-api-ingestion.md) | Routes du relais (`POST /v1/messages`, pièces, ping), validation, idempotence, HTTPS, filtre IP, erreurs, configuration de l'API | [3](../milestones/003-api-phoenix-socle-et-donnees.md), [4](../milestones/004-api-phoenix-routes.md) |
| [02 — API : routes développeurs et SDK](02-api-developer-sdk.md) | Jetons `mpt_`, portée, limite de requêtes, `wait` et `since`, SDK `amnesic-mail-sdk` | [4](../milestones/004-api-phoenix-routes.md), [10](../milestones/010-documentation-retrait-v1-et-cloture.md) |
| [03 — Dashboard](03-dashboard.md) | Pages `/v1/app`, sessions, droits, formulaires, textes, en-têtes de sécurité | [5](../milestones/005-dashboard-phoenix.md), [11](../milestones/011-revue-de-l-interface-et-du-parcours-utilisateur.md) |
| [04 — Données](04-data.md) | Schéma MySQL, fichiers des pièces, rétention, nettoyage, horloges | [2](../milestones/002-machine-a-la-maison.md), [3](../milestones/003-api-phoenix-socle-et-donnees.md), [6](../milestones/006-bascule-de-l-api.md) |
| [05 — Relais PHP](05-relay.md) | Lecture de Mailpit, analyse MIME, envoi à l'API, réessais, troncature, ping de santé, commandes | [7](../milestones/007-relais-elixir.md), [9](../milestones/009-bascule-de-la-reception.md) |
| [06 — Mailpit et exploitation](06-mailpit-ops.md) | Réception SMTP, domaines acceptés, Podman, systemd, TLS, DNS, pare-feu, recette, CI | [2](../milestones/002-machine-a-la-maison.md), [8](../milestones/008-postfix-reception-et-livraison-au-relais.md), [9](../milestones/009-bascule-de-la-reception.md) |

Les inventaires décrivent la V1 au moment où la roadmap a été écrite. Si la V1 change pendant la V2, c'est le code qui fait foi. Les points marqués ⚠️ ou « incertain » n'ont pas pu être vérifiés dans le dépôt : ils sont repris, avec l'essai qui les tranche, dans les étapes concernées.
