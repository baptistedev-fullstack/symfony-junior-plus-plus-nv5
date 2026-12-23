<?php

// Usage : php docker/verifier-environnement.php
//
// Code 1, avec une phrase par problème sur la sortie d'erreur, si :
//   - APP_SECRET, DATABASE_URL, APP_CACHE_DSN ou DEFAULT_URI est vide ou absent ;
//   - APP_SECRET vaut une valeur écrite dans le dépôt (publique) ou fait moins de 32 octets ;
//   - DATABASE_URL ne s'analyse pas : le plus souvent, un caractère spécial du mot de passe n'est pas encodé ;
//   - APP_CACHE_DSN n'est pas un DSN PDO « pgsql: » (le seul format que cache.default_provider accepte pour PostgreSQL) fait de segments
//     « nom=valeur » séparés par « ; » : noms host, port, dbname, user, password et sslmode, chacun une fois au plus, valeurs sans espace,
//     apostrophe ni barre oblique inverse. PDO coupe le DSN à chaque « ; » : un mot de passe qui en contient serait lu comme d'autres
//     paramètres (et un morceau en irait au journal). Le remède : un DSN sans password=… et la variable PGPASSWORD ;
//   - DEFAULT_URI ne commence pas par http:// ou https:// ; DATABASE_URL n'est pas une adresse postgresql:// ;
//   - SYMFONY_TRUSTED_PROXIES contient un sous-réseau « /0 » (toutes les adresses de confiance : n'importe qui choisirait son adresse IP) ;
//   - DEFAULT_URI est en https et SYMFONY_TRUSTED_PROXIES est vide : l'image ne parle que HTTP, donc un site en https est derrière un proxy.
//     Non déclaré, Symfony verrait l'adresse du proxy pour tous les visiteurs : une seule limite de connexion par adresse IP pour tous,
//     et un cookie de session sans « Secure ».
// Aucune valeur n'est jamais écrite dans un message : ni le secret, ni le mot de passe de la base.
// Ce fichier n'a besoin ni de Composer ni de Symfony : il tourne avant eux.

/** Les APP_SECRET écrits dans les fichiers .env commités du dépôt : publics. tests/Docker/VerifyEnvironmentTest.php les relit dans le dépôt. */
const SECRETS_DU_DEPOT = [
    '29243fb1cf8e70887e182944da2657cb', // .env.dev
    '$ecretf0rt3st', // .env.test
];

const CONSEIL_CACHE = 'donnez un APP_CACHE_DSN sans password=… et le mot de passe par la variable PGPASSWORD.';

const CONSEIL_MOT_DE_PASSE = 'Un caractère spécial du mot de passe doit être encodé, par exemple %40 pour @.';

/** Une valeur lue dans l'environnement du processus ; null si elle est absente, vide ou n'est pas du texte. */
function valeur(string $nom): ?string
{
    $valeur = getenv($nom);

    return \is_string($valeur) && '' !== $valeur ? $valeur : null;
}

/** La raison pour laquelle l'adresse de la base ne s'analyse pas, ou null si elle s'analyse. */
function probleme_adresse_de_base(string $adresse): ?string
{
    if (1 !== preg_match('~^[a-z][a-z0-9+.-]*://([^/?#]*)(.*)\z~is', $adresse, $morceaux)) {
        return 'ce n\'est pas une adresse de la forme postgresql://utilisateur:motdepasse@serveur:5432/base. '.CONSEIL_MOT_DE_PASSE;
    }
    [, $autorite, $reste] = $morceaux;
    if (1 !== preg_match('~^postgres(?:ql)?://~i', $adresse)) {
        return 'l\'adresse doit commencer par postgresql://. '.CONSEIL_MOT_DE_PASSE;
    }

    $arobase = strrpos($autorite, '@');
    $identifiants = false === $arobase ? '' : substr($autorite, 0, $arobase);
    $serveur = false === $arobase ? $autorite : substr($autorite, $arobase + 1);

    // Les caractères permis dans un identifiant (RFC 3986) : « @ », « / », « ? » et « # » doivent être écrits « %40 », « %2F »…
    // Le premier « : » sépare l'utilisateur du mot de passe ; un « % » doit être suivi de deux chiffres hexadécimaux.
    if (1 !== preg_match('/^(?:[A-Za-z0-9._~!$&\'()*+,;=:-]|%[0-9A-Fa-f]{2})*\z/', $identifiants) || str_contains($reste, '@')) {
        return 'l\'utilisateur ou le mot de passe contient un caractère qui doit être encodé. '.CONSEIL_MOT_DE_PASSE;
    }

    if (1 !== preg_match('/^(?:\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._-]+)(?::([0-9]+))?\z/', $serveur, $hote)) {
        return 'le serveur ou le port n\'est pas valable. '.CONSEIL_MOT_DE_PASSE;
    }
    if (isset($hote[1]) && ((int) $hote[1] < 1 || (int) $hote[1] > 65535)) {
        return 'le port n\'est pas valable. '.CONSEIL_MOT_DE_PASSE;
    }

    return null;
}

