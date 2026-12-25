<?php

declare(strict_types=1);

namespace app\service;

use app\model\LotteryTicket;
use app\model\LotteryTicketActivity;
use support\Log;

/**
 * 摸奖券「当期活动」选取与可用券统计 —— 唯一口径来源
 *
 * 使用方（口径必须一致，改动需同步核对）：
 * - v1/web LotteryTicketController::getSmartActivity（薄封装）
 * - v1 PlayerController::playerInfo 的 valid_lottery_ticket_count（活动可用摸奖券数量）
 * - web PlayerController::tickets 的劵匣 count（當期活動中持有的未使用摸獎券數量）
 *
 * 选取口径（按优先级取第一个可见活动）：
 *   1 开奖中 > 2 待开奖 > 3 进行中 > 4 即将开始（7天内）
 *   5 已结束——仅 $skipEnded=false 时降级兜底，避免空白
 *
 * 可见性口径（打码范围 / 参与门店，与发券链路一致）：
 *   - 范围外的活动视为不存在：跳过继续看下一个候选 / 更低优先级，
 *     不得遮挡低优先级活动，更不得把「已结束活动」的降级兜底顶掉
 *   - 已结束活动同样过滤（2026-12-25 口径更新）：上期/降级兜底只展示归属该玩家店家的活动
 *   - 无 scope 配置 = 全部门店可见（存量活动零变化）
 *   - $player 传 null 时不过滤（无玩家上下文的调用）
 *
 * 可用券口径（与劵匣 web/PlayerController::tickets 一致）：
 *   当期活动里玩家持有的未使用（STATUS_UNUSED）券；
 *   已结束活动的残券不算「可用」；无当期活动返回 0。
 */
class LotteryTicketActivityService
{
    /**
     * 智能选取当期活动（按优先级）
     *
     * @param int $departmentId 渠道ID
     * @param bool $skipEnded 是否跳过已结束活动（true=只要存活中的活动）
     * @param mixed $player 玩家（用于参与门店可见性过滤）；传 null 时不过滤
     * @return LotteryTicketActivity|null
     */
    public static function getCurrentActivity(int $departmentId, bool $skipEnded = false, $player = null): ?LotteryTicketActivity
    {
        try {
            // 优先级1: 开奖中的活动
            $activity = self::pickVisible(LotteryTicketActivity::query()
                ->where('department_id', $departmentId)
                ->where('status', LotteryTicketActivity::STATUS_DRAWING)
                ->orderBy('id', 'desc'), $player);

            // 优先级2: 待开奖的活动（活动已结束，等待开奖）
            if (!$activity) {
                $activity = self::pickVisible(LotteryTicketActivity::query()
                    ->where('department_id', $departmentId)
                    ->where('status', LotteryTicketActivity::STATUS_PENDING_DRAW)
                    ->orderBy('id', 'desc'), $player);
            }

            // 优先级3: 进行中的活动（打码中）
            if (!$activity) {
                $activity = self::pickVisible(LotteryTicketActivity::query()
                    ->where('department_id', $departmentId)
                    ->where('status', LotteryTicketActivity::STATUS_ONGOING)
                    ->orderBy('id', 'desc'), $player);
            }

            // 优先级4: 即将开始的活动（7天内）
            if (!$activity) {
                $activity = self::pickVisible(LotteryTicketActivity::query()
                    ->where('department_id', $departmentId)
                    ->where('status', LotteryTicketActivity::STATUS_NOT_STARTED)
                    ->where('start_time', '<=', date('Y-m-d H:i:s', strtotime('+7 days')))
                    ->orderBy('id', 'desc'), $player);
            }

            // 优先级5: 已结束的活动（降级展示，避免空白）
            // ⭐ 同样按参与门店过滤：只展示归属该玩家店家的上期活动，不串出其他门店的活动
            if (!$activity && !$skipEnded) {
                $activity = self::pickVisible(LotteryTicketActivity::query()
                    ->where('department_id', $departmentId)
                    ->where('status', LotteryTicketActivity::STATUS_ENDED)
                    ->orderBy('id', 'desc'), $player);
            }

            return $activity;
        } catch (\Exception $e) {
            // ✅ 异常处理：记录日志，返回null，不影响主流程
            Log::error('[摸奖券] 当期活动查询失败', [
                'department_id' => $departmentId,
                'error'         => $e->getMessage(),
                'file'          => $e->getFile(),
                'line'          => $e->getLine(),
            ]);

            return null;
        }
    }

