<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Shelter;

/**
 * Read-only mode. While a grave flaw is open, the web server shows a copy of the site made beforehand, as plain files:
 * PHP receives nothing from the visitors, so the flaw cannot be reached from the site. The switch is a file: no reload,
 * no root, and the site comes back the moment it is removed.
 *
 *   on         the switch: "auto" when a flaw put it there, "hand" when a person did
 *   key        what opens the real site in spite of the switch, to repair it and to look at it
 *   accepted   the flaws somebody decided to live with (uplift:shelter open)
 *   public/    what the visitors read
 */
final class Shelter
{
    public const HEADER = 'X-Uplift-Shelter';
    private const MOST_PAGES = 1000;
    private const MOST_FILES = 5000;
    private const MOST_BYTES = 1000000000;
    private const MOST_ONE = 30000000;
    private const SECONDS = 1200;
    /** what the web server may show; nothing that it could run */
    private const KEPT = ['css', 'js', 'mjs', 'map', 'json', 'webmanifest', 'xml', 'txt', 'ico', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'bmp', 'svg', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'pdf', 'mp3', 'mp4', 'webm', 'ogg', 'm4a', 'vtt', 'wasm', 'html', 'htm'];
    /** the pages that need the application: they lead to the page that explains */
    private const CLOSED = '#/(log-?(in|out|off)|sign-?(in|up|out)|connexion|deconnexion|admin|administrator|wp-admin|wp-login\.php|wp-json|xmlrpc\.php|register|inscription|panier|cart|basket|checkout|commande|order|compte|mon-compte|account|my-account|profile?|profil|api|_profiler|_wdt)(/|\.|$)#i';

    private string $base = '';
    private string $via = '';
    private int $bytes = 0;
    private float $end = 0.0;
    /** @var array<string, true> */
    private array $seen = [];
    /** @var list<string> */
    private array $pages = [];
    /** @var list<string> */
    private array $files = [];
    private int $asked = 0;

    public function __construct(public readonly string $dir)
    {
        if ('' === $dir || '/' !== $dir[0] || 1 !== preg_match('#^/[A-Za-z0-9._/-]+$#D', $dir) || str_contains($dir.'/', '/../')) {
            throw new \RuntimeException('The shelter directory must be an absolute path made of letters, digits, dots, dashes and underscores (uplift.shelter_dir).'.('' === $dir ? '' : ' Given: '.$dir));
        }
    }

    public function closed(): bool
    {
        clearstatcache();

        return is_file($this->dir.'/on');
    }

    public function ready(): bool
    {
        return is_file($this->dir.'/public/__uplift/index.html') && is_file($this->dir.'/public/__uplift/uplift-closed.html');
    }

    /** For the scripts that visit the real site while its visitors read the copy. */
    public function key(): string
    {
        return trim((string) @file_get_contents($this->dir.'/key'));
    }

    public function close(bool $hand): void
    {
        if (!$this->ready()) {
            throw new \RuntimeException('The site is NOT read-only: there is no copy to show yet. Run uplift:shelter prepare first.');
        }
        if (!$this->closed()) {
            $this->put('on', $hand ? "hand\n" : "auto\n", 0o644);
        }
    }

    public function open(): void
    {
        if ($this->closed() && !@unlink($this->dir.'/on')) {
            throw new \RuntimeException('The site could not be opened again: '.$this->dir.'/on cannot be removed.');
        }
    }

    /**
     * What to do after the flaws were compared. A site closed by hand is only opened by hand.
     *
     * @param list<string> $flaws the ones that close a site
     *
     * @return string|null what changed
     */
    public function follow(array $flaws): ?string
    {
        $left = array_diff($flaws, $this->lines('accepted'));
        $was = $this->closed();
        if ([] !== $left) {
            $this->close(false);
            $this->put('flaws', implode("\n", $flaws)."\n", 0o600);

            return $was ? null : 'A grave flaw is open: the site is now read-only.';
        }
        if ([] === $flaws) {
            @unlink($this->dir.'/flaws');
            @unlink($this->dir.'/accepted');
        }
        if ($was && 'auto' === trim((string) @file_get_contents($this->dir.'/on'))) {
            $this->open();

            return 'No grave flaw left: the site is back.';
        }

        return null;
    }

