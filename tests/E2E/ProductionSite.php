<?php

namespace App\Tests\E2E;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Le site des tests de navigateur : l'image de production, lancée par compose.prod.yaml seul (sans les outils d'observabilité), avec un projet
 * Compose, des secrets, un port libre et une base à lui. Démarré par le premier test, supprimé avec ses volumes à la fin du lancement.
 *
 * E2E_IMAGE : l'image à essayer (nv5-prod par défaut, construite par « docker build -t nv5-prod . »).
 *
 * Après kill -9, il reste des conteneurs : « docker compose ls » montre le projet junior-plus-plus-nv5-e2e-…, à supprimer par
 * « docker rm -f » et « docker volume rm ».
 */
final class ProductionSite
{
    private const string ROOT = __DIR__.'/../..';

    private static ?self $site = null;
    private static ?\RuntimeException $failure = null;

    /**
     * @param array<string, string|false> $environment
     */
    private function __construct(
        public readonly int $port,
        private readonly string $project,
        private readonly array $environment,
    ) {
    }

    /** Un démarrage raté n'est pas essayé une seconde fois : chaque test échoue avec la même cause. */
    public static function get(): self
    {
        if (null !== self::$failure) {
            throw self::$failure;
        }

        try {
            self::$site ??= self::start();
            self::$site->checkItAnswers();
        } catch (\RuntimeException $failure) {
            throw self::$failure = $failure;
        }

        return self::$site;
    }

    private static function start(): self
    {
        $image = getenv('E2E_IMAGE') ?: 'nv5-prod';
        $inspect = new Process(['docker', 'image', 'inspect', $image]);
        if (0 !== $inspect->run()) {
            throw new \RuntimeException(\sprintf("Le site ne peut pas démarrer : l'image « %s » est introuvable (docker build -t nv5-prod ., ou E2E_IMAGE).\n%s", $image, $inspect->getErrorOutput()));
        }

        $port = self::freePort();
        $site = new self($port, 'junior-plus-plus-nv5-e2e-'.bin2hex(random_bytes(4)), [
            'IMAGE' => $image,
            'APP_PORT' => (string) $port,
            'APP_SECRET' => bin2hex(random_bytes(32)),
            'POSTGRES_PASSWORD' => bin2hex(random_bytes(12)),
            // false : retirée. Une valeur de la machine changerait le site essayé.
            'PROD_DATABASE_URL' => false,
            'SITE_URL' => false,
            'FRANKENPHP_CONFIG' => false,
            'SYMFONY_TRUSTED_PROXIES' => false,
            'COMPOSE_FILE' => false,
            'COMPOSE_PROFILES' => false,
        ]);
        // Avant le démarrage : un démarrage interrompu laisse aussi des conteneurs. Sert encore après une erreur fatale ou un Ctrl-C.
        register_shutdown_function($site->remove(...));
        try {
            $site->compose(['up', '-d', '--wait'], 'Le site ne démarre pas');
        } catch (\RuntimeException $failure) {
            $site->keepLogs();

            throw $failure;
        }

        return $site;
    }

    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0') ?: throw new \RuntimeException('Aucun port libre.');
        $port = (int) explode(':', (string) stream_socket_get_name($socket, false))[1];
        fclose($socket);

        return $port;
    }

    /** L'adresse du site, celle de DEFAULT_URI : les liens courts affichés commencent par elle. */
    public function url(string $path = ''): string
    {
        return "http://127.0.0.1:$this->port$path";
    }

    /**
     * Une page du même conteneur, sous un autre nom d'hôte : le site refuse un lien vers lui-même (127.0.0.1), et une destination sur Internet
     * ferait dépendre le test d'un site extérieur.
     */
    public function destination(): string
    {
        return "http://localhost:$this->port/sante/vivant";
    }

    /** Le seul moyen d'avoir un compte en production : la commande. */
    public function createMember(string $email, string $password): void
    {
        $this->compose(
            ['exec', '-T', '-e', 'MEMBER_PASSWORD', 'app', 'php', 'bin/console', 'app:member:create', $email, 'Membre de test', '--no-interaction'],
            'app:member:create a échoué',
            ['MEMBER_PASSWORD' => $password],
        );
    }

    /**
     * Après un échec : les journaux de tous les conteneurs, dans var/e2e/. La CI en fait un artefact public, les secrets y sont donc masqués.
     */
    public function keepLogs(): void
    {
        try {
            $logs = $this->compose(['logs', '--no-color'], 'Les journaux sont illisibles');
        } catch (\RuntimeException $failure) {
            // L'échec du test reste le message utile.
            $logs = $failure->getMessage();
        }
        (new Filesystem())->dumpFile(self::ROOT.'/var/e2e/conteneurs.log', self::mask($logs, [(string) $this->environment['APP_SECRET'], (string) $this->environment['POSTGRES_PASSWORD']]));
    }

    /**
     * Remplace les secrets et les cookies de session, comme « masquer » dans tests/commun.sh.
     *
     * @param list<string> $secrets
     */
    public static function mask(string $logs, array $secrets): string
    {
        return (string) preg_replace('/PHPSESSID=[\w,%-]+/', 'PHPSESSID=[masqué]', str_replace($secrets, '[masqué]', $logs));
    }

    private function checkItAnswers(): void
    {
        $answer = @file_get_contents($this->url('/sante/pret'), false, stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]));
        if ('ok' !== $answer) {
            throw new \RuntimeException(\sprintf('Le site est absent : %s ne répond pas « ok » (docker compose -p %s ps -a).', $this->url('/sante/pret'), $this->project));
        }
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $more
     */
    private function compose(array $command, string $failure, array $more = []): string
    {
        $process = new Process(['docker', 'compose', '-p', $this->project, '-f', 'compose.prod.yaml', ...$command], self::ROOT, $more + $this->environment, timeout: 240);
        if (0 !== $process->run()) {
            throw new \RuntimeException($failure." (image {$this->environment['IMAGE']}).\n".$process->getErrorOutput().$process->getOutput());
        }

        return $process->getOutput();
    }

    private function remove(): void
    {
        $this->compose(['down', '-v', '--remove-orphans'], 'Des conteneurs du test restent');
    }
}
