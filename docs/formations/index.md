# Le guide de formation

Ce niveau apprend à **exploiter** une application : la livrer, la mesurer, et trouver la cause d'une panne. Les fiches se lisent dans l'ordre. Le code est à côté, et chaque fiche dit où le voir.

## Ce que vous saurez expliquer

- Que contient une image de production, et surtout que ne contient-elle pas ?
- Pourquoi la même image tourne partout, et pourquoi elle refuse parfois de démarrer ?
- Que gagne-t-on, et que risque-t-on, quand PHP garde l'application en mémoire ?
- Quels sont les quatre chiffres à regarder en premier sur un site ?
- Pourquoi une panne grave peut-elle ne montrer aucune erreur au début ?
- Comment passer d'une courbe à une requête précise, puis à la ligne de journal qui donne la cause ?
- Comment surveiller un site sans que la surveillance le fasse tomber ?

## L'ordre de lecture

| Fiche | Titre | Ce qu'elle répond |
|---|---|---|
| [1](01-une-image-de-production.md) | Une image de production | Les étapes du Dockerfile, ce qui n'entre pas, sans `root`, en lecture seule |
| [2](02-configurer-par-l-environnement.md) | Configurer par l'environnement | Variables, refus de démarrer, migrations à part, conteneur jetable |
| [3](03-classique-ou-worker.md) | Classique ou worker | Ce qui reste en mémoire, les pièges, les chiffres |
| [4](04-mesures.md) | Les mesures | Débit, erreurs, durée, saturation, percentile |
| [5](05-journaux.md) | Les journaux | JSON, identifiant de trace, syslog, vie privée |
| [6](06-traces.md) | Les traces | Trace, span, instrumentation automatique, part gardée |
| [7](07-surveiller-sans-casser.md) | Surveiller sans casser | Délai, pause, envoi forcé ; pourquoi pas le socket de Docker |
| [8](08-enqueter-sur-une-panne.md) | Enquêter sur une panne | L'exercice guidé : trois pannes à retrouver dans Grafana |

La fiche 8 est le but du niveau. Les fiches 4, 5 et 6 en donnent les trois outils.

## Le trajet d'une requête

Un visiteur ouvre un lien court. Sa réponse part tout de suite. Trois récits de cette même requête partent ensuite vers le tableau de bord : une **mesure** (combien, combien de temps), un **journal** (ce qui s'est passé) et une **trace** (où le temps est passé).

```mermaid
flowchart LR
    V[Navigateur]
    subgraph APP[Conteneur app]
        C[Caddy et FrankenPHP]
        S[Symfony]
    end
    B[(PostgreSQL)]
    D[Docker]
    P[Prometheus<br/>mesures]
    A[Alloy<br/>nettoie et range]
    L[Loki<br/>journaux]
    T[Tempo<br/>traces]
    R[sources<br/>lecture seule]
    G[Grafana<br/>tableau de bord]

    V -- "1. GET /abc2345" --> C --> S
    S -- "2. SQL" --> B
    S -- "3. 302" --> V
    P -- "4. lit /metrics toutes les 5 s" --> C
    C -- "5. journal JSON" --> D -- "syslog" --> A
    S -- "6. trace, 0,2 s au plus" --> A
    A --> L
    A --> T
    T -- "7. durées par route" --> P
    G --> R
    R --> P
    R --> L
    R --> T
```

| # | Ce qui se passe | Où le voir |
|---|---|---|
| 1 | Caddy, le serveur web, reçoit la requête et la donne à un worker PHP libre. Il attend 5 secondes au plus | [docker/Caddyfile](../../docker/Caddyfile), [fiche 3](03-classique-ou-worker.md) |
| 2 | Le contrôleur lit la destination, puis compte le clic : deux requêtes SQL | [src/Controller/RedirectController.php](../../src/Controller/RedirectController.php), [src/Link/LinkResolver.php](../../src/Link/LinkResolver.php), [src/Link/ClickCounter.php](../../src/Link/ClickCounter.php) |
| 3 | La réponse 302 part, avec l'en-tête `X-Trace-Id` : l'identifiant de la trace | [src/Telemetry/TraceIdHeaderListener.php](../../src/Telemetry/TraceIdHeaderListener.php) |
| 4 | Prometheus vient lire les compteurs de Caddy et de FrankenPHP sur un port interne | [observabilite/prometheus.yaml](../../observabilite/prometheus.yaml), [fiche 4](04-mesures.md) |
| 5 | Caddy écrit une ligne JSON. Docker l'envoie à Alloy, qui y lit l'identifiant de trace et la range dans Loki | [compose.observabilite.yaml](../../compose.observabilite.yaml), [observabilite/config.alloy](../../observabilite/config.alloy), [fiche 5](05-journaux.md) |
| 6 | Une fois la réponse partie, PHP envoie la trace à Alloy, qui en retire ce qui vient du visiteur et la range dans Tempo | [src/Telemetry/ProtectedSpanExporter.php](../../src/Telemetry/ProtectedSpanExporter.php), [fiche 6](06-traces.md), [fiche 7](07-surveiller-sans-casser.md) |
| 7 | Tempo calcule la durée de chaque route et donne quelques traces en exemple. Grafana lit le tout, à travers un gardien qui n'autorise que la lecture | [observabilite/tempo.yaml](../../observabilite/tempo.yaml), [observabilite/Caddyfile](../../observabilite/Caddyfile) |

Le même identifiant est dans la réponse, dans le journal et dans la trace. C'est lui qui permet de cliquer de l'un à l'autre.

## Les documents autour

| Document | Contenu |
|---|---|
| [README](../../README.md) | Démarrer, routes, limites connues, bilan du palier |
| [exploitation.md](../exploitation.md) | Les gestes de tous les jours : mettre à jour, revenir en arrière, sauvegarder |
| [docker.md](../docker.md) | Les services, les réseaux, toutes les variables |
| [ci-cd.md](../ci-cd.md) | Les étapes de la CI, et la publication |
| [base-de-donnees.md](../base-de-donnees.md) | Les tables |
| [arborescence.md](../arborescence.md) | Chaque dossier et fichier |
| [versions.md](../versions.md) | Paquets, images, nouveautés |