    /** A person opens the site again: the flaws of now no longer close it, a new one will. */
    public function accept(): void
    {
        $now = array_unique([...$this->lines('accepted'), ...$this->lines('flaws')]);
        if ([] !== $now) {
            $this->put('accepted', implode("\n", $now)."\n", 0o600);
        }
        $this->open();
    }

    /**
     * Visits the site as anybody would, and keeps what it reads. The copy of before stays until this one is whole.
     *
     * @param string $urls its address; several, separated by commas, when the same application answers to other names
     */
    public function prepare(string $urls, string $via = ''): string
    {
        $said = $bad = [];
        foreach (self::addresses($urls) as $i => $url) {
            try {
                $said[] = (0 === $i ? '' : $url.' : ').$this->copy($url, $via, 0 === $i ? '__uplift' : '__uplift.'.self::host($url));
            } catch (\RuntimeException $e) {
                $bad[] = (0 === $i ? '' : $url.' : ').$e->getMessage();
            }
        }
        if ([] !== $bad) {
            throw new \RuntimeException(implode("\n", [...$said, ...$bad]));
        }

        return implode("\n", $said);
    }

    /** @return non-empty-list<string> */
    private static function addresses(string $urls): array
    {
        $out = array_values(array_unique(array_map(static fn (string $u): string => rtrim(trim($u), '/'), explode(',', $urls))));
        foreach ($out as $u) {
            if (!preg_match('#^https?://[A-Za-z0-9.-]+(?::\d+)?$#D', $u)) {
                throw new \RuntimeException('Give the address of the site: --url=https://www.example.com, or UPLIFT_SHELTER_URL.');
            }
        }

        return $out;
    }

    private static function host(string $url): string
    {
        return strtolower((string) parse_url($url, \PHP_URL_HOST));
    }

    private function copy(string $url, string $via, string $name): string
    {
        $this->seen = $this->pages = $this->files = [];
        $this->asked = $this->bytes = 0;
        // behind a proxy, the site is asked where it is, as if it had been reached at its public address
        if ('' !== $via && !preg_match('#^https?://[A-Za-z0-9._-]+(:\d+)?$#D', $via = rtrim($via, '/'))) {
            throw new \RuntimeException('--via is the address to connect to, like http://app:80');
        }
        $this->via = $via;
        if ($this->closed()) {
            throw new \RuntimeException('The site is read-only right now: its copy is not made again.');
        }
        $this->base = $url;
        $count = '__uplift' === $name ? 'pages' : 'pages.'.substr($name, 9);
        $this->end = microtime(true) + self::SECONDS;
        $this->folder();
        $lock = fopen($this->dir.'/lock', 'c');
        if (false === $lock || !flock($lock, \LOCK_EX | \LOCK_NB)) {
            throw new \RuntimeException('This copy is already being made.');
        }
        foreach (glob($this->dir.'/public/new-*') ?: [] as $old) {
            self::remove($old);
        }
        $new = $this->dir.'/public/new-'.bin2hex(random_bytes(4));
        mkdir($new, 0o755);
        try {
            $home = $this->home();
            $this->visit($new, $home);
            $n = \count($this->pages);
            $before = (int) @file_get_contents($this->dir.'/'.$count);
            if ($n * 2 < $before) {
                throw new \RuntimeException('Only '.$n.' pages read, '.$before.' the last time: the previous copy is kept. If this is expected, remove '.$this->dir.'/'.$count.' and run it again.');
            }
            $this->write($new, 'uplift-closed.html', self::page());
            $live = $this->dir.'/public/'.$name;
            $old = $this->dir.'/public/old';
            if (is_dir($live) && !rename($live, $old) || !rename($new, $live)) {
                throw new \RuntimeException('The new copy could not take the place of the previous one.');
            }
            self::remove($old);
            $this->put($count, $n."\n", 0o644);
        } finally {
            self::remove($new);
            fclose($lock);
        }

        return 'Copy ready: '.$n.' page'.($n > 1 ? 's' : '').' and '.\count($this->files).' files, '.max(1, (int) round($this->bytes / 1000000)).' MB.'
            .($this->asked > 0 ? ' '.$this->asked.' link'.($this->asked > 1 ? 's' : '').' with a "?" (next pages, searches) will show the page without it.' : '');
    }

