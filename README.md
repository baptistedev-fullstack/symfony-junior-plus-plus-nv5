# Symfony Junior++ Nv5 : un raccourcisseur d'URL, livré et surveillé

Quinzième niveau du parcours de formation Symfony, et cinquième et dernier du palier Junior++. Le projet raccourcit des adresses : un membre connecté colle une longue adresse, reçoit un lien court, et voit combien de fois ce lien a été cliqué. Un visiteur sans compte suit le lien et arrive à destination.

L'application est volontairement petite. Le but est **ce qui vient après le code : l'exploitation**, c'est-à-dire faire tourner un site, le surveiller et le réparer.

- **construire une image de production** : seulement ce qui fait tourner le site, sans `root`, en lecture seule ;
- **configurer par l'environnement** : la même image partout, et un refus de démarrer si un réglage est dangereux ;
- **comparer deux façons de servir PHP**, classique et worker, avec des chiffres mesurés ;
- **mesurer** un site : débit, erreurs, durée, saturation ;
- **écrire des journaux et des traces** qui se répondent, sans rien y mettre du visiteur ;
- **surveiller sans casser** : une panne de la surveillance ne doit pas ralentir le site ;
- **enquêter** : partir d'une courbe qui monte et arriver à la requête SQL en cause, sans quitter le tableau de bord ;
- **publier l'image exacte qui a été testée**, sans la reconstruire.

