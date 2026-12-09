<?php
declare(strict_types=1);

namespace LiteBBS\Commerce;

use PDOException;
use RuntimeException;
use Throwable;

final class AdminController
{
    private const PATHS = ['/admin/shop', '/admin/orders', '/admin/vip', '/admin/coupons', '/admin/commerce'];

    public static function handle(\LiteBBS\Framework\Request $request): bool
    {
        if (!in_array($request->path, self::PATHS, true)) return false;
        \admin();
        $post = $request->post;
        if ($request->method === 'POST') {
            \require_post();
            $action = (string)($post['action'] ?? '');
            try {
                match ($action) {
                    'save-product' => self::saveProduct($post),
                    'mark-order-paid' => self::markOrderPaid($post),
                    'close-order' => self::closeOrder($post),
                    'save-plan' => self::savePlan($post),
                    'toggle-plan' => self::togglePlan($post),
                    'save-coupon' => self::saveCoupon($post),
                    'toggle-coupon' => self::toggleCoupon($post),
                    'save-settings' => self::saveSettings($post),
                    default => \fail(400, '后台操作无效'),
                };
            } catch (RuntimeException $error) {
                if ($error instanceof \LiteBBS\Framework\ResponseHalt) throw $error;
                \fail(422, $error->getMessage());
            } catch (PDOException $error) {
                if (str_contains(strtolower($error->getMessage()), 'duplicate')) \fail(409, '标识或编码已存在');
                throw $error;
            }
            return true;
        }
        match ($request->path) {
            '/admin/shop' => self::shopPage($request->query),
            '/admin/orders' => self::ordersPage($request->query),
            '/admin/vip' => self::vipPage(),
            '/admin/coupons' => self::couponsPage(),
            '/admin/commerce' => self::settingsPage($request->query),
            default => null,
        };
        return true;
    }

