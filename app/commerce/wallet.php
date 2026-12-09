<?php
declare(strict_types=1);

namespace LiteBBS\Commerce;

use RuntimeException;

final class Wallet
{
    private static array $memo = [];

    public static function balance(int $userId): int
    {
        if (array_key_exists($userId, self::$memo)) return self::$memo[$userId];
        $balance = (int)\h('SELECT balance_cents FROM commerce_wallets WHERE user_id=?', [$userId])->fetchColumn();
        return self::$memo[$userId] = $balance;
    }

    public static function forget(int $userId): void
    {
        unset(self::$memo[$userId]);
    }

    /**
     * Applies a signed wallet mutation inside the caller's transaction.
     * The event key makes payment callbacks and admin retries idempotent.
     */
    public static function mutate(int $userId, int $delta, string $kind, string $refType, int $refId, string $eventKey, string $memo = ''): int
    {
        $database = \db();
        if (!$database->inTransaction()) throw new RuntimeException('钱包变更必须位于事务中');
        if ($delta === 0) return self::currentForUpdate($userId);
        \h('INSERT IGNORE INTO commerce_wallets(user_id,balance_cents,total_recharge_cents,total_spent_cents,updated_at) VALUES(?,0,0,0,UTC_TIMESTAMP(6))', [$userId]);
        $seen = \h('SELECT balance_after FROM commerce_wallet_ledger WHERE event_key=?', [$eventKey])->fetchColumn();
        if ($seen !== false) return (int)$seen;
        $balance = self::currentForUpdate($userId);
        if ($delta < 0 && $balance + $delta < 0) throw new RuntimeException('余额不足，请先充值');
        $next = $balance + $delta;
        $recharge = $delta > 0 && $kind === 'recharge' ? $delta : 0;
        $spent = $delta < 0 ? -$delta : 0;
        \h('UPDATE commerce_wallets SET balance_cents=?,total_recharge_cents=total_recharge_cents+?,total_spent_cents=total_spent_cents+?,updated_at=UTC_TIMESTAMP(6) WHERE user_id=?', [$next, $recharge, $spent, $userId]);
        \h('INSERT INTO commerce_wallet_ledger(user_id,delta_cents,balance_after,kind,ref_type,ref_id,event_key,memo,created_at) VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6))', [$userId, $delta, $next, text_slice($kind, 0, 24), text_slice($refType, 0, 24), $refId, text_slice($eventKey, 0, 120), text_slice($memo, 0, 255)]);
        self::forget($userId);
        return $next;
    }

    private static function currentForUpdate(int $userId): int
    {
        return (int)\h('SELECT balance_cents FROM commerce_wallets WHERE user_id=? FOR UPDATE', [$userId])->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    public static function ledger(int $userId, int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        return \h('SELECT delta_cents,balance_after,kind,event_key,memo,created_at FROM commerce_wallet_ledger WHERE user_id=? ORDER BY id DESC LIMIT '.$limit, [$userId])->fetchAll();
    }
}
