# 1. Une image de production

## Le besoin

Sur votre machine, le site marche. Ailleurs, il manque une extension PHP, ou la version n'est pas la même. On veut donc livrer **tout ce qu'il faut pour tourner**, en un seul paquet, identique partout.

Une **image** est ce paquet : un petit système Linux, un serveur web, PHP et le code. Un **conteneur** est une image en marche. La même image donne autant de conteneurs qu'on veut.

Les niveaux précédents avaient déjà une image, mais pour développer. Elle contenait Composer, les tests et des mots de passe de démonstration. En production, chacun de ces éléments est un risque inutile : ce qui n'est pas dans l'image ne peut ni tomber en panne, ni servir à un attaquant.

## Le mécanisme : construire en plusieurs étapes

Un **Dockerfile** est la recette de l'image. Pour compiler le site, il faut des outils ; pour le faire tourner, non. Le Dockerfile a donc plusieurs **étapes** (un `FROM … AS nom` chacune), et l'image finale ne garde que le résultat de l'une d'elles.

Le [Dockerfile](../../Dockerfile) du projet a quatre étapes :

| Étape | Part de | Ce qu'elle fait | Livrée ? |
|---|---|---|---|
| `base` | l'image FrankenPHP | Ajoute les extensions PHP et le [Caddyfile](../../docker/Caddyfile), le réglage du serveur web | non |
| `dev` | `base` | Ajoute Composer, les paquets de développement et les tests | non |
| `build` | `base` | Installe les paquets, compile les fichiers CSS et JavaScript, prépare le cache de Symfony | non |
| `production` | `base` | Copie `/app` depuis `build`, puis change d'utilisateur | **oui** |

**FrankenPHP** est un serveur web, Caddy, avec PHP à l'intérieur. Un seul programme sert les pages : il n'y a pas de Nginx à côté.

Les lignes qui comptent le plus, dans l'étape `production` :

```dockerfile
COPY --from=build /app /app
USER 10001
```

La première ne prend que le résultat de `build`. Composer, resté dans `build`, n'arrive jamais ici. La seconde est expliquée plus bas.

### Pourquoi copier `composer.json` avant le reste

Docker garde chaque instruction dans une **couche** et la réutilise si rien n'a changé avant elle. L'étape `build` copie d'abord `composer.json` et `composer.lock`, installe les paquets, puis copie le code. Changer un contrôleur ne réinstalle donc pas les paquets.

## Ce qui n'entre pas

| Absent de l'image | Pourquoi |
|---|---|
| Composer, les tests, PHPUnit, PHPStan | Ils ne servent pas à faire tourner le site |
| Les fixtures (`src/DataFixtures`) | Elles créent des comptes au mot de passe public |
| Les fichiers `.env` du dépôt | Ils contiennent des valeurs de développement, publiques. L'image a un `.env` vide, car Symfony en veut un |
| Vos fichiers locaux | [.dockerignore](../../.dockerignore) empêche même Docker de les lire |

