<?php

namespace app\support;

use think\facade\Cache;

/**
 * 发行版信息：Gitee 主源，GitHub 备选
 */
class ReleaseFeed
{
    public const GITHUB_REPO = 'ImLinNai/Northmu_Docs';
    public const GITEE_REPO = 'imlinnai/Northmu_Docs';
    public const CACHE_KEY = 'update:latest-release';
    public const CACHE_TTL = 600;

    /**
     * @return array{release: ?array, errors: array, fallback_reason: string, cached: bool}
     */
    public static function latestWithMeta(bool $force = false): array
    {
        if (!$force) {
            $cached = Cache::get(self::CACHE_KEY);
            if (is_array($cached) && !empty($cached['latest'])) {
                return [
                    'release'         => $cached,
                    'errors'          => [],
                    'fallback_reason' => '',
                    'cached'          => true,
                ];
            }
        }

        $errors = [];
        $fallback = '';
        $gitee = self::fetchRelease('gitee');

        if ($gitee['ok']) {
            $release = $gitee['release'];
        } else {
            if ($gitee['error'] !== '') {
                $errors[] = 'Gitee：' . $gitee['error'];
            }
            $fallback = 'Gitee 访问失败，已切换 GitHub 检测';

            $github = self::fetchRelease('github');
            if (!$github['ok']) {
                if ($github['error'] !== '') {
                    $errors[] = 'GitHub：' . $github['error'];
                }
                return [
                    'release'         => null,
                    'errors'          => $errors,
                    'fallback_reason' => $fallback,
                    'cached'          => false,
                ];
            }
            $release = $github['release'];
        }

        Cache::set(self::CACHE_KEY, $release, self::CACHE_TTL);

        return [
            'release'         => $release,
            'errors'          => $errors,
            'fallback_reason' => $fallback,
            'cached'          => false,
        ];
    }

    public static function fetchRelease(string $source): array
    {
        if ($source === 'github') {
            $url = 'https://api.github.com/repos/' . self::GITHUB_REPO . '/releases/latest';
            $headers = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'];
        } else {
            $url = 'https://gitee.com/api/v5/repos/' . self::GITEE_REPO . '/releases/latest';
            $headers = ['Accept: application/json'];
        }

        $response = self::httpGetJson($url, $headers);
        if (!$response['ok']) {
            return ['ok' => false, 'error' => $response['error'], 'release' => null];
        }

        $raw = $response['data'];
        if (!is_array($raw) || empty($raw['tag_name'])) {
            return ['ok' => false, 'error' => '发行版数据格式不正确', 'release' => null];
        }

        $tag = trim((string) $raw['tag_name']);
        $version = ltrim($tag, 'vV');
        if ($version === '' || !preg_match('/^\d+(?:\.\d+)*/', $version)) {
            return ['ok' => false, 'error' => '发行版版本号格式不正确', 'release' => null];
        }

        $assets = is_array($raw['assets'] ?? null) ? $raw['assets'] : [];
        $downloadUrl = '';
        $downloadName = '';
        $downloadSize = 0;
        $fallbackUrl = '';
        $fallbackName = '';
        $fallbackSize = 0;
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = (string) ($asset['name'] ?? '');
            $link = (string) ($asset['browser_download_url'] ?? $asset['download_url'] ?? '');
            if ($link === '' || !preg_match('#^https://#i', $link) || !preg_match('/\.zip$/i', $name)) {
                continue;
            }
            if ($fallbackUrl === '') {
                $fallbackUrl = $link;
                $fallbackName = $name;
                $fallbackSize = (int) ($asset['size'] ?? 0);
            }
            if (stripos($name, 'Northmu_Docs') !== false) {
                $downloadUrl = $link;
                $downloadName = $name;
                $downloadSize = (int) ($asset['size'] ?? 0);
                break;
            }
        }
        if ($downloadUrl === '') {
            $downloadUrl = $fallbackUrl;
            $downloadName = $fallbackName;
            $downloadSize = $fallbackSize;
        }

        $body = (string) ($raw['body'] ?? '');
        $sha256 = '';
        if (preg_match('/sha-?256\s*[:：]\s*([a-f0-9]{64})/i', $body, $matches)) {
            $sha256 = strtolower($matches[1]);
        }

        $repoUrl = $source === 'github'
            ? 'https://github.com/' . self::GITHUB_REPO
            : 'https://gitee.com/' . self::GITEE_REPO;

        return [
            'ok'      => true,
            'error'   => '',
            'release' => [
                'latest'        => $version,
                'tag'           => $tag,
                'name'          => trim((string) ($raw['name'] ?? '')) ?: ('v' . $version),
                'notes'         => mb_substr($body, 0, 8000),
                'published_at'  => (string) ($raw['published_at'] ?? $raw['created_at'] ?? ''),
                'release_url'   => $repoUrl . '/releases/tag/' . rawurlencode($tag),
                'download_url'  => $downloadUrl,
                'download_name' => $downloadName,
                'download_size' => $downloadSize,
                'sha256'        => $sha256,
                'source'        => $source,
            ],
        ];
    }

    public static function isAllowedDownloadHost(string $url): bool
    {
        if (!preg_match('#^https://#i', $url)) {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        foreach (['gitee.com', 'github.com'] as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }
        return false;
    }

    protected static function httpGetJson(string $url, array $headers = []): array
    {
        $caFile = dirname(__DIR__, 2) . '/extend/certs/cacert.pem';
        if (!is_file($caFile)) {
            $iniCa = (string) ini_get('curl.cainfo');
            $caFile = $iniCa !== '' && is_file($iniCa) ? $iniCa : '';
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT        => 6,
                CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $headers),
                CURLOPT_USERAGENT      => 'NorthmuDocs/' . app_version(),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            if ($caFile !== '') {
                curl_setopt($ch, CURLOPT_CAINFO, $caFile);
            }
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = (string) curl_error($ch);
            curl_close($ch);

            if ($body === false) {
                return ['ok' => false, 'error' => $error !== '' ? $error : '网络请求失败', 'data' => null];
            }
            if ($status < 200 || $status >= 300) {
                return ['ok' => false, 'error' => '接口返回 HTTP ' . $status, 'data' => null];
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'method'        => 'GET',
                    'header'        => implode("\r\n", array_merge(['User-Agent: NorthmuDocs/' . app_version()], $headers)),
                    'timeout'       => 6,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer'      => true,
                    'verify_peer_name' => true,
                ] + ($caFile !== '' ? ['cafile' => $caFile] : []),
            ]);
            $body = @file_get_contents($url, false, $context);
            $status = 0;
            if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $matches)) {
                $status = (int) $matches[1];
            }
            if ($body === false) {
                return ['ok' => false, 'error' => '网络请求失败', 'data' => null];
            }
            if ($status !== 0 && ($status < 200 || $status >= 300)) {
                return ['ok' => false, 'error' => '接口返回 HTTP ' . $status, 'data' => null];
            }
        }

        $data = json_decode((string) $body, true);
        if (!is_array($data)) {
            return ['ok' => false, 'error' => '返回内容不是有效的 JSON', 'data' => null];
        }

        return ['ok' => true, 'error' => '', 'data' => $data];
    }
}
