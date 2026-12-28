# 2. Configurer par l'environnement

## Le besoin

La même image doit tourner chez vous, sur un serveur d'essai et en production. Or le mot de passe de la base, l'adresse du site et le secret de Symfony changent à chaque endroit. Les écrire dans l'image obligerait à en construire une par endroit, et y laisserait des secrets.

La solution : l'image ne contient **aucun** de ces réglages. Elle les lit au démarrage, dans des **variables d'environnement**, des valeurs que le système donne à un programme quand il le lance.

## Les variables du site

Trois sont obligatoires :

| Variable | Rôle |
|---|---|
| `APP_SECRET` | Le secret de Symfony. Il signe des données que le navigateur renvoie. Au moins 32 octets, tirés au hasard |
| `DATABASE_URL` | L'adresse de la base, avec l'utilisateur et le mot de passe |
| `DEFAULT_URI` | L'adresse publique du site. Elle sert à écrire les liens courts, et tout autre hôte est refusé |

La liste complète est dans [docker.md](../docker.md#les-variables-du-conteneur).

**Pourquoi `DEFAULT_URI`, alors que le navigateur envoie déjà le nom du site ?** Il l'envoie dans l'en-tête `Host`, que n'importe qui peut falsifier. Un lien court construit avec lui pourrait mener ailleurs. [ShortUrl](../../src/Link/ShortUrl.php) n'utilise donc que `DEFAULT_URI`.

### Deux jeux de noms

[compose.prod.yaml](../../compose.prod.yaml) construit ces variables pour le conteneur, à partir d'autres variables, à vous :

| Vous donnez à Compose | Le conteneur reçoit |
|---|---|
| `APP_SECRET` | `APP_SECRET` |
| `POSTGRES_PASSWORD` (ou `PROD_DATABASE_URL`) | `DATABASE_URL` |
| `SITE_URL` | `DEFAULT_URI` |

Les noms diffèrent pour une raison précise. Compose lit tout seul le fichier `.env` du dossier. Or celui du dépôt contient un `DATABASE_URL` et un `DEFAULT_URI` de développement : avec les mêmes noms, ils auraient été pris pour des valeurs de production.

## Refuser de démarrer

Un site mal réglé qui démarre quand même est pire qu'un site arrêté : il répond des erreurs 500, ou il marche avec un secret public. L'entrée du conteneur ([docker/entrypoint.sh](../../docker/entrypoint.sh)) lance donc d'abord un contrôle, [docker/verifier-environnement.php](../../docker/verifier-environnement.php). Au moindre problème, le conteneur s'arrête et dit pourquoi.

Essayez, avec l'image et aucune variable :

```bash
docker run --rm ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv5:latest
```

```text
Démarrage refusé, l'environnement du conteneur n'est pas bon.
  - APP_SECRET : est absente ou vide.
  - DATABASE_URL : est absente ou vide.
  - DEFAULT_URI : est absente ou vide.
Les valeurs ne sont jamais affichées. Passez-les par l'environnement du conteneur.
```

Il refuse aussi :

- un `APP_SECRET` trop court, ou **égal à une valeur écrite dans le dépôt**, donc connue de tous ;
- un `DATABASE_URL` illisible. Le cas classique : un mot de passe qui contient `@`, un caractère qui a déjà un sens dans une adresse. Il faut l'écrire `%40` ;
- un site en HTTPS sans proxy déclaré, ou un proxy déclaré trop largement. Voir [docker.md](../docker.md#derrière-un-proxy-https).

Le message ne répète jamais la valeur fautive : un journal est lu par plus de monde qu'un secret ne devrait l'être.

## Les migrations à part

Une **migration** est un petit programme qui change les tables de la base. On pourrait la lancer à chaque démarrage du site. Ce projet ne le fait pas :

- si deux conteneurs démarrent ensemble, ils migrent ensemble ;
- si la migration échoue, le site redémarre en boucle et le problème se cache dans les journaux ;
- on veut pouvoir redémarrer le site **sans** toucher à la base.

Le service `migrate` de [compose.prod.yaml](../../compose.prod.yaml) utilise la même image, lance `doctrine:migrations:migrate`, puis s'arrête. Le site l'attend : `depends_on` avec `service_completed_successfully` veut dire « seulement si la migration a réussi ».

```bash
docker compose ps --all migrate
```

L'état affiché est `Exited (0)` : terminé, sans erreur.

## Un conteneur jetable

Un conteneur se remplace : pour changer d'image ou de réglage, Docker supprime l'ancien et en crée un neuf. Tout ce qui était écrit dedans disparaît. Il ne doit donc rien contenir d'important.

Deux choses y vivent d'habitude sans qu'on y pense, et sont ici dans PostgreSQL :

- **les sessions**, qui retiennent qui est connecté : table `sessions`, réglée dans [framework.yaml](../../config/packages/framework.yaml) ;
- **les compteurs des limites** (essais de connexion, liens créés) : table `cache_items`, réglée dans [cache.yaml](../../config/packages/cache.yaml).

La preuve : connectez-vous au site, remplacez le conteneur, rechargez la page. Vous êtes toujours connecté. `--no-deps` ne remplace que le site : ni la base, ni la migration ne sont relancées.

```bash
docker compose up -d --wait --force-recreate --no-deps app
```

### Une nouveauté essayée, puis écartée

Symfony 8.2 ajoute `cache.default_provider` : une seule ligne donne l'adresse où ranger le cache de l'application. C'était le choix prévu pour ce projet. Il a été essayé, et retiré. L'histoire mérite d'être racontée, car aucun test habituel ne l'aurait montrée.

1. Avec une adresse PostgreSQL, Symfony utilise `PdoAdapter`, qui ouvre sa propre connexion et la garde.
2. En mode worker, PHP ne s'arrête pas entre deux requêtes ([fiche 3](03-classique-ou-worker.md)). La connexion reste donc ouverte longtemps.
3. La base redémarre. La connexion est morte, mais `PdoAdapter` ne le sait pas et ne la rouvre pas.
4. Chaque lecture échoue. Un cache qui échoue répond « je n'ai rien » : c'est voulu, un cache ne doit pas faire tomber un site.
5. Or le compteur des essais de connexion est dans ce cache. « Rien » veut dire « zéro essai ». **La limite ne refusait plus personne, sans une ligne au journal.**

Mesuré à ce moment-là : après un redémarrage de la base, sept mauvais mots de passe de suite pour le même compte, aucun refus. Avant, le sixième était refusé.

Le projet utilise donc `cache.adapter.doctrine_dbal`, qui passe par la connexion de Doctrine. Doctrine reconnaît une connexion perdue, la ferme, et en ouvre une neuve à la requête suivante. L'étape 9 de [tests/verifier-image.sh](../../tests/verifier-image.sh) rejoue la panne : base redémarrée, seize essais de plus, seize refus.

La leçon n'est pas que l'option est mauvaise. Elle convient à un site en mode classique, où la connexion ne dure qu'une requête (déduit du code, non essayé). La leçon est qu'**une protection se vérifie aussi après une panne**.

## Où le voir

| Ce que vous cherchez | Où |
|---|---|
| Le contrôle au démarrage, et ses cas | [docker/verifier-environnement.php](../../docker/verifier-environnement.php), [VerifyEnvironmentTest](../../tests/Docker/VerifyEnvironmentTest.php) |
| Les variables données au conteneur | [compose.prod.yaml](../../compose.prod.yaml) |
| Le cache et les sessions en base | [cache.yaml](../../config/packages/cache.yaml), [framework.yaml](../../config/packages/framework.yaml), [StorageTest](../../tests/Config/StorageTest.php) |

## À retenir

- Une image, plusieurs endroits : seul l'environnement change.
- Un réglage dangereux doit arrêter le démarrage, avec une phrase qui dit quoi faire.
- La migration est une étape à part, avant le site.
- Un conteneur se jette. Ce qui compte est dans la base.
