<?php

namespace App\Tests\Docs;

use App\Command\CreateMemberCommand;
use App\DataFixtures\AppFixtures;
use App\Entity\DailyClick;
use App\Link\CodeGenerator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * La documentation de formation reste fidèle au projet : fichiers cités présents, liens et ancres valides, versions, routes, variables
 * d'environnement, panneaux du tableau de bord, étapes des scripts et réglages chiffrés identiques à la source.
 * Seul le test des routes démarre l'application, pour lire le routeur.
 */
final class DocsConsistencyTest extends KernelTestCase
{
    private const string ROOT = __DIR__.'/../..';

    private const array CONCEPT_FILES = [
        '01-une-image-de-production.md',
        '02-configurer-par-l-environnement.md',
        '03-classique-ou-worker.md',
        '04-mesures.md',
        '05-journaux.md',
        '06-traces.md',
        '07-surveiller-sans-casser.md',
        '08-enqueter-sur-une-panne.md',
    ];

    private const array COMPOSE_FILES = ['compose.yaml', 'compose.override.yaml', 'compose.prod.yaml', 'compose.observabilite.yaml'];

    /** Fichiers cités qui ne sont pas dans le dépôt : créés par une commande, ou propres à la machine. */
    private const array CITED_BUT_GENERATED = ['.env.local', '.env.local.php', 'CHANGELOG.md', 'public/assets', 'assets/vendor', 'drivers/chromedriver'];

    public function testRequiredDocsExist(): void
    {
        $files = ['README.md'];
        foreach (['arborescence', 'versions', 'base-de-donnees', 'docker', 'ci-cd', 'exploitation', 'formations/index'] as $name) {
            $files[] = "docs/$name.md";
        }
        foreach (self::CONCEPT_FILES as $file) {
            $files[] = 'docs/formations/'.$file;
        }
        foreach ($files as $file) {
            self::assertFileExists(self::ROOT.'/'.$file);
        }
    }

    // --- Liens, fichiers cités, captures.

    public function testRelativeLinksResolve(): void
    {
        $checked = 0;
        $broken = [];
        foreach ($this->markdownFiles() as $file) {
            foreach ($this->relativeLinks($file) as $link) {
                ++$checked;
                if (null === $this->resolve($file, $link)) {
                    $broken[] = $this->fromRoot($file).' -> '.$link;
                }
            }
        }

        self::assertGreaterThan(0, $checked, 'Aucun lien relatif trouvé.');
        self::assertSame([], $broken, 'Liens relatifs cassés.');
    }

    public function testAnchorsPointToAnExistingHeading(): void
    {
        $checked = 0;
        $broken = [];
        foreach ($this->markdownFiles() as $file) {
            foreach ($this->relativeLinks($file, withInternalAnchors: true) as $link) {
                [$path, $anchor] = explode('#', $link, 2) + [1 => ''];
                $target = '' === $path ? $file : \dirname($file).'/'.$path;
                if ('' === $anchor || !str_ends_with($target, '.md')) {
                    continue;
                }
                ++$checked;
                if (!\in_array($anchor, $this->anchors($target), true)) {
                    $broken[] = $this->fromRoot($file).' -> '.$link;
                }
            }
        }

        self::assertGreaterThan(0, $checked, 'Aucune ancre trouvée.');
        self::assertSame([], $broken, 'Ancres sans titre correspondant.');
    }

    /** Un chemin écrit en `code`, sans lien : il doit exister aussi. */
    public function testFilesCitedAsCodeExist(): void
    {
        $checked = 0;
        $missing = [];
        foreach ($this->markdownFiles() as $file) {
            preg_match_all('/`([^`\n]+)`/', $this->withoutFences($file), $matches);
            foreach (array_unique($matches[1]) as $code) {
                $code = rtrim($code, '/');
                $isPath = 1 === preg_match('~^(?:\.github|assets|bin|config|docker|docs|drivers|exploitation|observabilite|public|src|templates|tests|translations)/[\w./-]+$~', $code);
                $isRootFile = 1 === preg_match('~^(?:[\w.-]+\.(?:yaml|php|json|lock|md|neon|xml)|\.env[\w.]*|Dockerfile|LICENSE)$~', $code);
                if (!$isPath && !$isRootFile || \in_array($code, self::CITED_BUT_GENERATED, true)) {
                    continue;
                }
                ++$checked;
                // Un nom de fichier seul (« framework.yaml ») peut être dans un sous-dossier, dont le texte autour donne le chemin.
                if (!file_exists(self::ROOT.'/'.$code) && !($isRootFile && $this->existsSomewhere($code))) {
                    $missing[] = $this->fromRoot($file).' : '.$code;
                }
            }
        }

        self::assertGreaterThan(0, $checked, 'Aucun fichier cité trouvé.');
        self::assertSame([], $missing, 'Fichiers cités qui n\'existent pas.');
    }

