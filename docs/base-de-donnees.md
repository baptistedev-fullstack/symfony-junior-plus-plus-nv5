# La base de données

PostgreSQL 16 ([versions.md](versions.md)), avec six tables. Cinq viennent des deux migrations de [src/Migrations/](../src/Migrations/). La sixième, `doctrine_migration_versions`, est tenue par Doctrine : elle retient quelles migrations ont été jouées.

| Table | Rôle | Qui l'écrit |
|---|---|---|
| `member` | Les comptes | La commande `app:member:create` |
| `link` | Les liens courts | [LinkRepository](../src/Repository/LinkRepository.php) |
| `daily_click` | Les clics, par lien et par jour | [ClickCounter](../src/Link/ClickCounter.php), et lui seul |
| `sessions` | Qui est connecté | Symfony |
| `cache_items` | Les compteurs des limites | Symfony |
| `doctrine_migration_versions` | Les migrations jouées | Doctrine |

Les sessions et les compteurs sont d'habitude dans des fichiers. Ici, le conteneur se jette : voir [la fiche 2](formations/02-configurer-par-l-environnement.md#un-conteneur-jetable).

## Les relations

```mermaid
erDiagram
    member ||--o{ link : "possède (owner_id)"
    link ||--o{ daily_click : "compte (link_id)"
```

Un lien a un propriétaire, obligatoire. Aucune suppression en cascade : la base refuse de supprimer un membre qui a des liens, ou un lien qui a des clics. L'application ne supprime d'ailleurs jamais un lien, elle le désactive.

## Les tables, colonne par colonne

Lisez-les vous-même :

```bash
docker compose exec database psql -U app -d app -c '\d link'
```

### `member`

| Colonne | Type | Remarque |
|---|---|---|
| `id` | entier | |
| `email` | `varchar(180)`, unique | L'identifiant de connexion, en minuscules |
| `display_name` | `varchar(80)` | Le nom affiché |
| `password` | `varchar(255)` | Le mot de passe **haché** : on peut le vérifier, pas le relire |

### `link`

| Colonne | Type | Remarque |
|---|---|---|
| `id` | entier | |
| `code` | `varchar(7)`, unique | 7 caractères tirés au hasard, sans ceux qui se confondent (`0` et `O`, `1`, `I` et `l`) : [CodeGenerator](../src/Link/CodeGenerator.php) |
| `target` | `varchar(2048)` | La destination, vérifiée par [SafeTarget](../src/Validator/SafeTarget.php) |
| `active` | booléen | Un lien désactivé répond 404, comme un lien inconnu |
| `created_at` | date et heure | En UTC |
| `owner_id` | entier | Le membre |

Si le code tiré existe déjà, la base le dit (`ON CONFLICT DO NOTHING`), et un autre est tiré, cinq fois au plus. Avec 55 caractères possibles à chaque place, cela n'arrive presque jamais.

Une destination avec des accents est enregistrée sous sa forme technique : `https://exämple.fr` devient `https://xn--exmple-cua.fr`. Un en-tête HTTP n'accepte que des caractères simples ([TargetNormalizer](../src/Link/TargetNormalizer.php)).

### `daily_click`

| Colonne | Type | Remarque |
|---|---|---|
| `link_id` | entier | |
| `day` | date | Un jour de Paris (`Europe/Paris`), et non un jour UTC : sinon les clics de minuit et demi compteraient pour la veille |
| `clicks` | entier | Le total du jour |

La clé est le couple (`link_id`, `day`) : une ligne par lien et par jour. **Rien d'autre sur le visiteur** : ni adresse IP, ni navigateur, ni heure.

Compter paraît simple : lire le total, ajouter un, écrire. Mais deux visiteurs au même instant liraient le même total, et un clic serait perdu. Une seule requête fait tout :

```sql
INSERT INTO daily_click (link_id, day, clicks) VALUES (?, ?, 1)
ON CONFLICT (link_id, day) DO UPDATE SET clicks = daily_click.clicks + 1
```

« Crée la ligne du jour à 1 ; si elle existe, ajoute 1. » PostgreSQL garantit que personne ne passe au milieu. [ClickCounterConcurrencyTest](../tests/Link/ClickCounterConcurrencyTest.php) le vérifie avec huit processus en même temps.

Si le comptage échoue, la redirection a lieu quand même et l'erreur va au journal : perdre un clic est moins grave que perdre un visiteur.

### `sessions` et `cache_items`

Leur format est celui de Symfony. Elles sont créées par la migration, et non à la volée au premier accès : le site n'a ainsi jamais à créer une table lui-même.

## Les données de démonstration

[AppFixtures](../src/DataFixtures/AppFixtures.php) crée deux membres et trois liens pour chacun, dont un désactivé. Elles ne servent qu'au développement : l'image de production n'a pas ce code.

```bash
symfony console doctrine:fixtures:load --no-interaction
```

Cette commande **vide la base** avant de la remplir.
