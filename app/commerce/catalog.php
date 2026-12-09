<?php
declare(strict_types=1);

namespace LiteBBS\Commerce;

use PDOException;
use RuntimeException;
use Throwable;

final class ProductService
{
    private static array $products = [];
    private static array $purchases = [];
    private static array $vip = [];

    public static function active(int $topicId): ?array
    {
        if ($topicId < 1) return null;
        if (array_key_exists($topicId, self::$products)) return self::$products[$topicId];
        $row = \h('SELECT id,topic_id,user_id,price_cents,vip_price_cents,vip_free,download_name,download_path,download_size,download_mime,sales_count,status,created_at,updated_at FROM commerce_products WHERE topic_id=? AND status="active"', [$topicId])->fetch();
        return self::$products[$topicId] = is_array($row) ? $row : null;
    }

    public static function any(int $topicId): ?array
    {
        $row = \h('SELECT * FROM commerce_products WHERE topic_id=?', [$topicId])->fetch();
        return is_array($row) ? $row : null;
    }

    public static function forget(int $topicId): void
    {
        unset(self::$products[$topicId]);
    }

    public static function forgetUser(int $userId): void
    {
        foreach (self::$purchases as $key => $value) {
            if (str_starts_with((string)$key, $userId.':')) unset(self::$purchases[$key]);
        }
        unset(self::$vip[$userId]);
    }

    public static function membership(int $userId): ?array
    {
        if ($userId < 1) return null;
        $row = \h('SELECT m.user_id,m.plan_id,m.started_at,m.expires_at,p.name,p.duration_days FROM commerce_vip_memberships m LEFT JOIN commerce_vip_plans p ON p.id=m.plan_id WHERE m.user_id=?', [$userId])->fetch();
        return is_array($row) ? $row : null;
    }

    public static function vipActive(int $userId): bool
    {
        if (array_key_exists($userId, self::$vip)) return self::$vip[$userId];
        $expires = \h('SELECT expires_at FROM commerce_vip_memberships WHERE user_id=?', [$userId])->fetchColumn();
        $active = is_string($expires) && $expires !== '' && strtotime($expires.' UTC') > time();
        return self::$vip[$userId] = $active;
    }

    public static function hasPurchase(int $userId, int $topicId): bool
    {
        if ($userId < 1 || $topicId < 1) return false;
        $key = $userId.':'.$topicId;
        if (array_key_exists($key, self::$purchases)) return self::$purchases[$key];
        return self::$purchases[$key] = (bool)\h('SELECT 1 FROM commerce_purchases WHERE user_id=? AND topic_id=?', [$userId, $topicId])->fetchColumn();
    }

    public static function entitled(?array $topic, ?array $user, ?array $product): bool
    {
        if (!is_array($product) || ($product['status'] ?? 'active') !== 'active') return true;
        if (!is_array($user)) return false;
        $userId = (int)($user['id'] ?? 0);
        if ($userId < 1) return false;
        if (in_array((string)($user['role'] ?? 'member'), ['admin', 'moderator'], true)) return true;
        if ((int)($topic['user_id'] ?? $topic['id'] ?? 0) === $userId && isset($topic['user_id'])) return true;
        if ((int)$product['price_cents'] === 0) return true;
        if ((int)$product['vip_free'] === 1 && self::vipActive($userId)) return true;
        return self::hasPurchase($userId, (int)$product['topic_id']);
    }

    /** @return array{cents:int,label:string,kind:string} */
    public static function priceFor(array $product, ?array $user): array
    {
        $userId = is_array($user) ? (int)($user['id'] ?? 0) : 0;
        $isVip = $userId > 0 && self::vipActive($userId);
        if ($isVip && (int)$product['vip_free'] === 1) return ['cents'=>0, 'label'=>'VIP 免费', 'kind'=>'vip_free'];
        if ($isVip && (int)$product['vip_price_cents'] > 0 && (int)$product['vip_price_cents'] < (int)$product['price_cents']) {
            return ['cents'=>(int)$product['vip_price_cents'], 'label'=>Money::compact((int)$product['vip_price_cents']), 'kind'=>'vip'];
        }
        return ['cents'=>(int)$product['price_cents'], 'label'=>Money::compact((int)$product['price_cents']), 'kind'=>'base'];
    }

