# CI/CD

La **CI** (intégration continue) relance toutes les vérifications à chaque changement, sur une machine neuve. Un seul fichier la décrit : [.github/workflows/ci.yml](../.github/workflows/ci.yml), pour GitHub Actions. Elle tourne à chaque `push` sur `main` et à chaque demande de fusion.

## L'idée : publier ce qui a été testé

Une CI courante teste une image, puis en **reconstruit** une pour la publier. Les deux se ressemblent, mais ne sont pas la même : entre les deux, un paquet du système a pu changer. On publie alors une image que personne n'a testée. C'était la limite du niveau précédent.

Ici, l'image est construite **une seule fois**. Elle est essayée, enregistrée dans un fichier, transmise au job suivant, et c'est elle qui part.

```text
quality ───────────────────────────────┐
                                       ├──> publish (seulement après un push sur main)
docker  construit → essaie → exporte ──┘       charge → compare → envoie
```

**La preuve est un identifiant.** Docker donne à chaque image une empreinte calculée sur son contenu (`sha256:…`). Le job `docker` note celle de l'image essayée. Le job `publish` recalcule celle de l'image reçue. Si elles diffèrent, rien n'est envoyé.

**La limite de cette preuve** : l'empreinte dépend aussi de la façon dont Docker range ses images. Il a deux « magasins » (classique et containerd), et la même image a un identifiant différent dans chacun. Si GitHub en changeait entre les deux jobs, `publish` s'arrêterait à tort, sans rien publier. Relancer l'exécution entière suffirait.

## Ce qui est mesuré

[La première exécution sur GitHub](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv5/actions/runs/51529504759), le 24 décembre 2026, sur une machine Linux `amd64` :

| Étape | Résultat |
|---|---|
| Tout le job `quality` | vert, 1 minute environ, 95,33 % des lignes couvertes, pour un seuil de 90 % |
| `verifier-image.sh`, `verifier-pannes.sh` | verts, 2 minutes et 3 minutes 30 environ |
| Tout le job `docker`, tests de navigateur compris | vert, 9 minutes 30 environ |

Une demande de fusion n'exécute pas `publish`. Ses étapes ont donc été essayées à part, avant la première fusion, avec un registre local : l'identifiant reçu est celui de l'image testée, et une image faussée est refusée. Les envois réels se lisent dans [la liste des exécutions](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv5/actions).

## Les réglages communs