    /**
     * 活动可用摸奖券数量：当期活动里玩家持有的未使用券
     *
     * 口径与劵匣（web/PlayerController::tickets）一致：
     * 只算当期活动的未使用券，已结束活动的残券不算「可用」；无当期活动返回 0。
     *
     * @param int $playerId 玩家ID
     * @param LotteryTicketActivity|null $activity 当期活动（getCurrentActivity 的返回）
     * @return int
     */
    public static function countAvailableTickets(int $playerId, ?LotteryTicketActivity $activity): int
    {
        if (!$activity) {
            return 0;
        }

        return LotteryTicket::query()
            ->where('player_id', $playerId)
            ->where('activity_id', $activity->id)
            ->where('status', LotteryTicket::STATUS_UNUSED)
            ->count();
    }

    /**
     * 上一期已结束活动：比指定活动 ID 小的、最新的「玩家门店可见」已结束活动
     *
     * ⭐ 门店范围过滤：只展示归属该玩家店家的活动，范围外的已结束活动跳过、
     * 继续往前找下一个（不能把「最新一条已结束」直接塞给玩家——那可能是别的门店的活动）。
     * 无 scope 配置的活动（全渠道）对所有门店可见（存量零变化）。
     *
     * @param int $departmentId 渠道ID
     * @param mixed $player 玩家（参与门店过滤用）
     * @param int|null $beforeActivityId 只找 ID 小于该活动的（传 null 表示不限）
     * @return LotteryTicketActivity|null
     */
    public static function getPreviousEndedActivity(int $departmentId, $player, ?int $beforeActivityId = null): ?LotteryTicketActivity
    {
        try {
            $query = LotteryTicketActivity::query()
                ->where('department_id', $departmentId)
                ->where('status', LotteryTicketActivity::STATUS_ENDED)
                ->orderBy('id', 'desc');

            if ($beforeActivityId !== null) {
                $query->where('id', '<', $beforeActivityId);
            }

            return self::pickVisible($query, $player);
        } catch (\Exception $e) {
            Log::error('[摸奖券] 上期活动查询失败', [
                'department_id'      => $departmentId,
                'before_activity_id' => $beforeActivityId,
                'error'              => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * 玩家所在门店是否落在活动的「参与门店」打码范围内
     *
     * 口径（与发券链路一致，见 LotteryTicketWagerScopeService::isStoreVisible）：
     * - scope 未配置（无记录）→ 视为全部门店可见，保持存量活动零变化
     * - 配置了 department 范围 → 玩家 store_admin_id 必须命中
     * - 只看「参与门店」维度；打码来源（machine_category / game_platform）
     *   只决定哪些打码计入门槛，不影响活动本身是否展示给玩家
     * - ⭐ 已结束的活动同样过滤（2026-12-25 口径更新）：
     *   上期/降级兜底只展示归属该玩家店家的活动，不得串出其他门店的活动
     * - 失败安全：读取 scope 异常时按「可见」处理
     *
     * @param LotteryTicketActivity $activity
     * @param mixed $player
     * @return bool
     */
    public static function isActivityVisible(LotteryTicketActivity $activity, $player): bool
    {
        return LotteryTicketWagerScopeService::isStoreVisible(
            (int) $activity->id,
            $player->store_admin_id !== null ? (int) $player->store_admin_id : null
        );
    }

    /**
     * 同一优先级内挑选第一个「玩家门店可见」的活动
     *
     * ⭐ 范围外的活动视为不存在：跳过后继续看下一个候选 / 更低优先级。
     * 否则一个范围外的新活动会把「上一期已结束活动」的降级兜底整个遮挡掉。
     *
     * @param mixed $query 已按状态排好序的活动查询
     * @param mixed $player 玩家；传 null 时不过滤
     * @return LotteryTicketActivity|null
     */
    private static function pickVisible($query, $player): ?LotteryTicketActivity
    {
        foreach ($query->get() as $candidate) {
            if ($player === null || self::isActivityVisible($candidate, $player)) {
                return $candidate;
            }
        }

        return null;
    }
}
