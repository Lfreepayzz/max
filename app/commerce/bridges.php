<?php
declare(strict_types=1);

use LiteBBS\Commerce\Controller;
use LiteBBS\Commerce\AdminController;
use LiteBBS\Commerce\Coupons;
use LiteBBS\Commerce\DownloadService;
use LiteBBS\Commerce\Money;
use LiteBBS\Commerce\OrderService;
use LiteBBS\Commerce\ProductService;
use LiteBBS\Commerce\Settings;
use LiteBBS\Commerce\Shortcodes;
use LiteBBS\Commerce\Wallet;

function commerce_ready(): bool
{
    return Settings::ready();
}

function commerce_money(int $cents): string
{
    return Money::format($cents);
}

function commerce_bytes(int $bytes): string
{
    return \LiteBBS\Commerce\format_bytes($bytes);
}

function commerce_amount_cents(mixed $value, bool $allowZero = true): int
{
    return Money::parse($value, $allowZero);
}

function commerce_product(int $topicId): ?array
{
    return ProductService::active($topicId);
}

function commerce_topic_product(int $topicId): ?array
{
    return ProductService::active($topicId);
}

function commerce_any_product(int $topicId): ?array
{
    return ProductService::any($topicId);
}

function commerce_is_vip(int $userId): bool
{
    return ProductService::vipActive($userId);
}

function commerce_user_membership(int $userId): ?array
{
    return ProductService::membership($userId);
}

function commerce_has_purchase(int $userId, int $topicId): bool
{
    return ProductService::hasPurchase($userId, $topicId);
}

function commerce_wallet_balance(int $userId): int
{
    return Settings::ready() ? Wallet::balance($userId) : 0;
}

function commerce_entitled(?array $topic, ?array $user, ?array $product): bool
{
    return ProductService::entitled($topic, $user, $product);
}

function commerce_price_for_user(array $product, ?array $user): array
{
    return ProductService::priceFor($product, $user);
}

function commerce_preview_html(string $bodyHtml): string
{
    return '<div class="cm-preview"><div class="cm-preview-text">'.e(ProductService::preview($bodyHtml)).'</div><div class="cm-preview-fade" aria-hidden="true"></div><div class="cm-preview-lock"><strong>付费内容</strong><span>购买后可查看全文与下载地址</span></div></div>';
}

function commerce_shortcodes(string $html, ?array $topic, ?array $user, ?array $product, bool $entitled): string
{
    return Shortcodes::render($html, $topic, $user, $product, $entitled);
}

function commerce_download_url(int $topicId, ?array $user): string
{
    if (!Settings::ready()) return '';
    try {
        return DownloadService::url($topicId, $user);
    } catch (Throwable $error) {
        cache_error('commerce download url failed: '.$error->getMessage());
        return '';
    }
}

function commerce_download_response(string $token): \LiteBBS\Framework\Response
{
    return DownloadService::response($token);
}

