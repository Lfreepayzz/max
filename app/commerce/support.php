<?php
declare(strict_types=1);

namespace LiteBBS\Commerce;

use PDO;
use RuntimeException;
use Throwable;

final class Money
{
    public const MAX_CENTS = 100000000; // ¥1,000,000

    public static function format(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        return $sign.'¥'.number_format(abs($cents) / 100, 2, '.', ',');
    }

    public static function compact(int $cents): string
    {
        if ($cents <= 0) return '免费';
        return '¥'.number_format($cents / 100, 2, '.', '');
    }

    public static function parse(mixed $value, bool $allowZero = true): int
    {
        if (is_int($value)) {
            $cents = $value * 100;
        } elseif (is_float($value)) {
            $cents = (int)round($value * 100);
        } else {
            $raw = str_replace([',', ' ', '，', '¥', '￥'], '', trim((string)$value));
            if ($raw === '' || !preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D', $raw)) {
                throw new RuntimeException('金额格式无效');
            }
            $cents = (int)round((float)$raw * 100);
        }
        if ($cents < 0 || $cents > self::MAX_CENTS || (!$allowZero && $cents === 0)) {
            throw new RuntimeException('金额超出允许范围');
        }
        return $cents;
    }

    public static function decimal(int $cents): string
    {
        return number_format(max(0, $cents) / 100, 2, '.', '');
    }

    public static function percent(int $basisPoints): string
    {
        return rtrim(rtrim(number_format($basisPoints / 100, 2, '.', ''), '0'), '.');
    }
}

final class Settings
{
    public static function ready(): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            if (\database_driver() === 'sqlite') {
                $exists = \h("SELECT 1 FROM sqlite_master WHERE type='table' AND name='commerce_products' LIMIT 1")->fetchColumn();
            } else {
                $exists = \h('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name="commerce_products" LIMIT 1')->fetchColumn();
            }
            return $ready = (bool)$exists;
        } catch (Throwable $error) {
            \cache_error('commerce schema check failed: '.$error->getMessage());
            return $ready = false;
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        return \setting('commerce_'.$key, $default);
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key, $default ? '1' : '0');
        return $value === '1' || strtolower($value) === 'true';
    }

    public static function int(string $key, int $default, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): int
    {
        $value = (int)self::get($key, (string)$default);
        return max($min, min($max, $value));
    }

    public static function siteUrl(): string
    {
        static $url = null;
        if (is_string($url)) return $url;
        $config = \load_config();
        $configured = rtrim((string)($config['url'] ?? ''), '/');
        if ($configured !== '') return $url = $configured;
        $scheme = \request_is_https() ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        return $url = $scheme.'://'.$host;
    }

    public static function absolute(string $path): string
    {
        return self::siteUrl().'/'.ltrim($path, '/');
    }

    public static function currency(): string
    {
        return 'CNY';
    }

    public static function orderTtlMinutes(): int
    {
        return self::int('order_ttl_minutes', 30, 5, 1440);
    }

    public static function downloadTtlSeconds(): int
    {
        return self::int('download_ttl_seconds', 3600, 60, 86400);
    }

    public static function uploadMaxBytes(): int
    {
        $configured = self::int('upload_max_mb', 100, 1, 1024) * 1024 * 1024;
        $ini = self::iniBytes((string)ini_get('upload_max_filesize'));
        return $ini > 0 ? min($configured, $ini) : $configured;
    }

    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') return 0;
        if (!preg_match('/^(\d+)([KMG]?)$/i', $value, $match)) return 0;
        $number = (int)$match[1];
        return match (strtoupper($match[2])) {
            'G' => $number * 1024 * 1024 * 1024,
            'M' => $number * 1024 * 1024,
            'K' => $number * 1024,
            default => $number,
        };
    }

    public static function shopPageSize(): int
    {
        return self::int('shop_page_size', 12, 4, 48);
    }

    public static function downloadExtensions(): array
    {
        return ['zip','rar','7z','tar','gz','pdf','txt','md','doc','docx','xls','xlsx','ppt','pptx','key','pages','numbers','psd','ai','sketch','fig','epub','mobi','azw3','png','jpg','jpeg','gif','webp','mp3','mp4','mov','avi','apk'];
    }

    /** @return array<string,string> */
    public static function gateways(bool $withBalance = true): array
    {
        $gateways = [];
        if ($withBalance) $gateways['balance'] = '余额支付';
        if (self::bool('alipay_enabled') && self::get('alipay_app_id') !== '' && self::get('alipay_private_key') !== '') {
            $gateways['alipay'] = '支付宝';
        }
        if (self::bool('wechat_enabled') && self::get('wechat_mch_id') !== '' && self::get('wechat_serial_no') !== '' && self::get('wechat_private_key') !== '' && strlen(self::get('wechat_api_v3_key')) >= 32) {
            $gateways['wechat'] = '微信支付';
        }
        if (self::bool('epay_enabled') && self::get('epay_url') !== '' && self::get('epay_pid') !== '' && self::get('epay_key') !== '') {
            $gateways['epay'] = '聚合支付';
        }
        return $gateways;
    }

    public static function gatewayLabel(string $code): string
    {
        return self::gateways()[$code] ?? match ($code) {
            'free' => '免费获取',
            'manual' => '后台确认',
            default => $code,
        };
    }
}

