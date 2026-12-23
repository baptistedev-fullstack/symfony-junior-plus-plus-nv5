# 4. Les mesures

## Le besoin

« Le site est lent. » Depuis quand ? Pour tout le monde ? Est-ce qu'il répond encore ? Sans chiffres, on devine.

Une **mesure** (metric en anglais) est un nombre relevé régulièrement : le total des requêtes, le nombre de workers occupés. Elle ne dit rien d'une requête en particulier. Elle dit comment va **l'ensemble**, et depuis quand ça change. C'est ce qu'on regarde en premier.

## Les quatre chiffres à regarder d'abord

| Signal | La question | Ici |
|---|---|---|
| **Débit** | Combien de requêtes ? | Requêtes par seconde |
| **Erreurs** | Combien échouent ? | Part des réponses 5xx |
| **Durée** | Combien de temps attend un visiteur ? | p50 et p95 |
| **Saturation** | Reste-t-il de la place ? | Workers occupés, file d'attente |

Les réponses **5xx** (500, 503…) disent que le serveur a échoué. Les **4xx** (404, 403…) disent que la demande était mauvaise. Seules les 5xx comptent comme erreurs du site : un robot qui essaie des liens au hasard provoque des centaines de 404, et rien n'est en panne.

La **saturation** est la moins connue et souvent la plus utile. Un site qui répond vite avec 15 workers occupés sur 16 est à un visiteur de la file d'attente.

## Lire un percentile

La moyenne trompe. Dix requêtes : neuf en 10 ms, une en 2 secondes. La moyenne est de 209 ms. Personne n'a attendu 209 ms.

Un **percentile** répond mieux. On range les durées de la plus courte à la plus longue :

- **p50** : la moitié des requêtes est plus rapide. Ici, 10 ms : l'expérience ordinaire ;
- **p95** : 95 % des requêtes sont plus rapides. Il montre les malchanceux, que la moyenne cache.

Si p95 monte et pas p50, une partie des requêtes souffre : une page, un lien, un worker. Si les deux montent, tout le site souffre.

Prometheus ne garde pas chaque durée. Caddy compte les requêtes dans des **cases** : moins de 5 ms, moins de 10 ms, moins de 25 ms… C'est un **histogramme**. Le percentile est estimé à partir des cases, et ne dépasse jamais la dernière : 10 secondes pour les mesures de Caddy, 16,4 secondes pour celles de Tempo. Une requête de 45 secondes s'affichera donc à 10 secondes.

## D'où viennent les nombres

**Prometheus** est une base de données faite pour les mesures. Il ne reçoit rien : c'est lui qui vient lire, toutes les 5 secondes, une page de texte du site. Son adresse est `/metrics`, sur le port 9180, réservé à cet usage. Lisez-la comme lui :

```bash
docker compose exec app sh -c 'curl -s http://127.0.0.1:9180/metrics | grep -E "^frankenphp_(total|busy)_workers"'
```

Trois précautions, dans le [Caddyfile](../../docker/Caddyfile) et [compose.prod.yaml](../../compose.prod.yaml) :

- le port 9180 n'est **jamais publié** : on ne l'atteint que depuis le réseau des conteneurs ;
- l'API d'administration de Caddy, qui permettrait de changer sa configuration, est coupée (`admin off`) ;
- les mesures sont produites par Caddy et FrankenPHP, pas par PHP. Elles restent justes quand PHP est bloqué.

La plupart sont des **compteurs** : un total qui ne fait que monter. « 12 482 requêtes depuis le démarrage » n'apprend rien. Ce qui compte, c'est sa vitesse. Prometheus la calcule avec `rate()`. Le débit du tableau de bord est donc, en simplifiant :

```text
rate(caddy_http_request_duration_seconds_count{handler="php"}[20s])
```

Lire : à quelle vitesse ce total a-t-il monté pendant les 20 dernières secondes ? Le filtre `handler="php"` ne garde que ce que PHP a traité : sans lui, chaque requête serait comptée plusieurs fois, une par module de Caddy.

## Le tableau de bord

