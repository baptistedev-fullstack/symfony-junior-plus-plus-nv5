<?php

// Usage : php tests/Link/count-in-process.php <id du lien> <dossier des signaux> <nom> <nombre de clics>
//
// Lancé par ClickCounterConcurrencyTest : un vrai processus, avec son propre noyau et sa propre connexion.
// Il dialogue avec le test par ses sorties et des fichiers-signaux :
//   1. noyau démarré, il écrit « PID <numéro> » (le processus PostgreSQL de sa connexion), puis « READY », puis attend le fichier « go » ;
//   2. il ouvre une transaction, compte son premier clic, écrit « COUNTED » et attend le fichier « release » avant de valider :
//      les huit processus se croisent donc sur la ligne du premier clic du jour, qui n'existe pas encore ;
//   3. une fois validé, il compte les clics restants, un par un ;
//   4. dernière ligne : {"clicks":<nombre>}.

use App\Kernel;
use App\Link\ClickCounter;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\NativeClock;

require \dirname(__DIR__).'/bootstrap.php';

[, $linkId, $signals, , $clicks] = ($_SERVER['argv'] ?? []) + array_fill(0, 5, null);
if (!is_numeric($linkId) || !\is_string($signals) || !is_numeric($clicks) || (int) $clicks < 1) {
    fwrite(\STDERR, "Arguments invalides.\n");
    exit(2);
}

$kernel = new Kernel('test', (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();
$connection = $kernel->getContainer()->get('test.service_container')->get(Connection::class);
$counter = new ClickCounter($connection, new NativeClock());

function say(string $line): void
{
    fwrite(\STDOUT, $line."\n");
    fflush(\STDOUT);
}

function waitFor(string $signal): void
{
    // Un signal qui ne vient pas ne doit pas bloquer la suite de tests : ce processus s'arrête de lui-même.
    for ($i = 0; $i < 3000 && !file_exists($signal); ++$i) {
        usleep(10000);
    }
    if (!file_exists($signal)) {
        fwrite(\STDERR, "Signal $signal jamais reçu.\n");
        exit(3);
    }
}

say('PID '.$connection->fetchOne('SELECT pg_backend_pid()'));
say('READY');
waitFor($signals.'/go');

$connection->beginTransaction();
$counter->record((int) $linkId);
say('COUNTED');
waitFor($signals.'/release');
$connection->commit();

for ($i = 1; $i < (int) $clicks; ++$i) {
    $counter->record((int) $linkId);
}
say(json_encode(['clicks' => (int) $clicks], \JSON_THROW_ON_ERROR));