function commerce_panel_html(array $topic, ?array $user, ?array $product, bool $entitled): string
{
    if (!is_array($product) || (string)($product['status'] ?? 'active') !== 'active') return '';
    $topicId = (int)($topic['id'] ?? $topic['topic_id'] ?? 0);
    $price = ProductService::priceFor($product, $user);
    $free = (int)$price['cents'] === 0;
    $hasDownload = ProductService::hasDownload($product);
    $remote = ProductService::downloadUrl($product) !== '';
    $size = (int)($product['download_size'] ?? 0) > 0 ? commerce_bytes((int)$product['download_size']) : '';
    $sales = (int)($product['sales_count'] ?? 0);
    if ($remote) $kind = $free ? '免费网盘' : '网盘下载';
    elseif ($hasDownload) $kind = ($free ? '免费 · 附件' : '正文 · 附件').($size !== '' ? ' '.$size : '');
    else $kind = $free ? '完整正文' : '付费正文';
    $html = '<aside class="cm-paywall'.($entitled ? ' is-unlocked' : '').'" id="commerce-paywall"><div class="cm-paywall-head"><span class="cm-paywall-icon" aria-hidden="true">'.($entitled ? '✓' : ($free ? '免' : '◆')).'</span><div class="cm-paywall-title"><strong>'.($entitled ? '已解锁内容' : ($free ? '免费内容' : '付费内容')).'</strong><span class="cm-paywall-meta"><span class="cm-paywall-chip">'.e($kind).'</span><span class="cm-paywall-chip">'.$sales.($free ? ' 人已获取' : ' 人已购买').'</span></span></div>';
    if (!$entitled) $html .= '<div class="cm-paywall-price"><small>'.($free ? '当前价格' : '解锁价格').'</small><strong>'.e($free ? '免费' : $price['label']).'</strong></div>';
    $html .= '</div>';
    if ($entitled) {
        if ($hasDownload && is_array($user)) {
            $url = commerce_download_url($topicId, $user);
            if ($url !== '') {
                $name = (string)($product['download_name'] ?? '');
                $target = $remote ? ' target="_blank" rel="noopener noreferrer nofollow"' : '';
                $label = $remote ? '打开网盘链接' : '下载 '.e($name !== '' ? $name : '附件');
                $html .= '<div class="cm-paywall-actions"><a class="cm-button cm-button-download" href="'.e($url).'"'.$target.'>'.$label.'</a><span class="cm-paywall-hint">'.($remote ? '将在新窗口打开网盘' : '下载链接').' '.Settings::downloadTtlSeconds().' 秒内有效</span></div>';
            }
        } elseif ($hasDownload) {
            $html .= '<p class="cm-paywall-note">登录后可获取下载地址。</p>';
        }
        $html .= '<p class="cm-paywall-note">'.($hasDownload ? '权益已生效' : '你已拥有本文的完整访问权限').'，可在 <a href="/me?tab=downloads">会员中心</a> 查看购买记录。</p>';
    } else {
        $perks = $free
            ? ['登录后立即获取全文', '永久保存在获取记录', '会员中心随时查看']
            : ($hasDownload
                ? ['购买后立即解锁全文', $remote ? '获取网盘分享链接' : '下载完整附件', '会员中心随时查看']
                : ['购买后立即解锁全文', '永久保存在购买记录', '支持余额、支付宝与微信']);
        $html .= '<ul class="cm-paywall-perks">';
        foreach ($perks as $perk) $html .= '<li>'.e($perk).'</li>';
        $html .= '</ul><div class="cm-paywall-actions">';
        $buyUrl = is_array($user) ? '/buy/'.$topicId : '/login?return_to='.rawurlencode('/buy/'.$topicId);
        $buyLabel = is_array($user) ? ($free ? '免费获取' : '立即购买 '.$price['label']) : ($free ? '登录后免费获取' : '登录后购买');
        $html .= '<a class="cm-button cm-button-buy" href="'.e($buyUrl).'">'.e($buyLabel).'</a>'.($free ? '' : '<a class="cm-button cm-button-ghost" href="/vip">开通 VIP</a>').'</div>';
        if (!$free && ((int)$product['vip_free'] === 1 || (int)$product['vip_price_cents'] > 0)) {
            $vipLabel = (int)$product['vip_free'] === 1 ? 'VIP 免费' : 'VIP 价 '.Money::format((int)$product['vip_price_cents']);
            $html .= '<p class="cm-vip-note"><span>VIP</span> '.e($vipLabel).' · <a href="/vip">了解会员</a></p>';
        }
        $html .= '<p class="cm-paywall-note">'.($free ? '登录后即可获取，获取记录可在会员中心查看。' : '支付成功后自动解锁，购买记录可在会员中心查看。').'</p>';
    }
    return $html.'</aside>';
}