    private static function shopPage(array $query): void
    {
        if (!Settings::ready()) { self::notReady(); return; }
        $stats = \h('SELECT (SELECT COUNT(*) FROM commerce_products) products,(SELECT COUNT(*) FROM commerce_orders WHERE status="paid") paid_orders,(SELECT COALESCE(SUM(amount_cents),0) FROM commerce_orders WHERE status="paid") revenue,(SELECT COUNT(*) FROM commerce_vip_memberships WHERE expires_at>UTC_TIMESTAMP(6)) vip_members')->fetch() ?: [];
        $rows = \h('SELECT cp.id,cp.topic_id,cp.price_cents,cp.vip_price_cents,cp.vip_free,cp.sales_count,cp.status,cp.download_name,cp.download_path,cp.download_size,cp.updated_at,t.title,u.username FROM commerce_products cp JOIN topics t ON t.id=cp.topic_id JOIN users u ON u.id=cp.user_id ORDER BY cp.id DESC LIMIT 100')->fetchAll();
        $body = self::pageOpen(
            'ARTICLE COMMERCE',
            '商品即文章本身。价格、VIP 价格与上下架状态可在此集中调整；网盘链接与下载名称由作者在文章编辑页维护。',
            '<a class="commerce-button" href="/admin/orders">订单管理</a><a class="commerce-button" href="/admin/commerce">支付设置</a>'
        );
        $body .= '<section class="commerce-metrics">'
            .self::metric('shop', '付费文章', number_format((int)($stats['products'] ?? 0)), 'blue')
            .self::metric('orders', '已支付订单', number_format((int)($stats['paid_orders'] ?? 0)), 'green')
            .self::metric('coupon', '成交金额', Money::format((int)($stats['revenue'] ?? 0)), 'amber')
            .self::metric('vip', '有效会员', number_format((int)($stats['vip_members'] ?? 0)), 'violet')
            .'</section>';
        $body .= '<section class="commerce-panel"><header class="commerce-panel-head"><div><h2>文章商品</h2><p>共 '.count($rows).' 件，可批量调整售价与上架状态</p></div><span class="commerce-panel-hint">最多显示 100 件</span></header><div class="commerce-list">';
        if (!$rows) $body .= self::emptyState('暂无付费文章', '作者发布或编辑文章时启用“付费购买/下载”即可。');
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $status = (string)$row['status'];
            $path = (string)$row['download_path'];
            $name = (string)$row['download_name'];
            if ($path === '') {
                $downloadLabel = '无下载';
                $downloadTone = 'none';
            } elseif (ProductService::isRemoteUrl($path)) {
                $downloadLabel = '网盘下载'.($name !== '' ? ' · '.e($name) : '');
                $downloadTone = 'net';
            } else {
                $downloadLabel = '本地附件 '.e($name).'（'.format_bytes((int)$row['download_size']).'）';
                $downloadTone = 'file';
            }
            $active = $status === 'active';
            $body .= '<article class="commerce-product"><div class="commerce-product-main"><div class="commerce-product-title"><a href="/t/'.(int)$row['topic_id'].'" target="_blank" rel="noopener">'.e((string)$row['title']).'</a>'.self::pill($active ? '上架' : '下架', $active ? 'active' : 'inactive').'</div><div class="commerce-meta"><span>#'.$id.'</span><span>作者 '.e((string)$row['username']).'</span><span>已售 '.(int)$row['sales_count'].'</span><span class="commerce-tag is-'.$downloadTone.'">'.$downloadLabel.'</span></div></div><form class="commerce-product-form" method="post" action="/admin/shop"><input type="hidden" name="csrf" value="'.e(\csrf()).'"><input type="hidden" name="action" value="save-product"><input type="hidden" name="id" value="'.$id.'"><label class="commerce-field commerce-field-money"><span>售价（元）</span><input name="price" type="number" min="0" step="0.01" value="'.e(Money::decimal((int)$row['price_cents'])).'"></label><label class="commerce-field commerce-field-money"><span>VIP 价（元）</span><input name="vip_price" type="number" min="0" step="0.01" value="'.e(Money::decimal((int)$row['vip_price_cents'])).'"></label><label class="commerce-switch"><input type="checkbox" name="vip_free" value="1"'.((int)$row['vip_free'] === 1 ? ' checked' : '').'><span class="commerce-switch-track" aria-hidden="true"></span>VIP 免费</label><label class="commerce-field commerce-field-status"><span>状态</span><select name="status"><option value="active"'.($active ? ' selected' : '').'>上架</option><option value="inactive"'.(!$active ? ' selected' : '').'>下架</option></select></label><button class="commerce-button primary" type="submit">保存</button></form></article>';
        }
        $body .= '</div></section></div>';
        \admin_page('文章商品', $body);
    }

    private static function ordersPage(array $query): void
    {
        if (!Settings::ready()) { self::notReady(); return; }
        $status = (string)($query['status'] ?? '');
        if (!in_array($status, ['pending', 'paid', 'closed', 'refunded', 'failed'], true)) $status = '';
        $params = [];
        $where = '';
        if ($status !== '') { $where = 'WHERE o.status=?'; $params[] = $status; }
        $rows = \h('SELECT o.*,u.username FROM commerce_orders o JOIN users u ON u.id=o.user_id '.$where.' ORDER BY o.id DESC LIMIT 100', $params)->fetchAll();
        $tabs = [''=>'全部', 'pending'=>'待支付', 'paid'=>'已支付', 'closed'=>'已关闭', 'refunded'=>'已退款', 'failed'=>'失败'];
        $body = self::pageOpen(
            'ORDER CENTER',
            '支付回调会自动入账。如遇掉单，可核对渠道流水后手动确认；待支付订单也可直接关闭。',
            '<a class="commerce-button" href="/admin/shop">文章商品</a><a class="commerce-button" href="/admin/commerce">支付设置</a>'
        );
        $body .= '<section class="commerce-panel"><header class="commerce-panel-head"><div><h2>订单流水</h2><p>共 '.count($rows).' 笔'.($status !== '' ? ' · '.$tabs[$status] : '').'</p></div><nav class="commerce-tabs" aria-label="订单状态">';
        foreach ($tabs as $value => $label) {
            $body .= '<a class="'.($status === $value ? 'is-active' : '').'" href="/admin/orders'.($value !== '' ? '?status='.$value : '').'"'.($status === $value ? ' aria-current="page"' : '').'>'.$label.'</a>';
        }
        $body .= '</nav></header><div class="commerce-list">';
        if (!$rows) $body .= self::emptyState('暂无订单', '用户购买文章或 VIP 时产生的订单会显示在这里。');
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $current = (string)$row['status'];
            $tone = in_array($current, ['pending', 'paid', 'closed', 'refunded', 'failed'], true) ? $current : 'closed';
            $body .= '<article class="commerce-order"><div class="commerce-order-main"><div class="commerce-order-top"><span class="commerce-order-title">'.e((string)$row['title']).'</span>'.self::pill(OrderService::statusLabel($current), $tone).'<span class="commerce-order-amount">'.e(Money::format((int)$row['amount_cents'])).'</span></div><div class="commerce-order-meta"><code>'.e((string)$row['order_no']).'</code><span>'.e((string)$row['username']).'</span><span>'.e(Settings::gatewayLabel((string)$row['gateway'])).'</span>'.((string)$row['trade_no'] !== '' ? '<span>流水 '.e((string)$row['trade_no']).'</span>' : '').'</div><div class="commerce-order-meta is-sub"><span>下单 '.e(substr((string)$row['created_at'], 0, 19)).'</span>'.($row['paid_at'] ? '<span>支付 '.e(substr((string)$row['paid_at'], 0, 19)).'</span>' : '').'</div></div><div class="commerce-order-actions">';
            if (in_array($current, ['pending', 'closed'], true)) {
                $body .= '<form method="post" action="/admin/orders"><input type="hidden" name="csrf" value="'.e(\csrf()).'"><input type="hidden" name="action" value="mark-order-paid"><input type="hidden" name="id" value="'.$id.'"><button class="commerce-button primary" type="submit">手动确认支付</button></form>';
            }
            if ($current === 'pending') {
                $body .= '<form method="post" action="/admin/orders"><input type="hidden" name="csrf" value="'.e(\csrf()).'"><input type="hidden" name="action" value="close-order"><input type="hidden" name="id" value="'.$id.'"><button class="commerce-button is-danger" type="submit">关闭订单</button></form>';
            }
            $body .= '</div></article>';
        }
        $body .= '</div></section></div>';
        \admin_page('订单管理', $body);
    }

    private static function vipPage(): void
    {
        if (!Settings::ready()) { self::notReady(); return; }
        $rows = \h('SELECT p.*,(SELECT COUNT(*) FROM commerce_vip_memberships m WHERE m.plan_id=p.id AND m.expires_at>UTC_TIMESTAMP(6)) members FROM commerce_vip_plans p ORDER BY p.position,p.id')->fetchAll();
        $body = self::pageOpen(
            'VIP MEMBERSHIP',
            '配置会员方案、价格与有效期。会员购买后立即享受会员价，VIP 免费内容可直接解锁。',
            '<a class="commerce-button" href="/admin/coupons">优惠券</a><a class="commerce-button" href="/admin/commerce">支付设置</a>'
        );
        $body .= '<section class="commerce-panel"><header class="commerce-panel-head"><div><h2>新增会员方案</h2><p>创建后立即出现在前台 VIP 页面</p></div></header><div class="commerce-panel-body"><form class="commerce-form" method="post" action="/admin/vip"><input type="hidden" name="csrf" value="'.e(\csrf()).'"><input type="hidden" name="action" value="save-plan"><div class="commerce-form-grid"><label class="commerce-field"><span>标识</span><input name="plan_key" maxlength="32" pattern="[a-z0-9_-]{2,32}" required placeholder="monthly"></label><label class="commerce-field"><span>名称</span><input name="name" maxlength="80" required placeholder="月度会员"></label><label class="commerce-field"><span>天数</span><input name="duration_days" type="number" min="1" max="3650" required value="30"></label><label class="commerce-field"><span>价格（元）</span><input name="price" type="number" min="0.01" step="0.01" required value="19.90"></label><label class="commerce-field"><span>排序</span><input name="position" type="number" min="-9999" max="9999" value="0"></label><label class="commerce-field"><span>状态</span><select name="status"><option value="active">启用</option><option value="inactive">停用</option></select></label></div><label class="commerce-field commerce-field-wide"><span>描述</span><textarea name="description" rows="2" maxlength="500" placeholder="展示在前台会员方案卡片上"></textarea></label><div class="commerce-form-actions"><button class="commerce-button primary" type="submit">创建方案</button><span class="commerce-form-hint">标识用于订单与回调，创建后仍可修改，但建议保持稳定。</span></div></form></div></section>';
        $body .= '<section class="commerce-panel"><header class="commerce-panel-head"><div><h2>会员方案</h2><p>共 '.count($rows).' 个方案 · 排序值越小越靠前</p></div></header>';
        if (!$rows) {
            $body .= '<div class="commerce-list">'.self::emptyState('暂无会员方案', '创建第一个方案后，前台 VIP 页面才会展示购买入口。').'</div>';
        } else {
            $body .= '<div class="commerce-plan-grid">';
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                $active = (string)$row['status'] === 'active';
                $description = trim((string)$row['description']);
                $fields = '<div class="commerce-form-grid"><label class="commerce-field"><span>标识</span><input name="plan_key" maxlength="32" value="'.e((string)$row['plan_key']).'" required></label><label class="commerce-field"><span>名称</span><input name="name" maxlength="80" value="'.e((string)$row['name']).'" required></label><label class="commerce-field"><span>天数</span><input name="duration_days" type="number" min="1" max="3650" value="'.(int)$row['duration_days'].'"></label><label class="commerce-field"><span>价格（元）</span><input name="price" type="number" min="0.01" step="0.01" value="'.e(Money::decimal((int)$row['price_cents'])).'"></label><label class="commerce-field"><span>排序</span><input name="position" type="number" value="'.(int)$row['position'].'"></label><label class="commerce-field"><span>状态</span><select name="status"><option value="active"'.($active ? ' selected' : '').'>启用</option><option value="inactive"'.(!$active ? ' selected' : '').'>停用</option></select></label></div><label class="commerce-field commerce-field-wide"><span>描述</span><textarea name="description" rows="2" maxlength="500">'.e($description).'</textarea></label><div class="commerce-form-actions"><button class="commerce-button primary" type="submit">保存修改</button></div>';
                $body .= '<article class="commerce-plan"><header class="commerce-plan-head"><div class="commerce-plan-name"><strong>'.e((string)$row['name']).'</strong><code>'.e((string)$row['plan_key']).'</code></div>'.self::pill($active ? '启用' : '停用', $active ? 'active' : 'inactive').'</header><p class="commerce-plan-price"><strong>'.e(Money::format((int)$row['price_cents'])).'</strong><span>/ '.(int)$row['duration_days'].' 天</span></p><p class="commerce-plan-desc'.($description === '' ? ' is-muted' : '').'">'.e($description !== '' ? $description : '暂无描述').'</p><div class="commerce-plan-meta"><span>'.(int)$row['members'].' 位有效会员</span><span>排序 '.(int)$row['position'].'</span></div><div class="commerce-plan-actions"><form method="post" action="/admin/vip"><input type="hidden" name="csrf" value="'.e(\csrf()).'"><input type="hidden" name="action" value="toggle-plan"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="status" value="'.($active ? 'inactive' : 'active').'"><button class="commerce-button'.($active ? ' is-warning' : '').'" type="submit">'.($active ? '下线方案' : '上线方案').'</button></form></div><details class="commerce-disclosure"><summary>编辑方案</summary><form class="commerce-form" method="post" action="/admin/vip"><input type="hidden" name="csrf" value="'.e(\csrf()).'"><input type="hidden" name="action" value="save-plan"><input type="hidden" name="id" value="'.$id.'">'.$fields.'</form></details></article>';
            }
            $body .= '</div>';
        }
        $body .= '</section></div>';
        \admin_page('VIP 会员', $body);
    }

    private static function couponsPage(): void
    {
        if (!Settings::ready()) { self::notReady(); return; }
        $rows = \h('SELECT * FROM commerce_coupons ORDER BY id DESC LIMIT 100')->fetchAll();
        $body = self::pageOpen(
            'COUPONS & CDK',
            '优惠券用于文章或 VIP 订单抵扣，CDK 兑换码可直接充值余额。优惠码统一保存为大写。',
            '<a class="commerce-button" href="/admin/vip">VIP 会员</a><a class="commerce-button" href="/admin/commerce">支付设置</a>'
        );
        $body .= '<section class="commerce-panel"><header class="commerce-panel-head"><div><h2>新增优惠券 / 兑换码</h2><p>固定减免与折扣百分比至少填写一项</p></div></header><div class="commerce-panel-body"><form class="commerce-form" method="post" action="/admin/coupons"><input type="hidden" name="csrf" value="'.e(\csrf()).'"><input type="hidden" name="action" value="save-coupon"><div class="commerce-form-grid"><label class="commerce-field"><span>优惠码</span><input name="code" maxlength="64" pattern="[A-Za-z0-9_-]{3,64}" required placeholder="SAVE10"></label><label class="commerce-field"><span>类型</span><select name="kind"><option value="topic">文章购买</option><option value="vip">VIP 会员</option><option value="all">全部订单</option><option value="cdk">CDK 充值码</option></select></label><label class="commerce-field"><span>状态</span><select name="status"><option value="active">启用</option><option value="inactive">停用</option></select></label><label class="commerce-field"><span>固定减免（元）</span><input name="discount" type="number" min="0" step="0.01" value="0"></label><label class="commerce-field"><span>折扣百分比</span><input name="percent" type="number" min="0" max="100" step="0.1" value="0"><small>例如 10 表示减 10%</small></label><label class="commerce-field"><span>最高减免（元）</span><input name="max_discount" type="number" min="0" step="0.01" value="0"><small>仅折扣百分比生效</small></label><label class="commerce-field"><span>最低金额（元）</span><input name="min_amount" type="number" min="0" step="0.01" value="0"></label><label class="commerce-field"><span>最大使用次数</span><input name="max_uses" type="number" min="0" max="1000000" value="0"><small>0 表示不限次数</small></label><label class="commerce-field"><span>开始时间</span><input name="starts_at" type="datetime-local"></label><label class="commerce-field"><span>结束时间</span><input name="ends_at" type="datetime-local"></label></div><label class="commerce-field commerce-field-wide"><span>备注</span><textarea name="note" rows="2" maxlength="255" placeholder="仅后台可见，可记录活动名称"></textarea></label><div class="commerce-form-actions"><button class="commerce-button primary" type="submit">创建</button><span class="commerce-form-hint">CDK 必须填写固定减免金额，兑换后直接进入用户余额。</span></div></form></div></section>';
        $body .= '<section class="commerce-panel"><header class="commerce-panel-head"><div><h2>优惠券列表</h2><p>共 '.count($rows).' 个，按下发时间倒序</p></div><span class="commerce-panel-hint">最多显示 100 个</span></header><div class="commerce-list">';
        if (!$rows) $body .= self::emptyState('暂无优惠券', '创建优惠券或 CDK 兑换码后，会显示在这里并可用于下单抵扣。');
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $active = (string)$row['status'] === 'active';
            $percent = (int)$row['percent_bp'];
            $valueMain = $percent > 0 ? Money::percent($percent).'%' : Money::format((int)$row['discount_cents']);
            $valueSub = $percent > 0 ? ((int)$row['max_discount_cents'] > 0 ? '最高减免 '.Money::format((int)$row['max_discount_cents']) : '无最高减免') : '固定减免';
            $used = (int)$row['used_count'];
            $max = (int)$row['max_uses'];
            $note = trim((string)$row['note']);
            $body .= '<article class="commerce-coupon"><div class="commerce-coupon-main"><div class="commerce-coupon-head"><code class="commerce-coupon-code">'.e((string)$row['code']).'</code>'.self::pill(self::couponKindLabel((string)$row['kind']), 'type').self::pill($active ? '启用' : '停用', $active ? 'active' : 'inactive').'</div><div class="commerce-coupon-value"><strong>'.e($valueMain).'</strong><span>'.e($valueSub).'</span></div><div class="commerce-meta"><span>已用 '.$used.($max > 0 ? ' / '.$max : ' 次 · 不限').'</span><span>'.($row['starts_at'] ? '开始 '.e(substr((string)$row['starts_at'], 0, 16)) : '立即生效').'</span><span>'.($row['ends_at'] ? '截止 '.e(substr((string)$row['ends_at'], 0, 16)) : '长期有效').'</span></div>'.($note !== '' ? '<p class="commerce-coupon-note">'.e($note).'</p>' : '').'</div><div class="commerce-coupon-side">';
            if ($max > 0) {
                $body .= '<div class="commerce-usage"><div class="commerce-usage-head"><span>使用进度</span><span>'.$used.' / '.$max.'</span></div><progress class="commerce-progress" value="'.$used.'" max="'.$max.'">'.$used.' / '.$max.'</progress></div>';
            } else {
                $body .= '<p class="commerce-usage-text">已使用 '.$used.' 次 · 不限次数</p>';
            }
            $body .= '<form method="post" action="/admin/coupons"><input type="hidden" name="csrf" value="'.e(\csrf()).'"><input type="hidden" name="action" value="toggle-coupon"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="status" value="'.($active ? 'inactive' : 'active').'"><button class="commerce-button'.($active ? ' is-warning' : '').'" type="submit">'.($active ? '停用' : '启用').'</button></form></div></article>';
        }
        $body .= '</div></section></div>';
        \admin_page('优惠券与兑换码', $body);
    }

    private static function settingsPage(array $query): void
    {
        if (!Settings::ready()) { self::notReady(); return; }
        $text = static function (string $key, string $default = '', string $type = 'text') {
            $value = Settings::get($key, $default);
            return '<label class="commerce-field"><span>'.e(self::settingLabel($key)).'</span><input name="commerce_'.$key.'" type="'.e($type).'" value="'.e($value).'"'.($type === 'password' ? ' autocomplete="new-password"' : '').'></label>';
        };
        $secret = static function (string $key) {
            return '<label class="commerce-field commerce-field-wide"><span>'.e(self::settingLabel($key)).'</span><textarea name="commerce_'.$key.'" rows="3" placeholder="留空表示不修改"></textarea></label>';
        };
        $toggle = static function (string $key, string $label) {
            return '<label class="commerce-switch"><input type="checkbox" name="commerce_'.$key.'" value="1"'.(Settings::bool($key) ? ' checked' : '').'><span class="commerce-switch-track" aria-hidden="true"></span>'.e($label).'</label>';
        };
        $body = self::pageOpen(
            'PAYMENT SETTINGS',
            '支付密钥只保存在本站设置中，请通过 HTTPS 访问后台。支付宝使用 RSA2 网页支付，微信使用 APIv3 Native，聚合支付兼容易支付 MD5 协议。',
            '<a class="commerce-button" href="/admin/shop">文章商品</a><a class="commerce-button" href="/admin/orders">订单管理</a>'
        );
        $body .= '<form class="commerce-form commerce-settings-form" method="post" action="/admin/commerce"><input type="hidden" name="csrf" value="'.e(\csrf()).'"><input type="hidden" name="action" value="save-settings">'
            .'<nav class="commerce-section-nav" aria-label="设置分组"><a href="#commerce-trade">交易参数</a><a href="#commerce-alipay">支付宝</a><a href="#commerce-wechat">微信支付</a><a href="#commerce-epay">聚合支付</a></nav>'
            .'<section class="commerce-panel commerce-settings-section" id="commerce-trade"><header class="commerce-panel-head"><div><h2>交易参数</h2><p>控制订单超时、下载链接有效期与商城分页</p></div></header><div class="commerce-panel-body"><div class="commerce-form-grid">'.$text('order_ttl_minutes', '30', 'number').$text('download_ttl_seconds', '3600', 'number').$text('shop_page_size', '12', 'number').$text('upload_max_mb', '100', 'number').'</div></div></section>'
            .'<section class="commerce-panel commerce-settings-section" id="commerce-alipay"><header class="commerce-panel-head"><div><h2>支付宝</h2><p>网页支付，异步通知会自动入账</p></div>'.$toggle('alipay_enabled', '启用支付宝').'</header><div class="commerce-panel-body"><div class="commerce-form-grid">'.$text('alipay_app_id').$text('alipay_gateway', 'https://openapi.alipay.com/gateway.do').$secret('alipay_private_key').$secret('alipay_public_key').'</div></div></section>'
            .'<section class="commerce-panel commerce-settings-section" id="commerce-wechat"><header class="commerce-panel-head"><div><h2>微信支付</h2><p>APIv3 Native 扫码支付</p></div>'.$toggle('wechat_enabled', '启用微信支付').'</header><div class="commerce-panel-body"><div class="commerce-form-grid">'.$text('wechat_mch_id').$text('wechat_app_id').$text('wechat_serial_no').$secret('wechat_api_v3_key').$secret('wechat_private_key').$secret('wechat_platform_public_key').'</div><p class="commerce-form-hint">平台公钥用于校验回调签名，可留空；APIv3 密钥必须为 32 位。</p></div></section>'
            .'<section class="commerce-panel commerce-settings-section" id="commerce-epay"><header class="commerce-panel-head"><div><h2>聚合支付</h2><p>兼容易支付 MD5 协议，可指定默认通道</p></div>'.$toggle('epay_enabled', '启用聚合支付').'</header><div class="commerce-panel-body"><div class="commerce-form-grid">'.$text('epay_url').$text('epay_pid').$secret('epay_key').'<label class="commerce-field"><span>默认通道</span><select name="commerce_epay_type"><option value="alipay"'.(Settings::get('epay_type', 'alipay') === 'alipay' ? ' selected' : '').'>支付宝</option><option value="wxpay"'.(Settings::get('epay_type') === 'wxpay' ? ' selected' : '').'>微信</option></select></label></div></div></section>'
            .'<footer class="commerce-savebar"><p>保存后立即生效，已保存的支付密钥不会回显。</p><button class="commerce-button primary" type="submit">保存支付设置</button></footer></form></div>';
        \admin_page('商城与支付', $body);
    }

    private static function saveProduct(array $post): void
    {
        $id = (int)($post['id'] ?? 0);
        $product = \h('SELECT * FROM commerce_products WHERE id=?', [$id])->fetch();
        if (!is_array($product)) \fail(404, '商品不存在');
        $price = self::cents($post['price'] ?? '0');
        $vipPrice = self::cents($post['vip_price'] ?? '0');
        $vipFree = !empty($post['vip_free']) ? 1 : 0;
        $status = (string)($post['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        \h('UPDATE commerce_products SET price_cents=?,vip_price_cents=?,vip_free=?,status=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?', [$price, $vipPrice, $vipFree, $status, $id]);
        ProductService::forget((int)$product['topic_id']);
        \invalidate_many(['commerce', 'topic:'.(int)$product['topic_id']]);
        \audit('commerce.product.admin-updated', 'commerce_product', $id, ['price_cents'=>$price, 'vip_price_cents'=>$vipPrice, 'vip_free'=>$vipFree, 'status'=>$status]);
        \redirect('/admin/shop');
    }

    private static function markOrderPaid(array $post): void
    {
        $id = (int)($post['id'] ?? 0);
        $order = OrderService::byId($id);
        if (!is_array($order)) \fail(404, '订单不存在');
        if ((string)$order['status'] === 'paid') \redirect('/admin/orders');
        try {
            OrderService::settle($id, 'manual', 'manual:'.(int)(\current_user()['id'] ?? 0).':'.time(), (int)$order['amount_cents']);
        } catch (RuntimeException $error) {
            if ($error instanceof \LiteBBS\Framework\ResponseHalt) throw $error;
            \fail(422, $error->getMessage());
        }
        \redirect('/admin/orders');
    }

    private static function closeOrder(array $post): void
    {
        $id = (int)($post['id'] ?? 0);
        $order = OrderService::byId($id);
        if (!is_array($order)) \fail(404, '订单不存在');
        \h('UPDATE commerce_orders SET status="closed",updated_at=UTC_TIMESTAMP(6) WHERE id=? AND status="pending"', [$id]);
        \audit('commerce.order.admin-closed', 'order', $id);
        \redirect('/admin/orders');
    }

    private static function savePlan(array $post): void
    {
        $id = (int)($post['id'] ?? 0);
        $key = strtolower(trim((string)($post['plan_key'] ?? '')));
        if (!preg_match('/^[a-z0-9_-]{2,32}$/D', $key)) throw new RuntimeException('会员标识格式无效');
        $name = trim((string)($post['name'] ?? ''));
        if ($name === '' || \text_length($name) > 80) throw new RuntimeException('会员名称长度无效');
        $days = (int)($post['duration_days'] ?? 0);
        if ($days < 1 || $days > 3650) throw new RuntimeException('会员天数无效');
        $price = self::cents($post['price'] ?? '0');
        if ($price <= 0) throw new RuntimeException('会员价格必须大于 0');
        $description = trim((string)($post['description'] ?? ''));
        if (\text_length($description) > 500) throw new RuntimeException('描述过长');
        $status = (string)($post['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        $position = max(-9999, min(9999, (int)($post['position'] ?? 0)));
        if ($id > 0) {
            if (!\h('SELECT 1 FROM commerce_vip_plans WHERE id=?', [$id])->fetchColumn()) \fail(404, '会员方案不存在');
            \h('UPDATE commerce_vip_plans SET plan_key=?,name=?,duration_days=?,price_cents=?,description=?,status=?,position=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?', [$key, \text_slice($name, 0, 80), $days, $price, \text_slice($description, 0, 500), $status, $position, $id]);
        } else {
            \h('INSERT INTO commerce_vip_plans(plan_key,name,duration_days,price_cents,description,status,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))', [$key, \text_slice($name, 0, 80), $days, $price, \text_slice($description, 0, 500), $status, $position]);
        }
        \invalidate('commerce');
        \audit('commerce.vip-plan.saved', 'vip_plan', $id ?: null, ['plan_key'=>$key, 'price_cents'=>$price]);
        \redirect('/admin/vip');
    }

    private static function togglePlan(array $post): void
    {
        $id = (int)($post['id'] ?? 0);
        $status = (string)($post['status'] ?? 'inactive') === 'active' ? 'active' : 'inactive';
        \h('UPDATE commerce_vip_plans SET status=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?', [$status, $id]);
        \invalidate('commerce');
        \audit('commerce.vip-plan.toggled', 'vip_plan', $id, ['status'=>$status]);
        \redirect('/admin/vip');
    }

    private static function saveCoupon(array $post): void
    {
        $id = (int)($post['id'] ?? 0);
        $code = strtoupper(trim((string)($post['code'] ?? '')));
        if (!preg_match('/^[A-Z0-9_-]{3,64}$/D', $code)) throw new RuntimeException('优惠码格式无效');
        $kind = (string)($post['kind'] ?? 'all');
        if (!in_array($kind, ['topic', 'vip', 'all', 'cdk'], true)) throw new RuntimeException('优惠券类型无效');
        $discount = self::cents($post['discount'] ?? '0');
        $percentInput = (float)($post['percent'] ?? 0);
        if ($percentInput < 0 || $percentInput > 100) throw new RuntimeException('折扣百分比无效');
        $percentBp = (int)round($percentInput * 100);
        $maxDiscount = self::cents($post['max_discount'] ?? '0');
        $minAmount = self::cents($post['min_amount'] ?? '0');
        if ($discount <= 0 && $percentBp <= 0) throw new RuntimeException('请填写固定减免或折扣百分比');
        if ($kind === 'cdk' && $discount <= 0) throw new RuntimeException('CDK 必须设置固定充值金额');
        $maxUses = max(0, min(1000000, (int)($post['max_uses'] ?? 0)));
        $starts = self::datetime($post['starts_at'] ?? '');
        $ends = self::datetime($post['ends_at'] ?? '');
        if ($starts !== null && $ends !== null && strtotime($starts.' UTC') >= strtotime($ends.' UTC')) throw new RuntimeException('结束时间必须晚于开始时间');
        $status = (string)($post['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        $note = trim((string)($post['note'] ?? ''));
        \h('INSERT INTO commerce_coupons(code,kind,discount_cents,percent_bp,max_discount_cents,min_amount_cents,max_uses,used_count,starts_at,ends_at,status,note,created_at,updated_at) VALUES(?,?,?,?,?,?,?,0,?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE kind=VALUES(kind),discount_cents=VALUES(discount_cents),percent_bp=VALUES(percent_bp),max_discount_cents=VALUES(max_discount_cents),min_amount_cents=VALUES(min_amount_cents),max_uses=VALUES(max_uses),starts_at=VALUES(starts_at),ends_at=VALUES(ends_at),status=VALUES(status),note=VALUES(note),updated_at=UTC_TIMESTAMP(6)', [$code, $kind, $discount, $percentBp, $maxDiscount, $minAmount, $maxUses, $starts, $ends, $status, \text_slice($note, 0, 255)]);
        \invalidate('commerce');
        \audit('commerce.coupon.saved', 'coupon', null, ['code'=>$code, 'kind'=>$kind]);
        \redirect('/admin/coupons');
    }

    private static function toggleCoupon(array $post): void
    {
        $id = (int)($post['id'] ?? 0);
        $status = (string)($post['status'] ?? 'inactive') === 'active' ? 'active' : 'inactive';
        \h('UPDATE commerce_coupons SET status=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?', [$status, $id]);
        \invalidate('commerce');
        \audit('commerce.coupon.toggled', 'coupon', $id, ['status'=>$status]);
        \redirect('/admin/coupons');
    }

    private static function saveSettings(array $post): void
    {
        $bools = ['alipay_enabled', 'wechat_enabled', 'epay_enabled'];
        $texts = ['alipay_app_id', 'alipay_gateway', 'wechat_mch_id', 'wechat_app_id', 'wechat_serial_no', 'epay_url', 'epay_pid', 'epay_type', 'order_ttl_minutes', 'download_ttl_seconds', 'shop_page_size', 'upload_max_mb'];
        $secrets = ['alipay_private_key', 'alipay_public_key', 'wechat_private_key', 'wechat_api_v3_key', 'wechat_platform_public_key', 'epay_key'];
        foreach ($bools as $key) self::storeSetting('commerce_'.$key, !empty($post['commerce_'.$key]) ? '1' : '0');
        foreach ($texts as $key) {
            $field = 'commerce_'.$key;
            if (!array_key_exists($field, $post)) continue;
            $value = trim((string)$post[$field]);
            if ($key === 'epay_type' && !in_array($value, ['alipay', 'wxpay'], true)) $value = 'alipay';
            if (in_array($key, ['order_ttl_minutes', 'download_ttl_seconds', 'shop_page_size', 'upload_max_mb'], true)) $value = (string)max(1, min(86400, (int)$value));
            self::storeSetting('commerce_'.$key, $value);
        }
        foreach ($secrets as $key) {
            $field = 'commerce_'.$key;
            if (!array_key_exists($field, $post)) continue;
            $value = trim((string)$post[$field]);
            if ($value === '') continue;
            if ($key === 'wechat_api_v3_key' && strlen($value) < 32) \fail(422, '微信 APIv3 密钥至少 32 位');
            self::storeSetting('commerce_'.$key, $value);
        }
        \invalidate_many(['settings', 'commerce']);
        \audit('commerce.settings.updated', 'settings', null);
        \redirect('/admin/commerce');
    }

    private static function storeSetting(string $key, string $value): void
    {
        \h('INSERT INTO settings(setting_key,setting_value,updated_at) VALUES(?,?,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),updated_at=VALUES(updated_at)', [$key, $value]);
    }

    private static function pageOpen(string $eyebrow, string $intro, string $actions = ''): string
    {
        return '<div class="commerce-admin"><section class="commerce-hero"><div class="commerce-hero-copy"><p class="commerce-eyebrow">'.e($eyebrow).'</p><p class="commerce-hero-text">'.e($intro).'</p></div>'.($actions !== '' ? '<div class="commerce-hero-actions">'.$actions.'</div>' : '').'</section>';
    }

    private static function metric(string $icon, string $label, string $value, string $tone): string
    {
        $iconHtml = function_exists('admin_navigation_icon') ? \admin_navigation_icon($icon) : '';
        return '<article class="commerce-metric is-'.$tone.'"><span class="commerce-metric-icon">'.$iconHtml.'</span><div class="commerce-metric-copy"><span>'.e($label).'</span><strong>'.e($value).'</strong></div></article>';
    }

    private static function pill(string $label, string $tone): string
    {
        return '<span class="commerce-pill is-'.$tone.'">'.e($label).'</span>';
    }

    private static function emptyState(string $title, string $text): string
    {
        return '<div class="commerce-empty"><strong>'.e($title).'</strong><p>'.e($text).'</p></div>';
    }

    private static function notReady(): void
    {
        $body = self::pageOpen('COMMERCE SETUP', '商城数据表尚未创建。请前往“程序更新”执行数据库结构同步后再访问。', '<a class="commerce-button primary" href="/admin/extensions">程序更新</a>')
            .'<section class="commerce-panel"><div class="commerce-list">'.self::emptyState('商城未初始化', '同步数据库结构后，商品、订单、会员与优惠券页面即可使用。').'</div></section></div>';
        \admin_page('商城未初始化', $body);
    }

    private static function cents(mixed $value): int
    {
        $raw = trim((string)$value);
        if ($raw === '') return 0;
        return Money::parse($raw, true);
    }

    private static function datetime(mixed $value): ?string
    {
        $raw = trim((string)$value);
        if ($raw === '') return null;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/', $raw)) throw new RuntimeException('时间格式无效');
        $raw = str_replace('T', ' ', $raw);
        if (strlen($raw) === 16) $raw .= ':00';
        if (!strtotime($raw.' UTC')) throw new RuntimeException('时间格式无效');
        return $raw;
    }

    private static function settingLabel(string $key): string
    {
        return match ($key) {
            'order_ttl_minutes' => '订单有效期（分钟）',
            'download_ttl_seconds' => '下载链接有效期（秒）',
            'shop_page_size' => '商城每页商品数',
            'upload_max_mb' => '旧版本地附件上限（MB）',
            'alipay_app_id' => '支付宝 App ID',
            'alipay_gateway' => '支付宝网关',
            'alipay_private_key' => '支付宝应用私钥',
            'alipay_public_key' => '支付宝公钥',
            'wechat_mch_id' => '微信商户号',
            'wechat_app_id' => '微信 AppID',
            'wechat_serial_no' => '微信商户证书序列号',
            'wechat_api_v3_key' => '微信 APIv3 密钥',
            'wechat_private_key' => '微信商户私钥',
            'wechat_platform_public_key' => '微信支付平台公钥',
            'epay_url' => '聚合支付提交地址',
            'epay_pid' => '聚合支付商户号',
            'epay_key' => '聚合支付密钥',
            default => $key,
        };
    }

    private static function couponKindLabel(string $kind): string
    {
        return match ($kind) {
            'topic' => '文章购买',
            'vip' => 'VIP 会员',
            'all' => '全部订单',
            'cdk' => 'CDK 充值码',
            default => $kind,
        };
    }
}