final class QrSvg
{
    public static function svg(string $text): string
    {
        if ($text === '') return '';
        if (!class_exists('\\QRcode')) {
            require_once __DIR__.'/../qrcode.php';
        }
        if (!class_exists('\\QRcode')) return '';
        try {
            $rows = \QRcode::text($text, false, QR_ECLEVEL_M, 3, 2);
        } catch (Throwable $error) {
            \cache_error('QR generation failed: '.$error->getMessage());
            return '';
        }
        if (!is_array($rows)) return '';
        $grid = [];
        foreach ($rows as $row) {
            if (is_string($row) && $row !== '') $grid[] = $row;
        }
        if (!$grid) return '';
        $width = 0;
        foreach ($grid as $row) $width = max($width, strlen($row));
        if ($width < 8) return '';
        $path = [];
        foreach ($grid as $y => $row) {
            $length = strlen($row);
            $x = 0;
            while ($x < $length) {
                if ($row[$x] !== '1') { $x++; continue; }
                $start = $x;
                while ($x < $length && $row[$x] === '1') $x++;
                $path[] = 'M'.$start.' '.$y.'h'.($x - $start).'v1h-'.($x - $start).'z';
            }
        }
        if (!$path) return '';
        $size = max(21, $width + 4);
        return '<svg class="commerce-qr" viewBox="0 0 '.$size.' '.$size.'" role="img" aria-label="支付二维码" xmlns="http://www.w3.org/2000/svg" shape-rendering="crispEdges"><rect width="'.$size.'" height="'.$size.'" fill="#fff"/><g transform="translate(2 2)" fill="#111"><path d="'.implode('', $path).'"/></g></svg>';
    }
}

final class Crypto
{
    public static function pem(string $key, string $kind = 'PRIVATE'): string
    {
        $key = str_replace(["\\n", "\r"], ["\n", ''], trim($key));
        if ($key === '') throw new RuntimeException('密钥未配置');
        if (!str_contains($key, '-----BEGIN')) {
            $body = preg_replace('/\s+/', '', $key) ?? '';
            if ($body === '') throw new RuntimeException('密钥格式无效');
            $key = "-----BEGIN {$kind} KEY-----\n".chunk_split($body, 64, "\n")."-----END {$kind} KEY-----\n";
        }
        return $key;
    }

    public static function sign(string $content, string $privateKey): string
    {
        $key = openssl_pkey_get_private(self::pem($privateKey, 'PRIVATE'));
        if ($key === false) throw new RuntimeException('支付私钥不可用');
        $signature = '';
        if (!openssl_sign($content, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('支付签名失败');
        }
        return base64_encode($signature);
    }

    public static function verify(string $content, string $signature, string $publicKey): bool
    {
        $key = openssl_pkey_get_public(self::pem($publicKey, 'PUBLIC'));
        if ($key === false) return false;
        $raw = base64_decode($signature, true);
        if (!is_string($raw) || $raw === '') return false;
        return openssl_verify($content, $raw, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    public static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return is_string($decoded) ? $decoded : '';
    }
}