function commerce_feed_badge(array $topic, ?array $viewer): string
{
    if (!Settings::ready()) return '';
    if (array_key_exists('cp_price_cents', $topic)) {
        if ((string)($topic['cp_status'] ?? 'active') !== 'active') return '';
        $product = [
            'topic_id'=>(int)($topic['id'] ?? 0),
            'price_cents'=>(int)$topic['cp_price_cents'],
            'vip_price_cents'=>(int)$topic['cp_vip_price_cents'],
            'vip_free'=>(int)$topic['cp_vip_free'],
        ];
    } else {
        $product = ProductService::active((int)($topic['id'] ?? $topic['topic_id'] ?? 0));
        if (!is_array($product)) return '';
    }
    $price = ProductService::priceFor($product, $viewer);
    if ($price['kind'] === 'vip_free') return '<span class="cm-feed-badge is-vip">VIP 免费</span>';
    if ((int)$product['price_cents'] === 0) return '<span class="cm-feed-badge is-owned">免费</span>';
    return '<span class="cm-feed-badge">'.e($price['label']).'</span>';
}

function commerce_product_fields(?array $product): string
{
    $active = is_array($product) && (string)($product['status'] ?? '') === 'active';
    $price = is_array($product) ? (int)$product['price_cents'] : 0;
    $vipPrice = is_array($product) ? (int)$product['vip_price_cents'] : 0;
    $vipFree = is_array($product) && (int)$product['vip_free'] === 1;
    $name = is_array($product) ? (string)$product['download_name'] : '';
    $path = is_array($product) ? (string)($product['download_path'] ?? '') : '';
    $url = ProductService::isRemoteUrl($path) ? $path : '';
    if ($url !== '') $path = '';
    $size = $path !== '' ? (int)($product['download_size'] ?? 0) : 0;
    $html = '<fieldset class="commerce-editor"><legend class="commerce-editor-legend">付费购买与下载</legend><div class="commerce-editor-head"><span class="commerce-editor-mark" aria-hidden="true">¥</span><div class="commerce-editor-title"><strong>付费购买与下载</strong><small>定价、VIP 权益与网盘下载地址</small></div><label class="commerce-switch"><input type="hidden" name="commerce_enabled" value="1"><input type="checkbox" name="commerce_active" value="1"'.($active ? ' checked' : '').'><span class="commerce-switch-track" aria-hidden="true"><span class="commerce-switch-knob"></span></span><span class="commerce-switch-text">启用</span></label></div><div class="commerce-editor-body"><div class="commerce-editor-grid"><label class="commerce-field"><span class="commerce-field-label">售价</span><span class="commerce-input"><span class="commerce-input-addon" aria-hidden="true">¥</span><input name="commerce_price" type="number" min="0" step="0.01" inputmode="decimal" value="'.e(Money::decimal($price)).'" placeholder="0.00"><span class="commerce-input-unit">元</span></span><small>0 表示登录用户免费获取</small></label><label class="commerce-field"><span class="commerce-field-label">VIP 价</span><span class="commerce-input"><span class="commerce-input-addon" aria-hidden="true">¥</span><input name="commerce_vip_price" type="number" min="0" step="0.01" inputmode="decimal" value="'.e(Money::decimal($vipPrice)).'" placeholder="0.00"><span class="commerce-input-unit">元</span></span><small>低于售价时会员自动享受</small></label><label class="commerce-field"><span class="commerce-field-label">VIP 权益</span><span class="commerce-check"><input type="checkbox" name="commerce_vip_free" value="1"'.($vipFree ? ' checked' : '').'><span>VIP 免费下载</span></span><small>会员无需购买即可解锁</small></label></div><div class="commerce-editor-grid commerce-editor-grid-wide"><label class="commerce-field"><span class="commerce-field-label">下载名称</span><input name="commerce_download_name" maxlength="255" value="'.e($name).'" placeholder="例如 全套素材"><small>展示在文章页与会员中心，可留空</small></label><label class="commerce-field"><span class="commerce-field-label">网盘链接</span><span class="commerce-input commerce-input-url"><span class="commerce-input-addon" aria-hidden="true">↗</span><input name="commerce_download_url" type="url" maxlength="255" value="'.e($url).'" placeholder="https://pan.baidu.com/s/xxxx"></span><small>支持百度网盘、阿里云盘、夸克网盘等 http(s) 分享链接，仅解锁用户可访问</small></label></div>';
    if ($path !== '') {
        $html .= '<div class="commerce-editor-current"><span class="commerce-current-icon" aria-hidden="true">◆</span><span class="commerce-current-text"><strong>现有本地附件</strong><small>'.e($name !== '' ? $name : basename($path)).($size > 0 ? ' · '.e(commerce_bytes($size)) : '').'</small></span><label class="commerce-check"><input type="checkbox" name="commerce_remove_file" value="1"><span>删除附件</span></label></div>';
    }
    $html .= '<p class="commerce-editor-note"><span aria-hidden="true">i</span>启用后，未解锁访客仅能看到正文预览；购买或满足 VIP 权益后即可查看全文并获取下载地址。</p></div></fieldset>';
    return $html;
}