    /** docs/arborescence.md a un lien vers chaque fichier du dépôt. Les fiches et les captures ont leurs propres listes. */
    public function testEveryFileIsInTheTree(): void
    {
        $tree = self::ROOT.'/docs/arborescence.md';
        $linked = array_map(fn (string $link): ?string => $this->resolve($tree, $link), $this->relativeLinks($tree));

        $files = array_filter(glob(self::ROOT.'/{,.}*', \GLOB_BRACE) ?: [], is_file(...));
        foreach (['.github', 'assets', 'bin', 'config', 'docker', 'docs', 'exploitation', 'observabilite', 'public', 'src', 'templates', 'tests', 'translations'] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/'.$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $files[] = $file->getPathname();
            }
        }
        // Ce que Git ignore : téléchargé, compilé, propre à une machine, ou copié par iCloud (« nom 2.php »). Les .gitignore des sous-dossiers
        // ne servent qu'à garder ces dossiers dans Git.
        $elsewhere = '~^(?:assets/vendor|public/(?:assets|bundles)|docs/formations)/|^\.env\..*local|^\.php-cs-fixer\.(?:php|cache)$|^phpunit\.xml$|(?:^|/)\.DS_Store$|/\.gitignore$| \d+(?:\.\w+)*$|^docs/arborescence\.md$~';
        $files = array_filter(array_map($this->fromRoot(...), $files), static fn (string $path): bool => 1 !== preg_match($elsewhere, $path));

