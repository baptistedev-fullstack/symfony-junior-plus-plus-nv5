# 3. Classique ou worker

## Le besoin

PHP a une habitude : à chaque requête, il repart de zéro. Il charge le code, démarre Symfony, répond, puis **oublie tout**. C'est simple et sûr. Mais démarrer Symfony peut coûter plus cher que répondre, surtout ici, où une redirection ne fait que deux petites requêtes SQL.

Le **mode worker** évite ce travail répété. PHP démarre Symfony une fois, puis reste en attente et traite les requêtes l'une après l'autre. Un **worker** est l'un de ces PHP qui restent en marche.

```text
Classique :  [démarre][répond][oublie]   [démarre][répond][oublie]   …
Worker :     [démarre][répond][répond][répond][répond]               …
```

## Le réglage

Une seule variable le choisit, `FRANKENPHP_CONFIG`, reprise dans le [Caddyfile](../../docker/Caddyfile). Sa valeur par défaut est dans le [Dockerfile](../../Dockerfile) :

| `FRANKENPHP_CONFIG` | Effet |
|---|---|
| `worker ./public/index.php` | Mode worker, le nombre de workers est choisi par FrankenPHP : 16 sur la machine d'essai, qui a 8 processeurs |
| `worker ./public/index.php 4` | Mode worker, quatre workers |
| vide | Mode classique |

**Sur une grosse machine, fixez ce nombre.** FrankenPHP lance deux workers par processeur. Chacun peut tenir deux connexions à PostgreSQL : une pour les données, une pour les sessions. PostgreSQL en accepte 100 en tout. Le site peut donc les dépasser à partir de 25 processeurs environ (calculé) : des visiteurs reçoivent alors une erreur 500, avec « too many clients already » dans le journal.

Le code n'a rien de spécial : le composant Runtime de Symfony reconnaît le mode worker tout seul, depuis Symfony 7.4. Voyez combien de workers tournent :

```bash
docker compose exec app sh -c 'curl -s http://127.0.0.1:9180/metrics | grep ^frankenphp_total_workers'
```

## Ce que ça change : le tableau mesuré

| Mode | Traces | Redirections par seconde | Moitié des réponses en moins de | 95 % en moins de |
|---|---|---|---|---|
| classique | non | **482** | 15 ms | 25 ms |
| classique | oui | **290** | 26 ms | 40 ms |
| worker | non | **2 986** | 2 ms | 6 ms |
| worker | oui | **1 011** | 7 ms | 14 ms |

Sans traces, le mode worker répond ici environ six fois plus de redirections par seconde. Les traces, expliquées dans [la fiche 6](06-traces.md), coûtent cher dans les deux modes : elles sont toutes gardées dans cette mesure.

**D'où viennent ces chiffres.** De [tests/comparer-modes.sh](../../tests/comparer-modes.sh), le 23 décembre 2026, sur un Apple M3 (macOS, Docker 29.8.2 avec 8 processeurs et 7,7 Gio de mémoire) : FrankenPHP 1.13.5, PHP 8.5.12, Symfony 8.2.2, PostgreSQL 16.13. Huit fils PHP dans les deux modes, 3 000 redirections à huit de front, trois passages, la valeur du milieu. L'image était construite pour cette machine (arm64), ce n'est pas l'image publiée. L'image est passée depuis à FrankenPHP 1.14.3 et PHP 8.5.14 ; les mesures n'ont pas été refaites. Votre machine donnera d'autres chiffres ; l'écart entre les modes, lui, devrait se retrouver.

Le script vérifie qu'il mesure bien ce qu'il annonce : chaque réponse est une 302, et les traces arrivent vraiment quand elles sont activées. Sans ce contrôle, un export de traces mal réglé, qui n'envoie rien, paraîtrait très rapide.

Pour le refaire, avec l'image construite sur votre machine (cinq à six minutes) :

```bash
docker build -t nv5-prod .
bash tests/comparer-modes.sh nv5-prod
```

## Ce qui reste en mémoire

En mode classique, tout disparaît après la réponse. En mode worker, tout **reste** : les objets de Symfony, les variables statiques, les connexions ouvertes. Symfony remet à zéro les services qui savent l'être entre deux requêtes, et relance chaque worker après 500 requêtes, par sécurité. Le reste est votre affaire.

La règle du projet : **un service ne garde rien d'une requête à l'autre**. [RedirectController](../../src/Controller/RedirectController.php) et les classes de `src/Link/` n'ont aucune propriété qui change.

Quatre pièges ont été rencontrés en construisant ce niveau.

### Piège 1 : la connexion morte

Un worker garde sa connexion à la base. La base redémarre : la connexion est morte, et le worker l'apprend au pire moment, en répondant à un visiteur.

