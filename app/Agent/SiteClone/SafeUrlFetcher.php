<?php

namespace App\Agent\SiteClone;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Throwable;

/**
 * 仿站唯一网络出口。
 *
 * 所有 URL 在建立连接前都要经过协议、端口、UserInfo、DNS 解析与 IP 段校验；
 * 连接固定到已校验的 IP，并保留 Host 与 TLS SNI，避免 DNS 重绑定。
 * 重定向逐跳重新校验，最多 5 跳。
 */
class SafeUrlFetcher
{
    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    /**
     * @param  (Closure(string): array<int, string>)|null  $resolver
     * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $transport
     */
    public function __construct(
        private readonly ?Closure $resolver = null,
        private readonly ?Closure $transport = null,
    ) {}

    /**
     * 归一化 URL：补全协议、拒绝异常协议/端口/UserInfo/控制字符。
     */
    public function normalizeUrl(string $url, ?string $base = null): string
    {
        $url = trim($url);

        if ($url === '') {
            throw new SiteCloneException('URL 不能为空', 'invalid_url');
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $url) === 1 || str_contains($url, '\\')) {
            throw new SiteCloneException('URL 含控制字符或反斜杠', 'invalid_url');
        }

        if ($base !== null && $base !== '' && preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) !== 1) {
            try {
                $url = (string) UriResolver::resolve(new Uri($this->normalizeUrl($base)), new Uri($url));
            } catch (Throwable) {
                throw new SiteCloneException('无法解析相对地址', 'invalid_url');
            }
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) !== 1) {
            $url = 'https://'.$url;
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host']) || (string) $parts['host'] === '') {
            throw new SiteCloneException('URL 缺少有效主机名', 'invalid_url');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new SiteCloneException('仅允许 http/https 协议', 'invalid_scheme');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new SiteCloneException('URL 不允许包含用户信息', 'invalid_url');
        }

        if (isset($parts['port']) && ! in_array((int) $parts['port'], [80, 443], true)) {
            throw new SiteCloneException('仅允许 80/443 端口', 'invalid_port');
        }

        $host = strtolower(rtrim((string) $parts['host'], '.'));

        if ($host === '') {
            throw new SiteCloneException('URL 缺少有效主机名', 'invalid_url');
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $path = (string) ($parts['path'] ?? '');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return $scheme.'://'.$host.($port === $defaultPort ? '' : ':'.$port).($path === '' ? '/' : $path).$query;
    }

    /**
     * 安全下载：逐跳重定向、固定 IP、限额校验。
     */
    public function fetch(string $url, int $maxBytes = 0, ?string $destination = null, ?Closure $beforeRequest = null): FetchedResource
    {
        $maxBytes = $maxBytes > 0 ? $maxBytes : (int) config('site_clone.crawl.max_html_bytes', 2 * 1024 * 1024);
        $current = $this->normalizeUrl($url);
        $visited = [];
        $maxRedirects = (int) config('site_clone.crawl.max_redirects', 5);

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            if (isset($visited[$current])) {
                throw new SiteCloneException('重定向出现循环', 'redirect_loop');
            }

            $visited[$current] = true;
            $target = $this->resolveTarget($current);
            if ($beforeRequest !== null) {
                $beforeRequest($current);
            }
            $response = $this->request($target);
            $status = (int) ($response['status'] ?? 0);
            $headers = $this->normalizeHeaders((array) ($response['headers'] ?? []));

            if (in_array($status, self::REDIRECT_STATUSES, true)) {
                $location = (string) ($headers['location'] ?? '');

                if ($location === '') {
                    return $this->makeResource($current, $status, $headers, $response, $maxBytes, $destination);
                }

                $current = $this->normalizeUrl($location, $current);

                continue;
            }

            return $this->makeResource($current, $status, $headers, $response, $maxBytes, $destination);
        }

        throw new SiteCloneException('重定向次数超过上限', 'too_many_redirects');
    }

    /**
     * 解析主机并校验所有 A/AAAA 记录；任一地址属于私网/保留段即拒绝。
     *
     * @return array<string, mixed>
     */
    private function resolveTarget(string $url): array
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            throw new SiteCloneException('URL 无法解析', 'invalid_url');
        }

        $host = strtolower(rtrim((string) $parts['host'], '.'));
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $lookupHost = trim($host, '[]');

        if ($lookupHost === 'localhost' || str_ends_with($lookupHost, '.localhost')
            || str_ends_with($lookupHost, '.local') || str_ends_with($lookupHost, '.internal')) {
            throw new SiteCloneException('禁止访问本地主机', 'private_host');
        }

        $isIp = filter_var($lookupHost, FILTER_VALIDATE_IP) !== false;

        if (! $isIp && ! str_contains($lookupHost, '.')) {
            throw new SiteCloneException('禁止访问单标签主机名', 'private_host');
        }

        $ips = $this->resolveIps($lookupHost);

        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                throw new SiteCloneException('目标地址解析到私网或保留地址', 'private_host');
            }
        }

        return [
            'url' => $url,
            'host' => $host,
            'lookup_host' => $lookupHost,
            'port' => $port,
            'ip' => $ips[0],
            'scheme' => $scheme,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function resolveIps(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        if ($this->resolver !== null) {
            $resolved = ($this->resolver)($host);
            $ips = array_values(array_filter(array_map('strval', (array) $resolved), static fn (string $ip): bool => $ip !== ''));

            if ($ips === []) {
                throw new SiteCloneException('域名没有可用解析结果', 'dns_failed');
            }

            return array_values(array_unique($ips));
        }

        $ips = [];
        $v4 = @gethostbynamel($host);

        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }

        $v6 = @dns_get_record($host, DNS_AAAA);

        if (is_array($v6)) {
            foreach ($v6 as $record) {
                $ip = (string) ($record['ipv6'] ?? '');

                if ($ip !== '') {
                    $ips[] = $ip;
                }
            }
        }

        $ips = array_values(array_unique(array_filter($ips)));

        if ($ips === []) {
            throw new SiteCloneException('域名解析失败', 'dns_failed');
        }

        return $ips;
    }

    private function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, '[]');

        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $matches) === 1) {
            $ip = $matches[1];
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $this->isPublicIpv4($ip);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $this->isPublicIpv6($ip);
        }

        return false;
    }

    private function isPublicIpv4(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $long = ip2long($ip);

        if ($long === false) {
            return false;
        }

        // 运营商级 NAT（100.64.0.0/10）与基准测试网段（198.18.0.0/15）同样不可访问。
        if ($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255')) {
            return false;
        }

        return ! ($long >= ip2long('198.18.0.0') && $long <= ip2long('198.19.255.255'));
    }

    private function isPublicIpv6(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $packed = @inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        // 组播 ff00::/8。
        if (ord($packed[0]) === 0xFF) {
            return false;
        }

        $hex = bin2hex($packed);
        $prefix = substr($hex, 0, 4);

        // 文档网段 2001:db8::/32。
        if (substr($hex, 0, 8) === '20010db8') {
            return false;
        }

        // 6to4 地址内嵌 IPv4，按内嵌地址判断。
        if ($prefix === '2002' && strlen($hex) >= 12) {
            $embedded = hexdec(substr($hex, 4, 2)).'.'.hexdec(substr($hex, 6, 2)).'.'.hexdec(substr($hex, 8, 2)).'.'.hexdec(substr($hex, 10, 2));

            return $this->isPublicIpv4($embedded);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    private function request(array $target): array
    {
        $headers = [
            'User-Agent' => (string) config('site_clone.crawl.user_agent', 'ShopAgentSiteClone/1.0'),
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,text/css;q=0.8,image/*;q=0.7,*/*;q=0.5',
            'Accept-Language' => 'zh-CN,zh;q=0.9,en;q=0.6',
            'Connection' => 'close',
        ];

        if ($this->transport !== null) {
            $result = ($this->transport)([
                'url' => $target['url'],
                'host' => $target['lookup_host'],
                'port' => $target['port'],
                'ip' => $target['ip'],
                'headers' => $headers,
            ]);

            if (! is_array($result)) {
                throw new SiteCloneException('抓取传输返回结构异常', 'fetch_failed');
            }

            return $result;
        }

        return $this->performRequest($target, $headers);
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function performRequest(array $target, array $headers): array
    {
        $stack = HandlerStack::create(new CurlHandler);
        $client = new Client([
            'handler' => $stack,
            'allow_redirects' => false,
            'http_errors' => false,
            'verify' => true,
            'proxy' => '',
            'timeout' => (int) config('site_clone.crawl.request_timeout', 15),
            'connect_timeout' => (int) config('site_clone.crawl.connect_timeout', 5),
        ]);

        $ip = (string) $target['ip'];
        $resolve = $target['lookup_host'].':'.$target['port'].':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip);

        try {
            $response = $client->request('GET', $target['url'], [
                'headers' => $headers,
                'stream' => true,
                'curl' => [CURLOPT_RESOLVE => [$resolve]],
            ]);
        } catch (GuzzleException $e) {
            throw new SiteCloneException('抓取失败：'.mb_substr($e->getMessage(), 0, 200), 'fetch_failed');
        }

        return [
            'status' => $response->getStatusCode(),
            'headers' => $response->getHeaders(),
            'stream' => $response->getBody(),
        ];
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function makeResource(string $url, int $status, array $headers, array $response, int $maxBytes, ?string $destination): FetchedResource
    {
        $declared = (int) ($headers['content-length'] ?? 0);

        if ($declared > $maxBytes) {
            throw new SiteCloneException('响应声明的长度超过限额', 'too_large');
        }

        $contentType = strtolower((string) ($headers['content-type'] ?? 'application/octet-stream'));
        $body = '';
        $bytes = 0;

        if (isset($response['stream']) && is_object($response['stream'])) {
            $stream = $response['stream'];
            $handle = null;

            if ($destination !== null) {
                $this->ensureDirectory(dirname($destination));
                $handle = fopen($destination, 'wb');

                if ($handle === false) {
                    throw new SiteCloneException('无法写入抓取文件', 'write_failed');
                }
            }

            try {
                while (! $stream->eof()) {
                    $chunk = $stream->read(8192);

                    if ($chunk === '') {
                        if ($stream->eof()) {
                            break;
                        }

                        continue;
                    }

                    $bytes += strlen($chunk);

                    if ($bytes > $maxBytes) {
                        throw new SiteCloneException('响应体超过限额', 'too_large');
                    }

                    if ($handle !== null) {
                        fwrite($handle, $chunk);
                    } else {
                        $body .= $chunk;
                    }
                }
            } catch (SiteCloneException $e) {
                if ($handle !== null) {
                    fclose($handle);
                    @unlink($destination);
                }

                throw $e;
            } finally {
                if ($handle !== null && is_resource($handle)) {
                    fclose($handle);
                }
            }
        } else {
            $body = (string) ($response['body'] ?? '');
            $bytes = strlen($body);

            if ($bytes > $maxBytes) {
                throw new SiteCloneException('响应体超过限额', 'too_large');
            }

            if ($destination !== null) {
                $this->ensureDirectory(dirname($destination));

                if (file_put_contents($destination, $body) === false) {
                    throw new SiteCloneException('无法写入抓取文件', 'write_failed');
                }

                $body = '';
            }
        }

        if ($destination !== null) {
            return new FetchedResource($url, $url, $status, $contentType, $headers, '', $bytes, $destination);
        }

        return new FetchedResource($url, $url, $status, $contentType, $headers, $body, $bytes);
    }

    /**
     * @param  array<string, mixed>  $headers
     * @return array<string, string>
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $key = strtolower((string) $name);

            if (is_array($value)) {
                $value = implode(', ', array_map('strval', $value));
            }

            $normalized[$key] = (string) $value;
        }

        return $normalized;
    }

    private function ensureDirectory(string $dir): void
    {
        if ($dir !== '' && ! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new SiteCloneException('无法创建抓取目录', 'write_failed');
        }
    }
}
