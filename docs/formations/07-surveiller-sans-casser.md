# 7. Surveiller sans casser

## Le besoin

On surveille un site pour qu'il marche mieux. Ce serait un comble qu'il tombe **à cause** de la surveillance. C'est pourtant ce qui arrive avec les réglages habituels.

L'essai qui a décidé de ce niveau : le site envoie ses traces avec l'exporteur standard d'OpenTelemetry (un **exporteur** est le code qui envoie). On arrête l'outil qui les reçoit. Résultat : **environ 20 secondes par requête**. Le site n'avait aucun problème. Il passait son temps à essayer de raconter chaque visite.

Pourtant, la réponse part **avant** l'envoi de la trace. Mais le worker, lui, reste occupé jusqu'à la fin de l'envoi. Il ne prend pas le visiteur suivant, qui attend à sa place.

La règle qui en découle : **le site ne dépend de rien de ce qui le surveille**. Il démarre sans, il répond sans, il ne ralentit pas quand la surveillance tombe.

## Trois protections pour les traces

L'exporteur du projet est [ProtectedSpanExporter](../../src/Telemetry/ProtectedSpanExporter.php). Il entoure l'exporteur standard et y ajoute peu de chose.

### Un délai très court

L'envoi dure 0,2 seconde au plus, sans nouvel essai. Les réglages d'origine sont de 10 secondes, avec trois nouveaux essais. Une trace n'est pas une commande de client : on accepte de la perdre.

Le réglage est dans [ProtectedSpanExporterFactory](../../src/Telemetry/ProtectedSpanExporterFactory.php). Il a caché un piège : quand le **DNS** (le service qui traduit un nom en adresse) ne répond pas, curl attendait la fin de sa recherche, soit 8 secondes, malgré le délai. L'option `CURLOPT_QUICK_EXIT` règle ce cas.

### Une pause

0,2 seconde à chaque requête, c'est encore trop. Après un échec, l'exporteur fait donc une **pause de 30 secondes** : il n'essaie plus. Une panne n'occupe donc plus chaque worker que 0,2 seconde par demi-minute, au lieu de 0,2 seconde à chaque requête.

Les traces de cette période sont **perdues**, pas mises de côté : les garder remplirait la mémoire d'un site déjà en difficulté. Une ligne au journal le dit :

```text
OpenTelemetry: [warning] Envoi des traces impossible (TransportException), nouvel essai dans 30 secondes.
```

### L'envoi forcé

En mode worker, PHP ne s'arrête pas entre deux requêtes. Le SDK attendait donc la requête suivante pour finir d'envoyer la trace. Sans trafic, la dernière requête, celle qui intéresse, restait invisible. [Kernel::terminate()](../../src/Kernel.php) force l'envoi à la fin de chaque requête.

## Ce que ça donne

200 redirections par série, à huit de front, seize workers, sur un Mac M3 (image arm64) :

| Situation | 95 % des réponses en moins de | La plus lente | Traces reçues |
|---|---|---|---|
| Tout va bien | 16 ms | 47 ms | 200 sur 200 |
| Alloy figé, juste après | 31 ms | 165 ms | 16 sur 200 |
| Alloy figé, pendant la pause | 7 ms | 10 ms | 0 |
| Alloy revenu | 23 ms | 43 ms | 200 sur 200 |
| Alloy arrêté, juste après | 18 ms | 172 ms | 0 |
| Le DNS ne répond pas | 20 ms au plus | 184 ms | sans objet |

Toutes les réponses étaient des redirections réussies. À comparer aux 20 secondes du début.

L'étape 6 de [tests/verifier-pannes.sh](../../tests/verifier-pannes.sh) rejoue ces pannes à chaque changement du code. Elle vérifie aussi que des envois ont **vraiment** été tentés : un site qui n'envoie rien est toujours rapide, et ne prouve rien.

## Et les mesures, et les journaux ?

Chacun est protégé par sa façon de voyager :

- **Les mesures** : le site n'envoie rien, c'est Prometheus qui vient lire. S'il s'arrête, personne ne vient, et c'est tout.
- **Les journaux** : Docker les envoie en UDP, qui n'attend pas de réponse. Le site ne sait même pas si Alloy existe.

## Pourquoi pas le socket de Docker

