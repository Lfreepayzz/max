<?php
declare(strict_types=1);

namespace LiteBBS\Commerce;

final class Shortcodes
{
    public static function render(string $html, ?array $topic, ?array $user, ?array $product, bool $entitled): string
    {
        if ($html === '' || !str_contains($html, '[')) return $html;
        $topicId = is_array($topic) ? (int)($topic['id'] ?? $topic['topic_id'] ?? 0) : 0;
        $userId = is_array($user) ? (int)($user['id'] ?? 0) : 0;
        $buyUrl = $userId > 0 ? '/buy/'.$topicId : '/login?return_to='.rawurlencode('/buy/'.$topicId);
        $html = preg_replace_callback('~\[(hide|vip)\](.*?)\[/\1\]~is', static function (array $match) use ($product, $user, $entitled, $buyUrl): string {
            $tag = strtolower($match[1]);
            $content = $match[2];
            if ($tag === 'hide') {
                if ($entitled) return $content;
                return self::lockedBox('付费内容', '购买本文后即可查看隐藏内容', $buyUrl);
            }
            $isVip = is_array($user) && (int)($user['id'] ?? 0) > 0 && ProductService::vipActive((int)$user['id']);
            if ($isVip || $entitled) return $content;
            return self::lockedBox('VIP 内容', '开通 VIP 会员后即可查看', '/vip');
        }, $html) ?? $html;
        $html = preg_replace_callback('~\[button([^\]]*)\](.*?)\[/button\]~is', static function (array $match): string {
            $href = self::attr($match[1], 'href');
            if ($href === '') $href = self::attr($match[1], 'url');
            if (!self::safeHref($href)) {
                return '<span class="cm-button cm-button-muted">'.trim($match[2]).'</span>';
            }
            return '<a class="cm-button cm-button-link" href="'.\e($href).'">'.trim($match[2]).'</a>';
        }, $html) ?? $html;
        $html = preg_replace_callback('~\[(buy|download|price|vip_price|shop|vip)(?:[^\]]*)\]~i', static function (array $match) use ($topicId, $user, $product, $entitled, $buyUrl): string {
            $tag = strtolower($match[1]);
            if ($tag === 'price') {
                if (!is_array($product)) return '免费';
                return \e(ProductService::priceFor($product, $user)['label']);
            }
            if ($tag === 'vip_price') {
                if (!is_array($product)) return '';
                if ((int)$product['vip_free'] === 1) return 'VIP 免费';
                if ((int)$product['vip_price_cents'] > 0) return \e(Money::compact((int)$product['vip_price_cents']));
                return \e(Money::compact((int)$product['price_cents']));
            }
            if ($tag === 'shop') return '<a class="cm-inline-link" href="/shop">进入商城</a>';
            if ($tag === 'vip') return '<a class="cm-inline-link" href="/vip">开通 VIP</a>';
            if (!is_array($product)) return '';
            $hasDownload = ProductService::hasDownload($product);
            $remote = ProductService::downloadUrl($product) !== '';
            if ($tag === 'buy') {
                if ($entitled) return '<span class="cm-badge cm-badge-owned">已购买</span>';
                $price = ProductService::priceFor($product, $user)['label'];
                return '<a class="cm-button cm-button-buy" href="'.\e($buyUrl).'">立即购买 '.$price.'</a>';
            }
            if ($tag === 'download') {
                if ($entitled) {
                    if (!$hasDownload) return '<span class="cm-badge">暂无下载</span>';
                    $url = \commerce_download_url($topicId, $user);
                    if ($url === '') return '';
                    $target = $remote ? ' target="_blank" rel="noopener noreferrer nofollow"' : '';
                    return '<a class="cm-button cm-button-download" href="'.\e($url).'"'.$target.'>'.($remote ? '打开网盘链接' : '下载文件').'</a>';
                }
                $price = ProductService::priceFor($product, $user)['label'];
                return '<a class="cm-button cm-button-buy" href="'.\e($buyUrl).'">购买后下载 '.$price.'</a>';
            }
            return '';
        }, $html) ?? $html;
        return $html;
    }

    private static function lockedBox(string $title, string $text, string $href): string
    {
        return '<span class="cm-locked-inline"><strong>'.\e($title).'</strong><span>'.\e($text).'</span> <a href="'.\e($href).'">继续</a></span>';
    }

    private static function attr(string $attrs, string $name): string
    {
        if (preg_match('/\b'.preg_quote($name, '/').'\s*=\s*"([^"]*)"/i', $attrs, $match)) return $match[1];
        if (preg_match("/\b".preg_quote($name, '/')."\s*=\s*'([^']*)'/i", $attrs, $match)) return $match[1];
        return '';
    }

    private static function safeHref(string $href): bool
    {
        $href = trim($href);
        if ($href === '' || preg_match('/[\x00-\x20\x7F]/', $href)) return false;
        if (str_starts_with($href, '/') && !str_starts_with($href, '//')) return true;
        return (bool)preg_match('~^https://[^\s]+$~i', $href);
    }
}
