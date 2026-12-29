<?php

declare(strict_types=1);

namespace app\service;

use support\Db;
use support\Log;
use support\Redis;

/**
 * 摸獎券打碼範圍（wager scope）讀取薄封裝 —— gk_api 版
 *
 * 跨倉庫契約（三份實作必須同語義，改動需同步）：
 * - 表：lottery_ticket_wager_scope
 *   （activity_id / scope_type / ref_id / game_ids，見摸獎券方案 §4-A1）
 * - Redis Key：gk_work:lottery_ticket:scope:{activityId}，TTL 300s
 * - 判定語義：與 gk_work/app/service/RedPacketWagerService.php:486-531 對齊
 *   （紅包牆參考實作，只讀不改）
 * - gk_admin 版：addons/webman/service/LotteryTicketWagerScopeService.php（getScope 語義一致）
 *
 * scope_type 取值：
 * - department      → ref_id = admin_users.id（門店）
 * - machine_category→ ref_id = machine_category.id
 * - game_platform   → ref_id = game_platform.id
 *
 * 無任何 scope 記錄 = 「全部參與 / 全部打碼來源均計算」（存量活動的兜底口徑）。
 */
class LotteryTicketWagerScopeService
{
    /** Redis 快取鍵前綴（與 gk_admin / gk_work 同鍵） */
    private const KEY_SCOPE = 'gk_work:lottery_ticket:scope:';

    /** 快取 TTL（秒） */
    private const TTL_SCOPE = 300;

    /**
     * 讀取活動的打碼範圍（Redis 快取 300s，含空值負快取）
     *
     * @param int $activityId 摸獎券活動ID（lottery_ticket_activity.id）
     * @return array ['department'=>int[], 'machine_category'=>int[], 'game_platform'=>int[]]；無記錄返回 []
     */
    public static function getScope(int $activityId): array
    {
        if ($activityId <= 0) {
            return [];
        }

        $redis = Redis::connection()->client();
        $key   = self::KEY_SCOPE . $activityId;

        try {
            $cached = $redis->get($key);
            if ($cached !== false && $cached !== null) {
                return json_decode((string)$cached, true) ?? [];
            }

            $rows = Db::table('lottery_ticket_wager_scope')
                ->where('activity_id', $activityId)
                ->get(['scope_type', 'ref_id']);

            $grouped = ['department' => [], 'machine_category' => [], 'game_platform' => []];
            $hasRow  = false;
            foreach ($rows as $row) {
                $type = (string)$row->scope_type;
                if (!array_key_exists($type, $grouped)) {
                    continue;
                }
                $grouped[$type][] = (int)$row->ref_id;
                $hasRow = true;
            }
            // 無任何記錄 → []（= 全部參與的兜底口徑）；有記錄 → 三鍵完整形態
            $result = $hasRow ? $grouped : [];

            $redis->setex($key, self::TTL_SCOPE, json_encode($result));
            return $result;
        } catch (\Throwable $e) {
            // 讀快取/讀表失敗時退化為「無 scope」= 現狀行為。
            // 紅包牆不動原則：新代碼任何失敗都不得影響既有發放鏈路。
            Log::warning('[LotteryTicketWagerScope] 讀取打碼範圍失敗，按無 scope 處理', [
                'activity_id' => $activityId,
                'error'       => $e->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * 门店是否可见该活动（用于玩家端展示与打码进度查询）
     *
     * 口径与发券链路一致：
     * - scope 未配置（无记录）→ 全部门店可见，存量活动零变化
     * - 配置了 department 范围 → 玩家 store_admin_id 必须命中
     * - **只看「参与门店」维度**；打码来源（machine_category / game_platform）
     *   只决定哪些打码计入门槛，不影响活动是否展示给玩家
     *
     * 失败安全：读取异常按「可见」处理，宁可多显示也不要让玩家看不到本该参与的活动。
     *
     * @param int $activityId
     * @param int|null $storeAdminId 玩家的 player.store_admin_id（门店 = admin_users.id, type=4）
     * @return bool
     */
    public static function isStoreVisible(int $activityId, ?int $storeAdminId): bool
    {
        try {
            $scope = self::getScope($activityId);
        } catch (\Throwable $e) {
            Log::warning('[摸奖券] 读取打码范围失败，本次活动按可见处理', [
                'activity_id'     => $activityId,
                'store_admin_id'  => $storeAdminId,
                'error'           => $e->getMessage(),
            ]);
            return true;
        }

        $storeScope = is_array($scope) ? ($scope['department'] ?? []) : [];
        if (empty($storeScope)) {
            return true;
        }

        return in_array((int) $storeAdminId, array_map('intval', $storeScope), true);
    }
}