- **Les droits** : lecture seule pour tout le monde. Seul `publish` peut écrire, et seulement des paquets.
- **Les actions** (du code écrit par d'autres) sont épinglées par l'empreinte de leur commit, avec la version en commentaire. Une étiquette comme `v7` peut être déplacée vers un autre code ; une empreinte, non.
- **Aucun échec masqué** : `bash` est lancé avec `-eo pipefail`, qui arrête l'étape à la première commande en échec, même au milieu d'un tube.
- **Sur `main`, une exécution à la fois.** Si plusieurs attendent, GitHub ne garde que la plus récente.

[CiWorkflowTest](../tests/Docker/CiWorkflowTest.php) lit ce fichier et compare chaque commande à une **liste fermée** : ajouter, retirer ou affaiblir une vérification fait échouer un test. Il faut alors changer la liste aussi, donc y penser.

## `quality` : le code, sans Docker

Une machine Ubuntu, PHP 8.5 et un PostgreSQL pour les tests, le même que celui des fichiers Compose.

| Étape | Ce qu'elle attrape |
|---|---|
| Installer PHP | Aucune extension d'office : seulement celles que le projet demande |
| Vérifier les extensions chargées | Une extension de cache, de débogage ou de traces qui s'inviterait |
| Repérer le cache Composer | (gagne du temps) |
| Restaurer le cache Composer | (gagne du temps) |
| Valider composer.json | Un fichier invalide |
| Installer les dépendances | Un `composer.lock` qui ne correspond plus |
| Installer les paquets JavaScript | Un paquet introuvable |
| Linter la configuration YAML | Une erreur de syntaxe |
| Linter les gabarits Twig | Une erreur dans une page |
| Linter le conteneur | Un service mal branché |
| Vérifier le style du code | Un fichier mal présenté |
| Chauffer le cache de test | (prépare la suivante) |
| Analyser le code avec PHPStan | Un type faux, une méthode qui n'existe pas |
| Créer la base de test | Une base injoignable |
| Appliquer les migrations | Une migration qui échoue sur une base vide |
| Valider le schéma contre PostgreSQL | Une entité changée sans migration |
| Lancer les tests avec la couverture | Un test qui échoue, ou qui se saute |
| Vérifier le seuil de couverture | Moins de 90 % des lignes de `src/` exécutées par les tests |
| Essayer la boucle d'envoi de l'image | Un envoi raté qui passerait pour réussi |
| Auditer les dépendances PHP | Une faille connue dans un paquet |
| Auditer les dépendances JavaScript | La même chose, côté JavaScript |
| Compiler les assets comme en production | Un fichier importé qui n'existe pas |
| Contrôler les assets compilés | Une compilation « réussie » qui n'a rien produit |

## `docker` : l'image, essayée sous toutes ses coutures

| Étape | Ce qu'elle fait |
|---|---|
| Télécharger les images de la base et des outils | À part, avec trois essais : une panne de Docker Hub ne ressemble pas à une panne du site |
| Construire l'image de production | La seule construction. Note l'identifiant |
| Construire l'image de développement | L'étape `dev`, pour les tests |
| Préparer la base de test | Crée et migre `app_test` |
| Lancer les tests dans l'image de développement | Les mêmes tests, avec le PHP et l'extension de traces de la production |
| Vérifier l'image de production | [`verifier-image.sh`](#testsverifier-imagesh) |
| Vérifier les pannes dans le tableau de bord | [`verifier-pannes.sh`](#testsverifier-pannessh) |
| Installer PHP | Pour les tests de navigateur, qui tournent hors de Docker |
| Repérer le cache Composer | (gagne du temps) |
| Restaurer le cache Composer | (gagne du temps) |
| Installer les dépendances | PHPUnit et Panther |
| Installer le chromedriver de la version de Chrome du runner | Le programme qui pilote Chrome, dans la bonne version |
| Lancer la suite de navigateur (e2e) | Connexion, création, clic, statistiques, dans un vrai Chrome, contre l'image de production |
| Exporter l'image testée | Sur `main` seulement. Vérifie d'abord que le nom désigne toujours l'image construite plus haut |
| Confier l'image testée au job publish | Un fichier gardé un jour |
| Garder les journaux du développement | Après un échec |
| Garder les journaux et les captures | Après un échec, cinq jours. Les secrets de l'essai y sont remplacés par « [masqué] », car tout le monde peut les télécharger |

### `tests/verifier-image.sh`

Lance l'image avec [compose.prod.yaml](../compose.prod.yaml), devant une vraie base, et contrôle ce que les tests PHPUnit ne voient pas.

| Étape | Son titre dans le script | Ce qu'elle prouve |
|---|---|---|
| 1 | Utilisateur et contenu de l'image | Pas de `root`, ni Composer, ni tests, ni fixtures, ni `.env` rempli |
| 2 | Refus de démarrer avec un secret absent ou public | Le message dit quoi faire, sans répéter la valeur |
| 3 | Démarrage avec les seules variables documentées, migration | La documentation suffit pour démarrer ; un seul port est publié ; les en-têtes de protection sont là |
| 4 | Compte, connexion, lien, redirection | Un membre et un visiteur font leur parcours, et le clic est compté. Un hôte étranger est refusé |
| 5 | Conteneur « app » supprimé puis recréé : session et compteurs gardés | Le conteneur peut se jeter : rien d'important n'y est |
| 6 | Lecture seule, capacités | Lecture seule, aucune capacité ; le site n'écrit que dans le dossier prévu |
| 7 | Aucune valeur factice de la construction dans le cache | L'image lit bien ses réglages au démarrage |
| 8 | Mot de passe de base avec « @ », « ; » et « % » | Refus expliqué si l'adresse est mal écrite, démarrage si elle est encodée |
| 9 | Base arrêtée, puis redémarrée, en mode worker | Base redémarrée : 60 redirections sans erreur, et les limites tiennent |
| 10 | Derrière un proxy : cookie Secure, adresse du visiteur | Chaque visiteur garde sa propre limite de connexion, et un inconnu ne choisit pas son adresse IP. Un membre se connecte sous l'adresse publique en `https` |
| 11 | Journaux : du JSON, rien du visiteur | Des journaux en JSON, sans rien du visiteur |
| 12 | Traces actives : collecte qui reçoit, puis DNS muet | Traces actives : elles arrivent, et un DNS muet ne ralentit rien |
| 13 | Sauvegarde, restauration, reprise | [`base.sh`](exploitation.md#sauvegarder-la-base) rend les liens et les clics d'avant une mauvaise mise à jour, puis ceux d'après |

### `tests/verifier-pannes.sh`

Lance aussi les outils, provoque des pannes et regarde si le tableau de bord les montre. Il lit les calculs **dans** le fichier du tableau de bord : un panneau cassé fait échouer la CI.

| Étape | Son titre dans le script | Ce qu'elle prouve |
|---|---|---|
| 1 | Au repos | Au repos, les panneaux vivent et rien n'est en alerte |
| 2 | 200 codes inconnus | 200 adresses inconnues : le taux d'erreur reste à 0 |
| 3 | Base arrêtée : de l'erreur à sa cause | Base arrêtée : de l'erreur à la trace, puis au journal |
| 4 | Base redémarrée sous des workers connectés | Base redémarrée : aucune erreur, sans redémarrer le site |
| 5 | Base figée | Base figée : workers occupés, file d'attente, plantages, puis retour seul |
| 6 | Collecte des traces en panne | Collecte arrêtée, DNS muet, collecte figée : le site reste rapide |
| 7 | Rien du visiteur dans Loki ni dans Tempo | Rien du visiteur dans Loki ni dans Tempo |

Les deux scripts ont leur propre projet Compose et leurs propres ports. Ils suppriment tout à la fin, même après un échec ou `Ctrl+C`. `VERIF_ETAPES="3 5"` n'en joue que certaines, `VERIF_GARDER=1` garde les conteneurs pour enquêter.

Un troisième, [tests/comparer-modes.sh](../tests/comparer-modes.sh), mesure la vitesse. Il n'est pas dans la CI : les machines de GitHub sont trop irrégulières pour qu'un seuil ait un sens.

## `publish` : envoyer l'image

Seulement après un `push` sur `main`, et seulement si les deux autres jobs sont verts.

| Étape | Ce qu'elle fait |
|---|---|
| Récupérer l'image testée | Le fichier du job `docker` |
| Charger l'image et vérifier que c'est celle qui a été testée | Compare les identifiants, s'arrête s'ils diffèrent |
| Se connecter à GHCR | Avec un jeton que GitHub crée pour ce job |
| Envoyer l'image du commit | L'étiquette `sha-…`. Trois essais au plus, sans reconstruire |
| Envoyer latest si le commit est la tête de main | Voir ci-dessous |
| Se déconnecter de GHCR | Toujours |

### `latest` et `sha-…`

- **`sha-1a2b3c4`** désigne un commit. Elle ne bouge jamais. C'est celle à utiliser en production.
- **`latest`** désigne la dernière image de `main`. Pratique pour essayer.

Relancer l'exécution d'un **ancien** commit aurait pu remettre `latest` en arrière, sur du vieux code. Le job relit donc la tête de `main` juste avant l'envoi, et n'envoie `latest` que si c'est ce commit.

La règle est prudente, donc `latest` peut être **en retard** :

- Un commit B arrive pendant l'exécution du commit A. A n'est plus la tête : il n'envoie que son étiquette `sha-…`. Si B échoue ou est ignoré, `latest` reste sur l'image d'avant A. Relancer A n'y change rien : il faut un nouveau commit vert.
- Trois commits arrivent de près. Celui du milieu peut ne pas avoir d'image du tout, car GitHub ne garde que la dernière exécution en attente.

Dans tous les cas, `latest` est une image testée. Elle peut être ancienne, jamais fausse.