    /** The first page that answers, when the site sends its visitors to https or to www. */
    private function home(): string
    {
        $path = '/';
        for ($i = 0; $i < 5; ++$i) {
            [$status, $type, $text, $to] = $this->get($path);
            if (200 === $status && str_contains($type, 'html')) {
                return $path;
            }
            if ($status < 300 || $status >= 400 || '' === $to || !preg_match('#^(https?://[^/?\#]+)?(/[^?\#]*)?#', $to, $m)) {
                break;
            }
            if ('' !== ($m[1] ?? '')) {
                $name = static fn (string $u): string => (string) preg_replace('/^www\./', '', (string) parse_url($u, \PHP_URL_HOST));
                if ($name($m[1]) !== $name($this->base)) {
                    break;
                }
                $this->base = $m[1];
            }
            $path = $m[2] ?? '/';
        }
        throw new \RuntimeException('The home page does not answer normally ('.($status ?: 'no answer').'): the previous copy is kept.');
    }

    private function visit(string $to, string $home): void
    {
        $queue = ['/', $home];
        foreach ($this->map() as $page) {
            $queue[] = $page;
        }
        $assets = [];
        while ([] !== $queue) {
            $path = (string) array_shift($queue);
            if (isset($this->seen[$path]) || \count($this->pages) >= self::MOST_PAGES || $this->late()) {
                continue;
            }
            $this->seen[$path] = true;
            [$status, $type, $text, $next] = $this->get($path);
            if ($status >= 300 && $status < 400 && null !== $there = $this->local($next, $path)) {
                // a page that moved leads to the other one, as on the site
                $this->save($to, $path, '<!doctype html><meta charset="utf-8"><meta http-equiv="refresh" content="0;url='.htmlspecialchars($there).'"><a href="'.htmlspecialchars($there).'">'.htmlspecialchars($there).'</a>');
                $queue[] = $there;
                continue;
            }
            if (200 !== $status) {
                continue;
            }
            if (!str_contains($type, 'html')) {
                $assets[$path] = true;
                unset($this->seen[$path]);
                continue;
            }
            [$links, $files] = $this->links($text, $path);
            if ($this->save($to, $path, self::still(self::utf8($text, $type)))) {
                $this->pages[] = $path;
            }
            array_push($queue, ...$links);
            $assets += array_fill_keys($files, true);
        }
        $assets += ['/favicon.ico' => true, '/robots.txt' => true, '/sitemap.xml' => true];
        $queue = array_map('strval', array_keys($assets));
        while ([] !== $queue) {
            $ask = (string) array_shift($queue);
            $path = explode('?', $ask, 2)[0];
            if (isset($this->seen[$path]) || \count($this->files) >= self::MOST_FILES || $this->late() || !\in_array(strtolower(pathinfo($path, \PATHINFO_EXTENSION)), self::KEPT, true)) {
                continue;
            }
            $this->seen[$path] = true;
            [$status, $type, $text] = $this->get($ask);
            if (200 !== $status || str_contains($type, 'html')) {
                continue;
            }
            if ($this->write($to, self::name($path), $text)) {
                $this->files[] = $path;
            }
            if (str_contains($type, 'css') || str_ends_with($path, '.css')) {
                preg_match_all('#url\(\s*[\'"]?([^\'")]+)|@import\s+[\'"]([^\'"]+)#', $text, $m);
                foreach ([...$m[1], ...$m[2]] as $u) {
                    if ('' !== $u && null !== $f = $this->local($u, $path, true)) {
                        $queue[] = $f;
                    }
                }
            }
        }
    }

    private function late(): bool
    {
        return microtime(true) > $this->end || $this->bytes > self::MOST_BYTES;
    }