        self::assertContains('.github/workflows/ci.yml', $files);
        self::assertSame([], array_values(array_diff($files, $linked)), 'Fichiers absents de docs/arborescence.md.');
    }

    public function testEveryCaptureIsLightDescribedAndUsed(): void
    {
        $used = [];
        foreach ($this->markdownFiles() as $file) {
            preg_match_all('/!\[([^\]]*)\]\(([^)]+)\)/', $this->withoutFences($file), $images, \PREG_SET_ORDER);
            foreach ($images as [, $alternative, $path]) {
                self::assertGreaterThan(20, mb_strlen($alternative), sprintf('%s : %s doit avoir un texte qui dit ce qu\'on y voit.', $this->fromRoot($file), $path));
                $used[] = $this->resolve($file, $path);
            }
        }
        $captures = array_map($this->fromRoot(...), glob(self::ROOT.'/docs/formations/captures/*') ?: []);
        $used = array_values(array_unique($used));
        sort($used);
        sort($captures);

        self::assertNotSame([], $captures);
        self::assertSame($captures, $used, 'Chaque capture est affichée quelque part.');
        foreach ($captures as $capture) {
            self::assertLessThan(150_000, filesize(self::ROOT.'/'.$capture), "$capture : 150 Ko au plus.");
        }
    }

    public function testEveryConceptFileLinksToProjectCode(): void
    {
        $files = glob(self::ROOT.'/docs/formations/0*.md') ?: [];
        self::assertSame(self::CONCEPT_FILES, array_map('basename', $files));

        foreach ($files as $file) {
            $targets = array_map(fn (string $link): ?string => $this->resolve($file, $link), $this->relativeLinks($file));
            $codeLinks = array_filter($targets, static fn (?string $target): bool => null !== $target
                && 'README.md' !== $target
                && !str_starts_with($target, 'docs/'));

            self::assertNotEmpty($codeLinks, $this->fromRoot($file).' ne renvoie vers aucun fichier du projet.');
        }
    }

    // --- Ce qu'un lecteur ne doit pas trouver.

    public function testDocsHideLocalPathsAndRealAddresses(): void
    {
        $found = [];
        foreach ([...$this->markdownFiles(), self::ROOT.'/AGENTS.md'] as $file) {
            $content = self::contents($file);
            if (str_contains($content, '/Users/') || str_contains($content, '/private/tmp')) {
                $found[] = $this->fromRoot($file).' : chemin de la machine';
            }
            // Le prénom de la personne qui a écrit le niveau n'a pas sa place dans la doc ; le nom du dépôt public, si.
            if (1 === preg_match('/bapti(?!stedev-)/i', $content)) {
                $found[] = $this->fromRoot($file).' : nom de la personne';
            }
            // Un domaine sans point, comme dans « when@test » ou « @database », n'est pas une adresse. « .example » est réservé aux exemples.
            preg_match_all('/[\w.%+-]+@([\w-]+(?:\.[\w-]+)+)/u', $content, $matches);
            foreach (array_unique($matches[1]) as $domain) {
                if (1 !== preg_match('/(?:^example\.(?:com|org)|\.example)$/i', $domain)) {
                    $found[] = $this->fromRoot($file).' : adresse en @'.$domain;
                }
            }
        }

        self::assertSame([], $found, 'Chemin local, nom ou adresse email réelle dans la doc.');
    }

    /**
     * Les mots du chantier (tâches, arbitrages de revue), un renvoi à un numéro de ligne (il se périme au premier changement), un nombre de
     * fichiers, de tests ou d'assertions (idem), et le tiret long.
     */
    public function testDocsHideBuildNotesLineNumbersCountsAndLongDashes(): void
    {
        $patterns = [
            '/\bTasks? ?\d+\b/i' => 'une « Task N »',
            '/\bRulings?\b/i' => 'un « Ruling »',
            '/\btask-\d+/i' => 'un « task-N »',
            '/\.(?:php|js|twig|yaml|yml|sh|md|alloy|json):\d+/' => 'un numéro de ligne après un nom de fichier',
            '/\blignes? \d+\b/iu' => 'un numéro de ligne',
            '/#L\d+/' => 'un renvoi #L à une ligne',
            '/\b\d+ (?:fichiers?|tests?|assertions?)\b/iu' => 'un nombre de fichiers, de tests ou d\'assertions',
            '/\x{2014}/u' => 'un tiret long',
        ];

        $found = [];
        foreach ($this->markdownFiles() as $file) {
            $content = $this->withoutFences($file);
            foreach ($patterns as $pattern => $label) {
                if (1 === preg_match($pattern, $content, $match)) {
                    $found[] = sprintf('%s : %s (« %s »)', $this->fromRoot($file), $label, $match[0]);
                }
            }
        }

        self::assertSame([], $found);
    }

    // --- Versions.

    public function testVersionsMatchLockFile(): void
    {
        $versions = $this->read('docs/versions.md');
        $composer = json_decode($this->read('composer.json'), true, flags: \JSON_THROW_ON_ERROR);
        $lock = json_decode($this->read('composer.lock'), true, flags: \JSON_THROW_ON_ERROR);

        $locked = array_column([...$lock['packages'], ...$lock['packages-dev']], 'version', 'name');
        $direct = array_keys([...$composer['require'], ...$composer['require-dev']]);
        $packages = array_filter($direct, static fn (string $name): bool => str_contains($name, '/'));
        self::assertNotEmpty($packages);
        foreach ($packages as $package) {
            self::assertArrayHasKey($package, $locked);
            self::assertVersionRow($package, $locked[$package], $versions);
        }

        // La base est épinglée par digest ; son étiquette, qui donne les versions, est écrite en commentaire au-dessus.
        $image = self::firstMatch('/^# dunglas\/frankenphp:([\d.]+)-php([\d.]+)-/m', $this->read('Dockerfile'));
        self::assertVersionRow('FrankenPHP', $image[1], $versions);
        self::assertVersionRow('PHP', $image[2], $versions);
        self::assertVersionRow('Symfony', $composer['extra']['symfony']['require'], $versions);
        self::assertVersionRow('Extension opentelemetry', $composer['config']['platform']['ext-opentelemetry'], $versions);
    }

    /** Chaque image épinglée : son étiquette et le début de son digest, sur la même ligne du tableau. */
    public function testPinnedImagesMatchTheirFiles(): void
    {
        $pinned = [];
        foreach (['Dockerfile', ...self::COMPOSE_FILES, 'tests/comparer-modes.sh'] as $file) {
            // L'étiquette est dans le commentaire qui précède, parfois au bout d'une phrase.
            preg_match_all('~#[^\n]*?((?:[\w.-]+/)?[\w-]+:[\w.-]*\d[\w.-]*?)(?:\.|, pour ab)?\n(?:FROM |\s*image: |image_ab=)[\w./-]+@sha256:([0-9a-f]{12})~', $this->read($file), $images, \PREG_SET_ORDER);
            self::assertSame(preg_match_all('/@sha256:[0-9a-f]{64}/', $this->read($file)), \count($images), "$file : une image épinglée n'a pas son étiquette en commentaire.");
            foreach ($images as [, $tag, $digest]) {
                $pinned[$tag] = $digest;
            }
        }
        self::assertCount(9, $pinned);

        $documented = [];
        preg_match_all('/^\| `([^`]+)` \| `([0-9a-f]{12})` \|/m', $this->read('docs/versions.md'), $rows, \PREG_SET_ORDER);
        foreach ($rows as [, $tag, $digest]) {
            $documented[$tag] = $digest;
        }
        ksort($pinned);
        ksort($documented);
        self::assertSame($pinned, $documented, 'Le tableau des images de docs/versions.md.');

        // La base de la CI est celle des fichiers Compose.
        self::assertStringContainsString('postgres@sha256:'.$pinned['postgres:16-alpine'], $this->read('.github/workflows/ci.yml'));
    }

    public function testActionsOfTheCiAreListed(): void
    {
        preg_match_all('/uses:\s*([\w.-]+\/[\w.-]+)@[0-9a-f]{40}\s*#\s*v?([\d.]+)/', $this->read('.github/workflows/ci.yml'), $actions, \PREG_SET_ORDER);
        self::assertNotEmpty($actions);
        foreach ($actions as [, $action, $version]) {
            self::assertMatchesRegularExpression(sprintf('/`%s` v?%s\b/', preg_quote($action, '/'), preg_quote($version, '/')), $this->read('docs/versions.md'), "versions.md doit citer $action $version.");
        }
    }

    // --- Ce que fait l'application.

    public function testRoutesTableMatchesTheRouter(): void
    {
        self::bootKernel();
        $expected = [];
        foreach (self::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            if (!str_starts_with((string) $name, '_')) {
                $methods = implode(', ', array_map(static fn (string $method): string => "`$method`", $route->getMethods()));
                $expected[] = sprintf('| `%s` | %s | `%s` |', $name, $methods, $route->getPath());
            }
        }
        preg_match_all('/^\| `app_\w+` \| [^|]+ \| `[^`]+` \|/m', $this->read('README.md'), $rows);

        self::assertNotEmpty($expected);
        self::assertEqualsCanonicalizing($expected, $rows[0], 'Le tableau des routes du README.');
    }

    public function testDemonstrationAccountsMatchTheFixtures(): void
    {
        preg_match_all('/\[\'([\w.]+@example\.com)\', \'([^\']+)\'/', $this->read('src/DataFixtures/AppFixtures.php'), $accounts, \PREG_SET_ORDER);
        self::assertNotEmpty($accounts);

        $readme = $this->read('README.md');
        foreach ($accounts as [, $email, $name]) {
            self::assertStringContainsString("| `$email` | $name |", $readme);
        }
        self::assertStringContainsString('`'.AppFixtures::PASSWORD.'`', $readme);
        self::assertSame(\count($accounts), preg_match_all('/^\| `\w+@example\.com` \|/m', $readme), 'Le README décrit un compte qui n\'existe pas.');
    }

    // --- Les variables d'environnement (docs/docker.md).

    /** Les variables que lit le conteneur : celles du Dockerfile, avec leur valeur, et celles que contrôle l'entrée du conteneur. */
    public function testContainerVariablesMatchTheImage(): void
    {
        $production = explode(' AS production', $this->read('Dockerfile'), 2)[1];
        $expected = [];
        // Les blocs « ENV A=b \ C=d », une variable par ligne.
        preg_match_all('/^ENV ((?:.*\\\\\n)*.*)$/m', $production, $blocks);
        foreach ($blocks[1] as $block) {
            preg_match_all('/^\s*([A-Z_]+)=("?)(.*?)\2(?: \\\\)?$/m', $block, $variables, \PREG_SET_ORDER);
            foreach ($variables as [, $name, , $value]) {
                $expected[$name] = "`$value`";
            }
        }
        self::assertCount(12, $expected);

        // Lues par docker/verifier-environnement.php, sans valeur par défaut.
        preg_match_all('/(?:valeur|getenv)\(\'(\w+)\'\)/', $this->read('docker/verifier-environnement.php'), $checked);
        foreach (array_unique($checked[1]) as $name) {
            $expected[$name] = 'SYMFONY_TRUSTED_PROXIES' === $name ? 'aucun' : '**obligatoire**';
        }
        // Données par le fichier d'observabilité.
        foreach (array_keys($this->yaml('compose.observabilite.yaml')['services']['app']['environment']) as $name) {
            $expected[(string) $name] ??= 'aucun';
        }

        self::assertSameTable($expected, $this->variablesTable('Les variables du conteneur'));
    }

    /** Les variables que lit Compose dans les deux fichiers de production, avec leur valeur par défaut. */
    public function testComposeVariablesMatchTheFiles(): void
    {
        $expected = [];
        foreach (['compose.prod.yaml', 'compose.observabilite.yaml'] as $file) {
            // Sans les commentaires, qui citent aussi des variables.
            $content = self::replace('/^\s*#.*$/m', '', $this->read($file));
            preg_match_all('/\$\{([A-Z_]+)(:?[-?])?((?:[^{}]|\$\{[^{}]*\})*)\}/', $content, $variables, \PREG_SET_ORDER);
            foreach ($variables as [, $name, $operator, $value]) {
                if ('' !== $operator) {
                    $expected[$name] = ':?' === $operator ? '**obligatoire**' : "`$value`";
                }
                // Une variable citée dans la valeur par défaut d'une autre.
                preg_match_all('/\$\{([A-Z_]+):-([^}]*)\}/', $value, $nested, \PREG_SET_ORDER);
                foreach ($nested as [, $inner, $default]) {
                    $expected[$inner] ??= "`$default`";
                }
            }
        }
        foreach ($this->yaml('compose.prod.yaml')['services']['app']['environment'] as $name => $value) {
            if (null === $value) {
                $expected[(string) $name] = 'aucun';
            }
        }
        self::assertArrayHasKey('APP_SECRET', $expected);
        self::assertArrayHasKey('SYSLOG_SUBNET_PREFIX', $expected);

        self::assertSameTable($expected, $this->variablesTable('Les variables de Compose'));
    }

    // --- Le tableau de bord (fiche 4).

    /** Les panneaux, dans l'ordre de l'écran, avec leur source. */
    public function testPanelsTableMatchesTheDashboard(): void
    {
        $dashboard = json_decode($this->read('observabilite/grafana/exploitation.json'), true, flags: \JSON_THROW_ON_ERROR);
        $panels = $dashboard['panels'];
        usort($panels, static fn (array $a, array $b): int => [$a['gridPos']['y'], $a['gridPos']['x']] <=> [$b['gridPos']['y'], $b['gridPos']['x']]);
        $expected = array_map(static fn (array $panel): array => [$panel['title'], ucfirst($panel['datasource']['type'])], $panels);
        self::assertNotEmpty($expected);

        preg_match_all('/^\| \*\*(.+?)\*\* \| (\w+) \|/m', $this->read('docs/formations/04-mesures.md'), $rows, \PREG_SET_ORDER);
        self::assertSame($expected, array_map(static fn (array $row): array => [$row[1], $row[2]], $rows), 'Le tableau des panneaux de la fiche 4.');

        // Un nom de panneau cité entre guillemets ailleurs existe : la fiche 8 en cite beaucoup.
        $titles = array_column($panels, 'title');
        preg_match_all('/panneau « ([^»]+) »/u', implode("\n", array_map(self::contents(...), $this->markdownFiles())), $cited);
        self::assertNotEmpty($cited[1]);
        self::assertSame([], array_values(array_diff($cited[1], $titles)), 'Un panneau cité n\'existe pas.');
    }

    // --- Les commandes et les étapes.

    /** Une commande « docker compose … <service> » cite un service qui existe. */
    public function testComposeCommandsNameRealServices(): void
    {
        $services = [];
        foreach (self::COMPOSE_FILES as $file) {
            $services = [...$services, ...array_keys($this->yaml($file)['services'])];
        }
        $checked = 0;
        foreach ($this->markdownFiles() as $file) {
            foreach ($this->servicesCitedIn(self::contents($file)) as $service) {
                ++$checked;
                self::assertContains($service, $services, sprintf('%s cite le service « %s ».', $this->fromRoot($file), $service));
            }
        }
        self::assertGreaterThan(10, $checked);

        // Les tableaux des services de docs/docker.md : le site, puis les outils.
        $docker = $this->read('docs/docker.md');
        foreach (['compose.prod.yaml' => 'La production', 'compose.observabilite.yaml' => 'Les outils d\'observabilité'] as $file => $title) {
            preg_match_all('/^\| `(\w+)` \|/m', $this->section($docker, $title), $rows);
            $expected = array_keys($this->yaml($file)['services']);
            self::assertEqualsCanonicalizing('compose.prod.yaml' === $file ? $expected : array_values(array_diff($expected, ['app'])), $rows[1], "Les services de $file.");
        }
    }

    /** Le README : les secrets, le démarrage, puis le compte. */
    public function testReadmeStartsInTheRightOrder(): void
    {
        $section = $this->section($this->read('README.md'), 'Démarrage avec l\'image publiée');
        $previous = -1;
        foreach (['git clone', 'openssl rand', 'export COMPOSE_ENV_FILES', 'docker compose up -d --wait', 'app:member:create', 'http://127.0.0.1:3000'] as $step) {
            $position = strpos($section, $step);
            self::assertIsInt($position, "Le démarrage doit contenir « $step ».");
            self::assertGreaterThan($previous, $position, "« $step » vient trop tôt.");
            $previous = $position;
        }
        // Une mauvaise adresse ici enverrait vers l'image d'un autre niveau.
        $image = self::firstMatch('/\$\{IMAGE:-([^:}]+):latest\}/', $this->read('compose.prod.yaml'))[1];
        self::assertStringContainsString($image, $section);
    }

    /** Les étapes des deux scripts de vérification et les étapes nommées de la CI sont dans docs/ci-cd.md. */
    public function testStepsOfTheScriptsAndOfTheCiAreListed(): void
    {
        $doc = $this->read('docs/ci-cd.md');
        foreach (['tests/verifier-image.sh', 'tests/verifier-pannes.sh'] as $script) {
            preg_match_all('/^  echo "== (\d+)\. (.+) =="$/m', $this->read($script), $steps, \PREG_SET_ORDER);
            preg_match_all('/^\| (\d+) \| ([^|]+) \| [^|]+ \|$/m', $this->section($doc, '`'.$script.'`'), $rows, \PREG_SET_ORDER);
            $numberAndTitle = static fn (array $match): array => [$match[1], $match[2]];
            self::assertNotSame([], $steps);
            self::assertSame(array_map($numberAndTitle, $steps), array_map($numberAndTitle, $rows), "Les étapes de $script.");
        }
        foreach ($this->yaml('.github/workflows/ci.yml')['jobs'] as $job => $settings) {
            preg_match_all('/^\| (?!Étape \||-)([^|]+) \| [^|]+ \|$/m', $this->section($doc, '`'.$job.'`'), $rows);
            self::assertSame(array_values(array_filter(array_column($settings['steps'], 'name'))), $rows[1], "Les étapes du job $job.");
        }
    }

    /** Les bases des deux projets portent les mêmes noms : ce qui copie ou efface passe par le script, qui vérifie lequel est visé. */
    public function testDataCommandsGoThroughTheScript(): void
    {
        $script = $this->read('exploitation/base.sh');
        preg_match_all('/^#   bash exploitation\/base\.sh (\w+)/m', $script, $commands);
        self::assertNotSame([], $commands[1]);
        $all = implode("\n", array_map(self::contents(...), $this->markdownFiles()));
        foreach ($commands[1] as $command) {
            self::assertStringContainsString('bash exploitation/base.sh '.$command, $all);
        }
        preg_match_all('/base\.sh (\w+)/', $all, $cited);
        self::assertSame([], array_values(array_diff($cited[1], $commands[1])), 'Une commande citée n\'existe pas.');
        self::assertSame(0, preg_match('/docker compose [^\n`]*(?:down (?:--volumes|-v)\b|pg_dump|pg_restore)/', $all, $match), $match[0] ?? '');
    }

    /** Les chiffres que les fiches répètent. */
    public function testDocumentedFiguresMatchTheSettings(): void
    {
        $limiter = $this->yaml('config/packages/rate_limiter.yaml')['rate_limiter']['link_creation'];
        self::assertSame('1 hour', $limiter['interval']);
        $login = $this->yaml('config/packages/security.yaml')['security']['firewalls']['main']['login_throttling'];
        self::assertSame('15 minutes', $login['interval']);
        $readme = $this->read('README.md');
        self::assertStringContainsString(sprintf('%d liens par heure', $limiter['limit']), $readme);
        self::assertStringContainsString(sprintf('%d échecs par quart d\'heure', $login['max_attempts']), $readme);
        self::assertStringContainsString(sprintf('%d caractères au moins', CreateMemberCommand::MIN_PASSWORD_LENGTH), $readme);
        self::assertStringContainsString(sprintf('%d caractères', CodeGenerator::LENGTH), $this->read('docs/base-de-donnees.md'));
        self::assertStringContainsString('`'.DailyClick::TIMEZONE.'`', $this->read('docs/base-de-donnees.md'));

        // L'export protégé et l'attente d'un worker.
        $timeout = self::firstMatch('/TIMEOUT = ([\d.]+);/', $this->read('src/Telemetry/ProtectedSpanExporterFactory.php'))[1];
        $pause = self::firstMatch('/\$pauseSeconds = (\d+)/', $this->read('src/Telemetry/ProtectedSpanExporter.php'))[1];
        $wait = self::firstMatch('/max_wait_time (\d+)s/', $this->read('docker/Caddyfile'))[1];
        $safety = $this->read('docs/formations/07-surveiller-sans-casser.md');
        self::assertStringContainsString(sprintf('%s seconde au plus', str_replace('.', ',', $timeout)), $safety);
        self::assertStringContainsString("pause de $pause secondes", $safety);
        self::assertStringContainsString("`max_wait_time {$wait}s`", $this->read('docs/formations/03-classique-ou-worker.md'));

        // Le délai entre deux lectures des mesures, et la conservation.
        self::assertSame('5s', $this->yaml('observabilite/prometheus.yaml')['global']['scrape_interval']);
        self::assertStringContainsString('toutes les 5 secondes', $this->read('docs/formations/04-mesures.md'));
        $retention = [
            'prometheus' => self::firstMatch('/retention\.time=(\d+)h/', $this->read('compose.observabilite.yaml'))[1],
            'loki' => rtrim($this->yaml('observabilite/loki.yaml')['limits_config']['retention_period'], 'h'),
            'tempo' => rtrim($this->yaml('observabilite/tempo.yaml')['overrides']['defaults']['compaction']['block_retention'], 'h'),
        ];
        foreach ($retention as $service => $hours) {
            self::assertMatchesRegularExpression("/^\\| `$service` \\|.*\\| $hours heures[^|]*\\|$/m", $this->read('docs/docker.md'), "La conservation de $service.");
        }
    }

    // --- Outils.

    /**
     * Les services des commandes « docker compose », dans un bloc ou en `code`. Après exec et run vient un service, puis une commande libre ; après
     * les autres, tous les mots qui ne sont pas des options sont des services.
     *
     * @return list<string>
     */
    private function servicesCitedIn(string $markdown): array
    {
        // Les options suivies d'une valeur.
        $valued = ['-e', '--tail', '--since', '--format', '-f'];
        $services = [];
        preg_match_all('/docker compose ([^\n`|<>;&]+)/', $markdown, $commands);
        foreach ($commands[1] as $command) {
            $words = preg_split('/\s+/', trim($command)) ?: [];
            $subcommand = null;
            for ($i = 0; $i < \count($words); ++$i) {
                if (str_starts_with($words[$i], '-')) {
                    $i += \in_array($words[$i], $valued, true) ? 1 : 0;
                } elseif (null === $subcommand) {
                    $subcommand = $words[$i];
                    if (!\in_array($subcommand, ['exec', 'run', 'logs', 'ps', 'up', 'stop', 'start', 'restart', 'pause', 'unpause', 'pull', 'build', 'images', 'port'], true)) {
                        break;
                    }
                } else {
                    // Dans une phrase, « docker compose » n'est pas suivi d'une commande.
                    $services[] = $words[$i];
                    if (\in_array($subcommand, ['exec', 'run', 'port'], true)) {
                        break;
                    }
                }
            }
        }

        return $services;
    }

    /**
     * Compare deux tableaux « nom => valeur », sans tenir compte de l'ordre.
     *
     * @param array<string, string> $expected
     * @param array<string, string> $documented
     */
    private static function assertSameTable(array $expected, array $documented): void
    {
        ksort($expected);
        ksort($documented);
        self::assertSame($expected, $documented);
    }

    /**
     * Le tableau d'une section de docs/docker.md : la variable, puis sa valeur par défaut.
     *
     * @return array<string, string>
     */
    private function variablesTable(string $title): array
    {
        preg_match_all('/^\| `([A-Z_]+)` \| ([^|]+) \|/m', $this->section($this->read('docs/docker.md'), $title), $rows, \PREG_SET_ORDER);

        return array_combine(array_column($rows, 1), array_map(trim(...), array_column($rows, 2)));
    }

    /** Le texte d'une section, de son titre au prochain titre de même niveau ou de niveau supérieur. */
    private function section(string $markdown, string $title): string
    {
        $pattern = '/^(#{2,4}) '.preg_quote($title, '/').'\b[^\n]*\n(.*?)(?=^#{2,4} |\z)/msu';
        if (1 !== preg_match('/\w$/u', $title)) {
            $pattern = str_replace('\b', '', $pattern);
        }

        return self::firstMatch($pattern, $markdown)[2];
    }

    /**
     * @return array<string, mixed>
     */
    private function yaml(string $file): array
    {
        return Yaml::parse($this->read($file), Yaml::PARSE_CUSTOM_TAGS);
    }

    /** Un fichier de ce nom, dans un dossier suivi par Git. */
    private function existsSomewhere(string $name): bool
    {
        foreach (['.github', 'config', 'docker', 'docs', 'exploitation', 'observabilite', 'public', 'src', 'tests'] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/'.$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getFilename() === $name) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Cherche une ligne de tableau : le nom et la version doivent être sur la même ligne. */
    private static function assertVersionRow(string $name, string $version, string $markdown): void
    {
        $row = sprintf('/^\|\s*`?%s`?\s*\|\s*`?%s`?\s*\|/m', preg_quote($name, '/'), preg_quote($version, '/'));

        self::assertMatchesRegularExpression($row, $markdown, sprintf('versions.md doit indiquer %s en version %s.', $name, $version));
    }

    /**
     * @return array<int, string> les groupes de la première correspondance ; le test échoue s'il n'y en a pas
     */
    private static function firstMatch(string $pattern, string $subject): array
    {
        self::assertSame(1, preg_match($pattern, $subject, $match), sprintf('Introuvable : %s', $pattern));

        return $match;
    }

    /**
     * @return list<string>
     */
    private function markdownFiles(): array
    {
        $files = [self::ROOT.'/README.md'];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/docs', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('md' === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * Les cibles des liens et des images, sans les URL absolues. Les ancres de la page même (« #titre ») sont sur demande.
     *
     * @return list<string>
     */
    private function relativeLinks(string $file, bool $withInternalAnchors = false): array
    {
        // [^)\n \t] et non \s : après un setlocale() d'un autre test, \s reconnaît l'octet 0xA0, qui coupe un lien contenant « à ».
        preg_match_all('/\]\(([^)\n \t]*)[^)]*\)/', $this->withoutFences($file), $matches);

        return array_values(array_filter($matches[1], static fn (string $target): bool => 1 !== preg_match('#^https?://#', $target) && ($withInternalAnchors || !str_starts_with($target, '#'))));
    }

    /**
     * Les ancres que GitHub donne aux titres : minuscules, accents gardés, ponctuation retirée, espaces en tirets.
     * Un titre répété reçoit « -1 », puis « -2 ».
     *
     * @return list<string>
     */
    private function anchors(string $file): array
    {
        preg_match_all('/^#{1,6} +(.+)$/m', $this->withoutFences($file), $matches);

        $anchors = [];
        $seen = [];
        foreach ($matches[1] as $heading) {
            $text = self::replace('/\[([^\]]*)\]\([^)]*\)/', '$1', trim($heading));
            $anchor = str_replace(' ', '-', self::replace('/[^\p{L}\p{M}\p{N}_ -]/u', '', mb_strtolower($text)));
            $count = $seen[$anchor] ?? 0;
            $seen[$anchor] = $count + 1;
            $anchors[] = 0 === $count ? $anchor : $anchor.'-'.$count;
        }

        return $anchors;
    }

    /** preg_replace() rend null si l'expression échoue (UTF-8 invalide, par exemple) : le test doit alors échouer. */
    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        $result = preg_replace($pattern, $replacement, $subject);
        self::assertIsString($result, sprintf('Expression %s en échec.', $pattern));

        return $result;
    }

    /** Le texte sans les blocs de code, y compris ceux d'une liste, qui sont en retrait. */
    private function withoutFences(string $file): string
    {
        return is_file($file) ? self::replace('/^ *```.*?^ *```/ms', '', self::contents($file)) : '';
    }

    /** Le chemin de la cible depuis la racine, ou null si elle n'existe pas dans le projet. */
    private function resolve(string $file, string $link): ?string
    {
        $target = strtok($link, '#');
        $path = false === $target ? false : realpath(\dirname($file).'/'.$target);
        $root = self::root();

        return false !== $path && str_starts_with($path, $root.'/') ? substr($path, \strlen($root) + 1) : null;
    }

    private function fromRoot(string $file): string
    {
        return substr(realpath($file) ?: $file, \strlen(self::root()) + 1);
    }

    private function read(string $file): string
    {
        return self::contents(self::ROOT.'/'.$file);
    }

    private static function contents(string $path): string
    {
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private static function root(): string
    {
        return (string) realpath(self::ROOT);
    }
}
