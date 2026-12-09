<?php
declare(strict_types=1);

namespace LiteBBS\Commerce;

use RuntimeException;

final class DownloadService
{
    public static function url(int $topicId, ?array $user): string
    {
        if (!is_array($user) || (int)($user['id'] ?? 0) < 1 || $topicId < 1) return '';
        $product = ProductService::any($topicId);
        if (!is_array($product) || (string)($product['download_path'] ?? '') === '') return '';
        return '/download/'.rawurlencode(self::token((int)$user['id'], $topicId));
    }

    public static function token(int $userId, int $topicId): string
    {
        $key = (string)(\load_config()['key'] ?? '');
        if ($key === '') throw new RuntimeException('站点密钥缺失，无法生成下载链接');
        $payload = json_encode(['u'=>$userId, 't'=>$topicId, 'e'=>time() + Settings::downloadTtlSeconds(), 'n'=>bin2hex(random_bytes(6))], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $encoded = Crypto::base64Url($payload);
        return $encoded.'.'.Crypto::base64Url(hash_hmac('sha256', $encoded, $key, true));
    }

    /** @return array{user_id:int,topic_id:int}|null */
    public static function verify(string $token): ?array
    {
        if (strlen($token) > 400 || substr_count($token, '.') !== 1) return null;
        [$encoded, $signature] = explode('.', $token, 2);
        $key = (string)(\load_config()['key'] ?? '');
        if ($key === '') return null;
        $expected = Crypto::base64Url(hash_hmac('sha256', $encoded, $key, true));
        if (!hash_equals($expected, $signature)) return null;
        $raw = Crypto::base64UrlDecode($encoded);
        if ($raw === '') return null;
        $data = json_decode($raw, true);
        if (!is_array($data)) return null;
        $userId = (int)($data['u'] ?? 0);
        $topicId = (int)($data['t'] ?? 0);
        $expires = (int)($data['e'] ?? 0);
        if ($userId < 1 || $topicId < 1 || $expires < time()) return null;
        return ['user_id'=>$userId, 'topic_id'=>$topicId];
    }

    public static function response(string $token): \LiteBBS\Framework\Response
    {
        $user = \current_user();
        if (!is_array($user)) \redirect('/login');
        $payload = self::verify($token);
        if ($payload === null) \fail(403, '下载链接无效或已过期，请回到文章重新获取');
        if ((int)$user['id'] !== $payload['user_id']) \fail(403, '下载链接不属于当前账号');
        $topicId = $payload['topic_id'];
        $topic = \h('SELECT t.id,t.title,t.user_id,t.category_id,t.status,c.is_visible FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.id=?', [$topicId])->fetch();
        if (!is_array($topic) || (string)$topic['status'] !== 'normal' || (int)$topic['is_visible'] !== 1) \fail(404, '主题不存在');
        $product = ProductService::any($topicId);
        if (!is_array($product) || !ProductService::hasDownload($product)) \fail(404, '该主题没有可下载内容');
        $allowed = in_array((string)($user['role'] ?? 'member'), ['admin', 'moderator'], true)
            || (int)$topic['user_id'] === (int)$user['id']
            || ProductService::hasPurchase((int)$user['id'], $topicId)
            || (string)$product['status'] === 'active' && ProductService::entitled($topic, $user, $product);
        if (!$allowed) \fail(403, '购买后才可以下载该文件');
        $orderId = \h('SELECT order_id FROM commerce_purchases WHERE user_id=? AND topic_id=?', [(int)$user['id'], $topicId])->fetchColumn();
        \h('INSERT INTO commerce_download_logs(user_id,topic_id,order_id,ip_hash,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6))', [(int)$user['id'], $topicId, $orderId !== false && $orderId !== null ? (int)$orderId : null, hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''))]);
        $remote = ProductService::downloadUrl($product);
        if ($remote !== '') {
            return (new \LiteBBS\Framework\Response('', 302))
                ->header('Location', $remote)
                ->header('Referrer-Policy', 'no-referrer')
                ->header('X-Content-Type-Options', 'nosniff')
                ->header('Cache-Control', 'private, no-store')
                ->header('X-LiteBBS-Download', '1');
        }
        $path = ProductService::absoluteDownloadPath((string)$product['download_path']);
        if ($path === null) \fail(404, '下载文件已丢失，请联系作者');
        $name = (string)($product['download_name'] ?? '');
        if ($name === '') $name = basename($path);
        $name = str_replace(["\r", "\n", '"'], '', $name);
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $name) ?: 'download';
        $type = (string)($product['download_mime'] ?? 'application/octet-stream');
        $response = (new \LiteBBS\Framework\Response(''))
            ->header('Content-Type', $type !== '' ? $type : 'application/octet-stream')
            ->header('Content-Length', (string)filesize($path))
            ->header('Content-Disposition', 'attachment; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($name))
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Cache-Control', 'private, no-store')
            ->header('X-LiteBBS-Download', '1');
        return $response->stream(static function () use ($path): void {
            $handle = fopen($path, 'rb');
            if ($handle === false) return;
            while (!feof($handle)) {
                $chunk = fread($handle, 8192);
                if ($chunk === false || $chunk === '') break;
                echo $chunk;
                flush();
            }
            fclose($handle);
        });
    }
}