**Grafana** affiche les mesures. Il ne garde pas de données : il interroge ses sources. Le tableau « Exploitation » est un fichier du dépôt, [exploitation.json](../../observabilite/grafana/exploitation.json). Il est donc relu, comparé et testé comme du code.

| Panneau | Source | Ce qu'il montre |
|---|---|---|
| **Requêtes/s** | Prometheus | Le débit. Le contrôle de santé compte : 0,1 requête par seconde même sans visiteur |
| **% d'erreurs 5xx** | Prometheus | La part des réponses en échec |
| **Temps de réponse p50, p95** | Prometheus | La durée, vue par Caddy |
| **Workers occupés / total** | Prometheus | Tous occupés longtemps : quelque chose les bloque. Total à 0 : site arrêté, ou mode classique |
| **File d'attente** | Prometheus | Les requêtes qui attendent un worker. Après 5 secondes, elles reçoivent une 503 |
| **Plantages de workers** | Prometheus | Les workers arrêtés par une erreur fatale, puis relancés |
| **Durée par route (p95)** | Prometheus | La durée de chaque page, calculée par Tempo. Chaque losange est une requête réelle, cliquable |
| **Dernières erreurs (journaux)** | Loki | Les lignes d'erreur, voir [la fiche 5](05-journaux.md) |
| **Requêtes lentes (traces)** | Tempo | Les requêtes de plus de 200 ms, voir [la fiche 6](06-traces.md) |

Chaque panneau a une icône d'information : elle donne le mode d'emploi du panneau.

Trois détails à connaître :

- **Le contrôle de santé compte** (une requête toutes les 10 secondes). Avec très peu de trafic, il fait baisser le taux d'erreur et le p50.
- **Un site arrêté affiche 0 % d'erreurs** : il ne répond rien, donc aucune erreur. C'est le total des workers, tombé à 0, qui le montre. Un arrêt plus court que l'écart entre deux points (10 secondes sur 15 minutes, 5 minutes sur 24 heures) ne se voit même pas là.
- **« Plantages de workers » peut afficher 5,3.** Prometheus estime la hausse entre deux lectures, d'où des valeurs non entières.

## Une panne sans erreur

Voici le piège qui a guidé tout ce tableau. La base se fige : elle ne refuse pas, elle ne répond plus. Que montre le taux d'erreur ? **Rien, au début.**

Une requête est comptée quand sa **réponse** part. Une requête bloquée n'a pas de réponse : elle n'est ni un succès ni une erreur, elle n'existe pas encore. Mesuré : quatre workers, quatre requêtes, base figée 26 secondes. Résultat : quatre redirections réussies, zéro erreur. Et pendant ces 26 secondes, le site ne servait personne.

Les premières erreurs arrivent quand d'autres visiteurs attendent un worker plus de 5 secondes et reçoivent une 503. Avec peu de trafic, il peut n'y en avoir aucune.

Ce qui montre la panne tout de suite, ce sont les workers : tous occupés, puis une file d'attente. Voilà pourquoi un tableau qui n'affiche que les erreurs peut rester vert pendant une panne. Vous le verrez dans [la fiche 8](08-enqueter-sur-une-panne.md#panne-2--la-base-est-figée).

## Où le voir

| Ce que vous cherchez | Où |
|---|---|
| Les mesures produites | [docker/Caddyfile](../../docker/Caddyfile) |
| Qui les lit, à quel rythme | [observabilite/prometheus.yaml](../../observabilite/prometheus.yaml) |
| Les panneaux et leurs calculs | [observabilite/grafana/exploitation.json](../../observabilite/grafana/exploitation.json) |
| La preuve que chaque panneau marche | [tests/verifier-pannes.sh](../../tests/verifier-pannes.sh) |

## À retenir

- Une mesure parle de l'ensemble, jamais d'une requête.
- Débit, erreurs, durée, saturation : regardez les quatre.
- p95 montre ceux que la moyenne cache.
- Une requête bloquée n'est pas une erreur. Surveillez aussi ce qui est occupé.
