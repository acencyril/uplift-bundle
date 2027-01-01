<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Tests;

use Acencyril\UpliftBundle\Command\ShelterCommand;
use Acencyril\UpliftBundle\Policy;
use Acencyril\UpliftBundle\Runner\RunResult;
use Acencyril\UpliftBundle\Shelter\Shelter;
use Acencyril\UpliftBundle\Semver\Version;
use Acencyril\UpliftBundle\Source\PhpAdvisorySource;
use Acencyril\UpliftBundle\Source\PhpFlaw;
use Acencyril\UpliftBundle\Source\PhpFlawSource;
use Acencyril\UpliftBundle\Tests\Fixtures\FakeRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ShelterTest extends TestCase
{
    private string $dir;
    private string $url;
    /** @var resource */
    private $server;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/uplift-shelter-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/site', 0o777, true);
        file_put_contents($this->dir.'/site/r.php', <<<'PHP'
            <?php
            $p = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
            if ('/api/points' === $p) { file_put_contents(__DIR__.'/recu', file_get_contents('php://input')); exit('{}'); }
            if ('/style.css' === $p) { header('Content-Type: text/css'); exit('h1{background:url("img/fond.svg")}'); }
            if ('/img/fond.svg' === $p) { header('Content-Type: image/svg+xml'); exit('<svg/>'); }
            if ('/ancienne' === $p) { header('Location: /produits/', true, 301); exit; }
            if ('/' === $p && is_file(__DIR__.'/panne')) { http_response_code(500); exit; }
            $pages = ['/', '/produits/', '/contact.php', '/été', '/connexion', '/seule'];
            if ('/sitemap.xml' === $p) { header('Content-Type: text/xml'); exit('<urlset><url><loc>http://'.$_SERVER['HTTP_HOST'].'/seule</loc></url></urlset>'); }
            if (!in_array($p, $pages, true)) { http_response_code(404); exit('rien'); }
            echo '<!DOCTYPE html><html lang="fr"><head><meta name="csrf-token" content="SECRET"><link rel=stylesheet href="/style.css?v=3"></head><body class="a"><h1>', $p, '</h1>';
            foreach (['/produits/', '/produits/?page=2', 'contact.php#x', '/%C3%A9t%C3%A9', '/ancienne', '/connexion', '/../../etc/passwd', '/.env', 'https://ailleurs.test/', 'javascript:x'] as $a) { echo '<a href="', $a, '">a</a>'; }
            echo '<form action="/contact.php" method="get"><input type="hidden" name="_token" value="SECRET"><input name="nom"><button>ok</button></form></body></html>';
            PHP);
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $this->url = 'http://'.stream_socket_get_name($s, false);
        fclose($s);
        $this->server = proc_open([\PHP_BINARY, '-S', substr($this->url, 7), $this->dir.'/site/r.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 50 && false === @file_get_contents($this->url.'/produits/'); ++$i) {
            usleep(50000);
        }
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        (new Filesystem())->remove($this->dir);
    }

    public function testACopyThatCanBeRead(): void
    {
        $shelter = new Shelter($this->dir.'/shelter');
        self::assertFalse($shelter->ready());
        self::assertStringContainsString('5 pages', $shelter->prepare($this->url));
        $in = $this->dir.'/shelter/public/__uplift';
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($in, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $found[] = substr((string) $f, \strlen($in));
            self::assertStringNotContainsString('SECRET', (string) file_get_contents((string) $f), 'what belongs to one visitor is not shown to all');
        }
        sort($found);
        self::assertSame(['/ancienne/index.html', '/contact.php/index.html', '/img/fond.svg', '/index.html', '/produits/index.html', '/seule/index.html', '/sitemap.xml', '/style.css', '/uplift-closed.html', '/été/index.html'], $found);
        $page = (string) file_get_contents($in.'/contact.php/index.html');
        self::assertStringContainsString('<body class="a"><div role="status"', $page);
        self::assertStringContainsString('<form inert method="post" action="/uplift-closed"><input disabled name="nom"><button disabled>', $page);
        self::assertSame('0600', substr(sprintf('%o', fileperms($this->dir.'/shelter/key')), -4));
    }

    public function testABadDayDoesNotReplaceAGoodCopy(): void
    {
        $shelter = new Shelter($this->dir.'/shelter');
        $shelter->prepare($this->url);
        touch($this->dir.'/site/panne');
        try {
            $shelter->prepare($this->url);
            self::fail();
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('the previous copy is kept', $e->getMessage());
        }
        self::assertTrue($shelter->ready());
        unlink($this->dir.'/site/panne');
        file_put_contents($this->dir.'/shelter/pages', '40');
        $this->expectExceptionMessage('Only 5 pages');
        $shelter->prepare($this->url);
    }

    public function testItClosesAndComesBackByItself(): void
    {
        $shelter = new Shelter($this->dir.'/shelter');
        try {
            $shelter->follow(['a']);
            self::fail('a site without a copy is never closed');
        } catch (\RuntimeException $e) {
            self::assertFalse($shelter->closed());
        }
        $shelter->prepare($this->url);
        self::assertNull($shelter->follow([]));
        self::assertStringContainsString('read-only', (string) $shelter->follow(['a']));
        self::assertTrue($shelter->closed());
        self::assertNull($shelter->follow(['a']), 'said once');
        $shelter->accept();
        self::assertNull($shelter->follow(['a']));
        self::assertFalse($shelter->closed(), 'somebody decided to live with this one');
        $shelter->follow(['a', 'b']);
        self::assertTrue($shelter->closed(), 'not with the new one');
        self::assertStringContainsString('is back', (string) $shelter->follow([]));
        self::assertFalse($shelter->closed());
        $shelter->close(true);
        $shelter->follow([]);
        self::assertTrue($shelter->closed(), 'closed by hand, opened by hand');
    }

    public function testTheCheckClosesAndOpens(): void
    {
        $audit = static fn (string $severity): RunResult => new RunResult(1, (string) json_encode(['advisories' => ['twig/twig' => [['advisoryId' => 'A', 'cve' => 'CVE-1', 'severity' => $severity, 'affectedVersions' => '<3.0']]]]));
        $clean = new RunResult(0, '{"advisories": []}');
        $shelter = new Shelter($this->dir.'/shelter');
        $check = function (RunResult $said, string $level = 'critical'): array {
            $runner = new FakeRunner(['audit' => $said]);
            $t = new CommandTester(new ShelterCommand($runner, Policy::fromEnv(['UPLIFT_SHELTER' => $level]), $this->dir.'/shelter', $this->dir));
            $code = $t->execute(['action' => 'check']);

            return [$code, $t->getDisplay(), $runner->commands];
        };
        [$code, , $ran] = $check($audit('critical'), 'off');
        self::assertSame([0, []], [$code, $ran], 'off by default');
        [$code, $said] = $check($audit('critical'));
        self::assertSame(1, $code);
        self::assertStringContainsString('NOT read-only', $said);
        $shelter->prepare($this->url);
        [$code, , $ran] = $check($audit('high'));
        self::assertSame(0, $code);
        self::assertStringContainsString('--no-dev', $ran[0]);
        self::assertFalse($shelter->closed());
        $check($audit(''), 'high');
        self::assertFalse($shelter->closed(), 'nobody said how serious it is');
        $check($audit('high'), 'high');
        self::assertTrue($shelter->closed());
        [$code] = $check(new RunResult(1, 'could not resolve host'), 'high');
        self::assertSame(1, $code);
        self::assertTrue($shelter->closed(), 'not checked is not repaired');
        self::assertStringContainsString('open again', $check($audit('high'), 'off')[1]);
        self::assertFalse($shelter->closed(), 'turned off while it was closed');
        $check($audit('high'), 'high');
        self::assertStringContainsString('is back', $check($clean, 'high')[1]);
        self::assertFalse($shelter->closed());
        $shelter->close(true);
        $check($clean, 'off');
        self::assertTrue($shelter->closed(), 'closed by hand, opened by hand');
    }

    public function testByHand(): void
    {
        $run = function (string $action, array $more = []): array {
            $t = new CommandTester(new ShelterCommand(new FakeRunner(), Policy::fromEnv(['UPLIFT_SHELTER_URL' => $this->url]), $this->dir.'/shelter', $this->dir));

            return [$t->execute(['action' => $action] + $more), $t->getDisplay()];
        };
        self::assertStringContainsString('has no copy', $run('status')[1]);
        self::assertSame(1, $run('close')[0]);
        self::assertSame(0, $run('rules')[0], 'before the first copy too');
        self::assertStringContainsString('5 pages', $run('prepare')[1]);
        foreach (['nginx' => 'server { }', 'apache' => '<VirtualHost>', 'caddy' => 'file_server'] as $server => $text) {
            self::assertStringContainsString($text, $run('rules', ['--server' => $server])[1]);
        }
        self::assertSame(1, $run('rules', ['--server' => 'iis'])[0]);
        self::assertSame(0, $run('close')[0]);
        self::assertStringContainsString('read the copy', $run('status')[1]);
        self::assertSame(0, $run('open')[0]);
        self::assertSame(2, $run('nothing')[0]);
    }

    public function testTheOtherNamesOfTheSiteHaveTheirOwnCopy(): void
    {
        $shelter = new Shelter($this->dir.'/shelter');
        $port = parse_url($this->url, \PHP_URL_PORT);
        $shelter->prepare($this->url.', http://localhost:'.$port, $this->url);
        $in = $this->dir.'/shelter/public';
        self::assertFileExists($in.'/__uplift/index.html');
        self::assertFileExists($in.'/__uplift.localhost/index.html');
        foreach (['nginx', 'apache', 'caddy'] as $s) {
            self::assertStringContainsString('__uplift.localhost', $shelter->rules($s, $this->url.',http://localhost:'.$port));
        }
        try {
            $shelter->prepare($this->url.',http://a.test/nothing');
            self::fail();
        } catch (\RuntimeException $e) {
            self::assertFileExists($in.'/__uplift/index.html');
        }
    }

    public function testTheSiteIsReachedBehindItsProxy(): void
    {
        $shelter = new Shelter($this->dir.'/shelter');
        self::assertStringContainsString('5 pages', $shelter->prepare('https://www.example.com', $this->url));
        $map = (string) file_get_contents($this->dir.'/shelter/public/__uplift/sitemap.xml');
        self::assertStringContainsString('www.example.com/seule', $map, 'the site believes it is at its public address');
        $this->expectExceptionMessage('--via');
        $shelter->prepare('https://www.example.com', 'app:80/x');
    }

    public function testTheFolderGoesIntoARuleOfTheServer(): void
    {
        foreach (['relative', '/a/../b', '/a"b', '/a b', "/a\n"] as $bad) {
            try {
                new Shelter($bad);
                self::fail($bad);
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('absolute path', $e->getMessage());
            }
        }
    }

    public function testTheSettingIsChecked(): void
    {
        self::assertSame('off', Policy::fromEnv([])->shelter);
        $this->expectException(\InvalidArgumentException::class);
        Policy::fromEnv(['UPLIFT_SHELTER' => 'medium']);
    }

    /** The rows are the ones of the advisories of November 2026, as the PHP project published them. */
    public static function phpCases(): iterable
    {
        $nov = [['part' => 'sapi-fpm (PHP)', 'affected' => '< 8.2.36', 'patched' => '8.2.36'], ['part' => 'sapi-fpm (PHP)', 'affected' => '>= 8.4.0, < 8.4.28', 'patched' => '8.4.28'], ['part' => 'sapi-fpm (PHP)', 'affected' => '>= 8.5.0, < 8.5.13', 'patched' => '8.5.13']];
        $one = [['part' => 'sapi-fpm (PHP)', 'affected' => '< 8.2.36, >= 8.4.0, < 8.4.28, >= 8.5.0, < 8.5.13', 'patched' => '8.2.36, 8.4.28, 8.5.13']];
        foreach (['a row per branch' => $nov, 'one row' => $one] as $n => $rows) {
            yield $n.', has it' => [$rows, '8.5.12', 'fpm', [], true];
            yield $n.', fixed' => [$rows, '8.5.13', 'fpm', [], false];
            yield $n.', fixed in the older branch' => [$rows, '8.4.28', 'fpm', [], false];
            yield $n.', another server' => [$rows, '8.5.12', 'frankenphp', [], false];
            yield $n.', newer branch' => [$rows, '8.6.0', 'fpm', [], false];
            yield $n.', a branch nobody fixes' => [$rows, '8.1.33', 'fpm', [], null];
        }
        $soap = [['part' => 'ext-soap (PHP)', 'affected' => '>= 8.5.0, < 8.5.13', 'patched' => '8.5.13']];
        yield 'extension not loaded' => [$soap, '8.5.1', 'fpm', ['json'], false];
        yield 'extension loaded' => [$soap, '8.5.1', 'fpm', ['json', 'soap'], true];
        yield 'the engine' => [[['part' => 'engine (PHP)', 'affected' => '>= 8.5.0, < 8.5.13', 'patched' => '8.5.13']], '8.5.1', 'frankenphp', [], true];
        yield 'no fix yet' => [[['part' => 'engine (PHP)', 'affected' => '>= 8.5.0', 'patched' => '']], '8.5.20', 'frankenphp', [], true];
        yield 'a range nobody can read' => [[['part' => 'PHP', 'affected' => 'all', 'patched' => '']], '8.5.20', 'frankenphp', [], true];
        yield 'an unknown server' => [[['part' => 'sapi-new (PHP)', 'affected' => '< 8.5.13', 'patched' => '8.5.13']], '8.5.1', 'frankenphp', [], true];
        yield 'a star' => [[['part' => 'PHP', 'affected' => '8.4.*', 'patched' => '']], '8.5.1', 'frankenphp', [], false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('phpCases')]
    public function testWhichPhpHasAFlaw(array $parts, string $php, string $server, array $extensions, ?bool $expected): void
    {
        self::assertSame($expected, (new PhpFlaw('CVE-1', 'critical', '', $parts))->touches(Version::of($php), $server, $extensions));
    }

    public function testTheFlawsOfPhpCloseTheSiteToo(): void
    {
        $shelter = new Shelter($this->dir.'/shelter');
        $shelter->prepare($this->url);
        $source = new class implements PhpFlawSource {
            public bool $down = false;

            public function flaws(): array
            {
                if ($this->down) {
                    throw new \RuntimeException('The published flaws of PHP could not be read.');
                }
                $row = static fn (string $part): array => [['part' => $part, 'affected' => '>= 8.5.0, < 8.5.13', 'patched' => '8.5.13']];

                return [
                    new PhpFlaw('CVE-FPM', 'critical', '', $row('sapi-fpm (PHP)')),
                    new PhpFlaw('CVE-ENGINE', 'high', 'CVSS:4.0/AV:N/AC:L/AT:N/PR:N/UI:N/VC:H/VI:H/VA:H/SC:N/SI:N/SA:N', $row('engine (PHP)')),
                    new PhpFlaw('CVE-RARE', 'high', 'CVSS:4.0/AV:N/AC:H/AT:P/PR:N/UI:N/VC:H/VI:H/VA:H/SC:N/SI:N/SA:N', $row('engine (PHP)')),
                ];
            }
        };
        $check = function (string $php, string $server, string $level = 'critical', string $audit = '{"advisories": []}') use ($source): array {
            $t = new CommandTester(new ShelterCommand(new FakeRunner(['audit' => new RunResult(0, $audit)]), Policy::fromEnv(['UPLIFT_SHELTER' => $level, 'UPLIFT_SHELTER_PHP' => $server]), $this->dir.'/shelter', $this->dir, 'composer', $source, $php));

            return [$t->execute(['action' => 'check']), $t->getDisplay()];
        };
        self::assertStringContainsString('not looked at', $check('8.5.1', 'off')[1]);
        $check('8.5.1', 'frankenphp');
        self::assertFalse($shelter->closed(), 'the flaw is in a server this site does not use');
        $check('8.5.1', 'fpm');
        self::assertTrue($shelter->closed());
        self::assertSame("php|CVE-FPM\n", file_get_contents($this->dir.'/shelter/flaws'));
        $source->down = true;
        self::assertSame(1, $check('8.5.13', 'fpm')[0]);
        self::assertTrue($shelter->closed(), 'not checked is not repaired');
        $source->down = false;
        self::assertSame(1, $check('8.5.13', 'fpm', 'critical', 'no network')[0]);
        self::assertTrue($shelter->closed(), 'half an answer does not open it');
        $check('8.5.13', 'fpm');
        self::assertFalse($shelter->closed(), 'PHP was updated');
        $check('8.5.1', 'frankenphp', 'high');
        self::assertSame("php|CVE-ENGINE\n", file_get_contents($this->dir.'/shelter/flaws'), 'the rare circumstance does not count');
        $check('8.5.13', 'frankenphp', 'high');
        [$code, $said] = $check('8.1.33', 'fpm');
        self::assertSame(0, $code);
        self::assertFalse($shelter->closed());
    }

    public function testThePhpProjectsList(): void
    {
        $row = static fn (string $id): array => ['ghsa_id' => 'GHSA-'.$id, 'cve_id' => 'a' === $id ? 'CVE-A' : null, 'severity' => 'a' === $id ? 'critical' : 'medium', 'description' => 'long', 'cvss' => ['vector_string' => null], 'cvss_severities' => ['cvss_v4' => ['vector_string' => 'CVSS:4.0/AV:N/AC:L/AT:N/PR:N/UI:N/VC:H/VI:H/VA:H/SC:N/SI:N/SA:N']], 'vulnerabilities' => [['package' => ['ecosystem' => '', 'name' => 'engine (PHP)'], 'vulnerable_version_range' => '>= 8.5.0, < 8.5.13', 'patched_versions' => '8.5.13']]];
        $asked = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$asked, $row): MockResponse {
            $asked[] = $url;

            return 1 === \count($asked)
                ? new MockResponse((string) json_encode([$row('a')]), ['response_headers' => ['link' => '<https://api.github.com/repositories/1/security-advisories?after=x>; rel="next"']])
                : new MockResponse((string) json_encode([$row('b'), ['withdrawn_at' => '2026'] + $row('c')]));
        });
        $file = $this->dir.'/php-flaws.json';
        $flaws = (new PhpAdvisorySource($http, file: $file))->flaws();
        self::assertSame(['CVE-A', 'GHSA-b'], array_map(static fn (PhpFlaw $f): string => $f->id, $flaws));
        self::assertTrue($flaws[0]->open());
        self::assertStringNotContainsString('long', (string) file_get_contents($file));
        (new PhpAdvisorySource($http, file: $file))->flaws();
        self::assertCount(2, $asked, 'an hour between two questions');
        foreach ([new MockResponse('', ['http_code' => 403]), new MockResponse('[]'), new MockResponse('{"message": "no"}')] as $bad) {
            try {
                (new PhpAdvisorySource(new MockHttpClient($bad)))->flaws();
                self::fail('an unreadable list is not an empty one');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('could not be read', $e->getMessage());
            }
        }
    }
}