La plupart des guides donnent à l'outil de collecte l'accès à `/var/run/docker.sock`. C'est la porte de commande de Docker : par elle, on lit les journaux de tous les conteneurs, sans rien régler. Pratique, et dangereux.

Voyez ce que montre une simple lecture, sans rien modifier :

```bash
docker inspect junior-plus-plus-nv5-prod-app-1 --format '{{range .Config.Env}}{{println .}}{{end}}' | grep -E 'APP_SECRET|DATABASE_URL' | cut -c1-20
```

`APP_SECRET` et le mot de passe de la base sont là, en clair (la commande coupe la fin). L'outil les verrait pour **tous** les conteneurs de la machine, y compris ceux d'autres projets. Et avec le droit d'écrire, il pourrait lancer un conteneur qui lit tout le disque.

Aucun conteneur de ce projet ne reçoit ce fichier : [ObservabilityConfigTest](../../tests/Docker/ObservabilityConfigTest.php) le vérifie. Docker **pousse** les lignes du site vers Alloy ; Alloy ne **tire** rien. Il ne voit que ce qu'on lui envoie.

## Le gardien entre Grafana et les données

Grafana est ici sans mot de passe. Il transmet à ses sources les demandes du visiteur, quelles qu'elles soient. Or une simple lecture de `/ingester/shutdown` **arrête Loki**. Une page web malveillante, ouverte dans le même navigateur, aurait pu la provoquer comme on charge une image.

Le service `sources` se place donc entre les deux. C'est un petit serveur Caddy, avec une **liste fermée** : les adresses de lecture dont Grafana a besoin passent, tout le reste reçoit une 403. Voir [observabilite/Caddyfile](../../observabilite/Caddyfile). Essayez depuis Grafana :

```bash
docker compose exec grafana curl -s -o /dev/null -w '%{http_code}\n' http://sources:3100/ingester/shutdown
docker compose exec grafana curl -s -o /dev/null -w '%{http_code}\n' http://sources:3100/loki/api/v1/labels
```

403, puis 200. Une liste d'interdits aurait laissé passer l'adresse à laquelle personne n'a pensé. Le revers : une nouvelle version de Grafana peut demander une adresse de plus. Le signe sera une 403 de `sources`.

## Ce qui reste imparfait

- **Pendant une panne de la collecte, on est aveugle.** Traces perdues, et les journaux écrits pendant un arrêt d'Alloy manquent dans Loki. `docker compose logs app` les a.
- **En mode classique, la pause ne sert à rien** : elle est oubliée avec le reste à la fin de chaque requête. Alloy figé, 95 % des réponses arrivent en moins de 186 ms, contre 48 ms d'ordinaire. Avec un DNS muet et beaucoup de trafic, le programme monte à 600 ou 700 fils d'exécution, puis les rend.
- **Un cas rare n'est pas couvert** : une collecte qui répond « d'accord », puis envoie sa réponse au compte-gouttes. L'envoi compte comme réussi, donc pas de pause : 0,2 seconde par requête.
- **Sans limite de taille**, Loki et Tempo effacent après 24 heures mais ne bornent pas leur place sur le disque. Prometheus s'arrête à 24 heures ou 1 Go. Ses calculs sont bornés aussi, car un visiteur de Grafana peut en demander d'énormes.
- **Les outils prennent de la mémoire** : 0,8 à 1 Go en tout, mesuré avec `docker stats` sur un Mac M3.

## Où le voir

| Ce que vous cherchez | Où |
|---|---|
| Le délai, la pause | [src/Telemetry/](../../src/Telemetry/), [ProtectedSpanExporterTest](../../tests/Telemetry/ProtectedSpanExporterTest.php) |
| L'envoi forcé | [src/Kernel.php](../../src/Kernel.php) |
| Les réseaux, l'absence de socket | [compose.observabilite.yaml](../../compose.observabilite.yaml) |
| Le gardien | [observabilite/Caddyfile](../../observabilite/Caddyfile) |

## À retenir

- Demandez toujours : que fait mon site quand l'outil de surveillance tombe ? Puis essayez.
- Arrêté et figé sont deux pannes différentes. Un outil arrêté refuse vite ; un outil figé fait attendre.
- Mieux vaut perdre une trace qu'un visiteur.
- Un outil de surveillance voit beaucoup : donnez-lui le moins possible.
