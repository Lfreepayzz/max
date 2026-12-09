<?php
declare(strict_types=1);

namespace LiteBBS\Commerce;

use RuntimeException;
use Throwable;

final class Controller
{
    public static function handle(\LiteBBS\Framework\Request $request): void
    {
        $path = $request->path;
        $method = $request->method;
        try {
            if (preg_match('~^/shop(?:/page-(\d+))?$~D', $path, $match) && $method === 'GET') {
                $page = isset($match[1]) ? (int)$match[1] : (int)($request->query['page'] ?? 1);
                self::shop($page, $request->query);
                return;
            }
            if (preg_match('~^/buy/(\d+)$~D', $path, $match)) {
                if ($method === 'GET') self::topicCheckout((int)$match[1]);
                elseif ($method === 'POST') self::topicCheckoutPost((int)$match[1], $request->post);
                else \fail(405, '请求方式无效');
                return;
            }
            if ($path === '/vip' && $method === 'GET') { self::vipPlans(); return; }
            if (preg_match('~^/vip/(\d+)$~D', $path, $match)) {
                if ($method === 'GET') self::vipCheckout((int)$match[1]);
                elseif ($method === 'POST') self::vipCheckoutPost((int)$match[1], $request->post);
                else \fail(405, '请求方式无效');
                return;
            }
            if (preg_match('~^/pay/([A-Za-z0-9]{8,40})$~D', $path, $match) && $method === 'GET') { self::payPage($match[1]); return; }
            if (preg_match('~^/pay/([A-Za-z0-9]{8,40})/status$~D', $path, $match) && $method === 'GET') { self::payStatus($match[1]); return; }
            if (preg_match('~^/pay/([A-Za-z0-9]{8,40})/launch$~D', $path, $match) && $method === 'GET') { self::payLaunch($match[1]); return; }
            if (preg_match('~^/pay/notify/(alipay|wechat|epay)$~D', $path, $match) && $method === 'POST') { self::notify($match[1]); return; }
            if (preg_match('~^/pay/return/(alipay|epay)$~D', $path, $match) && $method === 'GET') { self::payReturn($match[1], $request->query); return; }
            if ($path === '/commerce/redeem' && $method === 'POST') { self::redeem($request->post); return; }
        } catch (RuntimeException $error) {
            if ($error instanceof \LiteBBS\Framework\ResponseHalt) throw $error;
            \fail(422, $error->getMessage());
        }
        \fail(404, '页面不存在');
    }

    private static function shop(int $page, array $query): void
    {
        if (!Settings::ready()) self::notReady();
        $page = max(1, min(100, $page));
        $pageSize = Settings::shopPageSize();
        $q = trim((string)($query['q'] ?? ''));
        if (\text_length($q) > 80) $q = \text_slice($q, 0, 80);
        $cat = max(0, (int)($query['cat'] ?? 0));
        $sort = (string)($query['sort'] ?? 'new');
        if (!in_array($sort, ['new', 'sales', 'price_asc', 'price_desc'], true)) $sort = 'new';
        $where = ['cp.status="active"', 't.status="normal"', 'c.is_visible=1'];
        $params = [];
        if ($q !== '') {
            $where[] = 'INSTR(LOWER(t.title),LOWER(?))>0';
            $params[] = $q;
        }
        if ($cat > 0) {
            $where[] = 't.category_id=?';
            $params[] = $cat;
        }
        $orderBy = match ($sort) {
            'sales' => 'cp.sales_count DESC,t.id DESC',
            'price_asc' => 'cp.price_cents ASC,t.id DESC',
            'price_desc' => 'cp.price_cents DESC,t.id DESC',
            default => 't.last_post_at DESC,t.id DESC',
        };
        $whereSql = implode(' AND ', $where);
        $offset = ($page - 1) * $pageSize;
        $version = \cache_version('commerce');
        $cacheKey = 'commerce:shop:v1:'.$version.':'.$pageSize.':'.$page.':'.hash('sha256', json_encode([$q, $cat, $sort], JSON_UNESCAPED_UNICODE) ?: '');
        $data = \cached($cacheKey, 60, static function () use ($whereSql, $params, $orderBy, $pageSize, $offset): array {
            $total = (int)\h('SELECT COUNT(*) FROM commerce_products cp JOIN topics t ON t.id=cp.topic_id JOIN categories c ON c.id=t.category_id WHERE '.$whereSql, $params)->fetchColumn();
            $rows = \h('SELECT t.id,t.slug,t.title,t.reply_count,t.view_count,t.created_at,t.last_post_at,t.category_id,c.title category_title,c.slug category_slug,u.username author,cp.price_cents,cp.vip_price_cents,cp.vip_free,cp.sales_count,cp.download_name,cp.download_size FROM commerce_products cp JOIN topics t ON t.id=cp.topic_id JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id WHERE '.$whereSql.' ORDER BY '.$orderBy.' LIMIT '.$pageSize.' OFFSET '.$offset, $params)->fetchAll();
            return ['total'=>$total, 'rows'=>$rows];
        });
        $viewer = \current_user();
        $products = [];
        foreach ($data['rows'] as $row) {
            $price = ProductService::priceFor($row, $viewer);
            $row['price_cents'] = (int)$row['price_cents'];
            $row['vip_price_cents'] = (int)$row['vip_price_cents'];
            $row['vip_free'] = (int)$row['vip_free'];
            $row['sales_count'] = (int)$row['sales_count'];
            $row['download_size'] = (int)$row['download_size'];
            $row['price_label'] = $price['label'];
            $row['price_kind'] = $price['kind'];
            $row['is_free'] = (int)$row['price_cents'] === 0;
            $row['has_file'] = (string)$row['download_name'] !== '' || (int)$row['download_size'] > 0;
            $row['download_size_label'] = $row['download_size'] > 0 ? format_bytes($row['download_size']) : '';
            $row['href'] = \topic_url($row);
            $row['tone'] = 'cm-tone-'.((($row['id'] - 1) % 6) + 1);
            $products[] = $row;
        }
        $total = (int)$data['total'];
        $pageCount = min(25, max(1, (int)ceil($total / $pageSize)));
        $page = min($page, $pageCount);
        $baseQuery = array_filter(['q'=>$q, 'cat'=>$cat > 0 ? $cat : null, 'sort'=>$sort !== 'new' ? $sort : null], static fn($value): bool => $value !== null && $value !== '');
        $categories = \cached('commerce:shop:categories:v1:'.\cache_version('categories'), 120, static function (): array {
            return \h('SELECT id,slug,title FROM categories WHERE is_visible=1 ORDER BY position,id LIMIT 100')->fetchAll();
        });
        $filters = ['q'=>$q, 'cat'=>$cat, 'sort'=>$sort, 'categories'=>$categories, 'base_query'=>$baseQuery];
        $paginationHtml = self::paginationHtml($page, $pageCount, '/shop', $baseQuery);
        $fallback = '<section class="cm-shop"><header class="cm-shop-head"><div><p class="cm-kicker">LITEBBS SHOP</p><h1>资源商城</h1><p>每一件商品都是一篇文章，购买后回到文章页获取网盘下载。</p></div><a class="cm-button" href="/vip">VIP 会员</a></header>'
            .self::shopFilterHtml($filters)
            .'<div class="cm-product-grid">';
        foreach ($products as $item) $fallback .= self::productCardHtml($item, $viewer);
        $fallback .= $products ? '' : '<p class="cm-empty">没有找到匹配的资源</p>';
        $fallback .= '</div>'.$paginationHtml.'</section>';
        $body = \theme_render_page('shop', [
            'viewer'=>$viewer,
            'products'=>$products,
            'filters'=>$filters,
            'pagination'=>\ThemeTrustedHtml::fromCore($paginationHtml),
            'content'=>\ThemeTrustedHtml::fromCore($fallback),
        ], static fn(array $view): string => $fallback);
        \page('资源商城', $body, '付费文章、下载资源与会员内容商城', true);
    }