/** La raison pour laquelle le DSN du cache n'est pas accepté, ou null. Ne cite jamais une valeur. */
function probleme_dsn_du_cache(string $dsn): ?string
{
    if (!str_starts_with($dsn, 'pgsql:')) {
        return 'doit commencer par « pgsql: » (par exemple pgsql:host=database;port=5432;dbname=app;user=app). Si le mot de passe contient un « ; » : '.CONSEIL_CACHE;
    }
    $vus = [];
    foreach (explode(';', substr($dsn, \strlen('pgsql:'))) as $segment) {
        if (1 !== preg_match('/^(host|port|dbname|user|password|sslmode)=[^\s\'\\\\]+\z/', $segment, $morceaux)) {
            return 'n\'est pas un DSN « pgsql: » valable : ce doit être une suite de « nom=valeur » séparés par « ; » (noms permis : host, port, dbname, user, password, sslmode ; valeurs sans espace, '
                .'apostrophe ni barre oblique inverse). Un « ; » dans le mot de passe coupe le DSN : '.CONSEIL_CACHE;
        }
        if (isset($vus[$morceaux[1]])) {
            return 'répète un paramètre du DSN « pgsql: ». Un « ; » dans le mot de passe coupe le DSN : '.CONSEIL_CACHE;
        }
        $vus[$morceaux[1]] = true;
    }

    return null;
}

$problemes = [];

foreach (['APP_SECRET', 'DATABASE_URL', 'APP_CACHE_DSN', 'DEFAULT_URI'] as $nom) {
    if (null === valeur($nom)) {
        $problemes[$nom] = 'est absente ou vide.';
    }
}

// Jugé sans les espaces autour : « valeur-publique␣ » n'est pas un autre secret.
$secret = valeur('APP_SECRET');
$secret = null === $secret ? null : trim($secret);
if (null !== $secret) {
    if (\in_array($secret, SECRETS_DU_DEPOT, true)) {
        $problemes['APP_SECRET'] = 'vaut une valeur écrite dans le dépôt, donc publique : tirez-en une au hasard (openssl rand -hex 32).';
    } elseif (\strlen($secret) < 32) {
        // strlen() compte des octets, comme la signature des sessions et des jetons.
        $problemes['APP_SECRET'] = 'fait moins de 32 octets : tirez-en une au hasard (openssl rand -hex 32).';
    }
}

$base = valeur('DATABASE_URL');
if (null !== $base && null !== ($raison = probleme_adresse_de_base($base))) {
    $problemes['DATABASE_URL'] = 'ne s\'analyse pas : '.$raison;
}

$cache = valeur('APP_CACHE_DSN');
if (null !== $cache && null !== ($raison = probleme_dsn_du_cache($cache))) {
    $problemes['APP_CACHE_DSN'] = $raison;
}

$adresse_publique = valeur('DEFAULT_URI');
if (null !== $adresse_publique && 1 !== preg_match('~^https?://\S+\z~i', $adresse_publique)) {
    $problemes['DEFAULT_URI'] = 'doit être l\'adresse publique du site, commençant par http:// ou https://, sans espace.';
}

// Les proxys de confiance : une liste séparée par des virgules ; les éléments vides ne comptent pas.
$proxys = array_values(array_filter(array_map('trim', explode(',', getenv('SYMFONY_TRUSTED_PROXIES') ?: '')), static fn (string $proxy): bool => '' !== $proxy));
foreach ($proxys as $proxy) {
    if (1 === preg_match('~/\s*0+\z~', $proxy)) {
        $problemes['SYMFONY_TRUSTED_PROXIES'] = 'contient un sous-réseau « /0 » : toutes les adresses seraient de confiance, et n\'importe quel visiteur choisirait son adresse IP '
            .'par X-Forwarded-For. Donnez l\'adresse ou le sous-réseau exact du proxy (par exemple 172.18.0.0/16).';
        break;
    }
}
if (null !== $adresse_publique && 1 === preg_match('~^https://~i', $adresse_publique) && [] === $proxys && !isset($problemes['SYMFONY_TRUSTED_PROXIES'])) {
    $problemes['SYMFONY_TRUSTED_PROXIES'] = 'est vide alors que DEFAULT_URI est en https : un proxy est devant le conteneur, et Symfony doit le savoir. '
        .'Donnez l\'adresse ou le sous-réseau exact du proxy (par exemple 172.18.0.0/16), jamais une valeur large comme 0.0.0.0/0.';
}

if ([] !== $problemes) {
    fwrite(\STDERR, "Démarrage refusé, l'environnement du conteneur n'est pas bon.\n");
    foreach ($problemes as $nom => $phrase) {
        fwrite(\STDERR, "  - $nom : $phrase\n");
    }
    fwrite(\STDERR, "Les valeurs ne sont jamais affichées. Passez-les par l'environnement du conteneur.\n");

    exit(1);
}
