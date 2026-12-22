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
 * - gk_admin 版：addons/webman/service/LotteryTicketWagerScopeService.php（簽名一致）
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
     * 判斷本次打碼是否在活動範圍內（語義對齊 gk_work RedPacketWagerService::isInScope，:486-531）
     *
     * 規則：
     * - 無 scope 記錄 → 全部計入
     * - department scope → 玩家的 store_admin_id 必須在 ref_ids
     * - 無來源 scope（machine_category / game_platform 皆無）→ 所有打碼類型計入
     * - 有 machine_category scope → 機台打碼必須符合類別；無此 scope 則機台打碼不計入
     * - 有 game_platform scope → 遊戲打碼按平台過濾；
     *   gk_work 版由 processActivity() 透過 platform_amounts 完成平台過濾，
     *   此處以 $platformId 直接判定，口徑等價
     *
     * ⚠️ 非打碼來源的發券（VIP 升級 / 紅包牆中獎）只受「參與門店」約束，
     *    不受「打碼來源」約束（方案 §9-Q11）——調用方自行判 department，勿用本方法。
     *
     * @param array    $scope         getScope() 的返回值
     * @param string   $statType      'machine'=機台打碼 | 'game'=線上遊戲打碼
     * @param int      $machineCateId 機台類別ID（machine_category.id），未知傳 0
     * @param int      $platformId    遊戲平台ID（game_platform.id），未知傳 0
     * @param int      $storeAdminId  玩家所屬門店（player.store_admin_id）
     */
    public static function isInScope(
        array  $scope,
        string $statType,
        int    $machineCateId,
        int    $platformId,
        int    $storeAdminId
    ): bool {
        // 無 scope 配置 → 全部計入
        if (empty($scope)) {
            return true;
        }

        // department scope：過濾玩家所屬門店
        if (!empty($scope['department'])) {
            if (!in_array($storeAdminId, $scope['department'], true)) {
                return false;
            }
        }

        // 未設定任何來源 scope → 所有打碼類型計入（UI 說明：不選 = 全部來源）
        $hasMachineScope = !empty($scope['machine_category']);
        $hasGameScope    = !empty($scope['game_platform']);
        if (!$hasMachineScope && !$hasGameScope) {
            return true;
        }

        if ($statType === 'machine') {
            if (!$hasMachineScope) {
                return false; // 只設定了遊戲 scope，機台打碼不計入
            }
            if ($machineCateId === 0 || !in_array($machineCateId, $scope['machine_category'], true)) {
                return false;
            }
            return true;
        }

        if ($statType === 'game') {
            if (!$hasGameScope) {
                return false; // 只設定了機台 scope，遊戲打碼不計入
            }
            // 平台過濾（等價於 gk_work 的 platform_amounts 過濾，RedPacketWagerService:221-227）
            if ($platformId === 0 || !in_array($platformId, $scope['game_platform'], true)) {
                return false;
            }
            return true;
        }

        return false;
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