    private static function topicCheckout(int $topicId): void
    {
        if (!Settings::ready()) self::notReady();
        $user = self::requireUser('/buy/'.$topicId);
        $data = self::topicItem($topicId, $user);
        if ($data === null) \fail(404, '商品不存在或已下架');
        if (ProductService::entitled($data['topic'], $user, $data['product'])) \redirect($data['item']['href']);
        self::checkoutView('topic', $data['item'], $user, '/buy/'.$topicId, '购买内容');
    }

    private static function topicCheckoutPost(int $topicId, array $post): void
    {
        if (!Settings::ready()) self::notReady();
        $user = self::requireUser('/buy/'.$topicId);
        \require_post();
        \limit_action('commerce-order', 20, 300, 'user:'.(int)$user['id'], '下单过于频繁，请稍后再试');
        $data = self::topicItem($topicId, $user);
        if ($data === null) \fail(404, '商品不存在或已下架');
        $gateway = (string)($post['gateway'] ?? '');
        $coupon = (string)($post['coupon'] ?? '');
        try {
            $order = OrderService::create($user, 'topic', $data, $gateway, $coupon);
        } catch (RuntimeException $error) {
            if ($error instanceof \LiteBBS\Framework\ResponseHalt) throw $error;
            \fail(422, $error->getMessage());
        }
        self::continueOrder($order);
    }

    private static function vipPlans(): void
    {
        if (!Settings::ready()) self::notReady();
        $user = \current_user();
        $plans = \cached('commerce:vip:plans:v1:'.\cache_version('commerce'), 60, static function (): array {
            return \h('SELECT id,plan_key,name,duration_days,price_cents,description,status,position FROM commerce_vip_plans WHERE status="active" ORDER BY position,id LIMIT 30')->fetchAll();
        });
        foreach ($plans as &$plan) {
            $plan['price_cents'] = (int)$plan['price_cents'];
            $plan['duration_days'] = (int)$plan['duration_days'];
            $plan['price_label'] = Money::format((int)$plan['price_cents']);
            $plan['daily_label'] = Money::format((int)round($plan['price_cents'] / max(1, $plan['duration_days'])));
            $plan['href'] = '/vip/'.(int)$plan['id'];
        }
        unset($plan);
        $membership = is_array($user) ? ProductService::membership((int)$user['id']) : null;
        $active = is_array($membership) && strtotime((string)$membership['expires_at'].' UTC') > time();
        $fallback = '<section class="cm-vip"><header class="cm-vip-head"><p class="cm-kicker">LITEBBS VIP</p><h1>会员中心</h1><p>开通 VIP，畅享会员价与专属内容。</p></header>';
        if ($active) $fallback .= '<div class="cm-vip-status"><strong>'.e((string)$membership['name']).'</strong><span>有效期至 '.e(substr((string)$membership['expires_at'], 0, 10)).'</span></div>';
        $fallback .= '<div class="cm-plan-grid">';
        foreach ($plans as $plan) {
            $fallback .= '<article class="cm-plan"><p class="cm-kicker">'.e((string)$plan['plan_key']).'</p><h2>'.e((string)$plan['name']).'</h2><p class="cm-plan-price">'.e((string)$plan['price_label']).'</p><p>'.(int)$plan['duration_days'].' 天 · 约 '.e((string)$plan['daily_label']).'/天</p><p>'.e((string)$plan['description']).'</p><a class="cm-button cm-button-block" href="'.e((string)$plan['href']).'">'.($active ? '续费会员' : '立即开通').'</a></article>';
        }
        $fallback .= '</div><section class="cm-vip-benefits"><h2>会员权益</h2><div class="cm-benefit-grid"><div><strong>会员价</strong><span>付费内容享受专属折扣</span></div><div><strong>免费下载</strong><span>支持 VIP 免费的资源直接下载</span></div><div><strong>专属标识</strong><span>社区会员身份展示</span></div></div></section></section>';
        $body = \theme_render_page('vip', [
            'viewer'=>$user,
            'plans'=>$plans,
            'membership'=>$active ? $membership : null,
            'content'=>\ThemeTrustedHtml::fromCore($fallback),
        ], static fn(array $view): string => $fallback);
        \page('VIP 会员', $body, '开通 LiteBBS VIP 会员，享受会员价与专属资源', true);
    }