    /** The pages the site itself gives to the search engines. @return list<string> */
    private function map(): array
    {
        $out = [];
        $queue = ['/sitemap.xml'];
        [$status, , $robots] = $this->get('/robots.txt');
        if (200 === $status && preg_match_all('/^\s*Sitemap:\s*(\S+)/mi', $robots, $m)) {
            foreach ($m[1] as $u) {
                $queue[] = (string) $this->local($u, '/');
            }
        }
        $read = [];
        while ([] !== $queue && \count($read) < 30) {
            $one = (string) array_shift($queue);
            if ('' === $one || isset($read[$one])) {
                continue;
            }
            $read[$one] = true;
            [$status, , $text] = $this->get($one);
            if (200 !== $status || !preg_match_all('#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s]+)#', $text, $m)) {
                continue;
            }
            foreach ($m[1] as $u) {
                if (null !== $p = $this->local(html_entity_decode($u), '/')) {
                    str_contains($text, '<sitemapindex') || str_ends_with($p, '.xml') ? $queue[] = $p : $out[] = $p;
                }
            }
        }

        return \array_slice($out, 0, self::MOST_PAGES);
    }

    /** @return array{list<string>, list<string>} the pages, then the files */
    private function links(string $html, string $from): array
    {
        $pages = $files = [];
        $text = (string) preg_replace('#<!--.*?-->#s', '', $html);
        preg_match_all('#<(a|area|link|script|img|source|video|audio|iframe|object|embed|use|image|input)\b([^>]*)>#i', $text, $tags, \PREG_SET_ORDER);
        foreach ($tags as [, $tag, $inside]) {
            preg_match_all('#\b(href|src|poster|data-src|data-srcset|srcset|data)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))#i', $inside, $at, \PREG_SET_ORDER);
            foreach ($at as $a) {
                $value = html_entity_decode(trim(($a[2] ?? '').($a[3] ?? '').($a[4] ?? '')), \ENT_QUOTES | \ENT_HTML5);
                $several = str_ends_with(strtolower($a[1]), 'srcset');
                foreach ($several ? array_map(static fn (string $s): string => explode(' ', trim($s))[0], explode(',', $value)) : [$value] as $u) {
                    $page = \in_array(strtolower($tag), ['a', 'area', 'iframe'], true);
                    if (null === $p = $this->local($u, $from, !$page)) {
                        continue;
                    }
                    $page && !\in_array(strtolower(pathinfo($p, \PATHINFO_EXTENSION)), array_diff(self::KEPT, ['html', 'htm']), true) ? $pages[] = $p : $files[] = $p;
                }
            }
        }
        preg_match_all('#url\(\s*(?:[\'"]|&quot;)?([^\'")&]+)#', $text, $m);
        // the modules a page names (importmap), and the pictures given to the scripts
        preg_match_all('#"(\\\\?/[^"<>\s]{1,300}\.(?:js|mjs|css|png|jpe?g|webp|avif|svg|woff2?)(?:\?[^"<>\s]*)?)"#', $text, $n);
        foreach ([...$m[1], ...array_map('stripslashes', $n[1])] as $u) {
            if (null !== $p = $this->local($u, $from, true)) {
                $files[] = $p;
            }
        }

        return [$pages, $files];
    }

    /** An address of this site, as a path. Null for the others and for what needs the application. */
    private function local(string $u, string $from, bool $file = false): ?string
    {
        $u = trim(explode('#', $u, 2)[0]);
        if ('' === $u || preg_match('#^(?!https?:)[a-z][a-z0-9+.-]*:#i', $u)) {
            return null;
        }
        if (str_starts_with($u, '//')) {
            $u = explode(':', $this->base)[0].':'.$u;
        }
        if (preg_match('#^https?://([^/?]+)(.*)$#i', $u, $m)) {
            $host = static fn (string $h): string => (string) preg_replace('/^www\./', '', strtolower($h));
            if ($host($m[1]) !== $host(substr((string) strstr($this->base, '://'), 3))) {
                return null;
            }
            $u = '' === $m[2] || '?' === $m[2][0] ? '/'.$m[2] : $m[2];
        }
        [$path, $ask] = explode('?', $u, 2) + [1 => ''];
        if ('' === $path) {
            $path = $from;
        } elseif ('/' !== $path[0]) {
            $path = substr($from, 0, (int) strrpos($from, '/') + 1).$path;
        }
        $parts = [];
        foreach (explode('/', substr($path, 1)) as $p) {
            if ('..' === $p) {
                array_pop($parts);
            } elseif ('.' !== $p) {
                $parts[] = $p;
            }
        }
        $path = '/'.implode('/', $parts);
        if (!$file && preg_match(self::CLOSED, $path) || null === self::name($path)) {
            return null;
        }
        if ('' !== $ask && !$file) {
            ++$this->asked;

            return null;
        }

        return $path.('' === $ask ? '' : '?'.$ask);
    }

