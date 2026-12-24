#!/bin/sh
# Entrée du conteneur : contrôle l'environnement de production, puis lance ce qu'on lui donne (le serveur par défaut, ou une commande
# comme « php bin/console … »). Un conteneur mal configuré s'arrête ici, avec la raison, au lieu de répondre 500.
set -eu

cd /app

php /app/docker/verifier-environnement.php

exec docker-php-entrypoint "$@"
