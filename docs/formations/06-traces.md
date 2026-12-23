# 6. Les traces

## Le besoin

Une redirection a pris 3 secondes. Où sont-elles passées ? Dans PHP ? Dans la base ? Dans laquelle des deux requêtes SQL ? Ni la courbe ni le journal ne le disent.

Une **trace** est le récit d'une seule requête, découpé en étapes chronométrées. Chaque étape s'appelle un **span**. Le premier couvre toute la requête, les autres sont à l'intérieur.

![Une trace dans Grafana : la requête GET app_redirect en erreur, et ses étapes, dont PDO::connect en rouge](captures/panne-1-trace.webp)

Cette trace se lit de haut en bas : la requête `GET app_redirect` a échoué. Dedans, une étape `PDO::connect` a échoué aussi. **PDO** est la partie de PHP qui parle à la base : le site n'a pas pu s'y connecter.

## Le mécanisme : sans toucher au code

On pourrait écrire `commencerEtape()` et `finirEtape()` partout. Personne ne le ferait longtemps. Ici, les étapes viennent de l'**instrumentation automatique** :

1. L'extension PHP `opentelemetry`, ajoutée par le [Dockerfile](../../Dockerfile), permet d'exécuter du code avant et après n'importe quelle fonction.
2. Le paquet `open-telemetry/opentelemetry-auto-symfony` s'en sert pour chronométrer chaque requête, et `open-telemetry/opentelemetry-auto-pdo` pour chaque appel à la base.
3. Le **SDK** (la bibliothèque d'OpenTelemetry) rassemble les étapes et les envoie.

**OpenTelemetry** est un standard : le même format, quel que soit l'outil qui reçoit. Le site ne connaît donc pas Tempo. Il envoie à Alloy, qui transmet.

Les contrôleurs n'ont pas une ligne de plus. Tout se règle par des variables, dans le [Dockerfile](../../Dockerfile) et [compose.observabilite.yaml](../../compose.observabilite.yaml) :

| Variable | Valeur | Pourquoi |
|---|---|---|
| `OTEL_PHP_AUTOLOAD_ENABLED` | `false` dans l'image, `true` avec les outils | Sans outils pour les recevoir, pas de traces |
| `OTEL_TRACES_EXPORTER` | `protected` | L'envoi écrit pour ce projet, voir [la fiche 7](07-surveiller-sans-casser.md) |
| `OTEL_PROPAGATORS` | `none` | Un visiteur pourrait sinon choisir l'identifiant de sa trace, par un en-tête `traceparent` |
| `OTEL_TRACES_SAMPLER_ARG` | `1` | La part des requêtes tracées : toutes |

## Lire une étape SQL

Une requête SQL préparée donne plusieurs étapes : `PDO::prepare`, qui porte le texte SQL, puis `PDOStatement::execute`, qui porte la durée réelle. Le texte ne contient que des `?` à la place des valeurs : `SELECT id, target FROM link WHERE code = ? AND active`. Aucune donnée n'y passe.

Demandez votre lien court, puis l'identifiant de sa trace :

```bash
curl -s -o /dev/null -D - http://127.0.0.1:8080/votre-code | grep -i x-trace-id
```

Dans Grafana, ouvrez « Explorer », choisissez la source Tempo, collez l'identifiant dans la requête et lancez-la.

## Du chiffre à la requête

**Tempo** garde les traces 24 heures. Il fait aussi un travail utile : il calcule la durée de chaque route et l'envoie à Prometheus, avec quelques identifiants **en exemple** (exemplars). Ce sont les losanges du panneau « Durée par route (p95) ». Un clic sur un losange ouvre la trace d'une vraie requête. C'est le pont entre la courbe et le détail.

## La part gardée, et son coût

Tracer coûte : il faut chronométrer, puis envoyer. Mesuré ici, en mode worker, sans panne :

| Part des requêtes tracées | Redirections par seconde | p50 | p95 |
|---|---|---|---|
| toutes | 924 | 8 ms | 16 ms |
| une sur dix | 2 229 | 3 ms | 8 ms |
| aucune | 2 588 | 2 ms | 7 ms |

Conditions : trois passages de 3 000 redirections à huit de front, huit workers, la valeur du milieu ; Apple M3, Docker 29.8.2 avec 8 processeurs, image construite pour cette machine, le 23 décembre 2026. Même méthode que [tests/comparer-modes.sh](../../tests/comparer-modes.sh), dont le tableau de [la fiche 3](03-classique-ou-worker.md) donne 1 011 et 2 986 pour les lignes « toutes » et « aucune », le même jour : d'un essai à l'autre, les chiffres bougent. L'ordre de grandeur reste : tout garder divise le débit par trois environ, en garder une sur dix coûte peu.

Pour une démonstration, tout garder est confortable : la requête que vous venez de faire est là. Sur un site très visité, on en garde une partie. Ajoutez une ligne aux variables de `app` dans `compose.observabilite.yaml`, puis relancez `docker compose up -d --wait` :

```yaml
      OTEL_TRACES_SAMPLER_ARG: "0.1"
```

Deux conséquences :

- **Les panneaux du haut restent justes.** Débit, erreurs et temps de réponse viennent de Caddy, pas des traces.
- **Un lien vers une trace peut être vide.** La réponse et le journal portent toujours un identifiant, même quand la trace n'a pas été gardée.

## Ce qui est retiré avant d'être rangé

L'instrumentation automatique note beaucoup de choses, dont le navigateur du visiteur et l'adresse complète avec ce qui suit « ? ». Alloy les supprime ([config.alloy](../../observabilite/config.alloy)), ainsi que les messages d'erreur, qui sont des textes libres. Le journal garde le détail de l'erreur, et le même identifiant y mène.

Il remplace aussi une méthode HTTP inventée par « méthode inconnue ». Sans cela, un robot qui invente des méthodes créerait autant de courbes dans Prometheus.

## Les limites

- **Une trace peut se perdre.** L'envoi est abandonné au bout de 0,2 seconde, sans nouvel essai. Vu une fois pendant la construction du projet : 199 traces reçues pour 200 requêtes. Cela ne s'est pas reproduit sur les 6 600 suivantes.
- **Pas de trace sans réponse de PHP.** Une 503 de la file d'attente est écrite par FrankenPHP : elle est au journal, sans identifiant.
- **Une requête bloquée n'a pas encore de trace.** Elle apparaît quand la requête finit.

## Où le voir

| Ce que vous cherchez | Où |
|---|---|
| Les réglages | [Dockerfile](../../Dockerfile), [compose.observabilite.yaml](../../compose.observabilite.yaml) |
| Le branchement de l'envoi au SDK | [TelemetryRegistrar](../../src/Telemetry/TelemetryRegistrar.php), et `extra.spi` dans [composer.json](../../composer.json) |
| Ce qu'Alloy retire | [observabilite/config.alloy](../../observabilite/config.alloy) |
| Le rangement et les durées par route | [observabilite/tempo.yaml](../../observabilite/tempo.yaml) |
| Les liens entre les trois outils | [observabilite/grafana/sources.yaml](../../observabilite/grafana/sources.yaml) |

## À retenir

- Mesure : combien. Journal : pourquoi. Trace : où est passé le temps.
- Une trace est une requête, un span est une étape.
- L'instrumentation automatique évite d'écrire du code, et note plus que voulu : il faut trier.
- Garder toutes les traces a un prix. Mesurez-le avant de choisir la part.