[LinkResolver](../../src/Link/LinkResolver.php) fait la première requête SQL d'une redirection. S'il reçoit `ConnectionLost`, il ferme la connexion et recommence, **une seule fois**. Une autre erreur, ou une seconde coupure, remonte normalement.

Mesuré : base redémarrée, puis 60 redirections. Avec ce nouvel essai, 60 réussites. Sans lui, 54 : une erreur par worker qui tenait une connexion morte.

Les pages des membres n'ont pas cette protection. Après un redémarrage de la base, un membre peut voir une page d'erreur, puis devoir se reconnecter. C'est une limite acceptée : un redémarrage est rare. Autre effet, sur les limites de connexion :

| Limite | Essais de plus après un redémarrage de la base |
|---|---|
| 5 échecs, même email et même adresse IP | aucun |
| 25 échecs, même adresse IP seule | jusqu'à 25 par worker |

### Piège 2 : une protection qui disparaît en silence

Le même problème, dans le cache, avait éteint la limite de connexion. C'est l'histoire racontée dans [la fiche 2](02-configurer-par-l-environnement.md#une-nouveauté-essayée-puis-écartée).

### Piège 3 : ce qui devait partir « à la fin »

Beaucoup de bibliothèques attendent la fin du programme pour envoyer leurs données. Un worker ne finit pas. La fin de chaque trace restait donc en mémoire jusqu'à la requête suivante. [Kernel::terminate()](../../src/Kernel.php) force l'envoi après chaque requête : voir [la fiche 7](07-surveiller-sans-casser.md#lenvoi-forcé).

### Piège 4 : tous les workers attendent

Les workers sont peu nombreux. Si la base ne répond plus, sans être arrêtée, chaque requête attend, et son worker avec elle. Seize visiteurs suffisent à occuper seize workers. Le dix-septième n'est servi par personne, même s'il demande une page qui n'a pas besoin de la base.

Le Caddyfile borne cette attente : `max_wait_time 5s`. Après 5 secondes sans worker libre, le visiteur reçoit une erreur 503 (« service indisponible ») au lieu d'attendre sans fin.

Et les requêtes qui tiennent déjà un worker ? Mesuré avec quatre workers et la base figée (`docker compose pause database`) :

| Connexion du worker à la base | Base figée | Le worker est libéré | Le visiteur reçoit | Workers relancés |
|---|---|---|---|---|
| déjà ouverte | 26 s | au retour de la base | sa redirection, en retard | 0 |
| déjà ouverte | 80 s | au retour de la base seulement | une erreur 500 | 4 |
| à ouvrir | 25 s | au retour de la base | sa redirection, en retard | 0 |
| à ouvrir | 75 s | au bout de 30 s, base encore figée | une erreur 500 | 4 |

PHP a une limite de 30 secondes par requête, mais il ne la vérifie que lorsque l'appel à la base lui rend la main. Avec une connexion déjà ouverte, il ne la rend qu'au retour de la base. Aucun réglage de PHP n'y change rien : c'est écrit dans [docker/php-prod.ini](../../docker/php-prod.ini), et vous le verrez vous-même dans [la fiche 8](08-enqueter-sur-une-panne.md#panne-2--la-base-est-figée).

Quand la limite s'applique enfin, PHP arrête le worker et FrankenPHP en relance un neuf. Le tableau de bord compte ces relances sous le nom « Plantages de workers ».

## Et le code modifié ?

Un worker a chargé le code une fois : il ne voit pas vos changements. De plus, [docker/php-prod.ini](../../docker/php-prod.ini) dit à PHP de ne jamais relire les fichiers (`opcache.validate_timestamps=0`). C'est voulu : en production, le code d'un conteneur ne change pas. On change l'image, donc le conteneur.

## Lequel choisir

| | Classique | Worker |
|---|---|---|
| Vitesse | Démarre Symfony à chaque requête | Le démarre une fois |
| Oublis dans le code | Effacés à chaque requête | S'accumulent |
| Connexion morte | Impossible, elle ne dure qu'une requête | À prévoir |
| Bon choix pour | Une application ancienne, jamais relue pour cet usage | Une application neuve, dont les services ne gardent rien |

## À essayer

1. Ajoutez `FRANKENPHP_CONFIG=` (sans valeur) dans `../raccourcisseur.env`, puis `docker compose up -d --wait`. Dans Grafana, le total des workers tombe à 0 : le site tourne en mode classique. Retirez la ligne et relancez pour revenir.
2. Relisez `src/Link/` en cherchant une propriété qui change après le constructeur. Il ne doit pas y en avoir.

## À retenir

- Le mode worker garde l'application en mémoire. Il gagne le temps de démarrage, et garde aussi vos oublis.
- Une connexion peut mourir entre deux requêtes : on la ferme et on recommence, une fois.
- Les workers sont une ressource limitée. Une base lente les occupe tous, donc arrête tout le site.
- Un chiffre de vitesse ne vaut qu'avec sa machine et sa méthode.
