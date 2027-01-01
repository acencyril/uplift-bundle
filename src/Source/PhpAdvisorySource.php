<?php

declare(strict_types=1);

namespace Acencyril\UpliftBundle\Source;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The advisories the PHP project publishes on GitHub (php/php-src), the same day as the releases that fix them. No key
 * needed; GitHub allows 60 requests an hour to an address, so the list is read at most once an hour and kept in a file.
 */
final class PhpAdvisorySource implements PhpFlawSource
{
    private const PAGES = 5;
    private readonly HttpClientInterface $http;

    public function __construct(?HttpClientInterface $http = null, private readonly string $url = 'https://api.github.com/repos/php/php-src/security-advisories', private readonly string $file = '', private readonly int $seconds = 3600)
    {
        $this->http = $http ?? HttpClient::create();
    }

    public function flaws(): array
    {
        $kept = '' !== $this->file && is_file($this->file) ? json_decode((string) @file_get_contents($this->file), true) : null;
        if (\is_array($kept) && \is_array($kept['list'] ?? null) && ($kept['url'] ?? '') === $this->url && ($kept['at'] ?? 0) > time() - $this->seconds && $kept['at'] <= time()) {
            return self::read($kept['list']);
        }
        $list = [];
        $next = $this->url.'?state=published&sort=published&per_page=100';
        try {
            for ($i = 0; null !== $next && $i < self::PAGES; ++$i) {
                $answer = $this->http->request('GET', $next, ['timeout' => 20, 'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'uplift-bundle']]);
                $page = $answer->toArray();
                if (!array_is_list($page)) {
                    throw new \RuntimeException('not a list');
                }
                // only what is used is kept: the texts are long
                array_push($list, ...array_map(static fn (mixed $a): array => \is_array($a) ? array_intersect_key($a, ['ghsa_id' => 1, 'cve_id' => 1, 'severity' => 1, 'cvss' => 1, 'cvss_severities' => 1, 'vulnerabilities' => 1, 'withdrawn_at' => 1]) : [], $page));
                $next = preg_match('/<([^>]+)>;\s*rel="next"/', implode(',', $answer->getHeaders()['link'] ?? []), $m) && parse_url($m[1], \PHP_URL_HOST) === parse_url($this->url, \PHP_URL_HOST) ? $m[1] : null;
            }
            if ([] === $list) {
                throw new \RuntimeException('an empty list');
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('The published flaws of PHP could not be read ('.$e->getMessage().').', 0, $e);
        }
        if ('' !== $this->file && is_dir(\dirname($this->file))) {
            $tmp = $this->file.'.'.bin2hex(random_bytes(4));
            if (false !== @file_put_contents($tmp, json_encode(['at' => time(), 'url' => $this->url, 'list' => $list]))) {
                @rename($tmp, $this->file);
            }
        }

        return self::read($list);
    }

    /** @param array<mixed> $list @return list<PhpFlaw> */
    private static function read(array $list): array
    {
        $out = [];
        foreach ($list as $a) {
            if (!\is_array($a) || !empty($a['withdrawn_at']) || [] === ($a['vulnerabilities'] ?? [])) {
                continue;
            }
            $severity = strtolower((string) ($a['severity'] ?? ''));
            $vector = (string) ($a['cvss']['vector_string'] ?? '') ?: (string) ($a['cvss_severities']['cvss_v4']['vector_string'] ?? '') ?: (string) ($a['cvss_severities']['cvss_v3']['vector_string'] ?? '');
            $out[] = new PhpFlaw(
                (string) ($a['cve_id'] ?? '') ?: (string) ($a['ghsa_id'] ?? '?'),
                'moderate' === $severity ? 'medium' : $severity,
                $vector,
                array_map(static fn (array $v): array => ['part' => (string) ($v['package']['name'] ?? ''), 'affected' => (string) ($v['vulnerable_version_range'] ?? ''), 'patched' => (string) ($v['patched_versions'] ?? '')], array_values(array_filter($a['vulnerabilities'], 'is_array'))),
            );
        }

        return $out;
    }
}