Vérifiez-le sur le site qui tourne (le [README](../../README.md#démarrage-avec-limage-publiée) explique comment le démarrer) :

```bash
docker compose exec app ls -A /app
docker compose exec app sh -c 'command -v composer || echo "pas de Composer"'
docker compose exec app sh -c 'ls src/DataFixtures; wc -c .env'
```

La deuxième commande affiche « pas de Composer ». La troisième ne trouve pas le dossier, et compte 0 octet dans `.env`.

L'étape `build` prépare le cache de Symfony, et pour cela Symfony veut des variables. On lui donne de fausses valeurs, qui contiennent toutes le mot `construction-nv5`. Si l'une d'elles restait dans l'image, le site démarrerait avec une fausse adresse de base. [tests/verifier-image.sh](../../tests/verifier-image.sh) cherche donc ce mot dans toute l'application, et échoue s'il le trouve.

## Sans `root`

Dans un conteneur, un programme tourne par défaut en `root`, l'utilisateur qui a tous les droits. Si un attaquant prend le contrôle du site, il hérite de ces droits. `USER 10001` fait tourner le site sous un utilisateur ordinaire, qui ne possède rien d'important.

```bash
docker compose exec app id
```

```text
uid=10001(app) gid=10001(app) groups=10001(app)
```

Deux conséquences :

- **Le port.** Sous Linux, écouter sur un port inférieur à 1024 demande un privilège. Le site écoute donc sur 8080, et non sur 80.
- **Une capacité à retirer.** Les droits de `root` sont découpés en **capacités**. L'image FrankenPHP en donne une à son programme, pour écouter sur le port 80. Avec le durcissement ci-dessous, Linux refuse de lancer un programme qui en porte une : le conteneur s'arrêtait au démarrage, avec le code 126. Le Dockerfile la retire par `setcap -r`.

## En lecture seule

[compose.prod.yaml](../../compose.prod.yaml) ajoute trois protections au lancement :

| Ligne | Effet |
|---|---|
| `read_only: true` | Aucun fichier du conteneur ne peut être créé ni modifié. Un attaquant ne peut pas y déposer un programme |
| `cap_drop: [ALL]` | Aucune capacité |
| `no-new-privileges:true` | Aucun programme lancé ensuite ne peut gagner des droits |

```bash
docker compose exec app touch /app/essai
docker compose exec app grep -E 'CapBnd|NoNewPrivs' /proc/1/status
```

La première commande est refusée : « Read-only file system ». La seconde montre des capacités à zéro, et `NoNewPrivs` à 1.

Un serveur a quand même besoin d'écrire un peu. Quatre dossiers sont montés **en mémoire** (`tmpfs`) : `/tmp`, `/data` et `/config` pour Caddy, et `var/cache/prod/pools` pour le cache interne de Symfony. Ils disparaissent avec le conteneur. Le dernier garde par exemple l'analyse des requêtes DQL, le langage de requêtes de Doctrine : elle est donc refaite après chaque remplacement du conteneur, à la première visite de chaque page de membre. Le vérificateur compare aussi ce que le site écrit à cette liste : une écriture de plus le fait échouer.

## Le contrôle de vie

Docker doit savoir si le site répond, pas seulement si le programme tourne. L'instruction `HEALTHCHECK` demande régulièrement `/sante/vivant`. Si la réponse manque trois fois de suite, le conteneur est marqué `unhealthy`.

Le projet a deux adresses ([HealthController](../../src/Controller/HealthController.php)) :

- `/sante/vivant` : PHP répond. Elle ne touche **pas** à la base ;
- `/sante/pret` : la base répond aussi.

Le contrôle de vie utilise la première, exprès. Beaucoup de systèmes redémarrent un conteneur qui n'est plus « vivant ». Si le contrôle dépendait de la base, une panne de la base ferait redémarrer un site en bonne santé, en boucle.

## Le poids

L'image construite sur un Mac M3 (arm64) pèse 772 Mo (`docker image inspect`). La base FrankenPHP en prend 620, les extensions 50, le retrait de la capacité 55 (il réécrit le programme dans une nouvelle couche), et le site lui-même 46.

## Où le voir

| Ce que vous cherchez | Où |
|---|---|
| Les quatre étapes | [Dockerfile](../../Dockerfile) |
| Les protections au lancement | [compose.prod.yaml](../../compose.prod.yaml) |
| Les réglages de PHP | [docker/php-prod.ini](../../docker/php-prod.ini) |
| Le contrôle de tout ce qui précède | [tests/verifier-image.sh](../../tests/verifier-image.sh), [DockerSetupTest](../../tests/Docker/DockerSetupTest.php) |

## À retenir

- On construit avec des outils, on livre sans eux : c'est le rôle des étapes.
- Ce qui est absent ne peut pas nuire. Vérifiez l'absence, ne la supposez pas.
- Un utilisateur sans droits, un système de fichiers en lecture seule, aucune capacité : trois protections, trois lignes.
- Un contrôle de vie ne dépend pas de la base.