    /** Where a path goes in the copy. Null when it could go out of it, or hide something. */
    private static function name(string $path): ?string
    {
        $p = rawurldecode($path);
        if ('' === $p || '/' !== $p[0] || \strlen($p) > 1000 || preg_match('#[\x00-\x1f\\\\]|/\.(?!well-known/)|//|^/__uplift#', $p)) {
            return null;
        }
        foreach (explode('/', $p) as $part) {
            if (\strlen($part) > 200) {
                return null;
            }
        }

        return ltrim($p, '/');
    }

    private function save(string $to, string $path, string $html): bool
    {
        $name = self::name($path);
        if (null === $name) {
            return false;
        }

        return $this->write($to, preg_match('/\.html?$/i', $name) ? $name : rtrim($name, '/').('' === rtrim($name, '/') ? '' : '/').'index.html', $html);
    }

    private function write(string $to, ?string $name, string $text): bool
    {
        if (null === $name || '' === $name) {
            return false;
        }
        $f = $to.'/'.$name;
        // the folder is new and ours: no link can wait there
        if (!is_dir(\dirname($f)) && !@mkdir(\dirname($f), 0o755, true) || is_dir($f) || false === @file_put_contents($f, $text)) {
            return false;
        }
        for ($d = \dirname($f); \strlen($d) > \strlen($to); $d = \dirname($d)) {
            @chmod($d, 0o755);
        }
        chmod($f, 0o644);
        $this->bytes += \strlen($text);

        return true;
    }

    /** The page, with a word for its reader and its forms at rest. */
    public static function still(string $html): string
    {
        // what a form keeps hidden belongs to one visitor, and nobody can send it
        $html = (string) preg_replace_callback('#<form\b[^>]*>.*?</form>#is', static function (array $m): string {
            $form = (string) preg_replace('#<input\b[^>]*\btype\s*=\s*["\']?hidden\b[^>]*>#i', '', $m[0]);
            $form = (string) preg_replace('#<(input|button|select|textarea)\b(?![^>]*\sdisabled\b)#i', '<$1 disabled', $form);

            // "post": whatever a script lets through never ends in an address
            return (string) preg_replace_callback('#^<form\b([^>]*)>#i', static fn (array $f): string => '<form inert method="post" action="/uplift-closed"'.preg_replace('#\s(method|action|inert)(\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?#i', '', $f[1]).'>', $form);
        }, $html);
        $html = (string) preg_replace('#<meta\b[^>]*\bname\s*=\s*["\']?csrf[^>]*>#i', '', $html);
        $french = 1 === preg_match('#<html\b[^>]*\blang\s*=\s*["\']?fr#i', $html);
        $say = $french ? 'Site en maintenance. Vous pouvez le lire, mais les comptes, les formulaires et les paiements sont coupés pour le moment.' : 'This site is under maintenance. You can read it, but accounts, forms and payments are off for now.';
        $line = '<div role="status" style="all:initial;display:block;box-sizing:border-box;width:100%;padding:12px 16px;background:#1d2327;color:#fff;font:600 16px/1.4 system-ui,sans-serif;text-align:center;position:relative;z-index:2147483647">'.$say.'</div>';
        $with = preg_replace('#<body\b[^>]*>#i', '$0'.$line, $html, 1, $n);

        return 1 === $n ? (string) $with : $line.$html;
    }

    private static function utf8(string $text, string $type): string
    {
        if (!preg_match('/charset=["\']?([\w-]+)/', $type, $m) || \in_array($m[1], ['utf-8', 'utf8'], true) || !\function_exists('iconv') || false === $new = @iconv($m[1], 'UTF-8//IGNORE', $text)) {
            return $text;
        }

        return (string) preg_replace('/(<meta\b[^>]*charset\s*=\s*["\']?)[\w-]+/i', '$1utf-8', $new);
    }

