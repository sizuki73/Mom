<?php

namespace App\Services;

use App\Exceptions\InvalidBaseUrlException;

/**
 * Validasi Base URL provider sebelum disimpan maupun sebelum dipakai.
 *
 * Mencegah SSRF: server tidak boleh diminta menghubungi alamat internal yang
 * tidak sah (endpoint metadata cloud, jaringan privat) lewat Base URL yang
 * diisi pengguna. Loopback tetap diizinkan karena preset 9router memakainya.
 * Lihat docs/adr/0005-validasi-base-url-provider.md.
 */
class BaseUrlValidator
{
    /**
     * Skema yang diizinkan.
     *
     * @var list<string>
     */
    public const array ALLOWED_SCHEMES = ['http', 'https'];

    /**
     * Host yang tetap diizinkan walau termasuk loopback.
     *
     * @var list<string>
     */
    private const array ALLOWED_LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1'];

    /**
     * Jaringan loopback IPv4: 127.0.0.0/8.
     */
    private const string LOOPBACK_IPV4 = '127.0.0.0/8';

    /**
     * @return string|null pesan penolakan, null bila URL valid
     */
    public static function problem(string $rawUrl): ?string
    {
        $url = trim($rawUrl);

        if ($url === '') {
            return 'Base URL wajib diisi.';
        }

        $parts = parse_url($url);

        if ($parts === false) {
            // parse_url gagal untuk URL seperti "http://" (tanpa host).
            if (preg_match('~^https?://~i', $url) === 1) {
                return 'Base URL harus memuat host.';
            }

            return 'Base URL tidak valid.';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($scheme === '') {
            return 'Base URL harus diawali http:// atau https://.';
        }

        if (! in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            return 'Skema Base URL harus http atau https.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'Base URL tidak boleh memuat kredensial.';
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($host === '') {
            return 'Base URL harus memuat host.';
        }

        if (self::isBlockedIp($host)) {
            return 'Alamat tujuan tidak diizinkan.';
        }

        return null;
    }

    public static function isValid(string $rawUrl): bool
    {
        return self::problem($rawUrl) === null;
    }

    /**
     * Pastikan URL boleh dipakai; lempar galat bila tidak.
     *
     * @throws InvalidBaseUrlException
     */
    public static function assertUsable(string $rawUrl): void
    {
        $problem = self::problem($rawUrl);

        if ($problem !== null) {
            throw new InvalidBaseUrlException($problem);
        }
    }

    /**
     * Opsi Guzzle untuk memeriksa setiap tujuan redirect sebelum diminta.
     *
     * Redirect adalah jalur keluar dari validasi Base URL, jadi setiap hop
     * diperiksa ulang dengan aturan yang sama.
     *
     * @return array<string, mixed>
     */
    public static function redirectGuard(): array
    {
        return [
            'allow_redirects' => [
                'max' => 5,
                'strict' => true,
                'referer' => false,
                'protocols' => self::ALLOWED_SCHEMES,
                'on_redirect' => function ($request, $response, $uri): void {
                    $target = (string) $uri;

                    if (self::problem($target) !== null) {
                        throw new InvalidBaseUrlException('Alamat tujuan tidak diizinkan.');
                    }
                },
            ],
        ];
    }

    /**
     * Host berupa IP literal di luar daftar putih yang diizinkan.
     *
     * Nama host biasa (misalnya `router.internal`) tidak disentuh: DNS tidak
     * dipecah di dalam proses server.
     */
    private static function isBlockedIp(string $host): bool
    {
        if (in_array($host, self::ALLOWED_LOOPBACK_HOSTS, true)) {
            return false;
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP);

        if ($ip === false) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return self::isBlockedIpv4($ip);
        }

        return self::isBlockedIpv6($ip);
    }

    private static function isBlockedIpv4(string $ip): bool
    {
        $long = ip2long($ip);

        if ($long === false) {
            return true;
        }

        $blocked = [
            // 169.254.0.0/16 — link-local dan endpoint metadata cloud.
            ['169.254.0.0', 16],
            // 10.0.0.0/8 — jaringan privat.
            ['10.0.0.0', 8],
            // 172.16.0.0/12 — jaringan privat.
            ['172.16.0.0', 12],
            // 192.168.0.0/16 — jaringan privat.
            ['192.168.0.0', 16],
            // 127.0.0.0/8 — loopback; hanya 127.0.0.1 yang diizinkan.
            ['127.0.0.0', 8],
        ];

        foreach ($blocked as [$network, $bits]) {
            $mask = -1 << (32 - $bits);
            $base = ip2long($network);

            if ($base === false) {
                continue;
            }

            if (($long & $mask) === ($base & $mask)) {
                return true;
            }
        }

        // 0.0.0.0 — alamat "any".
        if ($long === 0) {
            return true;
        }

        return false;
    }

    private static function isBlockedIpv6(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return true;
        }

        // fe80::/10 — link-local.
        if (str_starts_with(bin2hex($packed), 'fe8')
            || str_starts_with(bin2hex($packed), 'fe9')
            || str_starts_with(bin2hex($packed), 'fea')
            || str_starts_with(bin2hex($packed), 'feb')) {
            return true;
        }

        // fc00::/7 — unique-local.
        $hex = bin2hex($packed);

        if (str_starts_with($hex, 'fc') || str_starts_with($hex, 'fd')) {
            return true;
        }

        // :: — alamat "any".
        if ($hex === str_repeat('0', 32)) {
            return true;
        }

        return false;
    }
}
