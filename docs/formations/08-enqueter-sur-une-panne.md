# 8. Enquêter sur une panne

Trois pannes, à provoquer vous-même, puis à retrouver dans Grafana comme si vous n'en connaissiez pas la cause. Comptez trois quarts d'heure. Rien n'est abîmé : chaque panne se répare par une commande.

La méthode est toujours la même :

1. **Les mesures** : qu'est-ce qui a changé, et depuis quand ?
2. **Une requête** : prendre un exemple précis, ouvrir sa trace.
3. **Le journal** de cette requête : lire la cause.
4. **Réparer**, puis vérifier que les courbes reviennent.

## Préparer

**1. Démarrez le site et ses outils** en suivant le [README](../../README.md#démarrage-avec-limage-publiée), jusqu'à la création d'un lien court. Gardez ce terminal : c'est celui des **commandes**. Il doit avoir reçu la ligne `export COMPOSE_ENV_FILES=…`.

**2. Réduisez le nombre de workers à quatre.** FrankenPHP en lance d'habitude deux par processeur. Avec quatre, les courbes seront les mêmes chez vous qu'ici, et une petite panne suffit à les occuper tous.

```bash
echo 'FRANKENPHP_CONFIG=worker ./public/index.php 4' >> ../raccourcisseur.env
docker compose up -d --wait
```

**3. Ouvrez un second terminal**, celui des **visiteurs**. Remplacez `votre-code` par le code de votre lien, puis lancez cette boucle : huit visiteurs suivent le lien en même temps, attendent une seconde, et recommencent.

```bash
LIEN=http://127.0.0.1:8080/votre-code
while true; do date +%T; seq 8 | xargs -P 8 -I{} curl -s -o /dev/null -m 10 -w '%{http_code}\n' "$LIEN" | sort | uniq -c; sleep 1; done
```

Chaque vague affiche l'heure et les réponses reçues :

```text
22:13:40
   8 302
22:13:41
   8 302
```

Huit fois 302 : huit redirections. Laissez tourner. `Ctrl+C` l'arrêtera à la fin.

**4. Ouvrez Grafana** sur <http://127.0.0.1:3000>. Le tableau « Exploitation » s'affiche. Attendez deux minutes, pour voir à quoi ressemble un site en bonne santé. C'est l'étape qu'on oublie toujours : **on ne reconnaît une panne que si l'on connaît l'état normal**.

![Le tableau de bord d'un site en bonne santé : environ sept requêtes par seconde, aucune erreur, quatre workers dont aucun n'est occupé longtemps](captures/tableau-de-bord.webp)

Un peu plus de sept requêtes par seconde, 0 % d'erreurs, quatre workers, aucune file d'attente. La marche dans le panneau des workers, de seize à quatre, est votre réglage du point 2. Le pic de durée à gauche est votre connexion au site : vérifier un mot de passe est lent, exprès.

## Panne 1 : la base est arrêtée

### Provoquer

Dans le terminal des commandes :

```bash
docker compose stop database
```

Les visiteurs reçoivent aussitôt des erreurs :

```text
22:14:29
   8 302
22:14:30
   8 500
```

Attendez trente secondes, puis oubliez ce que vous venez de faire.

### 1. Les mesures

![Le tableau de bord, base arrêtée : le panneau des erreurs monte à près de 100 %, les autres restent calmes](captures/panne-1-tableau.webp)

- Le panneau « % d'erreurs 5xx » monte à près de 100 %. L'heure du début se lit sur la courbe.
- Le panneau « Workers occupés / total » reste calme, et la file d'attente aussi. Un pic d'un seul point peut apparaître : huit visiteurs arrivent ensemble devant quatre workers.

Le site n'est donc pas débordé. Il répond vite, mais il répond une erreur. **Quelque chose dont il a besoin refuse.**

### 2. Une requête

Descendez au panneau « Durée par route (p95) ». Les losanges sont de vraies requêtes. Cliquez sur un losange **après le début de la panne**, près de la courbe `GET app_redirect`. Une bulle s'ouvre, avec le lien « Voir la trace ». Si elle ne contient pas `STATUS_CODE_ERROR`, prenez-en un autre : c'était peut-être le contrôle de santé, qui n'a pas besoin de la base.

![La bulle d'un losange de la courbe : route app_redirect, statut STATUS_CODE_ERROR, et le lien Voir la trace](captures/panne-1-losange.webp)

Cliquez sur « Voir la trace ».

![La trace de la requête en erreur : l'étape PDO::connect est marquée en rouge](captures/panne-1-trace.webp)

L'étape `PDO::connect` est en rouge : le site n'arrive pas à **se connecter** à la base. Le code n'est pas en cause, ni une requête SQL mal écrite.

### 3. Le journal

Cliquez sur l'étape `PDO::connect`, puis sur « Journaux associés ». Grafana ouvre, à droite, les lignes de cette requête et d'aucune autre. Il y en a deux : l'accès, vu par Caddy, et l'erreur de Symfony.

![Les journaux de cette requête : l'erreur critique de Symfony, avec le message could not translate host name "database" to address](captures/panne-1-journal.webp)

Pour y voir clair, fermez le volet de gauche (bouton « Fermer »), puis descendez jusqu'à la ligne marquée `CRIT`. Lisez son `message` :

```text
could not translate host name "database" to address
```

Le nom `database` n'existe plus sur le réseau : le conteneur de la base est arrêté.

### 4. Réparer

```bash
docker compose ps --all database
docker compose start database
```

La première commande confirme : `Exited`. Après la seconde, les visiteurs retrouvent leurs 302 en quelques secondes, et la courbe rouge redescend. Le site n'a pas été redémarré : il a rouvert ses connexions seul.

## Panne 2 : la base est figée

Une base **arrêtée** refuse tout de suite. Une base **figée** ne dit rien. C'est plus rare, et bien plus grave.

### Provoquer

Attendez que les courbes soient revenues à la normale, puis :

```bash
docker compose pause database
```

Regardez les visiteurs pendant une minute :

```text
22:17:57
   4 000
   4 503
22:18:08
   8 503
22:18:15
   8 503
```

La première vague est la plus instructive. Quatre visiteurs n'ont **aucune réponse** (`000`) : ils tiennent les quatre workers, et `curl` abandonne après 10 secondes. Les quatre autres reçoivent une 503 après 5 secondes d'attente. Ensuite, plus personne n'est servi.

Le site entier est touché, même une page qui ne touche pas à la base :

```bash
curl -s -o /dev/null -w '%{http_code} en %{time_total} s\n' http://127.0.0.1:8080/sante/vivant
```

```text
503 en 5.004327 s
```

Personne ne l'a prise en charge : après 5 secondes d'attente, elle est refusée comme les autres.

### 1. Les mesures

![Le tableau de bord, base figée : quatre workers occupés sur quatre, une file d'attente, un temps de réponse à dix secondes](captures/panne-2-tableau.webp)

Comparez avec la panne 1. Le taux d'erreur monte aussi, mais l'essentiel est ailleurs :

- Le panneau « Workers occupés / total » montre quatre workers sur quatre, sans retomber.
- Le panneau « File d'attente » n'est plus à zéro.
- Le panneau « Requêtes/s » s'effondre.
- Le p95 monte à 10 secondes et n'ira pas plus haut : c'est la dernière case de l'histogramme ([fiche 4](04-mesures.md#lire-un-percentile)).

Le site ne refuse pas : il **attend**. La question devient : qu'attend-il ?

### 2. Une requête

Cherchez une trace de la panne : il n'y en a pas. Une trace part à la fin de la requête, et ces requêtes ne finissent pas. Dans le panneau « Dernières erreurs (journaux) », il n'y a que des 503 écrites par Caddy, sans identifiant de trace, car PHP ne les a jamais vues.

**L'absence de trace est un indice** : les requêtes sont encore en cours. Le site n'a qu'un seul fournisseur, la base. Demandez son état :

```bash
docker compose ps database
```

`(Paused)` : trouvé. Au bout d'une minute environ, `docker compose ps` montre aussi le site `unhealthy` : son contrôle de vie attend un worker, comme tout le monde.

### 3. Réparer, puis lire la preuve

Laissez passer au moins 40 secondes depuis le début de la panne, puis :

```bash
docker compose unpause database
```

Les requêtes bloquées finissent d'un coup, et **leurs traces arrivent enfin**. Dans le panneau « Requêtes lentes (traces) », quatre lignes durent à peu près le temps de votre panne. Cliquez sur l'identifiant de l'une d'elles, au début du texte.

![La trace d'une requête restée bloquée : l'étape PDOStatement::execute occupe presque toute la durée](captures/panne-2-trace.webp)

L'étape `PDOStatement::execute` occupe presque tout : le temps n'a pas été passé dans PHP, mais à attendre la réponse de la base. L'étape juste au-dessus, `PDO::prepare`, donne le texte SQL.

Ces quatre requêtes ont fini en erreur 500, et le panneau « Plantages de workers » a bougé. PHP a une limite de 30 secondes par requête, mais il ne peut la vérifier que lorsque la base lui rend la main. À ce moment, il est trop tard : il arrête le worker, et FrankenPHP en relance un. « Journaux associés » le confirme :

```text
Maximum execution time of 30 seconds exceeded
```

Avec un gel plus court que 30 secondes, ces visiteurs auraient eu leur redirection, en retard, et aucun worker n'aurait planté. Le détail est dans [la fiche 3](03-classique-ou-worker.md#piège-4--tous-les-workers-attendent).

## Panne 3 : la surveillance est en panne

La plus trompeuse : le site va très bien. C'est le tableau de bord qui ment par omission.

### Provoquer

Une fois les courbes revenues à la normale :

```bash
docker compose stop alloy
```

Les visiteurs ne remarquent rien :

```text
22:22:21
   8 302
22:22:22
   8 302
```

### 1. Les mesures

Attendez une minute.

![Le tableau de bord, Alloy arrêté : le débit continue, sans erreur, mais la durée par route affiche aucune trace](captures/panne-3-tableau.webp)

- Le panneau « Requêtes/s » continue, sans erreur. Le site est donc en marche, et servi.
- Le panneau « Durée par route (p95) » passe à la ligne blanche « aucune trace », tout à droite, et plus aucun losange n'arrive. (Les bosses précédentes sont vos deux premières pannes.)

Deux panneaux se contredisent : l'un voit des requêtes, l'autre non. Ils n'ont pas la même source. Le premier lit Caddy directement. Le second a besoin des traces, qui passent par Alloy. **C'est la collecte qui est coupée, pas le site.**

### 2. Le journal, sans Grafana

Inutile de chercher dans « Dernières erreurs (journaux) » : les journaux passent aussi par Alloy. Docker, lui, garde toujours sa copie :

```bash
docker compose logs --no-log-prefix --since 2m app | grep -o 'Envoi des traces impossible.*secondes' | tail -1
docker compose ps --all alloy
```

```text
Envoi des traces impossible (TransportException), nouvel essai dans 30 secondes
```

Le site a essayé, a renoncé, et fait une pause au lieu de ralentir ses visiteurs. C'est tout l'objet de [la fiche 7](07-surveiller-sans-casser.md).

### 3. Réparer

```bash
docker compose start alloy
```

Les traces reviennent dans la demi-minute : chaque worker finit sa pause avant de réessayer. Le trou, lui, reste dans les courbes. Les traces et les journaux de cette période sont perdus pour Grafana.

## Ranger

Arrêtez la boucle des visiteurs avec `Ctrl+C`. Ouvrez `../raccourcisseur.env`, retirez la ligne `FRANKENPHP_CONFIG`, puis :

```bash
docker compose up -d --wait
```

## Reconnaître les trois pannes

| | Base arrêtée | Base figée | Surveillance arrêtée |
|---|---|---|---|
| Visiteurs | Erreur 500 immédiate | Rien, ou 503 après 5 secondes | Aucun effet |
| Erreurs 5xx | Presque 100 % | Montent après quelques secondes | 0 % |
| Workers occupés | Non, sauf un pic bref | Tous | Non |
| File d'attente | Vide, sauf un pic bref | Remplie | Vide |
| Traces | Présentes, en rouge | Absentes, puis très longues | Absentes |
| La cause se lit dans | Le journal de la requête | L'état du conteneur, puis la trace | Le journal de Docker |

## Où le voir

Un script provoque ces pannes et d'autres, puis vérifie que chaque panneau les montre : [tests/verifier-pannes.sh](../../tests/verifier-pannes.sh). Il tourne à chaque passage de la CI ([ci-cd.md](../ci-cd.md)). Les panneaux sont dans [exploitation.json](../../observabilite/grafana/exploitation.json), les liens entre les outils dans [sources.yaml](../../observabilite/grafana/sources.yaml).

## À retenir

- D'abord l'ensemble, puis un exemple, puis sa cause. Pas l'inverse.
- Une erreur rapide accuse un refus ; une attente accuse un silence.
- L'absence d'une information en est une.
- Quand deux panneaux se contredisent, demandez-vous d'où vient chacun.