![Le tableau de bord Exploitation dans Grafana : débit, erreurs, temps de réponse, workers, file d'attente, plantages et durée par route, pendant un trafic normal](docs/formations/captures/tableau-de-bord.webp)

Ce dépôt se lit : le code d'un côté, la documentation de l'autre. Commencez par [le guide de formation](docs/formations/index.md). Si vous n'avez qu'une heure, démarrez le site, puis faites [la fiche 8](docs/formations/08-enqueter-sur-une-panne.md) : trois pannes à provoquer et à retrouver.

## Prérequis

- Avoir suivi le [niveau précédent](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv4), ou connaître les routes, Doctrine, la sécurité, Docker Compose et les tests de Symfony : ils ne sont pas réexpliqués ici.
- Docker avec Docker Compose 2.24 ou plus, `git`, `curl` et `openssl`. C'est tout pour faire tourner le site et ses outils.
- Environ 4 Go de disque pour les images, et 1 Go de mémoire pour les outils de surveillance.
- Pour les tests : PHP 8.5.12 ou plus avec les extensions `intl` et `pdo_pgsql`, Composer et la [Symfony CLI](https://symfony.com/download). Les scripts de vérification demandent aussi `jq`.

Les commandes sont écrites pour un terminal `bash` ou `zsh`. Sous Windows, utilisez WSL (non essayé).

## Démarrage avec l'image publiée

Une **image** est un paquet qui contient le site, son serveur web et PHP. Celle de ce projet est publiée sur GHCR, le registre d'images de GitHub : vous n'avez rien à construire.

**1. Récupérer le dépôt.** Les fichiers Compose et les réglages des outils y sont.

```bash
git clone https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv5.git
cd symfony-junior-plus-plus-nv5
```

**2. Tirer deux secrets au hasard**, dans un fichier à côté du dépôt, lisible par vous seul. Il n'est pas dans le dépôt : il ne peut pas être commité par erreur.

```bash
( umask 077; printf 'APP_SECRET=%s\nPOSTGRES_PASSWORD=%s\n' "$(openssl rand -hex 32)" "$(openssl rand -hex 24)" > ../raccourcisseur.env )
```

**3. Dire à Docker Compose quels fichiers lire**, pour ce terminal. Refaites cette ligne dans chaque nouveau terminal.

```bash
export COMPOSE_ENV_FILES=../raccourcisseur.env COMPOSE_FILE=compose.prod.yaml:compose.observabilite.yaml
```

`compose.prod.yaml` lance le site et sa base. `compose.observabilite.yaml` ajoute les outils de surveillance : il est facultatif. Sans la ligne `export`, Compose lirait `compose.yaml`, le projet de développement.

**4. Démarrer.**

```bash
docker pull --platform linux/amd64 ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv5:latest
docker compose up -d --wait
```

L'image n'existe que pour les processeurs `amd64` (Intel et AMD). Sur un Mac Apple Silicon, Docker l'exécute en l'**émulant**, c'est-à-dire en traduisant ses instructions : elle marche, plus lentement. Docker le signale par un avertissement (« The requested image's platform […] does not match »), sans conséquence. Pour une image à la mesure de votre machine, voir [Construire l'image soi-même](#construire-limage-soi-même).

Compose lance dans l'ordre la base, la **migration** (la création des tables), puis le site. `--wait` rend la main quand tout est prêt : 22 secondes sur un Mac M3, images déjà téléchargées.

**5. Créer votre compte.** Il n'y a pas de page d'inscription : un compte se crée par une commande. Elle demande le mot de passe deux fois, sans l'afficher : 12 caractères au moins.

```bash
docker compose exec app php bin/console app:member:create lea@example.com "Léa Martin"
```

**6. Raccourcir une adresse.** Ouvrez <http://127.0.0.1:8080>, connectez-vous, collez une adresse et cliquez sur « Raccourcir ». Ouvrez le lien court dans un autre onglet, puis revenez sur « Statistiques » : un clic est compté.

**7. Regarder le tableau de bord.** Ouvrez <http://127.0.0.1:3000>. C'est Grafana, qui affiche le débit, les erreurs et les traces du site. Écrivez bien `127.0.0.1` et non `localhost`.

Si le port 8080 ou 3000 est pris, ajoutez `APP_PORT=8090` ou `GRAFANA_PORT=3001` dans `../raccourcisseur.env`, puis relancez `docker compose up -d --wait`.

### Arrêter

```bash
docker compose down
```

Les données restent : `docker compose up -d --wait` les retrouve. Mettre à jour, revenir en arrière, sauvegarder, tout effacer : voir [exploitation.md](docs/exploitation.md).

### Construire l'image soi-même

```bash
docker build -t raccourcisseur .
echo 'IMAGE=raccourcisseur' >> ../raccourcisseur.env
docker compose up -d --wait
```

La variable `IMAGE` remplace l'image publiée par la vôtre. Faites de même après avoir changé le code : le conteneur contient une copie du code, il ne lit pas votre dossier.

## Démarrage pour développer

Ici, PHP tourne sur votre machine et seule la base est dans Docker. Prenez un **nouveau terminal**, sans la ligne `export` du démarrage précédent : `docker compose` y lit `compose.yaml`.

```bash
composer install
docker compose up -d --wait database
symfony console doctrine:migrations:migrate --no-interaction
symfony console doctrine:fixtures:load --no-interaction
symfony serve --no-tls
```

Le site répond sur <http://127.0.0.1:8000>, et la dernière commande garde le terminal : `Ctrl+C` l'arrête. Utilisez toujours **`symfony console`** et **`symfony php`**, et non `php bin/console` : la Symfony CLI trouve le port que Docker a choisi pour la base et le donne à l'application.

Les **fixtures** sont des données de démonstration : deux comptes, au mot de passe `motdepasse`, réservés au développement. Elles ne sont pas dans l'image de production.

| Compte | Nom |
|---|---|
| `lea@example.com` | Léa Martin |
| `karim@example.com` | Karim Benali |

### Les tests

Ils ont leur propre base, `app_test`, à créer une fois :

```bash
symfony console doctrine:database:create --env=test --if-not-exists
symfony console doctrine:migrations:migrate --env=test --no-interaction
symfony php bin/phpunit
```

Trois autres vérifications essaient une image de production, avec leur propre projet Docker, supprimé à la fin :

```bash
docker build -t nv5-prod .
bash tests/verifier-image.sh nv5-prod
bash tests/verifier-pannes.sh nv5-prod
composer install && vendor/bin/bdi detect drivers && symfony php bin/phpunit --testsuite e2e
```

La première contrôle l'image (deux minutes environ), la deuxième provoque de vraies pannes et les cherche dans le tableau de bord (trois à quatre minutes), la troisième suit le parcours d'un membre dans un vrai Chrome. Leur contenu est dans [ci-cd.md](docs/ci-cd.md).

Le style et l'analyse du code :

```bash
vendor/bin/php-cs-fixer check
symfony console cache:warmup --env=test
vendor/bin/phpstan analyse --memory-limit=512M
```

## Ce que fait l'application

| Route | Méthodes | Chemin | Rôle |
|---|---|---|---|
| `app_home` | `GET` | `/` | Renvoie vers la liste des liens |
| `app_link_index` | `GET`, `POST` | `/liens` | Les liens du membre, et la création d'un lien |
| `app_link_statistics` | `GET` | `/liens/{code}/statistiques` | Les clics des trente derniers jours |
| `app_link_disable` | `POST` | `/liens/{code}/desactiver` | Désactive un lien, sans retour possible |
| `app_redirect` | `GET`, `HEAD` | `/{code}` | La redirection, publique |
| `app_login` | `GET`, `POST` | `/connexion` | Le formulaire de connexion, et son envoi |
| `app_logout` | `POST` | `/deconnexion` | La déconnexion |
| `app_health_alive` | `GET`, `HEAD` | `/sante/vivant` | PHP répond (sans toucher la base) |
| `app_health_ready` | `GET`, `HEAD` | `/sante/pret` | La base répond aussi |

Un test, [DocsConsistencyTest](tests/Docs/DocsConsistencyTest.php), compare ce tableau au routeur.

- **La redirection** est une 302, jamais gardée en cache : sinon le navigateur ne repasserait plus par le site, et le clic ne serait pas compté. Un lien inconnu ou désactivé donne une 404.
- **Aucune donnée sur le visiteur n'est gardée** : ni adresse IP, ni navigateur. Seul un total par lien et par jour est enregistré.
- **Une adresse dangereuse est refusée** : seules `http` et `https` sont permises, sans identifiants cachés dans l'adresse, et jamais vers le raccourcisseur lui-même, ce qui tournerait en boucle.
- **Des limites** protègent le site : 20 liens par heure et par membre, 5 échecs par quart d'heure à la connexion pour une même adresse email et une même adresse IP.

## Limites connues

Elles sont assumées à ce niveau. Chacune renvoie à l'endroit qui l'explique.

**Le site**

- **Un seul serveur, sans HTTPS.** L'image parle HTTP. En ligne, un **proxy** (un serveur placé devant) doit assurer le HTTPS et être déclaré. Voir [docker.md](docs/docker.md#derrière-un-proxy-https).
- **Un redémarrage de la base se voit un peu.** Les redirections continuent sans erreur, mais un membre connecté peut recevoir une page d'erreur, puis être déconnecté. La limite de connexion par adresse email tient. Celle par adresse IP seule (25 échecs) peut laisser passer jusqu'à 25 essais de plus par worker. Voir [la fiche 3](docs/formations/03-classique-ou-worker.md#piège-1--la-connexion-morte).
- **Une base figée bloque tout le site**, même les pages qui n'en ont pas besoin : les workers sont tous occupés à attendre. Voir [la fiche 3](docs/formations/03-classique-ou-worker.md#piège-4--tous-les-workers-attendent).
- **La limite de création n'est pas verrouillée** : deux envois au même instant peuvent laisser passer un lien de plus. Les envois refusés comptent aussi : un membre qui se trompe souvent atteint la limite avec moins de 20 liens.
- **La table du cache grossit** : les compteurs périmés des limites y restent jusqu'à ce que vous lanciez une commande. Voir [exploitation.md](docs/exploitation.md#vider-le-cache-périmé).
- **En mode classique**, une collecte de traces en panne peut ralentir chaque réponse, jusqu'à 0,2 seconde environ. L'image tourne en mode worker, qui n'a pas ce défaut. Voir [la fiche 7](docs/formations/07-surveiller-sans-casser.md#ce-qui-reste-imparfait).

**La surveillance**

- **Grafana est sans mot de passe** : acceptable parce qu'il n'écoute que sur `127.0.0.1`. Ne publiez pas ce port. Voir [docker.md](docs/docker.md#grafana-sans-compte).
- **Des traces et des journaux peuvent se perdre.** Pendant une panne de la collecte, les traces ne sont pas mises de côté, et les journaux manquent dans Grafana. `docker compose logs app` les a toujours. Voir [la fiche 7](docs/formations/07-surveiller-sans-casser.md#ce-qui-reste-imparfait).
- **Pas d'alerte** : personne n'est prévenu, il faut regarder.
- **Ajouter ou retirer les outils coupe le site quelques secondes.** Voir [exploitation.md](docs/exploitation.md#ajouter-ou-retirer-la-surveillance).

**L'image et la CI**

- **`amd64` seulement.** Les mesures de cette documentation viennent d'une image construite sur un Mac M3 (arm64), pas de l'image publiée.
- **`latest` peut être en retard** sur la branche `main`. En production, préférez une étiquette `sha-…`, qui ne bouge pas. Voir [ci-cd.md](docs/ci-cd.md#latest-et-sha-).

**Hors sujet à ce niveau** : inscription, adresses courtes personnalisées, expiration, QR codes, détection de sites malveillants, hébergement en ligne, plusieurs serveurs, recherche de failles dans l'image, test de charge.

## Documentation

| Document | Contenu |
|---|---|
| [Le guide](docs/formations/index.md) | L'ordre de lecture, et le trajet d'une requête du navigateur au tableau de bord |
| [1. Une image de production](docs/formations/01-une-image-de-production.md) | Les étapes du Dockerfile, ce qui n'entre pas dans l'image, sans `root`, en lecture seule |
| [2. Configurer par l'environnement](docs/formations/02-configurer-par-l-environnement.md) | Les variables, le refus de démarrer, les migrations à part, le conteneur jetable |
| [3. Classique ou worker](docs/formations/03-classique-ou-worker.md) | Ce qui reste en mémoire, quatre pièges, le tableau mesuré |
| [4. Les mesures](docs/formations/04-mesures.md) | Débit, erreurs, durée, saturation ; le percentile ; la panne sans erreur |
| [5. Les journaux](docs/formations/05-journaux.md) | Le JSON, l'identifiant de trace, le syslog, ce qu'on n'écrit jamais |
| [6. Les traces](docs/formations/06-traces.md) | Trace, span, instrumentation automatique, la part gardée et son coût |
| [7. Surveiller sans casser](docs/formations/07-surveiller-sans-casser.md) | Vingt secondes par requête, et comment l'éviter |
| [8. Enquêter sur une panne](docs/formations/08-enqueter-sur-une-panne.md) | L'exercice : trois pannes, de la courbe à la cause |
| [exploitation.md](docs/exploitation.md) | Démarrer, migrer, créer un compte, mettre à jour, revenir en arrière, sauvegarder |
| [docker.md](docs/docker.md) | Les fichiers Compose, les services, les réseaux, toutes les variables |
| [ci-cd.md](docs/ci-cd.md) | Chaque étape de la CI, et la publication de l'image testée |
| [base-de-donnees.md](docs/base-de-donnees.md) | Les tables et les relations |
| [arborescence.md](docs/arborescence.md) | Chaque dossier et fichier du projet |
| [versions.md](docs/versions.md) | Paquets, images, nouveautés vérifiées |

## Le bilan du palier Junior++

Cinq projets, cinq situations qu'on rencontre dans un vrai métier :

| Niveau | Projet | Ce qu'il apprend |
|---|---|---|
| [Nv1](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv1) | Une API de catalogue | API Platform, connexion par JWT, première image publiée |
| [Nv2](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv2) | Un agrégateur météo | Dépendre d'API qu'on ne contrôle pas : délais, cache, réponse de secours |
| [Nv3](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv3) | Un suivi de tickets | Une machine à états, tout ou rien, un verrou, des emails en file |
| [Nv4](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv4) | Des scores en direct | Pousser vers le navigateur, et rattraper ce qui s'est perdu |
| Nv5 | Ce raccourcisseur | Livrer, surveiller, trouver la cause d'une panne |

Un même fil les relie : **que se passe-t-il quand quelque chose tombe en panne ?** Une API au Nv2, une transaction au Nv3, une connexion au Nv4, la base ou la surveillance elle-même ici. Après ce palier, vous savez faire vivre une application, pas seulement l'écrire. Le palier Senior passe à une autre question : comment **choisir et défendre une architecture**.

## Navigation dans le parcours

- Niveau précédent : [symfony-junior-plus-plus-nv4](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv4), des scores de football en direct.
- Niveau suivant : [`symfony-senior-nv1`](https://github.com/baptistedev-fullstack/symfony-senior-nv1), des réservations d'hôtel et une architecture hexagonale.

## Licence

MIT, voir [LICENSE](LICENSE).
