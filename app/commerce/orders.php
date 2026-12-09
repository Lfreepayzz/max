<?php
declare(strict_types=1);

namespace LiteBBS\Commerce;

use PDOException;
use RuntimeException;
use Throwable;

final class OrderService
{
    public const KINDS = ['topic', 'vip', 'recharge'];

    public static function create(array $user, string $kind, array $item, string $gateway, ?string $couponCode = null): array
    {
        if (!Settings::ready()) throw new RuntimeException('商城数据表尚未初始化，请先执行数据库升级');
        if (!in_array($kind, self::KINDS, true)) throw new RuntimeException('订单类型无效');
        $userId = (int)($user['id'] ?? 0);
        if ($userId < 1) throw new RuntimeException('请先登录');
        $gateways = Settings::gateways(true);
        if (!isset($gateways[$gateway])) throw new RuntimeException('支付方式不可用');
        $topicId = 0;
        $planId = 0;
        $originalCents = 0;
        $title = '订单';
        $topic = null;
        if ($kind === 'topic') {
            $topic = $item['topic'] ?? null;
            $product = $item['product'] ?? null;
            if (!is_array($topic) || !is_array($product)) throw new RuntimeException('商品不存在');
            $topicId = (int)$topic['id'];
            if (ProductService::entitled($topic, $user, $product)) throw new RuntimeException('你已拥有该内容');
            $originalCents = ProductService::priceFor($product, $user)['cents'];
            $title = (string)$topic['title'];
        } elseif ($kind === 'vip') {
            $plan = $item['plan'] ?? null;
            if (!is_array($plan) || (string)($plan['status'] ?? '') !== 'active') throw new RuntimeException('会员方案不存在或已下线');
            $planId = (int)$plan['id'];
            $originalCents = (int)$plan['price_cents'];
            $title = 'VIP 会员 · '.(string)$plan['name'];
        } else {
            if ($gateway === 'balance') throw new RuntimeException('余额充值不支持余额支付');
            $originalCents = (int)($item['amount_cents'] ?? 0);
            if ($originalCents < 100) throw new RuntimeException('单次充值金额不得低于 ¥1.00');
            $title = '余额充值';
        }
        if ($originalCents <= 0 && $kind !== 'recharge') throw new RuntimeException('该商品当前无需支付');
        $coupon = null;
        $discount = 0;
        if ($couponCode !== null && trim($couponCode) !== '') {
            if ($kind === 'recharge') throw new RuntimeException('充值订单不能使用优惠券');
            $resolved = Coupons::resolve($couponCode, $kind, $originalCents, $userId);
            $coupon = $resolved['coupon'];
            $discount = $resolved['discount'];
        }
        $amountCents = max(0, $originalCents - $discount);
        if ($gateway === 'balance' && $amountCents > 0 && Wallet::balance($userId) < $amountCents) {
            throw new RuntimeException('余额不足，请选择其他支付方式或先充值');
        }
        if ($amountCents === 0) $gateway = 'free';
        $couponId = $coupon ? (int)$coupon['id'] : 0;
        $pending = \h('SELECT * FROM commerce_orders WHERE user_id=? AND status="pending" AND kind=? AND gateway=? AND amount_cents=? AND COALESCE(topic_id,0)=? AND COALESCE(plan_id,0)=? AND COALESCE(coupon_id,0)=? AND expires_at>UTC_TIMESTAMP(6) ORDER BY id DESC LIMIT 1', [$userId, $kind, $gateway, $amountCents, $topicId, $planId, $couponId])->fetch();
        if (is_array($pending)) return $pending;

        $expiresAt = gmdate('Y-m-d H:i:s', time() + Settings::orderTtlMinutes() * 60);
        $lastError = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $orderNo = self::orderNumber();
            try {
                \h('INSERT INTO commerce_orders(order_no,user_id,kind,topic_id,plan_id,coupon_id,title,original_amount_cents,amount_cents,discount_cents,currency,gateway,status,trade_no,expires_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,"pending","",?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))', [
                    $orderNo,
                    $userId,
                    $kind,
                    $topicId > 0 ? $topicId : null,
                    $planId > 0 ? $planId : null,
                    $couponId > 0 ? $couponId : null,
                    \text_slice($title, 0, 160),
                    $originalCents,
                    $amountCents,
                    $discount,
                    Settings::currency(),
                    $gateway,
                    $expiresAt,
                ]);
                $order = \h('SELECT * FROM commerce_orders WHERE order_no=?', [$orderNo])->fetch();
                if (!is_array($order)) throw new RuntimeException('订单创建失败');
                if ($gateway === 'balance' || $gateway === 'free') {
                    return self::settle((int)$order['id'], $gateway, $gateway === 'free' ? 'free:'.$orderNo : 'balance:'.$orderNo, $amountCents);
                }
                \invalidate('commerce');
                return $order;
            } catch (PDOException $error) {
                $lastError = $error;
                if (!str_contains(strtolower($error->getMessage()), 'duplicate')) throw $error;
            }
        }
        throw new RuntimeException('订单号生成失败，请重试', 0, $lastError);
    }

    public static function settle(int $orderId, string $gateway, string $tradeNo, int $paidCents): array
    {
        $order = \LiteBBS\Application\transaction_manager()->run(static function () use ($orderId, $gateway, $tradeNo, $paidCents): array {
            $order = \h('SELECT * FROM commerce_orders WHERE id=? FOR UPDATE', [$orderId])->fetch();
            if (!is_array($order)) throw new RuntimeException('订单不存在');
            if ((string)$order['status'] === 'paid') return $order;
            if (!in_array((string)$order['status'], ['pending', 'closed'], true)) throw new RuntimeException('订单状态不允许支付');
            $amount = (int)$order['amount_cents'];
            if ($paidCents !== $amount) throw new RuntimeException('支付金额与订单金额不一致');
            if ($gateway === 'balance' && $amount > 0) {
                Wallet::mutate((int)$order['user_id'], -$amount, 'order', 'order', (int)$order['id'], 'order-debit:'.$order['order_no'], '订单支付 '.$order['order_no']);
            }
            \h('UPDATE commerce_orders SET gateway=?,status="paid",trade_no=?,paid_at=UTC_TIMESTAMP(6),updated_at=UTC_TIMESTAMP(6) WHERE id=?', [\text_slice($gateway, 0, 24), \text_slice($tradeNo, 0, 120), (int)$order['id']]);
            self::grant($order + ['gateway'=>$gateway]);
            \audit('commerce.order.paid', 'order', (int)$order['id'], ['order_no'=>$order['order_no'], 'amount_cents'=>$amount, 'gateway'=>$gateway, 'trade_no'=>$tradeNo]);
            $paid = \h('SELECT * FROM commerce_orders WHERE id=?', [(int)$order['id']])->fetch();
            if (!is_array($paid)) throw new RuntimeException('订单读取失败');
            return $paid;
        });
        ProductService::forgetUser((int)$order['user_id']);
        \invalidate_many(['commerce', 'home-feed']);
        if ((int)($order['topic_id'] ?? 0) > 0) {
            ProductService::forget((int)$order['topic_id']);
            \invalidate('topic:'.(int)$order['topic_id']);
        }
        return $order;
    }

    private static function grant(array $order): void
    {
        $kind = (string)$order['kind'];
        $userId = (int)$order['user_id'];
        $amount = (int)$order['amount_cents'];
        $couponId = (int)($order['coupon_id'] ?? 0);
        if ($kind === 'topic') {
            $topicId = (int)$order['topic_id'];
            $inserted = \h('INSERT IGNORE INTO commerce_purchases(user_id,topic_id,order_id,price_cents,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6))', [$userId, $topicId, (int)$order['id'], $amount])->rowCount() > 0;
            if ($inserted) {
                \h('UPDATE commerce_products SET sales_count=sales_count+1,updated_at=UTC_TIMESTAMP(6) WHERE topic_id=?', [$topicId]);
            }
        } elseif ($kind === 'vip') {
            $plan = \h('SELECT * FROM commerce_vip_plans WHERE id=?', [(int)$order['plan_id']])->fetch();
            if (!is_array($plan)) throw new RuntimeException('会员方案已被删除，请联系管理员');
            $current = \h('SELECT expires_at FROM commerce_vip_memberships WHERE user_id=? FOR UPDATE', [$userId])->fetchColumn();
            $base = is_string($current) && $current !== '' ? max(time(), strtotime($current.' UTC') ?: 0) : time();
            $expires = gmdate('Y-m-d H:i:s', $base + max(1, (int)$plan['duration_days']) * 86400);
            \h('INSERT INTO commerce_vip_memberships(user_id,plan_id,started_at,expires_at,updated_at) VALUES(?,?,UTC_TIMESTAMP(6),?,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE plan_id=VALUES(plan_id),expires_at=VALUES(expires_at),updated_at=UTC_TIMESTAMP(6)', [$userId, (int)$plan['id'], $expires]);
            ProductService::forgetUser($userId);
        } elseif ($kind === 'recharge') {
            Wallet::mutate($userId, $amount, 'recharge', 'order', (int)$order['id'], 'order-credit:'.$order['order_no'], '余额充值 '.$order['order_no']);
        }
        if ($couponId > 0) {
            Coupons::consume($couponId, $userId, (int)$order['id'], (int)$order['discount_cents']);
        }
    }

    /** @return array{url:string,qr:string,payload:string} */
    public static function launch(array $order): array
    {
        if ((string)$order['status'] !== 'pending') throw new RuntimeException('订单不可支付');
        if (strtotime((string)$order['expires_at'].' UTC') < time()) {
            self::closeExpired((int)$order['id']);
            throw new RuntimeException('订单已过期，请重新下单');
        }
        $gateway = (string)$order['gateway'];
        if ($gateway === 'wechat' && (string)($order['pay_payload'] ?? '') !== '') {
            $qr = (string)($order['pay_qr'] ?? '');
            if ($qr === '') {
                $qr = QrSvg::svg((string)$order['pay_payload']);
                \h('UPDATE commerce_orders SET pay_qr=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?', [$qr, (int)$order['id']]);
            }
            return ['url'=>'/pay/'.rawurlencode((string)$order['order_no']), 'qr'=>$qr, 'payload'=>(string)$order['pay_payload']];
        }
        $result = Gateways::launch($order, []);
        if ($gateway === 'wechat') {
            \h('UPDATE commerce_orders SET pay_payload=?,pay_qr=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?', [$result['payload'], $result['qr'], (int)$order['id']]);
            $result['url'] = '/pay/'.rawurlencode((string)$order['order_no']);
        }
        return $result;
    }

    public static function byNo(string $orderNo): ?array
    {
        if (!preg_match('/^[A-Za-z0-9]{8,40}$/D', $orderNo)) return null;
        $row = \h('SELECT * FROM commerce_orders WHERE order_no=?', [$orderNo])->fetch();
        return is_array($row) ? $row : null;
    }

    public static function byId(int $orderId): ?array
    {
        $row = \h('SELECT * FROM commerce_orders WHERE id=?', [$orderId])->fetch();
        return is_array($row) ? $row : null;
    }

    public static function closeExpired(int $orderId): void
    {
        \h('UPDATE commerce_orders SET status="closed",updated_at=UTC_TIMESTAMP(6) WHERE id=? AND status="pending" AND expires_at<UTC_TIMESTAMP(6)', [$orderId]);
        \invalidate('commerce');
    }

    public static function cancel(array $order, int $userId): void
    {
        if ((int)$order['user_id'] !== $userId) throw new RuntimeException('无权操作该订单');
        if ((string)$order['status'] !== 'pending') throw new RuntimeException('只有待支付订单可以取消');
        \h('UPDATE commerce_orders SET status="closed",updated_at=UTC_TIMESTAMP(6) WHERE id=? AND user_id=? AND status="pending"', [(int)$order['id'], $userId]);
        \audit('commerce.order.closed', 'order', (int)$order['id'], ['order_no'=>$order['order_no']]);
        \invalidate('commerce');
    }

    public static function redirectPath(array $order): string
    {
        return match ((string)$order['kind']) {
            'topic' => '/t/'.(int)$order['topic_id'],
            'vip' => '/me?tab=vip',
            'recharge' => '/me?tab=charge',
            default => '/me?tab=orders',
        };
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'pending' => '待支付',
            'paid' => '已支付',
            'closed' => '已关闭',
            'refunded' => '已退款',
            'failed' => '支付失败',
            default => $status,
        };
    }

    private static function orderNumber(): string
    {
        return 'C'.gmdate('ymdHis').strtoupper(bin2hex(random_bytes(5)));
    }
}