    private static function vipCheckout(int $planId): void
    {
        if (!Settings::ready()) self::notReady();
        $user = self::requireUser('/vip/'.$planId);
        $plan = \h('SELECT * FROM commerce_vip_plans WHERE id=? AND status="active"', [$planId])->fetch();
        if (!is_array($plan)) \fail(404, '会员方案不存在或已下线');
        $item = self::planItem($plan);
        self::checkoutView('vip', $item, $user, '/vip/'.$planId, '开通会员');
    }

    private static function vipCheckoutPost(int $planId, array $post): void
    {
        if (!Settings::ready()) self::notReady();
        $user = self::requireUser('/vip/'.$planId);
        \require_post();
        \limit_action('commerce-order', 20, 300, 'user:'.(int)$user['id'], '下单过于频繁，请稍后再试');
        $plan = \h('SELECT * FROM commerce_vip_plans WHERE id=? AND status="active"', [$planId])->fetch();
        if (!is_array($plan)) \fail(404, '会员方案不存在或已下线');
        try {
            $order = OrderService::create($user, 'vip', ['plan'=>$plan], (string)($post['gateway'] ?? ''), (string)($post['coupon'] ?? ''));
        } catch (RuntimeException $error) {
            if ($error instanceof \LiteBBS\Framework\ResponseHalt) throw $error;
            \fail(422, $error->getMessage());
        }
        self::continueOrder($order);
    }

    private static function checkoutView(string $kind, array $item, array $user, string $action, string $title): void
    {
        $gateways = self::gatewayOptions($user);
        if (!$gateways) \fail(503, '站点尚未配置可用的支付方式');
        $fallback = self::checkoutHtml($kind, $item, $gateways, $action, $user);
        $body = \theme_render_page('checkout', [
            'viewer'=>$user,
            'kind'=>$kind,
            'item'=>$item,
            'gateways'=>$gateways,
            'content'=>\ThemeTrustedHtml::fromCore($fallback),
        ], static fn(array $view): string => $fallback);
        \page($title, $body, '确认订单并选择支付方式', false);
    }

    private static function payPage(string $orderNo): void
    {
        if (!Settings::ready()) self::notReady();
        $user = \current_user();
        if (!is_array($user)) \redirect('/login');
        $order = OrderService::byNo($orderNo);
        if (!is_array($order)) \fail(404, '订单不存在');
        if ((int)$order['user_id'] !== (int)$user['id'] && (string)$user['role'] !== 'admin') \fail(403, '无权查看该订单');
        if ((string)$order['status'] === 'pending' && strtotime((string)$order['expires_at'].' UTC') < time()) {
            OrderService::closeExpired((int)$order['id']);
            $order['status'] = 'closed';
        }
        $qr = (string)($order['pay_qr'] ?? '');
        $payHref = '';
        $payError = '';
        if ((string)$order['status'] === 'pending') {
            try {
                $launch = OrderService::launch($order);
                if ($launch['qr'] !== '') $qr = $launch['qr'];
                $payHref = $launch['url'];
                if (str_starts_with($payHref, '/')) {
                    $fresh = OrderService::byNo((string)$order['order_no']);
                    if (is_array($fresh)) $order = $fresh;
                }
            } catch (Throwable $error) {
                $payError = $error->getMessage();
                $payHref = '/pay/'.$orderNo.'/launch';
                \cache_error('commerce pay launch failed: '.$error->getMessage());
            }
        }
        $statusUrl = '/pay/'.$orderNo.'/status';
        $returnUrl = OrderService::redirectPath($order);
        $fallback = self::payHtml($order, $qr, $payHref, $statusUrl, $returnUrl, $payError);
        $body = \theme_render_page('pay', [
            'viewer'=>$user,
            'order'=>$order,
            'gateway'=>Settings::gatewayLabel((string)$order['gateway']),
            'qr'=>$qr,
            'pay_href'=>$payHref,
            'status_url'=>$statusUrl,
            'return_url'=>$returnUrl,
            'error'=>$payError,
            'content'=>\ThemeTrustedHtml::fromCore($fallback),
        ], static fn(array $view): string => $fallback);
        \page('支付订单 · '.$orderNo, $body, '完成订单支付', false);
    }