    public static function isRemoteUrl(string $value): bool
    {
        return (bool)preg_match('~^https?://[^\s]+$~i', trim($value));
    }

    /** Remote links reuse the legacy download_path column for schema compatibility. */
    public static function normalizeUrl(mixed $value): string
    {
        $url = trim((string)$value);
        if ($url === '') return '';
        if (\text_length($url) > 255) throw new RuntimeException('网盘链接过长，请控制在 255 个字符以内');
        $host = parse_url($url, PHP_URL_HOST);
        if (!self::isRemoteUrl($url) || !is_string($host) || $host === '' || preg_match('/[\x00-\x20\x7F]/', $url)) {
            throw new RuntimeException('网盘链接需以 http:// 或 https:// 开头');
        }
        return $url;
    }

    public static function downloadUrl(array $product): string
    {
        $value = trim((string)($product['download_path'] ?? ''));
        return self::isRemoteUrl($value) ? $value : '';
    }

    public static function hasDownload(array $product): bool
    {
        return trim((string)($product['download_path'] ?? '')) !== '';
    }

    public static function preview(string $html, int $length = 360): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') return '作者已将正文设为付费可见。';
        $sliced = \text_slice($text, 0, max(80, $length));
        return $sliced.(\text_length($text) > \text_length($sliced) ? '…' : '');
    }

    public static function save(int $topicId, int $userId, array $data): array
    {
        $topicId = (int)$topicId;
        $userId = (int)$userId;
        $price = max(0, (int)($data['price_cents'] ?? 0));
        $vipPrice = max(0, (int)($data['vip_price_cents'] ?? 0));
        $vipFree = !empty($data['vip_free']) ? 1 : 0;
        $name = \text_slice((string)($data['download_name'] ?? ''), 0, 255);
        $path = trim((string)($data['download_path'] ?? ''));
        if (self::isRemoteUrl($path)) {
            $path = self::normalizeUrl($path);
        } elseif ($path !== '' && !str_starts_with($path, 'uploads/commerce/')) {
            throw new RuntimeException('下载文件路径无效');
        }
        $remote = self::isRemoteUrl($path);
        $size = $remote ? 0 : max(0, (int)($data['download_size'] ?? 0));
        $mime = $remote ? 'application/octet-stream' : (string)($data['download_mime'] ?? 'application/octet-stream');
        if ($remote && $name === '') $name = '网盘链接';
        \h('INSERT INTO commerce_products(topic_id,user_id,price_cents,vip_price_cents,vip_free,download_name,download_path,download_size,download_mime,sales_count,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,0,"active",UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),price_cents=VALUES(price_cents),vip_price_cents=VALUES(vip_price_cents),vip_free=VALUES(vip_free),download_name=VALUES(download_name),download_path=VALUES(download_path),download_size=VALUES(download_size),download_mime=VALUES(download_mime),status="active",updated_at=UTC_TIMESTAMP(6)', [$topicId, $userId, $price, $vipPrice, $vipFree, $name, $path, $size, \text_slice($mime, 0, 120)]);
        self::forget($topicId);
        $row = self::any($topicId);
        \invalidate('commerce');
        \invalidate_topic_read_cache($topicId);
        \audit('commerce.product.updated', 'topic', $topicId, ['price_cents'=>$price, 'vip_price_cents'=>$vipPrice, 'vip_free'=>$vipFree, 'download'=>$remote ? 'url' : ($path !== '' ? 'file' : 'none')]);
        return $row ?? [];
    }

    public static function delete(int $topicId): void
    {
        \h('DELETE FROM commerce_products WHERE topic_id=?', [$topicId]);
        self::forget($topicId);
        \invalidate('commerce');
        \invalidate_topic_read_cache($topicId);
        \audit('commerce.product.removed', 'topic', $topicId);
    }

    /** @return array{path:string,absolute:string,name:string,size:int,mime:string} */
    public static function storeUpload(array $file, int $maxBytes): array
    {
        $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) throw new RuntimeException('未选择文件');
        if ($error !== UPLOAD_ERR_OK) throw new RuntimeException('文件上传失败，错误码 '.$error);
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) throw new RuntimeException('文件大小超出限制（最大 '.format_bytes($maxBytes).'）');
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) throw new RuntimeException('上传文件无效');
        $original = str_replace('\\', '/', (string)($file['name'] ?? 'file'));
        $original = trim(basename($original));
        $original = preg_replace('/[\x00-\x1F\x7F"\']/u', '', $original) ?? 'file';
        if ($original === '' || $original === '.' || $original === '..') $original = 'file';
        $original = \text_slice($original, 0, 200);
        $ext = strtolower((string)pathinfo($original, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, Settings::downloadExtensions(), true)) throw new RuntimeException('不允许上传该文件类型');
        $dir = self::uploadDirectory();
        $stored = bin2hex(random_bytes(18)).'.'.$ext;
        $absolute = $dir.'/'.$stored;
        if (!@move_uploaded_file($tmp, $absolute)) throw new RuntimeException('保存上传文件失败');
        @chmod($absolute, 0640);
        $mime = 'application/octet-stream';
        if (class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = $finfo->file($absolute);
            if (is_string($detected) && $detected !== '') $mime = $detected;
        }
        return ['path'=>'uploads/commerce/'.$stored, 'absolute'=>$absolute, 'name'=>$original, 'size'=>$size, 'mime'=>$mime];
    }

    public static function uploadDirectory(): string
    {
        $dir = dirname(__DIR__, 2).'/uploads/commerce';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('无法创建下载目录');
        return $dir;
    }

    public static function deleteUpload(?string $relative): void
    {
        if (!is_string($relative) || $relative === '') return;
        if (!preg_match('~^uploads/commerce/[A-Za-z0-9]+\.[A-Za-z0-9]{1,12}$~D', $relative)) return;
        $absolute = dirname(__DIR__, 2).'/'.$relative;
        $real = realpath($absolute);
        $root = realpath(self::uploadDirectory());
        if (!is_string($real) || !is_string($root) || !str_starts_with($real, $root.DIRECTORY_SEPARATOR)) return;
        @unlink($real);
    }

    public static function absoluteDownloadPath(string $relative): ?string
    {
        if (!preg_match('~^uploads/commerce/[A-Za-z0-9]+\.[A-Za-z0-9]{1,12}$~D', $relative)) return null;
        $real = realpath(dirname(__DIR__, 2).'/'.$relative);
        $root = realpath(self::uploadDirectory());
        if (!is_string($real) || !is_string($root) || !str_starts_with($real, $root.DIRECTORY_SEPARATOR) || !is_file($real)) return null;
        return $real;
    }
}

