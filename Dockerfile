# Quatre cibles. Sans --target, la dernière (production) est construite.
#   base       : FrankenPHP, les extensions PHP et le Caddyfile, communs aux trois autres ;
#   dev        : Composer, dépendances de développement, tests, pcov (développement et CI) ;
#   build      : construit le site (Composer sans les paquets de développement, assets compilés, cache chauffé) ;
#   production : ne garde que ce qui fait tourner le site, sous un utilisateur sans privilège.
#
# Base épinglée par digest (l'index multi-architecture) : une étiquette peut être repoussée. L'étiquette correspondante :
# dunglas/frankenphp:1.14.3-php8.5.14-trixie
FROM dunglas/frankenphp@sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb AS base

# intl : formats et traductions de Symfony. pdo_pgsql : le pilote de PostgreSQL. opcache : le code compilé gardé en mémoire.
# opentelemetry : les traces ; installée mais inactive, l'environnement l'active (OTEL_PHP_AUTOLOAD_ENABLED, cible « production »).
RUN install-php-extensions intl pdo_pgsql opcache opentelemetry

# L'image de base donne au binaire le droit d'écouter sur un port inférieur à 1024 (cap_net_bind_service). Un binaire qui porte une
# capacité refuse de démarrer sous « no-new-privileges » ou « cap_drop: ALL » : on la retire. Le site écoute sur 8080, sans besoin d'elle.
RUN setcap -r /usr/local/bin/frankenphp

COPY docker/Caddyfile /etc/frankenphp/Caddyfile

WORKDIR /app


# Développement et CI : dépendances de développement, tests et pcov (mesure de couverture). Reste en root : l'image ne sert qu'à travailler.
FROM base AS dev

RUN install-php-extensions @composer zip pcov

COPY . /app

RUN composer install --no-interaction --prefer-dist


# Construction de la production. Composer reste ici : seul /app (dépendances, code, assets, cache chauffé) passe à la cible finale.
FROM base AS build

RUN install-php-extensions @composer zip

# Les dépendances d'abord : cette couche ne change que si composer.lock change.
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader

# Seulement ce que le site exécute : ni tests, ni outils, ni fichiers .env du dépôt.
COPY assets assets
COPY bin bin
COPY config config
COPY docker/entrypoint.sh docker/verifier-environnement.php docker/php-prod.ini docker/
COPY importmap.php ./
COPY public public
COPY src src
COPY templates templates
COPY translations translations

# Les fixtures chargent des comptes de démonstration avec un mot de passe public : elles n'ont rien à faire en production.
# Leur paquet, doctrine/doctrine-fixtures-bundle, est une dépendance de développement.
RUN rm -r src/DataFixtures

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    APP_SHARE_DIR=var/share

# Le .env du dépôt n'est pas copié : il contient des valeurs de développement. Symfony veut pourtant un fichier .env, on en crée un
# vide, et chaque valeur vient de l'environnement du conteneur.
RUN touch .env \
    && composer dump-autoload --no-dev --classmap-authoritative --no-interaction

# Les assets sont compilés (empreintes dans les noms de fichiers) dans public/assets : en production, rien ne les sert à la volée.
# Le cache est chauffé ici, avec des valeurs de construction qui ne ressemblent à aucune vraie (toutes contiennent « construction-nv5 »).
# Symfony 8.2 résout certaines variables à la compilation du conteneur : si l'une d'elles s'y figeait, le conteneur démarrerait avec
# la valeur de construction. L'étape 7 de tests/verifier-image.sh cherche « construction-nv5 » dans /app (le code, le cache, les assets).
RUN set -e; \
    export APP_SECRET=secret-construction-nv5-0123456789 \
        DATABASE_URL='postgresql://construction-nv5:construction-nv5@construction-nv5.invalid:5432/construction-nv5?serverVersion=16&charset=utf8' \
        DEFAULT_URI=http://construction-nv5.invalid; \
    php bin/console importmap:install; \
    php bin/console asset-map:compile; \
    php bin/console cache:warmup

# Rien de ce que l'utilisateur de l'image (10001) ne possède ne doit être modifiable par lui : les recettes de Symfony laissent
# config/reference.php et config/schema.json en 0666. Personne d'autre que root n'écrit dans /app (le système de fichiers est en lecture seule de toute façon).
RUN chmod -R go-w /app


FROM base AS production

# En-têtes du noyau, venus de l'image de base : Debian en a corrigé les failles après sa construction. À retirer quand une
# base plus récente les contient.
RUN apt-get update \
    && apt-get install --yes --no-install-recommends --only-upgrade linux-libc-dev \
    && rm -rf /var/lib/apt/lists/*

# 10001 : un identifiant sans compte connu sur la machine hôte, loin des identifiants habituels (1000 et suivants).
RUN useradd --uid 10001 --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin app \
    && chown -R 10001:10001 /data /config \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    APP_SHARE_DIR=var/share \
    FRANKENPHP_CONFIG="worker ./public/index.php"

# Les traces, coupées par défaut. Pour les envoyer : OTEL_PHP_AUTOLOAD_ENABLED=true et OTEL_EXPORTER_OTLP_ENDPOINT (http://alloy:4318, par exemple).
#   OTEL_TRACES_EXPORTER=protected : src/Telemetry/ProtectedSpanExporter.php. L'exporteur habituel (otlp) ferait attendre chaque requête
#     quand la collecte est en panne ;
#   OTEL_PROPAGATORS=none : un visiteur ne choisit pas l'identifiant de trace (en-tête traceparent) ;
#   OTEL_TRACES_SAMPLER_ARG : la part des requêtes tracées, de 0 à 1.
ENV OTEL_PHP_AUTOLOAD_ENABLED=false \
    OTEL_TRACES_EXPORTER=protected \
    OTEL_METRICS_EXPORTER=none \
    OTEL_LOGS_EXPORTER=none \
    OTEL_PROPAGATORS=none \
    OTEL_TRACES_SAMPLER=parentbased_traceidratio \
    OTEL_TRACES_SAMPLER_ARG=1 \
    OTEL_SERVICE_NAME=raccourcisseur

COPY --from=build /app/docker/php-prod.ini $PHP_INI_DIR/conf.d/zz-php-prod.ini
COPY --from=build /app /app

USER 10001

EXPOSE 8080

# Le contrôle « vivant » : PHP répond, sans la base.
HEALTHCHECK --interval=15s --timeout=5s --start-period=20s --retries=3 \
    CMD ["curl", "--fail", "--silent", "--max-time", "4", "--output", "/dev/null", "http://127.0.0.1:8080/sante/vivant"]

# Avant le serveur : l'environnement est contrôlé (docker/verifier-environnement.php), puis l'entrée de l'image FrankenPHP lance ce
# qu'on lui donne. Le CMD reprend celui de l'image FrankenPHP, que ENTRYPOINT efface.
ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]