    private static function page(): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Maintenance</title><style>body{margin:0;min-height:100vh;display:grid;place-content:center;padding:24px;box-sizing:border-box;font:18px/1.5 system-ui,sans-serif;color:#1d2327;background:#fff}main{max-width:34em}h1{font-size:28px;line-height:1.2;margin:0 0 12px}p{margin:0 0 16px}a{color:inherit}</style></head><body><main><h1>This part of the site is under maintenance</h1><p>It will be back soon. Until then, you can read the rest of the site.</p><p lang="fr">Cette partie du site est en maintenance. Elle revient bientôt, et le reste du site peut se lire.</p><p><a href="/">Home / Accueil</a></p></main></body></html>';
    }

    /** @return array{int, string, string, string} status, type, text, where it leads */
    private function get(string $path): array
    {
        $f = @fopen(($this->via ?: $this->base).$path, 'r', false, stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true, 'follow_location' => 0, 'header' => "User-Agent: uplift-shelter\r\nAccept: text/html,*/*\r\nConnection: close".('' === $this->via ? '' : "\r\nHost: ".substr((string) strstr($this->base, '://'), 3)."\r\nX-Forwarded-Proto: ".explode(':', $this->base)[0])]]));
        if (false === $f) {
            return [0, '', '', ''];
        }
        $text = (string) stream_get_contents($f, self::MOST_ONE + 1);
        $said = implode("\n", stream_get_meta_data($f)['wrapper_data'] ?? []);
        fclose($f);
        if (\strlen($text) > self::MOST_ONE) {
            return [0, '', '', ''];
        }

        return [
            preg_match('#^HTTP/\S+ (\d{3})#m', $said, $m) ? (int) $m[1] : 0,
            preg_match('#^Content-Type:\s*([^\n]+)#mi', $said, $m) ? strtolower(trim($m[1])) : '',
            $text,
            preg_match('#^Location:\s*([^\n]+)#mi', $said, $m) ? trim($m[1]) : '',
        ];
    }

    /** The folder and its key. A container can ask for the rules before the first copy: nothing closes without one. */
    private function folder(): void
    {
        foreach (['', '/public'] as $d) {
            if (!is_dir($this->dir.$d) && !@mkdir($this->dir.$d, 0o755, true)) {
                throw new \RuntimeException('This account cannot create '.$this->dir.'.');
            }
            @chmod($this->dir.$d, 0o755);
        }
        if ('' === $this->key()) {
            $this->put('key', bin2hex(random_bytes(16))."\n", 0o600);
        }
    }

    /** What the web server must be told, once. */
    public function rules(string $server, string $urls = ''): string
    {
        // the other names of the same application have a copy of their own
        $hosts = '' === $urls ? [] : array_map([self::class, 'host'], \array_slice(self::addresses($urls), 1));
        $nginx = implode('', array_map(static fn (string $h): string => "\nif (\$host = \"$h\") { set \$uplift_copy __uplift.$h; }", $hosts));
        $apache = implode('', array_map(static fn (string $h): string => "\nRewriteCond \"%{HTTP_HOST}\" \"^".preg_quote($h)."(:\\d+)?\$\" [NC]\nRewriteRule \"^\" \"-\" [E=UPLIFT_COPY:__uplift.$h]", $hosts));
        $caddy = implode('', array_map(static fn (string $h): string => "\n    $h __uplift.$h", $hosts));
        $skip = 4 + \count($hosts) + 1;
        $d = rtrim($this->dir, '/');
        $this->folder();
        $key = $this->key();
        switch ($server) {
            case 'nginx':
                return <<<TXT
                    # Uplift, read-only mode. In the server { } block of the site, before its locations.
                    set \$uplift_shelter 0;
                    if (-f $d/on) { set \$uplift_shelter 1; }
                    if (\$http_x_uplift_shelter = "$key") { set \$uplift_shelter 0; }
                    if (\$uri ~ "^/__uplift") { set \$uplift_shelter 0; }
                    set \$uplift_copy __uplift;$nginx
                    if (\$uplift_shelter) { rewrite ^ /\$uplift_copy\$uri last; }
                    location ^~ /__uplift {
                        internal;
                        root $d/public;
                        charset utf-8;
                        add_header Cache-Control "no-store" always;
                        add_header X-Content-Type-Options "nosniff" always;
                        add_header Retry-After "3600" always;
                        error_page 403 404 405 =503 /__uplift/uplift-closed.html;
                        try_files \$uri \$uri/index.html =404;
                    }

                    TXT;
            case 'apache':
                return <<<TXT
                    # Uplift, read-only mode. In the <VirtualHost> of the site. Modules: rewrite and headers.
                    RewriteEngine On
                    RewriteCond "$d/on" !-f [OR]
                    RewriteCond "%{HTTP:X-Uplift-Shelter}" "=$key"
                    RewriteRule "^" "-" [S=$skip]
                    RewriteRule "^" "-" [E=UPLIFT_COPY:__uplift]$apache
                    RewriteCond "%{REQUEST_METHOD}" "!^(GET|HEAD)\$"
                    RewriteRule "^" "-" [R=503,L]
                    RewriteCond "$d/public/%{ENV:UPLIFT_COPY}%{REQUEST_URI}" -f
                    RewriteRule "^" "$d/public/%{ENV:UPLIFT_COPY}%{REQUEST_URI}" [L]
                    RewriteCond "$d/public/%{ENV:UPLIFT_COPY}%{REQUEST_URI}/index.html" -f
                    RewriteRule "^" "$d/public/%{ENV:UPLIFT_COPY}%{REQUEST_URI}/index.html" [L]
                    RewriteRule "^" "-" [R=503,L]
                    <If "-f '$d/on' && %{HTTP:X-Uplift-Shelter} != '$key'">
                        ErrorDocument 503 "<!doctype html><meta charset=utf-8><title>Maintenance</title><h1>This part of the site is under maintenance</h1><p>It will be back soon. <a href=/>Home</a></p><p lang=fr>Cette partie du site est en maintenance.</p>"
                        Header always set Cache-Control "no-store"
                        Header always set Retry-After "3600"
                    </If>
                    <Directory "$d/public">
                        Require all granted
                        AllowOverride None
                        Options None
                        AddDefaultCharset utf-8
                    </Directory>

                    TXT;
            case 'caddy':
                return <<<TXT
                    # Uplift, read-only mode. In the block of the site, before the rest. The same with FrankenPHP.
                    map {host} {uplift_copy} { $caddy
                        default __uplift
                    }
                    @uplift_shelter {
                        file {
                            root $d
                            try_files /on
                        }
                        not header X-Uplift-Shelter $key
                    }
                    route @uplift_shelter {
                        header Cache-Control no-store
                        header X-Content-Type-Options nosniff
                        header Retry-After 3600
                        root * $d/public/{uplift_copy}
                        @uplift_page {
                            method GET HEAD
                            file {
                                try_files {path} {path}/index.html
                            }
                        }
                        rewrite @uplift_page {file_match.relative}
                        file_server @uplift_page
                        root * $d/public/__uplift
                        rewrite * /uplift-closed.html
                        method GET
                        file_server {
                            status 503
                        }
                    }

                    TXT;
        }
        throw new \RuntimeException('--server is nginx, apache or caddy (caddy for FrankenPHP).');
    }

    /** @return list<string> */
    private function lines(string $file): array
    {
        return array_values(array_filter(explode("\n", (string) @file_get_contents($this->dir.'/'.$file))));
    }

    private function put(string $file, string $text, int $mode): void
    {
        $old = umask(0o077);
        $tmp = $this->dir.'/'.$file.'.'.bin2hex(random_bytes(4));
        $ok = false !== @file_put_contents($tmp, $text) && chmod($tmp, $mode) && rename($tmp, $this->dir.'/'.$file);
        umask($old);
        if (!$ok) {
            throw new \RuntimeException('Cannot write in '.$this->dir.'. Nothing changed for the visitors.');
        }
    }

    private static function remove(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $n) {
            is_dir($dir.'/'.$n) && !is_link($dir.'/'.$n) ? self::remove($dir.'/'.$n) : @unlink($dir.'/'.$n);
        }
        @rmdir($dir);
    }
}