function commerce_prepare_product_change(array $post, ?array $old): ?array
{
    if (!isset($post['commerce_enabled'])) return null;
    $active = !empty($post['commerce_active']);
    $remove = !empty($post['commerce_remove_file']);
    $price = trim((string)($post['commerce_price'] ?? '')) === '' ? 0 : Money::parse((string)$post['commerce_price'], true);
    $vipPrice = trim((string)($post['commerce_vip_price'] ?? '')) === '' ? 0 : Money::parse((string)$post['commerce_vip_price'], true);
    $url = ProductService::normalizeUrl($post['commerce_download_url'] ?? '');
    $oldPath = is_array($old) ? trim((string)($old['download_path'] ?? '')) : '';
    $oldRemote = ProductService::isRemoteUrl($oldPath);
    // A remote link replaces the local attachment; clearing it keeps an untouched local file.
    $path = $url !== '' ? $url : ($remove || $oldRemote ? '' : $oldPath);
    $remote = $url !== '';
    $name = trim((string)($post['commerce_download_name'] ?? ''));
    if ($name === '' && !$remote && $path !== '') $name = is_array($old) ? (string)($old['download_name'] ?? '') : '';
    $size = !$remote && $path !== '' ? (int)($old['download_size'] ?? 0) : 0;
    $mime = !$remote && $path !== '' ? (string)($old['download_mime'] ?? 'application/octet-stream') : 'application/octet-stream';
    $vipFree = !empty($post['commerce_vip_free']) ? 1 : 0;
    $hasValue = $price > 0 || $vipPrice > 0 || $vipFree === 1 || $path !== '';
    $removeProduct = !$active || !$hasValue;
    $deleteOld = ($remove || $remote || $removeProduct) && !$oldRemote && $oldPath !== '' ? $oldPath : '';
    return [
        'active'=>$active,
        'remove_product'=>$removeProduct,
        'fields'=>[
            'price_cents'=>$price,
            'vip_price_cents'=>$vipPrice,
            'vip_free'=>$vipFree,
            'download_name'=>text_slice($name, 0, 255),
            'download_path'=>$path,
            'download_size'=>$size,
            'download_mime'=>$mime,
        ],
        'delete_old_path'=>$deleteOld,
    ];
}

function commerce_commit_product_change(int $topicId, int $userId, array $change): ?array
{
    if (!empty($change['remove_product'])) {
        ProductService::delete($topicId);
        return null;
    }
    return ProductService::save($topicId, $userId, $change['fields']);
}

function commerce_finalize_product_change(array $change): void
{
    if (!empty($change['delete_old_path'])) ProductService::deleteUpload((string)$change['delete_old_path']);
}

function commerce_member_tab_labels(): array
{
    return Controller::memberTabLabels();
}

function commerce_member_content(string $tab, array $user): string
{
    return Controller::memberContent($tab, $user);
}

function commerce_member_action(array $user): bool
{
    return Controller::memberAction($user);
}

function handle_commerce_routes(\LiteBBS\Framework\Request $request): void
{
    Controller::handle($request);
}

function handle_commerce_admin(\LiteBBS\Framework\Request $request): bool
{
    return AdminController::handle($request);
}