final class Coupons
{
    public static function find(string $code): ?array
    {
        $code = strtoupper(trim($code));
        if ($code === '') return null;
        $row = \h('SELECT * FROM commerce_coupons WHERE code=?', [$code])->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return array{coupon:?array,discount:int} */
    public static function resolve(?string $code, string $kind, int $amountCents, int $userId): array
    {
        $code = strtoupper(trim((string)$code));
        if ($code === '') return ['coupon'=>null, 'discount'=>0];
        $coupon = self::find($code);
        if (!$coupon || (string)$coupon['status'] !== 'active') throw new RuntimeException('优惠券不存在或已停用');
        if (!in_array((string)$coupon['kind'], ['all', $kind], true)) throw new RuntimeException('该优惠券不适用于当前订单');
        if ((int)$coupon['min_amount_cents'] > 0 && $amountCents < (int)$coupon['min_amount_cents']) throw new RuntimeException('订单金额未达到优惠券使用门槛');
        $now = time();
        if (!empty($coupon['starts_at']) && strtotime((string)$coupon['starts_at'].' UTC') > $now) throw new RuntimeException('优惠券尚未生效');
        if (!empty($coupon['ends_at']) && strtotime((string)$coupon['ends_at'].' UTC') < $now) throw new RuntimeException('优惠券已过期');
        if ((int)$coupon['max_uses'] > 0 && (int)$coupon['used_count'] >= (int)$coupon['max_uses']) throw new RuntimeException('优惠券已领完');
        if (\h('SELECT 1 FROM commerce_coupon_redemptions WHERE coupon_id=? AND user_id=?', [(int)$coupon['id'], $userId])->fetchColumn()) {
            throw new RuntimeException('该优惠券已使用');
        }
        $discount = self::discount($coupon, $amountCents);
        if ($discount <= 0) throw new RuntimeException('该优惠券没有可用优惠');
        return ['coupon'=>$coupon, 'discount'=>$discount];
    }

    public static function discount(array $coupon, int $amountCents): int
    {
        $discount = 0;
        if ((int)$coupon['percent_bp'] > 0) {
            $discount = (int)floor($amountCents * (int)$coupon['percent_bp'] / 10000);
            if ((int)$coupon['max_discount_cents'] > 0) $discount = min($discount, (int)$coupon['max_discount_cents']);
        } else {
            $discount = (int)$coupon['discount_cents'];
        }
        return max(0, min($amountCents, $discount));
    }

    public static function consume(int $couponId, int $userId, int $orderId, int $amount): bool
    {
        $inserted = \h('INSERT IGNORE INTO commerce_coupon_redemptions(coupon_id,user_id,order_id,amount_cents,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6))', [$couponId, $userId, $orderId, max(0, $amount)])->rowCount() > 0;
        if ($inserted) \h('UPDATE commerce_coupons SET used_count=used_count+1,updated_at=UTC_TIMESTAMP(6) WHERE id=?', [$couponId]);
        return $inserted;
    }

    public static function redeemCdk(int $userId, string $code): int
    {
        $code = strtoupper(trim($code));
        if (!preg_match('/^[A-Z0-9_-]{4,64}$/D', $code)) throw new RuntimeException('兑换码格式无效');
        $amount = \LiteBBS\Application\transaction_manager()->run(static function () use ($userId, $code): int {
            $coupon = \h('SELECT * FROM commerce_coupons WHERE code=? AND kind="cdk" FOR UPDATE', [$code])->fetch();
            if (!$coupon || (string)$coupon['status'] !== 'active') throw new RuntimeException('兑换码无效或已停用');
            $now = time();
            if (!empty($coupon['starts_at']) && strtotime((string)$coupon['starts_at'].' UTC') > $now) throw new RuntimeException('兑换码尚未生效');
            if (!empty($coupon['ends_at']) && strtotime((string)$coupon['ends_at'].' UTC') < $now) throw new RuntimeException('兑换码已过期');
            if ((int)$coupon['max_uses'] > 0 && (int)$coupon['used_count'] >= (int)$coupon['max_uses']) throw new RuntimeException('兑换码已被使用');
            if (\h('SELECT 1 FROM commerce_coupon_redemptions WHERE coupon_id=? AND user_id=?', [(int)$coupon['id'], $userId])->fetchColumn()) throw new RuntimeException('你已使用过该兑换码');
            $amount = (int)$coupon['discount_cents'];
            if ($amount <= 0) throw new RuntimeException('兑换码金额无效');
            \h('INSERT INTO commerce_coupon_redemptions(coupon_id,user_id,order_id,amount_cents,created_at) VALUES(?,?,0,?,UTC_TIMESTAMP(6))', [(int)$coupon['id'], $userId, $amount]);
            \h('UPDATE commerce_coupons SET used_count=used_count+1,updated_at=UTC_TIMESTAMP(6) WHERE id=?', [(int)$coupon['id']]);
            Wallet::mutate($userId, $amount, 'cdk', 'coupon', (int)$coupon['id'], 'cdk:'.(int)$coupon['id'].':'.$userId, '兑换码充值');
            \audit('commerce.cdk.redeemed', 'coupon', (int)$coupon['id'], ['user_id'=>$userId, 'amount_cents'=>$amount]);
            return $amount;
        });
        \invalidate('commerce');
        return $amount;
    }
}

function format_bytes(int $bytes): string
{
    if ($bytes < 1024) return $bytes.' B';
    $units = ['KB', 'MB', 'GB', 'TB'];
    $value = $bytes / 1024;
    foreach ($units as $unit) {
        if ($value < 1024 || $unit === 'TB') return number_format($value, $value >= 100 ? 0 : 1).' '.$unit;
        $value /= 1024;
    }
    return $bytes.' B';
}