    private static function payStatus(string $orderNo): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        $user = \current_user();
        if (!is_array($user)) { echo '{"paid":false,"status":"auth"}'; return; }
        $order = OrderService::byNo($orderNo);
        if (!is_array($order) || ((int)$order['user_id'] !== (int)$user['id'] && (string)$user['role'] !== 'admin')) {
            http_response_code(404);
            echo '{"paid":false,"status":"missing"}';
            return;
        }
        if ((string)$order['status'] === 'pending' && strtotime((string)$order['expires_at'].' UTC') < time()) {
            OrderService::closeExpired((int)$order['id']);
            $order['status'] = 'closed';
        }
        echo json_encode([
            'paid'=>(string)$order['status'] === 'paid',
            'status'=>(string)$order['status'],
            'redirect'=>OrderService::redirectPath($order),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function payLaunch(string $orderNo): void
    {
        $user = \current_user();
        if (!is_array($user)) \redirect('/login');
        $order = OrderService::byNo($orderNo);
        if (!is_array($order)) \fail(404, '订单不存在');
        if ((int)$order['user_id'] !== (int)$user['id']) \fail(403, '无权操作该订单');
        \limit_action('commerce-launch', 12, 60, 'user:'.(int)$user['id'], '操作过于频繁，请稍后再试');
        try {
            $launch = OrderService::launch($order);
        } catch (RuntimeException $error) {
            if ($error instanceof \LiteBBS\Framework\ResponseHalt) throw $error;
            \fail(422, $error->getMessage());
        }
        if (str_starts_with($launch['url'], 'http://') || str_starts_with($launch['url'], 'https://')) {
            self::externalRedirect($launch['url']);
        }
        \redirect($launch['url']);
    }

    private static function notify(string $gateway): void
    {
        try {
            if ($gateway === 'wechat') {
                $raw = (string)file_get_contents('php://input');
                $result = Gateways::verifyWechat($raw, $_SERVER);
            } elseif ($gateway === 'alipay') {
                $result = Gateways::verifyAlipay($_POST);
            } else {
                $result = Gateways::verifyEpay($_POST + $_GET);
            }
            $order = OrderService::byNo($result['order_no']);
            if (!is_array($order)) throw new RuntimeException('订单不存在');
            if ((string)$order['gateway'] !== $gateway) throw new RuntimeException('支付渠道与订单不匹配');
            OrderService::settle((int)$order['id'], $gateway, (string)$result['trade_no'], (int)$result['amount_cents']);
            http_response_code(200);
            if ($gateway === 'wechat') {
                header('Content-Type: application/json; charset=utf-8');
                echo '{"code":"SUCCESS","message":"成功"}';
            } else {
                header('Content-Type: text/plain; charset=utf-8');
                echo 'success';
            }
        } catch (Throwable $error) {
            \cache_error('commerce notify failed ('.$gateway.'): '.$error->getMessage());
            error_log('LiteBBS commerce notify failed ('.$gateway.'): '.$error->getMessage());
            http_response_code(400);
            if ($gateway === 'wechat') {
                header('Content-Type: application/json; charset=utf-8');
                echo '{"code":"FAIL","message":"失败"}';
            } else {
                header('Content-Type: text/plain; charset=utf-8');
                echo 'fail';
            }
        }
    }

    private static function payReturn(string $gateway, array $query): void
    {
        try {
            $orderNo = $gateway === 'alipay' ? Gateways::alipayReturnOrderNo($query) : Gateways::epayReturnOrderNo($query);
        } catch (Throwable $error) {
            \fail(400, '支付返回校验失败：'.$error->getMessage());
        }
        \redirect('/pay/'.rawurlencode($orderNo));
    }

    private static function redeem(array $post): void
    {
        if (!Settings::ready()) self::notReady();
        $user = self::requireUser('/me?tab=charge');
        \require_post();
        \limit_action('commerce-cdk', 10, 300, 'user:'.(int)$user['id'], '兑换过于频繁，请稍后再试');
        try {
            Coupons::redeemCdk((int)$user['id'], (string)($post['code'] ?? ''));
        } catch (RuntimeException $error) {
            if ($error instanceof \LiteBBS\Framework\ResponseHalt) throw $error;
            \fail(422, $error->getMessage());
        }
        \redirect('/me?tab=charge&redeemed=1');
    }

    private static function continueOrder(array $order): void
    {
        if ((string)$order['status'] === 'paid') {
            \redirect(OrderService::redirectPath($order));
        }
        // form-action 'self' 会拦截表单 303 的跨域跳转，先进站内支付页，由页面按钮引导到收银台
        \redirect('/pay/'.rawurlencode((string)$order['order_no']));
    }

    private static function externalRedirect(string $url): never
    {
        if (!preg_match('~^https?://[^\s]+$~i', $url) || preg_match('/[\r\n]/', $url)) \fail(400, '支付跳转地址无效');
        if (defined('LITEBBS_FRAMEWORK_DISPATCH')) {
            throw new \LiteBBS\Framework\ResponseHalt((new \LiteBBS\Framework\Response('', 303))->header('Location', $url));
        }
        header('Location: '.$url, true, 303);
        exit;
    }

    private static function requireUser(string $returnTo): array
    {
        $user = \current_user();
        if (!is_array($user)) \redirect('/login?return_to='.rawurlencode($returnTo));
        return $user;
    }

    private static function notReady(): never
    {
        \fail(503, '商城数据表尚未初始化，请管理员在后台执行数据库升级');
    }

    /** @return array{topic:array,product:array,item:array}|null */
    private static function topicItem(int $topicId, array $user): ?array
    {
        $topic = \h('SELECT t.id,t.slug,t.title,t.user_id,t.category_id,t.reply_count,t.view_count,t.created_at,t.last_post_at,u.username author,c.title category_title,c.slug category_slug FROM topics t JOIN users u ON u.id=t.user_id JOIN categories c ON c.id=t.category_id WHERE t.id=? AND t.status="normal" AND c.is_visible=1', [$topicId])->fetch();
        if (!is_array($topic)) return null;
        $product = ProductService::active($topicId);
        if (!is_array($product)) return null;
        $price = ProductService::priceFor($product, $user);
        $item = [
            'kind'=>'topic',
            'id'=>$topicId,
            'title'=>(string)$topic['title'],
            'subtitle'=>(string)$topic['category_title'],
            'href'=>\topic_url($topic),
            'author'=>(string)$topic['author'],
            'price_cents'=>$price['cents'],
            'price_label'=>$price['label'],
            'base_price_label'=>Money::format((int)$product['price_cents']),
            'vip_price_cents'=>(int)$product['vip_price_cents'],
            'vip_free'=>(int)$product['vip_free'],
            'vip_price_label'=>(int)$product['vip_free'] === 1 ? 'VIP 免费' : ((int)$product['vip_price_cents'] > 0 ? Money::format((int)$product['vip_price_cents']) : ''),
            'sales_count'=>(int)$product['sales_count'],
            'has_file'=>ProductService::hasDownload($product),
            'download_remote'=>ProductService::downloadUrl($product) !== '',
            'download_size_label'=>(int)$product['download_size'] > 0 ? format_bytes((int)$product['download_size']) : '',
            'tone'=>'cm-tone-'.((($topicId - 1) % 6) + 1),
            'coupon_allowed'=>true,
        ];
        return ['topic'=>$topic, 'product'=>$product, 'item'=>$item];
    }

    private static function planItem(array $plan): array
    {
        $price = (int)$plan['price_cents'];
        return [
            'kind'=>'vip',
            'id'=>(int)$plan['id'],
            'title'=>'VIP 会员 · '.(string)$plan['name'],
            'subtitle'=>(int)$plan['duration_days'].' 天会员权益',
            'href'=>'/vip/'.(int)$plan['id'],
            'author'=>'',
            'price_cents'=>$price,
            'price_label'=>Money::format($price),
            'base_price_label'=>Money::format($price),
            'vip_price_cents'=>0,
            'vip_free'=>0,
            'vip_price_label'=>'',
            'sales_count'=>0,
            'has_file'=>false,
            'download_size_label'=>'',
            'tone'=>'cm-tone-2',
            'coupon_allowed'=>true,
            'duration_days'=>(int)$plan['duration_days'],
            'description'=>(string)$plan['description'],
        ];
    }

    /** @return list<array{code:string,label:string,note:string}> */
    private static function gatewayOptions(array $user): array
    {
        $available = Settings::gateways(true);
        $wallet = Wallet::balance((int)$user['id']);
        $notes = [
            'balance' => '当前余额 '.Money::format($wallet),
            'alipay' => '跳转支付宝安全支付',
            'wechat' => '使用微信扫码支付',
            'epay' => '跳转聚合支付收银台',
        ];
        $options = [];
        foreach ($available as $code => $label) {
            $options[] = ['code'=>$code, 'label'=>$label, 'note'=>$notes[$code] ?? ''];
        }
        return $options;
    }

    private static function checkoutHtml(string $kind, array $item, array $gateways, string $action, array $user): string
    {
        $html = '<section class="cm-checkout"><header class="cm-checkout-head"><div><p class="cm-kicker">CHECKOUT</p><h1>确认订单</h1></div><a href="'.e((string)$item['href']).'">返回</a></header>'
            .'<div class="cm-checkout-grid"><article class="cm-checkout-item"><span class="cm-checkout-tone '.e((string)$item['tone']).'"></span><div><p class="cm-kicker">'.e($kind === 'vip' ? 'VIP MEMBERSHIP' : 'PAID CONTENT').'</p><h2>'.e((string)$item['title']).'</h2><p>'.e((string)$item['subtitle']).'</p>'.(!empty($item['download_remote']) ? '<p class="cm-muted">网盘下载 · 购买后获取链接</p>' : (!empty($item['download_size_label']) ? '<p class="cm-muted">附件 '.e((string)$item['download_size_label']).'</p>' : '')).'</div></article>'
            .'<form class="cm-checkout-form" method="post" action="'.e($action).'"><input type="hidden" name="csrf" value="'.e(\csrf()).'">'
            .'<div class="cm-price-lines"><div><span>商品金额</span><strong>'.e((string)$item['base_price_label']).'</strong></div>';
        if ($kind === 'topic' && !empty($item['vip_price_label'])) $html .= '<div class="cm-muted"><span>VIP 价格</span><strong>'.e((string)$item['vip_price_label']).'</strong></div>';
        $html .= '</div>';
        if (!empty($item['coupon_allowed'])) {
            $html .= '<label class="cm-field">优惠券<input name="coupon" maxlength="64" placeholder="输入优惠码（可选）" autocomplete="off"></label>';
        }
        $html .= '<fieldset class="cm-gateways"><legend>支付方式</legend>';
        foreach ($gateways as $index => $gateway) {
            $html .= '<label class="cm-gateway"><input type="radio" name="gateway" value="'.e((string)$gateway['code']).'" required'.($index === 0 ? ' checked' : '').'><span><strong>'.e((string)$gateway['label']).'</strong><small>'.e((string)$gateway['note']).'</small></span></label>';
        }
        $html .= '</fieldset><button class="cm-button cm-button-block" type="submit">提交订单并支付 '.e((string)$item['price_label']).'</button><p class="cm-muted cm-small">支付完成后自动开通权益。订单 '.Settings::orderTtlMinutes().' 分钟内有效。</p></form></div></section>';
        return $html;
    }

    private static function payHtml(array $order, string $qr, string $payHref, string $statusUrl, string $returnUrl, string $error): string
    {
        $paid = (string)$order['status'] === 'paid';
        $pending = (string)$order['status'] === 'pending';
        $html = '<section class="cm-pay" data-commerce-status-url="'.e($statusUrl).'" data-commerce-redirect="'.e($returnUrl).'"><header class="cm-pay-head"><p class="cm-kicker">PAYMENT</p><h1>'.($paid ? '支付成功' : '订单支付').'</h1><p>订单号 '.e((string)$order['order_no']).'</p></header><div class="cm-pay-card">';
        if ($paid) {
            $html .= '<div class="cm-pay-success"><span class="cm-success-mark">✓</span><h2>权益已开通</h2><p>'.e((string)$order['title']).'</p><a class="cm-button" href="'.e($returnUrl).'">继续访问</a></div>';
        } elseif (!$pending) {
            $html .= '<div class="cm-pay-closed"><h2>'.e(OrderService::statusLabel((string)$order['status'])).'</h2><p>订单无法继续支付，请重新下单。</p><a class="cm-button" href="/shop">返回商城</a></div>';
        } else {
            $html .= '<div class="cm-pay-summary"><span>应付金额</span><strong>'.e(Money::format((int)$order['amount_cents'])).'</strong><small>'.e((string)$order['title']).'</small></div>';
            if ($qr !== '') $html .= '<div class="cm-qr-wrap">'.$qr.'<p>请使用微信扫描二维码支付</p></div>';
            if ($error !== '') $html .= '<p class="cm-alert">'.e($error).'</p>';
            if ($qr === '' && $payHref !== '') $html .= '<a class="cm-button cm-button-block" href="'.e($payHref).'">前往支付</a>';
            $html .= '<p class="cm-muted">支付完成后页面会自动更新，请勿关闭。</p><div class="cm-pay-status" data-commerce-status>等待支付结果…</div>';
        }
        $html .= '</div></section>';
        return $html;
    }

    private static function productCardHtml(array $item, ?array $viewer): string
    {
        $html = '<article class="cm-product-card"><a class="cm-product-cover '.e((string)$item['tone']).'" href="'.e((string)$item['href']).'"><span>'.e((string)($item['category_title'] ?? '资源')).'</span><strong>'.e((string)$item['title']).'</strong></a><div class="cm-product-body"><div class="cm-product-meta"><span>'.e((string)($item['category_title'] ?? '')).'</span><span>'.(int)$item['sales_count'].' 人购买</span></div><h3><a href="'.e((string)$item['href']).'">'.e((string)$item['title']).'</a></h3><footer><strong class="cm-price">'.e((string)$item['price_label']).'</strong><a class="cm-card-link" href="'.e((string)$item['href']).'">查看 →</a></footer></div></article>';
        return $html;
    }

    private static function shopFilterHtml(array $filters): string
    {
        $html = '<form class="cm-shop-filters" method="get" action="/shop"><label class="cm-search-field"><span class="cm-sr-only">搜索资源</span><input type="search" name="q" maxlength="80" value="'.e((string)$filters['q']).'" placeholder="搜索资源标题…"></label><label class="cm-select-field"><span class="cm-sr-only">分区</span><select name="cat"><option value="0">全部分区</option>';
        foreach ($filters['categories'] as $category) {
            $html .= '<option value="'.(int)$category['id'].'"'.((int)$filters['cat'] === (int)$category['id'] ? ' selected' : '').'>'.e((string)$category['title']).'</option>';
        }
        $sorts = ['new'=>'最新发布', 'sales'=>'销量优先', 'price_asc'=>'价格从低到高', 'price_desc'=>'价格从高到低'];
        $html .= '</select></label><label class="cm-select-field"><span class="cm-sr-only">排序</span><select name="sort">';
        foreach ($sorts as $value => $label) $html .= '<option value="'.e($value).'"'.((string)$filters['sort'] === $value ? ' selected' : '').'>'.e($label).'</option>';
        $html .= '</select></label><button class="cm-button">筛选</button>'.($filters['q'] !== '' || $filters['cat'] > 0 || $filters['sort'] !== 'new' ? '<a class="cm-reset" href="/shop">重置</a>' : '').'</form>';
        return $html;
    }

    private static function paginationHtml(int $page, int $pageCount, string $path, array $query): string
    {
        if ($pageCount <= 1) return '';
        $numbers = $pageCount <= 7 ? range(1, $pageCount) : array_values(array_unique(array_filter([1, 2, $page - 1, $page, $page + 1, $pageCount - 1, $pageCount], static fn(int $number): bool => $number >= 1 && $number <= $pageCount)));
        sort($numbers, SORT_NUMERIC);
        $link = static function (int $number) use ($path, $query): string {
            $params = $query;
            if ($number > 1) $params['page'] = $number;
            $qs = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
            return $path.($qs !== '' ? '?'.$qs : '');
        };
        $html = '<nav class="pagination cm-pagination" aria-label="商城分页">';
        if ($page > 1) $html .= '<a href="'.e($link($page - 1)).'" rel="prev">上一页</a>';
        foreach ($numbers as $number) {
            $html .= $number === $page ? '<span aria-current="page">'.$number.'</span>' : '<a href="'.e($link($number)).'">'.$number.'</a>';
        }
        if ($page < $pageCount) $html .= '<a href="'.e($link($page + 1)).'" rel="next">下一页</a>';
        return $html.'</nav>';
    }

    public static function memberTabLabels(): array
    {
        return ['orders'=>'我的订单', 'downloads'=>'已购下载', 'charge'=>'余额充值', 'vip'=>'会员中心', 'mypost'=>'我的发布'];
    }

    public static function memberContent(string $tab, array $user): string
    {
        if (!Settings::ready()) return '<p class="cm-empty">商城数据表尚未初始化，请管理员在后台执行数据库升级。</p>';
        return match ($tab) {
            'charge' => self::memberCharge($user),
            'orders' => self::memberOrders($user),
            'vip' => self::memberVip($user),
            'downloads' => self::memberDownloads($user),
            'mypost' => self::memberPosts($user),
            default => '',
        };
    }

    public static function memberAction(array $user): bool
    {
        $action = (string)($_POST['action'] ?? '');
        if (!in_array($action, ['recharge', 'order-cancel'], true)) return false;
        if (!Settings::ready()) \fail(503, '商城数据表尚未初始化');
        if ($action === 'order-cancel') {
            $order = OrderService::byNo((string)($_POST['order_no'] ?? ''));
            if (!is_array($order)) \fail(404, '订单不存在');
            try {
                OrderService::cancel($order, (int)$user['id']);
            } catch (RuntimeException $error) {
                if ($error instanceof \LiteBBS\Framework\ResponseHalt) throw $error;
                \fail(422, $error->getMessage());
            }
            \redirect('/me?tab=orders');
        }
        \limit_action('commerce-recharge', 10, 300, 'user:'.(int)$user['id'], '充值操作过于频繁，请稍后再试');
        try {
            $amount = Money::parse((string)($_POST['amount'] ?? ''), false);
            $order = OrderService::create($user, 'recharge', ['amount_cents'=>$amount], (string)($_POST['gateway'] ?? ''));
            if ((string)$order['status'] === 'paid') \redirect('/me?tab=charge');
            // 同上：表单 POST 后不能直接 303 到外部收银台
            \redirect('/pay/'.rawurlencode((string)$order['order_no']));
        } catch (RuntimeException $error) {
            if ($error instanceof \LiteBBS\Framework\ResponseHalt) throw $error;
            \fail(422, $error->getMessage());
        }
        return true;
    }

    private static function memberCharge(array $user): string
    {
        $balance = Wallet::balance((int)$user['id']);
        $gateways = \array_filter(self::gatewayOptions($user), static fn(array $gateway): bool => $gateway['code'] !== 'balance');
        $html = '<h2>余额充值</h2><div class="cm-wallet-card cm-wallet-charge"><div class="cm-wallet-balance"><span>当前余额</span><strong>'.e(Money::format($balance)).'</strong><small>可用于购买付费内容与 VIP 会员</small></div><div class="cm-wallet-actions"><a class="cm-button" href="#cdk">兑换码充值</a><a class="cm-wallet-link" href="#ledger">余额明细</a></div></div>';
        if (isset($_GET['redeemed'])) $html .= '<p class="cm-alert cm-alert-success cm-alert-inline"><span aria-hidden="true">✓</span>兑换成功，余额已到账</p>';
        $html .= '<div class="cm-charge-grid"><section class="cm-charge-card" aria-labelledby="cm-charge-title"><header class="cm-charge-head"><div><h3 id="cm-charge-title">在线充值</h3><p>选择面额或输入金额，支付成功后余额自动到账</p></div><span class="cm-charge-badge">自动入账</span></header>';
        if ($gateways) {
            $html .= '<form class="cm-charge-form" method="post"><input type="hidden" name="csrf" value="'.e(\csrf()).'"><input type="hidden" name="action" value="recharge"><div class="cm-charge-field"><span class="cm-charge-label">常用面额</span><div class="cm-quick-amounts" data-commerce-amounts>';
            foreach ([10, 30, 50, 100, 200, 500] as $amount) $html .= '<button type="button" data-amount="'.$amount.'">¥'.$amount.'</button>';
            $html .= '</div></div><label class="cm-charge-field"><span class="cm-charge-label">充值金额</span><span class="cm-amount-input"><span class="cm-amount-symbol" aria-hidden="true">¥</span><input name="amount" type="number" min="1" max="1000000" step="0.01" inputmode="decimal" required placeholder="输入充值金额"><span class="cm-amount-suffix">元</span></span><small>单笔 1 - 1,000,000 元</small></label><fieldset class="cm-gateways"><legend>支付方式</legend>';
            foreach ($gateways as $index => $gateway) $html .= '<label class="cm-gateway"><input type="radio" name="gateway" value="'.e((string)$gateway['code']).'" required'.($index === 0 ? ' checked' : '').'><span><strong>'.e((string)$gateway['label']).'</strong><small>'.e((string)$gateway['note']).'</small></span></label>';
            $html .= '</fieldset><button class="cm-button cm-charge-submit">立即充值</button></form>';
        } else {
            $html .= '<p class="cm-empty cm-charge-empty">管理员尚未配置在线支付方式，可先使用兑换码充值。</p>';
        }
        $html .= '</section><div class="cm-charge-side"><section class="cm-cdk-card" id="cdk" aria-labelledby="cm-cdk-title"><header class="cm-cdk-head"><span class="cm-cdk-icon" aria-hidden="true">CDK</span><div><h3 id="cm-cdk-title">兑换码充值</h3><p>输入兑换码，余额立即到账</p></div></header><form class="cm-cdk-form" method="post" action="/commerce/redeem"><input type="hidden" name="csrf" value="'.e(\csrf()).'"><label class="cm-cdk-field"><span class="cm-sr-only">CDK 兑换码</span><input name="code" maxlength="64" required placeholder="输入 CDK 兑换码" autocomplete="off" spellcheck="false"></label><button class="cm-button cm-cdk-submit">兑换到余额</button></form><p class="cm-cdk-hint">兑换码不区分大小写，每个账号限用一次。</p></section><aside class="cm-charge-tips"><h4>充值说明</h4><ul><li>支付成功后余额自动入账，可在下方明细中核对。</li><li>兑换码每个账号限用一次，输入后立即到账。</li><li>余额可用于购买付费文章、开通 VIP 会员。</li></ul></aside></div></div>';
        $ledger = Wallet::ledger((int)$user['id'], 20);
        $html .= '<section class="cm-ledger-card" id="ledger" aria-labelledby="cm-ledger-title"><header class="cm-ledger-head"><div><h3 id="cm-ledger-title">余额明细</h3><p>最近 20 条余额变动</p></div>'.($ledger ? '<span class="cm-ledger-count">'.count($ledger).' 条</span>' : '').'</header>';
        if ($ledger) {
            $labels = ['recharge'=>'在线充值', 'cdk'=>'兑换码充值', 'order'=>'购买消费'];
            $html .= '<div class="cm-ledger">';
            foreach ($ledger as $row) {
                $delta = (int)$row['delta_cents'];
                $in = $delta >= 0;
                $kind = (string)$row['kind'];
                $label = $labels[$kind] ?? '余额变动';
                $memo = trim((string)$row['memo']);
                if ($memo === $label) $memo = '';
                $html .= '<div class="cm-ledger-row"><span class="cm-ledger-icon '.($in ? 'is-in' : 'is-out').'" aria-hidden="true">'.($in ? '↑' : '↓').'</span><div class="cm-ledger-info"><strong>'.e($label).'</strong><span>'.($memo !== '' ? e($memo).' · ' : '').e(substr((string)$row['created_at'], 0, 16)).'</span></div><div class="cm-ledger-amount"><strong class="'.($in ? 'is-in' : 'is-out').'">'.($in ? '+' : '').e(Money::format($delta)).'</strong><span>余额 '.e(Money::format((int)$row['balance_after'])).'</span></div></div>';
            }
            $html .= '</div>';
        } else {
            $html .= '<p class="cm-ledger-empty">暂无余额变动，充值或兑换后将显示在这里。</p>';
        }
        return $html.'</section>';
    }

    private static function memberOrders(array $user): string
    {
        $rows = \h('SELECT o.*,cp.download_path FROM commerce_orders o LEFT JOIN commerce_products cp ON cp.topic_id=o.topic_id WHERE o.user_id=? ORDER BY o.id DESC LIMIT 50', [(int)$user['id']])->fetchAll();
        $html = '<h2>我的订单</h2><div class="cm-order-list">';
        foreach ($rows as $order) {
            $status = (string)$order['status'];
            $html .= '<article class="cm-order"><header><div><strong>'.e((string)$order['title']).'</strong><small>订单号 '.e((string)$order['order_no']).' · '.e(substr((string)$order['created_at'], 0, 16)).'</small></div><span class="cm-status cm-status-'.e($status).'">'.e(OrderService::statusLabel($status)).'</span></header><div class="cm-order-meta"><span>'.e(Money::format((int)$order['amount_cents'])).'</span><span>'.e(Settings::gatewayLabel((string)$order['gateway'])).'</span></div><footer>';
            if ((string)$order['kind'] === 'topic' && (int)$order['topic_id'] > 0) $html .= '<a class="cm-card-link" href="/t/'.(int)$order['topic_id'].'">查看内容</a>';
            if ($status === 'pending') {
                $html .= '<a class="cm-card-link" href="/pay/'.rawurlencode((string)$order['order_no']).'">去支付</a><form method="post"><input type="hidden" name="csrf" value="'.e(\csrf()).'"><input type="hidden" name="action" value="order-cancel"><input type="hidden" name="order_no" value="'.e((string)$order['order_no']).'"><button class="cm-link-button">取消订单</button></form>';
            }
            if ($status === 'paid' && (string)$order['kind'] === 'topic' && (int)$order['topic_id'] > 0) {
                $url = \commerce_download_url((int)$order['topic_id'], $user);
                if ($url !== '') {
                    $remote = ProductService::downloadUrl($order) !== '';
                    $html .= '<a class="cm-card-link" href="'.e($url).'"'.($remote ? ' target="_blank" rel="noopener noreferrer nofollow"' : '').'>'.($remote ? '打开网盘链接' : '下载附件').'</a>';
                }
            }
            $html .= '</footer></article>';
        }
        $html .= $rows ? '' : '<p class="empty-state">还没有订单</p>';
        return $html.'</div>';
    }

    private static function memberVip(array $user): string
    {
        $membership = ProductService::membership((int)$user['id']);
        $active = is_array($membership) && strtotime((string)$membership['expires_at'].' UTC') > time();
        $html = '<h2>会员中心</h2>';
        if ($active) $html .= '<div class="cm-wallet-card cm-vip-card"><span>'.e((string)$membership['name']).'</span><strong>有效期至 '.e(substr((string)$membership['expires_at'], 0, 10)).'</strong><a href="/vip">续费</a></div>';
        else $html .= '<div class="cm-wallet-card"><span>尚未开通 VIP</span><strong>会员价与专属资源</strong><a href="/vip">立即开通</a></div>';
        $plans = \h('SELECT id,name,duration_days,price_cents,description FROM commerce_vip_plans WHERE status="active" ORDER BY position,id LIMIT 20')->fetchAll();
        $html .= '<div class="cm-plan-grid cm-plan-grid-compact">';
        foreach ($plans as $plan) $html .= '<article class="cm-plan"><h3>'.e((string)$plan['name']).'</h3><p class="cm-plan-price">'.e(Money::format((int)$plan['price_cents'])).'</p><p>'.(int)$plan['duration_days'].' 天</p><a class="cm-button cm-button-block" href="/vip/'.(int)$plan['id'].'">'.($active ? '续费' : '开通').'</a></article>';
        return $html.'</div>';
    }

    private static function memberDownloads(array $user): string
    {
        $rows = \h('SELECT p.topic_id,p.created_at,p.price_cents,t.title,t.slug,t.category_id,c.slug category_slug,u.username author,cp.download_name,cp.download_size,cp.download_path,cp.status product_status FROM commerce_purchases p JOIN topics t ON t.id=p.topic_id JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id LEFT JOIN commerce_products cp ON cp.topic_id=p.topic_id WHERE p.user_id=? ORDER BY p.created_at DESC LIMIT 50', [(int)$user['id']])->fetchAll();
        $html = '<h2>已购下载</h2><div class="member-list cm-download-list">';
        foreach ($rows as $row) {
            $url = is_array($row) ? \commerce_download_url((int)$row['topic_id'], $user) : '';
            $remote = ProductService::downloadUrl($row) !== '';
            $name = (string)($row['download_name'] ?? '');
            $html .= '<div class="member-row"><div><a href="'.e(\topic_url($row)).'">'.e((string)$row['title']).'</a><small>'.e(substr((string)$row['created_at'], 0, 16)).' · '.e(Money::format((int)$row['price_cents'])).'</small></div><span>'.($name !== '' ? e($name) : '无下载').'</span>'.($url !== '' ? '<a class="cm-button cm-button-small" href="'.e($url).'"'.($remote ? ' target="_blank" rel="noopener noreferrer nofollow"' : '').'>'.($remote ? '网盘' : '下载').'</a>' : '<span class="cm-muted">暂不可下载</span>').'</div>';
        }
        $html .= $rows ? '' : '<p class="empty-state">还没有购买记录</p>';
        return $html.'</div>';
    }

    private static function memberPosts(array $user): string
    {
        $rows = \h('SELECT t.id,t.title,t.reply_count,t.last_post_at,cp.price_cents,cp.vip_price_cents,cp.vip_free,cp.sales_count,cp.status product_status,(SELECT MIN(p2.id) FROM posts p2 WHERE p2.topic_id=t.id AND p2.status="normal") post_id FROM topics t LEFT JOIN commerce_products cp ON cp.topic_id=t.id WHERE t.user_id=? AND t.status="normal" ORDER BY t.id DESC LIMIT 50', [(int)$user['id']])->fetchAll();
        $html = '<h2>我的发布</h2><div class="member-list cm-mypost-list">';
        foreach ($rows as $row) {
            $postId = (int)$row['post_id'];
            $html .= '<div class="member-row"><div><a href="/t/'.(int)$row['id'].'">'.e((string)$row['title']).'</a><small>'.(int)$row['reply_count'].' 条回复 · '.e(substr((string)$row['last_post_at'], 0, 16)).'</small></div>';
            if (is_string($row['product_status']) && $row['product_status'] === 'active') $html .= '<span class="cm-badge">售价 '.e(Money::format((int)$row['price_cents'])).' · '.((int)$row['vip_free'] === 1 ? 'VIP 免费' : '已售 '.(int)$row['sales_count']).'</span>';
            else $html .= '<span class="cm-muted">未设置付费</span>';
            if ($postId > 0) $html .= '<a class="cm-card-link" href="'.\e(\post_edit_url($postId)).'">编辑</a>';
            $html .= '</div>';
        }
        $html .= $rows ? '' : '<p class="empty-state">还没有发布内容</p>';
        return $html.'</div>';
    }
}
