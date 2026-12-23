<?php

namespace App\Tests\Link;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Huit vrais processus PHP comptent le premier clic du jour du même lien au même instant, puis 24 clics chacun : 200 en tout.
 *
 * Le premier clic du jour crée la ligne du jour : c'est là qu'une lecture suivie d'une écriture perdrait des clics ou lèverait une
 * erreur d'unicité. Les huit processus sont démarrés et connectés avant que quiconque compte (barrière « go »). Chacun compte son
 * premier clic dans une transaction qu'il garde ouverte : le test ne donne « release » qu'après avoir vu les sept autres bloqués par
 * un verrou de la base (pg_blocking_pids). La course a donc bien eu lieu, sinon le test échoue au lieu de passer sans rien prouver.
 *
 * Les données sont écrites par une connexion à part et validées pour de bon : un processus ne voit pas la transaction de DAMA, qui
 * enveloppe les autres tests. Le test les supprime à la fin, même après un échec.
 */
class ClickCounterConcurrencyTest extends TestCase
{
    private const string PREFIX = 'concurrence-';
    private const int PROCESSES = 8;
    private const int CLICKS_EACH = 25;

    private Connection $db;
    private string $tag;
    private ?string $signals = null;

    protected function setUp(): void
    {
        $url = $_SERVER['DATABASE_URL'] ?? getenv('DATABASE_URL');
        $this->assertIsString($url, 'DATABASE_URL est fournie par « symfony php ».');
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse($url);
        $params['dbname'] = ($params['dbname'] ?? '').'_test';
        $this->db = DriverManager::getConnection($params);
        $this->tag = self::PREFIX.bin2hex(random_bytes(4));
        // Les restes d'un lancement interrompu (Ctrl+C, panne) ne doivent pas s'accumuler.
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->db->close();
        if (null !== $this->signals) {
            array_map('unlink', glob($this->signals.'/*') ?: []);
            rmdir($this->signals);
        }
    }

    public function testSimultaneousFirstClicksAreAllCounted(): void
    {
        $code = substr(md5($this->tag), 0, 7);
        $this->db->executeStatement("INSERT INTO member (email, display_name, password) VALUES (?, 'Concurrence', 'sans-importance')", [$this->tag.'@example.test']);
        $this->db->executeStatement(
            "INSERT INTO link (code, target, owner_id, created_at, active) VALUES (?, 'https://example.org/concurrence', (SELECT id FROM member WHERE email = ?), now() at time zone 'utc', TRUE)",
            [$code, $this->tag.'@example.test'],
        );
        $linkId = (int) $this->db->fetchOne('SELECT id FROM link WHERE code = ?', [$code]);

        $signals = sys_get_temp_dir().'/'.$this->tag;
        mkdir($signals);
        $this->signals = $signals;
        $processes = [];
        $output = [];
        for ($i = 1; $i <= self::PROCESSES; ++$i) {
            $name = 'p'.$i;
            $output[$name] = '';
            $processes[$name] = new Process(
                [\PHP_BINARY, 'tests/Link/count-in-process.php', (string) $linkId, $signals, $name, (string) self::CLICKS_EACH],
                \dirname(__DIR__, 2),
                ['APP_ENV' => 'test'],
                timeout: 90,
            );
            $processes[$name]->start();
        }
        $read = static function () use ($processes, &$output): void {
            foreach ($processes as $name => $process) {
                $output[$name] .= $process->getIncrementalOutput();
            }
        };
        $fail = fn (string $why) => $this->fail($why.' Sorties : '.json_encode($output, \JSON_UNESCAPED_UNICODE).' Erreurs : '.implode(' | ', array_map(static fn (Process $p) => $p->getErrorOutput(), $processes)));

        try {
            // Barrière : les huit noyaux sont démarrés et leur connexion est ouverte avant que quiconque compte.
            $this->waitUntil(function () use ($read, &$output) {
                $read();

                return self::PROCESSES === \count(array_filter($output, static fn (string $o) => str_contains($o, "READY\n")));
            }, $fail, 'Les huit processus ne sont pas prêts à temps.');
            touch($signals.'/go');

            // La course doit avoir lieu : un processus a compté sans valider, et tous les autres attendent un verrou (ils butent sur la
            // ligne du jour du premier, qui n'est pas encore visible). Sinon, le test échoue au lieu de passer sans rien prouver.
            $this->waitUntil(function () use ($read, &$output) {
                $read();
                $counted = \count(array_filter($output, static fn (string $o) => str_contains($o, "COUNTED\n")));

                return $counted >= 1 && $counted + $this->blockedProcesses($output) >= self::PROCESSES;
            }, $fail, 'Les huit processus ne se sont pas croisés (un compte, les sept autres attendent un verrou).');
        } finally {
            touch($signals.'/release');
        }

        foreach ($processes as $name => $process) {
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $name.' : '.$process->getErrorOutput().$process->getOutput());
            $this->assertStringContainsString('{"clicks":'.self::CLICKS_EACH.'}', $output[$name].$process->getIncrementalOutput());
        }

        $this->assertSame(
            [self::PROCESSES * self::CLICKS_EACH, 1],
            array_map('intval', (array) $this->db->fetchNumeric('SELECT SUM(clicks), COUNT(*) FROM daily_click WHERE link_id = ?', [$linkId])),
            'Les 200 clics sont comptés, sur une seule ligne du jour.',
        );
    }

    /**
     * @param \Closure():bool        $condition
     * @param \Closure(string):never $fail
     */
    private function waitUntil(\Closure $condition, \Closure $fail, string $why, float $seconds = 30.0): void
    {
        $deadline = microtime(true) + $seconds;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                $fail($why);
            }
            usleep(20000);
        }
    }

    /**
     * Vu par une troisième connexion : combien des huit processus du test attendent un verrou tenu par un autre des huit. Ils sont
     * repérés par leur numéro de processus PostgreSQL (ligne « PID » de leur sortie) : la session d'un autre outil, ou d'un autre
     * test, ne fausse rien.
     *
     * @param array<string, string> $output
     */
    private function blockedProcesses(array $output): int
    {
        $pids = [];
        foreach ($output as $text) {
            if (1 !== preg_match('/^PID (\d+)$/m', $text, $match)) {
                return 0;
            }
            $pids[] = (int) $match[1];
        }

        return (int) $this->db->fetchOne(
            'SELECT count(*) FROM pg_stat_activity WHERE pid = ANY(:pids) AND pg_blocking_pids(pid) && :pids',
            ['pids' => '{'.implode(',', $pids).'}'],
        );
    }

    /**
     * Supprime ce que ce test crée : les clics, le lien, le membre.
     */
    private function cleanUp(): void
    {
        $this->db->executeStatement('DELETE FROM daily_click WHERE link_id IN (SELECT l.id FROM link l JOIN member m ON m.id = l.owner_id WHERE m.email LIKE ?)', [self::PREFIX.'%']);
        $this->db->executeStatement('DELETE FROM link WHERE owner_id IN (SELECT id FROM member WHERE email LIKE ?)', [self::PREFIX.'%']);
        $this->db->executeStatement('DELETE FROM member WHERE email LIKE ?', [self::PREFIX.'%']);
    }
}
