<?php

namespace app\service;

use app\model\Player;
use app\model\PlayerPoints;
use app\model\PlayerPointsRecord;
use app\model\PlayGameRecord;
use app\model\VipLevel;
use app\model\VipLevelPoint;
use Carbon\Carbon;
use Exception;
use support\Db;
use support\Log;
use support\Redis;

/**
 * 玩家积分服务
 *
 * 核心功能：
 * 1. 从打码量实时累加积分（Redis原子操作）
 * 2. 每日定时汇总积分记录到MySQL
 * 3. 支持积分兑换、冻结、过期等操作
 * 4. 提供积分查询接口
 *
 * 性能保证：
 * - Redis Lua 原子操作（高并发安全）
 * - 异步队列写入MySQL（不阻塞主流程）
 * - 乐观锁版本控制（防止并发冲突）
 * - 批量处理（提升性能）
 *
 * @author Claude Code
 * @date 2026-09-08
 */
class PlayerPointsService
{
    /**
     * Redis Key 前缀
     */
    const REDIS_KEY_PREFIX = 'gk_api:player_points:';

    /**
     * Redis 配置缓存 Key
     */
    const REDIS_CONFIG_KEY = 'gk_api:points_config:default';

    /**
     * VIP 等級積分比例快取 Key（格式：vip_level_id:platform_id）
     */
    const REDIS_VIP_LEVEL_POINT_KEY = 'gk_api:vip_level_point:%d:%d';

    /**
     * VIP 等級積分比例快取鎖 Key（防快取擊穿）
     */
    const REDIS_VIP_LEVEL_POINT_LOCK_KEY = 'gk_api:vip_level_point_lock:%d:%d';

    /**
     * 日志通道
     */
    private static $log;

    /**
     * 获取日志实例
     */
    private static function log()
    {
        if (!self::$log) {
            self::$log = Log::channel(config('points_config.log_channel', 'player_points'));
        }
        return self::$log;
    }

    // ========================================
    // 积分累加（从打码量）
    // ========================================

    /**
     * 从打码中增加积分（实时累加到Redis）
     *
     * 推广积分拆分（2026-11-24 口径，算分处一次算出两人份额）：
     * 应得积分按 上級 children_points_ratio% 拆分——上級应得与下級所得都走
     * 【累加（余额）+ 每日汇总（记录）】，不逐消息写积分流水（否则记录爆炸）。
     * 下級打码汇总=剩餘、上級每日一条推廣積分匯總，剩餘+拆分额=应得，账实相符。
     *
     * @param int $playerId 玩家ID
     * @param float $betAmount 打码金额（元）
     * @param array $recordIds 游戏记录IDs（可选，用于查询平台信息）
     * @param string $batchId 批次ID（幂等性）
     * @param Carbon|null $createdAt 时间
     * @return array ['points_earned' => float(下級實入), 'promote_points' => float(上級应得), 'total_points' => float, 'available_points' => float]
     * @throws Exception
     */
    public static function addPointsFromBetting(
        int $playerId,
        array $platformAmounts,
        array $recordIds = [],
        string $batchId = '',
        ?Carbon $createdAt = null
    ): array {
        $createdAt = $createdAt ?? Carbon::now();

        try {
            // 1. 获取玩家信息
            $playerInfo = self::getPlayerInfoCached($playerId);
            if (!$playerInfo) {
                self::log()->error('[积分] 玩家不存在', [
                    'player_id' => $playerId,
                ]);
                throw new Exception("Player not found: {$playerId}");
            }

            // 2. 按平台分别计算积分（calculatePoints 算分处一次算出两人份额），再汇总
            $promote = self::resolvePromoteFor($playerId);
            $promoteParentId = (int) ($promote['parent_id'] ?? 0);
            $promoteRatio = floatval($promote['ratio'] ?? 0);

            $totalPointsEarned = 0; // 下級所得（剩餘）合计
            $promotePoints = 0.0;   // 上級应得合计
            $totalBetAmount = 0;
            $platformDetails = [];

            foreach ($platformAmounts as $platformId => $betAmount) {
                $betAmount = floatval($betAmount);
                if ($betAmount <= 0) {
                    continue;
                }

                $platformId = intval($platformId);
                $calc = self::calculatePoints(
                    $betAmount,
                    $playerInfo['vip_level_id'],
                    $platformId,
                    $playerInfo['department_id'],
                    $promoteRatio
                );

                $totalBetAmount += $betAmount;
                $totalPointsEarned += $calc['points'];
                $promotePoints += $calc['promote'];
                $platformDetails[] = "platform:{$platformId} bet:{$betAmount} points:{$calc['points']} promote:{$calc['promote']}";
            }

            $totalPointsEarned = round($totalPointsEarned, 4);
            $promotePoints = round($promotePoints, 4);
            $totalGross = round($totalPointsEarned + $promotePoints, 4);

            self::log()->debug('[积分] 汇总完成', [
                'player_id' => $playerId,
                'total_bet_amount' => $totalBetAmount,
                'gross' => $totalGross,
                'points_earned' => $totalPointsEarned,
                'promote_points' => $promotePoints,
                'platform_details' => $platformDetails,
            ]);

            if ($totalGross <= 0) {
                self::log()->debug('[积分] 总积分为0，跳过', [
                    'player_id' => $playerId,
                ]);
                return [
                    'points_earned' => 0,
                    'promote_points' => 0,
                    'total_points' => 0,
                    'available_points' => 0,
                ];
            }

            // 4. 检查 batch_id 幂等性
            if (!empty($batchId)) {
                if (self::isDuplicateBatch($batchId)) {
                    self::log()->debug('[积分] batch_id重复，跳过', [
                        'player_id' => $playerId,
                        'batch_id' => $batchId,
                    ]);

                    $currentPoints = self::getPlayerPoints($playerId);
                    return [
                        // 回读首次处理时的实际入账积分（供日志/通知展示）
                        'points_earned' => self::getProcessedBatchPoints($batchId),
                        'promote_points' => 0.0,
                        'total_points' => $currentPoints['total_points'],
                        'available_points' => $currentPoints['available_points'],
                    ];
                }
            }

            // 5. 原子检查并记录每日上限（Lua 保证检查+累加不可分割，防并发超限）
            $config = config('points_config');
            $dailyLimit = $config['daily_limit'] ?? 0;
            $redis = Redis::connection()->client();

            if ($dailyLimit > 0 && !self::checkAndRecordDailyPoints($playerId, $totalGross)) {
                self::log()->info('[积分] 今日积分已达上限', [
                    'player_id'   => $playerId,
                    'daily_limit' => $dailyLimit,
                ]);
                return [
                    'points_earned'   => 0,
                    'promote_points'  => 0,
                    'total_points'    => 0,
                    'available_points' => 0,
                ];
            }

            // 6. Redis Lua 原子累加积分（下級只入账剩餘）
            self::log()->debug('[积分] 准备调用Lua累加', [
                'player_id' => $playerId,
                'points' => $totalPointsEarned,
            ]);
            try {
                $result = self::incrementPointsByLua($playerId, $totalPointsEarned);
            } catch (Exception $e) {
                // 步骤5已消耗每日限额，步骤6失败需回滚，否则重试时限额被永久浪费
                if ($dailyLimit > 0) {
                    try {
                        $dailyKey = 'gk_api:player_points_daily:' . date('Ymd') . ':' . $playerId;
                        $redis->incrByFloat($dailyKey, -$totalGross);
                    } catch (Exception $rollbackEx) {
                        self::log()->error('[积分] 回滚每日限额失败', [
                            'player_id' => $playerId,
                            'points'    => $totalGross,
                            'error'     => $rollbackEx->getMessage(),
                        ]);
                    }
                }
                throw $e;
            }
            self::log()->debug('[积分] Lua累加返回', [
                'player_id' => $playerId,
                'result' => $result,
            ]);

            // 6.5 上級应得同款累加（余额走 Lua，记录走推广每日汇总 Key，由 dailySummary 每日一条）
            if ($promotePoints > 0 && $promoteParentId > 0) {
                try {
                    self::incrementPointsByLua($promoteParentId, $promotePoints);
                    self::markPlayerAsDirty($promoteParentId);
                } catch (Exception $e) {
                    // 上級累加失败不回滚下級（下級已入账）：记 error 告警人工补，不能抛出重试
                    // （抛出会把下級也重入一遍造成翻倍）
                    self::log()->error('[积分] 上級推广积分累加失败', [
                        'parent_player_id' => $promoteParentId,
                        'child_player_id'  => $playerId,
                        'promote_points'   => $promotePoints,
                        'batch_id'         => $batchId,
                        'error'            => $e->getMessage(),
                    ]);
                }
            }

            // 7. 标记 batch_id 已处理（记录下級實入，供重复批次回读）
            if (!empty($batchId)) {
                self::markBatchAsProcessed($batchId, $totalPointsEarned);
            }

            // 8. 标记玩家需要同步到 MySQL
            self::markPlayerAsDirty($playerId);

            // 10. 累加当日打码积分到 Redis（供 dailySummary 写汇总记录用）——只记剩餘
            try {
                $dailyBettingKey = 'gk_api:player_points_betting_daily:' . $createdAt->toDateString() . ':' . $playerId;
                $redis->incrByFloat($dailyBettingKey, $totalPointsEarned);
                $redis->expire($dailyBettingKey, 86400 * 7);

                // 上級推广积分同款汇总 Key（dailySummary 每日写一条推廣積分匯總）
                if ($promotePoints > 0 && $promoteParentId > 0) {
                    $promoteDailyKey = 'gk_api:player_points_promote_daily:' . $createdAt->toDateString() . ':' . $promoteParentId;
                    $redis->incrByFloat($promoteDailyKey, $promotePoints);
                    $redis->expire($promoteDailyKey, 86400 * 7);
                }
            } catch (Exception $e) {
                // 此处失败会导致 dailySummary 永久遗漏该玩家的汇总记录（积分本身已正确入账）
                self::log()->error('[积分] 累加当日打码积分Key失败，dailySummary将遗漏该玩家', [
                    'player_id' => $playerId,
                    'error'     => $e->getMessage(),
                ]);
            }

            // 11. 记录成功日志
            self::log()->debug('[积分] 累加成功', [
                'player_id' => $playerId,
                'total_bet_amount' => $totalBetAmount,
                'platform_details' => $platformDetails,
                'points_earned' => $totalPointsEarned,
                'promote_points' => $promotePoints,
                'new_total' => $result['new_total'],
                'batch_id' => $batchId,
            ]);

            return [
                'points_earned' => $totalPointsEarned,
                'promote_points' => $promotePoints,
                'total_points' => $result['new_total'],
                'available_points' => $result['new_available'],
            ];

        } catch (Exception $e) {
            self::log()->error('[积分] 处理异常', [
                'player_id' => $playerId,
                'platform_amounts' => $platformAmounts,
                'batch_id' => $batchId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * 直接增加积分（用于活动奖励、后台补偿等）
     *
     * total_points（累计获得）规则：
     * - 活动/后台调整等入账：增加 total_points
     * - 退还积分（TYPE_REFUND / SOURCE_REFUND）：只恢复 available_points，不增加 total_points
     *
     * @param int $playerId 玩家ID
     * @param float $points 增加的积分数
     * @param int $type 类型（4=后台调整 5=活动奖励 6=订单退款）
     * @param string $source 来源（admin/activity/refund）
     * @param string $remark 备注
     * @param array $extraData 额外数据
     * @param array|null $adminInfo 操作人员信息 ['admin_id' => int, 'admin_name' => string, 'admin_ip' => string]
     * @return array ['points_added' => float, 'total_points' => float, 'available_points' => float]
     */
    public static function addPoints(
        int $playerId,
        float $points,
        int $type = 5, // 默认活动奖励
        string $source = 'activity',
        string $remark = '',
        array $extraData = [],
        ?array $adminInfo = null
    ): array {
        if ($points <= 0) {
            throw new Exception('增加的积分必须大于0');
        }

        // 保留4位小数
        $points = round($points, 4);

        // 退还积分：只回补可用余额，不计入累计获得
        $isRefund = $type === PlayerPointsRecord::TYPE_REFUND
            || $source === PlayerPointsRecord::SOURCE_REFUND;

        Db::beginTransaction();

        try {
            // 1. ✅ 获取玩家信息（使用缓存）
            $playerInfo = self::getPlayerInfoCached($playerId);
            if (!$playerInfo) {
                throw new Exception("玩家不存在: {$playerId}");
            }

            // 2. 获取或创建玩家积分记录
            $playerPoints = PlayerPoints::getOrCreate($playerId, $playerInfo['department_id']);

            // 3. 记录变动前的积分
            $pointsBefore = $playerPoints->available_points;

            // 4. 检查 batch_id 幂等性（如果提供）
            if (!empty($extraData['batch_id'])) {
                $existing = PlayerPointsRecord::where('batch_id', $extraData['batch_id'])->exists();
                if ($existing) {
                    self::log()->warning('[积分] batch_id已存在，跳过重复处理', [
                        'player_id' => $playerId,
                        'batch_id' => $extraData['batch_id'],
                    ]);

                    Db::rollBack();

                    // 返回当前积分（不累加）
                    $currentPoints = self::getPlayerPoints($playerId);
                    return [
                        'points_added' => 0,
                        'total_points' => $currentPoints['total_points'],
                        'available_points' => $currentPoints['available_points'],
                    ];
                }
            }

            // 5. 更新 MySQL（使用乐观锁，先更新数据库保证持久化）
            $currentVersion = $playerPoints->version;
            $pointsStr = number_format($points, 4, '.', '');

            $updateData = [
                'available_points' => Db::raw('available_points + ' . $pointsStr),
                'version' => $currentVersion + 1,
                'updated_at' => date('Y-m-d H:i:s'),
            ];

            // 非退还入账同步累计 total_points；退还只恢复可用余额
            if (!$isRefund) {
                $updateData['total_points'] = Db::raw('total_points + ' . $pointsStr);
            }

            // ✅ 使用 DB::raw() 进行数据库层面的原子计算（保证一致性）
            $affected = PlayerPoints::where('id', $playerPoints->id)
                ->where('version', $currentVersion)
                ->update($updateData);

            if ($affected === 0) {
                throw new Exception("乐观锁冲突，增加积分失败");
            }

            // 6. 刷新模型数据（获取最新值，用于精确记录）
            $playerPoints->refresh();

            $result = [
                'new_total' => $playerPoints->total_points,
                'new_available' => $playerPoints->available_points,
            ];

            // ✅ 使用实际的变动后积分（从 MySQL 读取的准确值）
            $pointsAfter = $playerPoints->available_points;

            // 7. 创建记录（捕获唯一约束异常）
            try {
                // 准备记录数据
                $recordData = [
                    'player_id' => $playerId,
                    'department_id' => $playerPoints->department_id,
                    'type' => $type,
                    'source' => $source,
                    'points' => $points,
                    'points_before' => $pointsBefore,
                    'points_after' => $pointsAfter,  // ✅ 使用刷新后的实际值
                    'remark' => $remark,
                ];

                // 合并额外数据
                $recordData = array_merge($recordData, $extraData);

                // 后台調整或玩家操作時記錄操作人員資訊
                if (!empty($adminInfo)) {
                    $recordData['admin_id'] = $adminInfo['admin_id'] ?? null;
                    $recordData['admin_name'] = $adminInfo['admin_name'] ?? null;
                    $recordData['admin_ip'] = $adminInfo['admin_ip'] ?? null;
                }

                PlayerPointsRecord::query()->create($recordData);
            } catch (\Illuminate\Database\QueryException $e) {
                // 捕获唯一约束冲突（batch_id 重复）
                if ($e->getCode() == 23000 || strpos($e->getMessage(), 'Duplicate entry') !== false) {
                    self::log()->warning('[积分] 创建记录时batch_id冲突（已累加积分，跳过记录创建）', [
                        'player_id' => $playerId,
                        'batch_id' => $extraData['batch_id'] ?? null,
                    ]);
                    // 不抛出异常，允许事务提交（积分已累加成功）
                } else {
                    throw $e; // 其他数据库异常继续抛出
                }
            }

            Db::commit();

            // 7. 更新 Redis（MySQL 已成功提交，Redis 失败不影响数据一致性）
            try {
                $redis = Redis::connection()->client();
                $key = self::REDIS_KEY_PREFIX . $playerId;

                // 同步最新的 MySQL 数据到 Redis
                $redis->hMSet($key, [
                    'available_points' => $result['new_available'],
                    'total_points' => $result['new_total'],
                    'frozen_points' => $playerPoints->frozen_points,
                    'used_points' => $playerPoints->used_points,
                    'last_update' => time(),
                ]);
                $redis->expire($key, config('points_config.redis_ttl', 86400 * 365));

            } catch (Exception $e) {
                // Redis 更新失败不影响业务（会从 MySQL 重新加载）
                self::log()->warning('[积分] Redis更新失败（不影响数据一致性）', [
                    'player_id' => $playerId,
                    'error' => $e->getMessage(),
                ]);
            }

            self::log()->info('[积分] 直接增加积分成功', [
                'player_id' => $playerId,
                'points' => $points,
                'type' => $type,
                'source' => $source,
                'is_refund' => $isRefund,
                'increase_total' => !$isRefund,
                'remark' => $remark,
            ]);

            return [
                'points_added' => $points,
                'total_points' => $result['new_total'],
                'available_points' => $result['new_available'],
            ];

        } catch (Exception $e) {
            Db::rollBack();

            self::log()->error('[积分] 直接增加积分失败', [
                'player_id' => $playerId,
                'points' => $points,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    // ========================================
    // 积分计算
    // ========================================

    /**
     * 计算应得积分（算分处一次算出两人份额）
     *
     * 应得 = 打码量 × 积分比例 × 活动倍数；按 上級 children_points_ratio% 拆分——
     * 下級所得（剩餘）与上級应得一并返回，由调用方各自累加/汇总。
     *
     * @param float $betAmount 打码金额（元）
     * @param int $vipLevel 下級VIP等级
     * @param int $platform 平台
     * @param int $departmentId 渠道ID
     * @param float $promoteRatio 上級推广积分比例（children_points_ratio，0=不拆分）
     * @return array{points: float, promote: float} points=下級所得(剩餘)，promote=上級应得
     */
    public static function calculatePoints(
        float $betAmount,
        int $vipLevel,
        int $platform,
        int $departmentId,
        float $promoteRatio = 0.0
    ): array {
        // 從快取讀取 VIP 等級積分比例，避免高頻打碼時重複查詢資料庫
        $vipConfig = self::getVipLevelPointConfig($vipLevel, $platform);

        if (empty($vipConfig)) {
            self::log()->debug('[积分] 无VIP积分配置，跳过', [
                'vip_level_id' => $vipLevel,
                'platform_id' => $platform,
            ]);
            return ['points' => 0, 'promote' => 0];
        }

        // 1. 邊界檢查：負數
        if ($betAmount <= 0) {
            self::log()->warning('[积分] 打码金额无效', [
                'bet_amount' => $betAmount,
                'vip_level_id' => $vipLevel,
            ]);
            return ['points' => 0, 'promote' => 0];
        }

        // 2. 活動倍數
        $activityMultiple = self::getActivityMultiple();

        // 3. 計算應得積分（/100，保留4位小數）
        $gross = max(0, round($betAmount * (float)$vipConfig['ratio_point'] * $activityMultiple / 100, 4));

        // 4. 推广积分拆分：上級应得 = 應得 × children_points_ratio%，下級得剩餘
        $promote = 0.0;
        if ($promoteRatio > 0 && $gross > 0) {
            $promote = min(round($gross * $promoteRatio / 100, 4), $gross);
        }
        $points = round($gross - $promote, 4);

        self::log()->debug('[积分] 计算明细', [
            'bet_amount' => $betAmount,
            'ratio_point' => $vipConfig['ratio_point'],
            'activity_multiple' => $activityMultiple,
            'gross' => $gross,
            'promote' => $promote,
            'points' => $points,
        ]);

        return ['points' => $points, 'promote' => $promote];
    }

    /**
     * 解析下級玩家的上級与推广积分比例（进程内短缓存，机台每注消息高频防打库）
     *
     * 名称口径与后台「玩家帳號」列一致：name → account → player ID。
     *
     * @param int $childPlayerId 下級玩家ID
     * @return array{parent_id:int, child_name:string, parent_name:string, ratio:float}|null 无上级/未配置返回 null
     */
    private static function resolvePromoteFor(int $childPlayerId): ?array
    {
        static $cache = [];
        static $cacheTtl = 60;

        if ($childPlayerId <= 0) {
            return null;
        }

        $now = time();
        if (isset($cache[$childPlayerId]) && $cache[$childPlayerId]['exp'] > $now) {
            $entry = $cache[$childPlayerId];
            return ($entry['parent_id'] > 0 && $entry['ratio'] > 0) ? $entry : null;
        }

        $entry = null;
        try {
            $child = Player::query()->find($childPlayerId);
            if ($child) {
                $entry = [
                    'exp'         => $now + $cacheTtl,
                    'parent_id'   => (int) ($child->recommend_id ?? 0),
                    'child_name'  => $child->name ?: ($child->account ?: $childPlayerId),
                    'parent_name' => '',
                    'ratio'       => 0.0,
                ];

                if ($entry['parent_id'] > 0) {
                    $parent = Player::query()->find($entry['parent_id']);
                    if (!$parent) {
                        $entry['parent_id'] = 0;
                    } else {
                        $entry['parent_name'] = $parent->name ?: ($parent->account ?: $entry['parent_id']);
                        $parentVip = VipLevel::query()->find($parent->vip_level_id);
                        $entry['ratio'] = floatval($parentVip->children_points_ratio ?? 0);
                    }
                }
            }
        } catch (\Throwable $e) {
            // 解析失败按无推广处理：下級全额入账，不拆分（宁可少发推广，不可错扣下級）
            self::log()->warning('[积分] 推广积分比例解析失败，本次不拆分', [
                'child_player_id' => $childPlayerId,
                'error'           => $e->getMessage(),
            ]);
            return null;
        }

        $cache[$childPlayerId] = $entry ?? ['exp' => $now + $cacheTtl, 'parent_id' => 0, 'child_name' => '', 'parent_name' => '', 'ratio' => 0.0];

        return ($entry && $entry['parent_id'] > 0 && $entry['ratio'] > 0) ? $entry : null;
    }

    /**
     * 獲取 VIP 等級積分比例
     *
     * ✅ 效能最佳化：高頻操作用 Redis 快取，降低資料庫壓力
     * ✅ 防快取穿透：不存在的等級/平台快取空值（5分鐘）
     * ✅ 防快取擊穿：使用 SETNX 互斥鎖
     *
     * @param int $vipLevel VIP等級
     * @param int $platform 平台ID
     * @return array|null ['ratio_point' => float] 或 null
     */
    private static function getVipLevelPointConfig(int $vipLevel, int $platform): ?array
    {
        $redis = Redis::connection()->client();
        $key = sprintf(self::REDIS_VIP_LEVEL_POINT_KEY, $vipLevel, $platform);

        // 嘗試從 Redis 讀取
        $data = $redis->hGetAll($key);

        if (!empty($data)) {
            // ✅ 檢查是否為空值快取（防穿透）
            if (isset($data['not_found']) && $data['not_found'] == '1') {
                return null;
            }

            if (isset($data['ratio_point'])) {
                return [
                    'ratio_point' => (float)$data['ratio_point'],
                ];
            }
        }

        // ✅ 防快取擊穿：使用互斥鎖
        $lockKey = sprintf(self::REDIS_VIP_LEVEL_POINT_LOCK_KEY, $vipLevel, $platform);
        $locked = ($redis->set($lockKey, 1, ['NX', 'EX' => 10]) === true);  // 10秒鎖

        if ($locked) {
            try {
                // 獲得鎖，查詢資料庫
                $vipLevelPoint = VipLevelPoint::query()
                    ->where('vip_level_id', $vipLevel)
                    ->where('platform_id', $platform)
                    ->first();

                if (!$vipLevelPoint) {
                    // ✅ 快取空值（5分鐘），防止穿透
                    $redis->hMSet($key, ['not_found' => '1']);
                    $redis->expire($key, 300);
                    self::log()->warning('[积分] 数据库无VIP积分配置，已缓存空值5分钟', [
                        'vip_level_id' => $vipLevel,
                        'platform_id' => $platform,
                    ]);
                    return null;
                }

                // 寫入 Redis 快取1小時
                $redis->hMSet($key, [
                    'ratio_point' => $vipLevelPoint->ratio_point,
                ]);
                $redis->expire($key, 3600);

                return [
                    'ratio_point' => (float)$vipLevelPoint->ratio_point,
                ];

            } finally {
                // 釋放鎖
                $redis->del($lockKey);
            }
        } else {
            // 未獲得鎖，直接查詢資料庫兜底
            $vipLevelPoint = VipLevelPoint::query()
                ->where('vip_level_id', $vipLevel)
                ->where('platform_id', $platform)
                ->first();

            if (!$vipLevelPoint) {
                self::log()->warning('[积分] 数据库无VIP积分配置（兜底查询）', [
                    'vip_level_id' => $vipLevel,
                    'platform_id' => $platform,
                ]);
                return null;
            }

            return [
                'ratio_point' => (float)$vipLevelPoint->ratio_point,
            ];
        }
    }

    /**
     * 获取当前活动倍数
     *
     * @return float
     */
    private static function getActivityMultiple(): float
    {
        $config = config('points_config');
        $multiple = $config['activity_multiple'] ?? 1.0;

        // 检查活动时间范围
        if (!empty($config['activity_period']['start']) && !empty($config['activity_period']['end'])) {
            $now = Carbon::now();
            $start = Carbon::parse($config['activity_period']['start']);
            $end = Carbon::parse($config['activity_period']['end']);

            if ($now->lt($start) || $now->gt($end)) {
                return 1.0; // 不在活动期间
            }
        }

        return $multiple;
    }

    // ========================================
    // Redis 原子操作
    // ========================================

    /**
     * Lua 脚本原子累加积分（使用HINCRBYFLOAT支持小数）
     *
     * @param int $playerId 玩家ID
     * @param float $points 积分数量
     * @return array ['old_available' => float, 'new_available' => float, 'old_total' => float, 'new_total' => float]
     */
    private static function incrementPointsByLua(int $playerId, float $points): array
    {
        $redis = Redis::connection()->client();
        $key = self::REDIS_KEY_PREFIX . $playerId;
        $now = time();

        // 保留4位小数，防止浮点精度问题
        $points = round($points, 4);

        $lua = <<<'LUA'
local key = KEYS[1]
local points = tonumber(ARGV[1])
local now = ARGV[2]
local ttl = tonumber(ARGV[3])

local old_available = redis.call('HGET', key, 'available_points')
local old_total = redis.call('HGET', key, 'total_points')

if old_available == false then
    old_available = 0
    redis.call('HSET', key, 'available_points', 0)
    redis.call('HSET', key, 'frozen_points', 0)
    redis.call('HSET', key, 'used_points', 0)
else
    old_available = tonumber(old_available) or 0
end

if old_total == false then
    old_total = 0
    redis.call('HSET', key, 'total_points', 0)
else
    old_total = tonumber(old_total) or 0
end

-- 使用 HINCRBYFLOAT 原子累加（支持小数）
local new_available = redis.call('HINCRBYFLOAT', key, 'available_points', points)
local new_total = redis.call('HINCRBYFLOAT', key, 'total_points', points)

redis.call('HSET', key, 'last_update', now)
redis.call('EXPIRE', key, ttl)

return {tostring(old_available), tostring(new_available), tostring(old_total), tostring(new_total)}
LUA;

        $config = config('points_config');
        $ttl = $config['redis_ttl'] ?? 86400 * 365;

        $result = $redis->eval($lua, [$key, $points, $now, $ttl], 1);

        if ($result === false || $result === null) {
            self::log()->error('[积分] Lua脚本执行失败', [
                'player_id' => $playerId,
                'points' => $points,
                'key' => $key,
                'result' => $result,
            ]);
            throw new Exception("Lua eval failed for player {$playerId}");
        }

        return [
            'old_available' => round(floatval($result[0]), 4),
            'new_available' => round(floatval($result[1]), 4),
            'old_total' => round(floatval($result[2]), 4),
            'new_total' => round(floatval($result[3]), 4),
        ];
    }

    // ========================================
    // 积分查询
    // ========================================

    /**
     * 获取玩家积分（优先从Redis读取）
     *
     * @param int $playerId 玩家ID
     * @return array ['available_points' => float, 'frozen_points' => float, 'total_points' => float, 'used_points' => float]
     */
    public static function getPlayerPoints(int $playerId): array
    {
        $redis = Redis::connection()->client();
        $key = self::REDIS_KEY_PREFIX . $playerId;

        // 尝试从Redis读取
        $data = $redis->hGetAll($key);

        if (!empty($data) && isset($data['available_points'])) {
            return [
                'available_points' => round(floatval($data['available_points'] ?? 0), 4),
                'frozen_points' => round(floatval($data['frozen_points'] ?? 0), 4),
                'total_points' => round(floatval($data['total_points'] ?? 0), 4),
                'used_points' => round(floatval($data['used_points'] ?? 0), 4),
            ];
        }

        // Redis中没有，从MySQL读取
        $playerPoints = PlayerPoints::where('player_id', $playerId)->first();

        if ($playerPoints) {
            // 写入Redis
            $redis->hMSet($key, [
                'available_points' => $playerPoints->available_points,
                'frozen_points' => $playerPoints->frozen_points,
                'total_points' => $playerPoints->total_points,
                'used_points' => $playerPoints->used_points,
                'last_update' => time(),
            ]);
            $redis->expire($key, config('points_config.redis_ttl', 86400 * 365));

            return [
                'available_points' => round(floatval($playerPoints->available_points), 4),
                'frozen_points' => round(floatval($playerPoints->frozen_points), 4),
                'total_points' => round(floatval($playerPoints->total_points), 4),
                'used_points' => round(floatval($playerPoints->used_points), 4),
            ];
        }

        // 都没有，返回0
        return [
            'available_points' => 0.0,
            'frozen_points' => 0.0,
            'total_points' => 0.0,
            'used_points' => 0.0,
        ];
    }

    /**
     * 获取玩家信息（带缓存）
     *
     * ✅ 性能优化：高频操作使用Redis缓存，降低数据库压力
     * ✅ 防缓存穿透：不存在的玩家缓存空值（5分钟）
     * ✅ 防缓存击穿：使用SETNX互斥锁
     *
     * @param int $playerId 玩家ID
     * @return array|null ['vip_level_id' => int, 'department_id' => int] 或 null
     */
    private static function getPlayerInfoCached(int $playerId): ?array
    {
        $redis = Redis::connection()->client();
        $key = 'gk_api:player_info:' . $playerId;

        // 尝试从Redis读取
        $data = $redis->hGetAll($key);

        if (!empty($data)) {
            // ✅ 检查是否是空值缓存（防穿透）
            if (isset($data['not_found']) && $data['not_found'] == '1') {
                return null;
            }

            if (isset($data['vip_level_id'])) {
                return [
                    'vip_level_id' => intval($data['vip_level_id'] ?? 1),
                    'department_id' => intval($data['department_id'] ?? 0),
                ];
            }
        }

        // ✅ 防缓存击穿：使用互斥锁
        $lockKey = 'gk_api:player_info_lock:' . $playerId;
        $locked = ($redis->set($lockKey, 1, ['NX', 'EX' => 10]) === true);  // 10秒锁

        if ($locked) {
            try {
                // 获得锁，查询数据库
                $player = Player::find($playerId);

                if (!$player) {
                    // ✅ 缓存空值（5分钟），防止穿透
                    $redis->hMSet($key, ['not_found' => '1']);
                    $redis->expire($key, 300);
                    return null;
                }

                // 写入Redis（缓存1小时）
                $redis->hMSet($key, [
                    'vip_level_id' => $player->vip_level_id ?? 1,
                    'department_id' => $player->department_id ?? 0,
                ]);
                $redis->expire($key, 3600);

                return [
                    'vip_level_id' => $player->vip_level_id ?? 1,
                    'department_id' => $player->department_id ?? 0,
                ];

            } finally {
                // 释放锁
                $redis->del($lockKey);
            }
        } else {
            // 未获得锁，等待50ms后重试读取缓存
            usleep(50000);
            $data = $redis->hGetAll($key);

            if (!empty($data)) {
                if (isset($data['not_found']) && $data['not_found'] == '1') {
                    return null;
                }

                if (isset($data['vip_level_id'])) {
                    return [
                        'vip_level_id' => intval($data['vip_level_id'] ?? 1),
                        'department_id' => intval($data['department_id'] ?? 0),
                    ];
                }
            }

            // 兜底：直接查询数据库（锁等待超时）
            $player = Player::find($playerId);
            return $player ? [
                'vip_level_id' => $player->vip_level_id ?? 1,
                'department_id' => $player->department_id ?? 0,
            ] : null;
        }
    }

    // ========================================
    // 积分扣除
    // ========================================

    /**
     * 扣除积分（兑换、过期、后台调整等）
     *
     * @param int $playerId 玩家ID
     * @param float $points 扣除积分数
     * @param int $type 类型（2=兑换 3=过期 4=后台调整）
     * @param string $remark 备注
     * @param array $extraData 额外数据
     * @param array|null $adminInfo 操作人员信息 ['admin_id' => int, 'admin_name' => string, 'admin_ip' => string]
     * @param bool $useTransaction 是否使用事务（默认true，嵌套调用时传false）
     * @return bool
     */
    public static function deductPoints(
        int $playerId,
        float $points,
        int $type,
        string $remark = '',
        array $extraData = [],
        ?array $adminInfo = null,
        bool $useTransaction = true
    ): bool {
        if ($points <= 0) {
            return false;
        }

        // ✅ 幂等：同一 batch_id 只扣一次（队列重投/补算重跑防重复扣）
        if (!empty($extraData['batch_id']) && PlayerPointsRecord::where('batch_id', $extraData['batch_id'])->exists()) {
            self::log()->info('[积分] batch_id已存在，跳过重复扣除', [
                'player_id' => $playerId,
                'batch_id' => $extraData['batch_id'],
            ]);
            return true;
        }

        if ($useTransaction) {
            Db::beginTransaction();
        }

        try {
            // 1. 获取玩家积分记录（使用共享锁，防止并发读取）
            // 注意：这里不使用悲观锁，而是依赖乐观锁的 version 字段
            $playerPoints = PlayerPoints::where('player_id', $playerId)->first();

            if (!$playerPoints) {
                // ✅ 获取玩家信息（使用缓存）
                $playerInfo = self::getPlayerInfoCached($playerId);
                if (!$playerInfo) {
                    throw new Exception("玩家不存在: {$playerId}");
                }
                $playerPoints = PlayerPoints::getOrCreate($playerId, $playerInfo['department_id']);
                // 刷新获取最新数据
                $playerPoints->refresh();
            }

            // ⚠️ 第一次检查积分（快速失败）
            if ($playerPoints->available_points < $points) {
                throw new Exception("积分不足");
            }

            // 2. 使用乐观锁更新（不使用悲观锁）
            $currentVersion = $playerPoints->version;
            $pointsBefore = $playerPoints->available_points;

            // ✅ 使用 DB::raw() 进行数据库层面的原子计算，并添加积分足够检查
            $affected = PlayerPoints::where('id', $playerPoints->id)
                ->where('version', $currentVersion)
                ->where('available_points', '>=', $points)  // ✅ 确保积分足够（数据库层面检查）
                ->update([
                    'available_points' => Db::raw('available_points - ' . number_format($points, 4, '.', '')),
                    'used_points' => Db::raw('used_points + ' . number_format($points, 4, '.', '')),
                    'version' => $currentVersion + 1,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            if ($affected === 0) {
                throw new Exception("积分不足或乐观锁冲突");
            }

            // 3. 创建记录
            $recordData = [
                'player_id' => $playerId,
                'department_id' => $playerPoints->department_id,
                'type' => $type,
                'source' => $type === 2 ? 'exchange' : ($type === 3 ? 'expire' : 'admin'),
                'points' => -$points,
                'points_before' => $pointsBefore,
                'points_after' => $pointsBefore - $points,
                'remark' => $remark,
            ];

            // 合并额外数据
            $recordData = array_merge($recordData, $extraData);

            // 后台調整或玩家操作時記錄操作人員資訊
            if (!empty($adminInfo)) {
                $recordData['admin_id'] = $adminInfo['admin_id'] ?? null;
                $recordData['admin_name'] = $adminInfo['admin_name'] ?? null;
                $recordData['admin_ip'] = $adminInfo['admin_ip'] ?? null;
            }

            PlayerPointsRecord::create($recordData);

            if ($useTransaction) {
                Db::commit();
            }

            // 4. 更新 Redis（MySQL 已成功提交，Redis 失败不影响数据一致性）
            try {
                self::deductPointsFromRedis($playerId, $points);
            } catch (Exception $e) {
                // Redis 更新失败不影响业务（会从 MySQL 重新加载）
                self::log()->warning('[积分] Redis扣除失败（不影响数据一致性）', [
                    'player_id' => $playerId,
                    'error' => $e->getMessage(),
                ]);
            }

            self::log()->info('[积分] 扣除积分成功', [
                'player_id' => $playerId,
                'points' => $points,
                'type' => $type,
                'remark' => $remark,
            ]);

            return true;

        } catch (Exception $e) {
            if ($useTransaction) {
                Db::rollBack();
            }
            self::log()->error('[积分] 扣除积分失败', [
                'player_id' => $playerId,
                'points' => $points,
                'error' => $e->getMessage(),
            ]);

            if (!$useTransaction) {
                throw $e;  // 嵌套调用时抛出异常，让外层事务处理
            }

            return false;
        }
    }

    /**
     * 从Redis扣除积分
     */
    private static function deductPointsFromRedis(int $playerId, float $points): void
    {
        $redis = Redis::connection()->client();
        $key = self::REDIS_KEY_PREFIX . $playerId;

        $points = round($points, 4);

        $lua = <<<'LUA'
local key = KEYS[1]
local points = tonumber(ARGV[1])
local ttl = tonumber(ARGV[2])
local now = ARGV[3]

local current = redis.call('HGET', key, 'available_points')
if current == false then
    current = 0
else
    current = tonumber(current) or 0
end

local new_value = math.max(0, current - points)

redis.call('HSET', key, 'available_points', string.format("%.4f", new_value))
redis.call('HINCRBYFLOAT', key, 'used_points', points)

redis.call('HSET', key, 'last_update', now)
redis.call('EXPIRE', key, ttl)

return tostring(new_value)
LUA;

        $config = config('points_config');
        $ttl = $config['redis_ttl'] ?? 86400 * 365;
        $redis->eval($lua, [$key, $points, $ttl, time()], 1);
    }

    /**
     * 冻结积分（用于兑换处理中）
     *
     * @param int $playerId 玩家ID
     * @param float $points 冻结积分数
     * @param string $remark 备注
     * @param array $extraData 额外数据（如订单ID）
     * @param bool $useTransaction 是否使用事务（默认true，嵌套调用时传false）
     * @return bool
     */
    public static function freezePoints(
        int $playerId,
        float $points,
        string $remark = '',
        array $extraData = [],
        bool $useTransaction = true
    ): bool {
        if ($points <= 0) {
            return false;
        }

        if ($useTransaction) {
            Db::beginTransaction();
        }

        try {
            // 1. 检查可用积分是否足够
            $playerPoints = PlayerPoints::where('player_id', $playerId)->first();

            if (!$playerPoints) {
                throw new Exception("玩家积分记录不存在");
            }

            if ($playerPoints->available_points < $points) {
                throw new Exception("可用积分不足");
            }

            // 记录变动前的积分
            $availableBefore = $playerPoints->available_points;
            $frozenBefore = $playerPoints->frozen_points;

            // 2. 使用乐观锁更新（不使用悲观锁，避免长时间锁表）
            $currentVersion = $playerPoints->version;

            // ✅ 使用 DB::raw() 进行数据库层面的原子计算，并添加积分足够检查
            $affected = PlayerPoints::where('id', $playerPoints->id)
                ->where('version', $currentVersion)
                ->where('available_points', '>=', $points)  // ✅ 确保积分足够（数据库层面检查）
                ->update([
                    'available_points' => Db::raw('available_points - ' . number_format($points, 4, '.', '')),
                    'frozen_points' => Db::raw('frozen_points + ' . number_format($points, 4, '.', '')),
                    'version' => $currentVersion + 1,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            if ($affected === 0) {
                throw new Exception("可用积分不足或乐观锁冲突");
            }

            // ✅ 新增：创建冻结记录（审计追踪）
            PlayerPointsRecord::create(array_merge([
                'player_id' => $playerId,
                'department_id' => $playerPoints->department_id,
                'type' => 2, // 兑换消耗类型（冻结是兑换流程的一部分）
                'source' => 'exchange',
                'points' => -$points, // 可用积分减少量（冻结转移，total_points不变）
                'points_before' => $availableBefore,
                'points_after' => $availableBefore - $points,
                'remark' => '[冻结] ' . $remark,
            ], $extraData));

            if ($useTransaction) {
                Db::commit();
            }

            // 3. 更新 Redis（MySQL 已成功提交，Redis 失败不影响数据一致性）
            try {
                self::freezePointsInRedis($playerId, $points);
            } catch (Exception $e) {
                // Redis 更新失败不影响业务（会从 MySQL 重新加载）
                self::log()->warning('[积分] Redis冻结失败（不影响数据一致性）', [
                    'player_id' => $playerId,
                    'error' => $e->getMessage(),
                ]);
            }

            self::log()->info('[积分] 冻结积分成功', [
                'player_id' => $playerId,
                'points' => $points,
                'remark' => $remark,
            ]);

            return true;

        } catch (Exception $e) {
            if ($useTransaction) {
                Db::rollBack();
            }

            self::log()->error('[积分] 冻结积分失败', [
                'player_id' => $playerId,
                'points' => $points,
                'error' => $e->getMessage(),
            ]);

            if (!$useTransaction) {
                throw $e;  // 嵌套调用时抛出异常
            }

            return false;
        }
    }

    /**
     * 解冻积分
     *
     * @param int $playerId 玩家ID
     * @param float $points 解冻积分数
     * @param bool $deduct 是否扣除（true=兑换成功扣除，false=兑换失败退回）
     * @param string $remark 备注
     * @param array $extraData 额外数据
     * @param bool $useTransaction 是否使用事务（默认true，嵌套调用时传false）
     * @return bool
     */
    public static function unfreezePoints(
        int $playerId,
        float $points,
        bool $deduct = true,
        string $remark = '',
        array $extraData = [],
        bool $useTransaction = true
    ): bool {
        if ($points <= 0) {
            return false;
        }

        if ($useTransaction) {
            Db::beginTransaction();
        }

        try {
            // 1. 获取玩家积分记录
            $playerPoints = PlayerPoints::where('player_id', $playerId)->first();

            if (!$playerPoints) {
                throw new Exception("玩家积分记录不存在");
            }

            if ($playerPoints->frozen_points < $points) {
                throw new Exception("冻结积分不足");
            }

            // 记录变动前的积分
            $frozenBefore = $playerPoints->frozen_points;
            $availableBefore = $playerPoints->available_points;
            $usedBefore = $playerPoints->used_points;

            // 2. 使用乐观锁更新（不使用悲观锁，避免长时间锁表）
            $currentVersion = $playerPoints->version;

            // ✅ 使用 DB::raw() 进行数据库层面的原子计算
            $updateData = [
                'frozen_points' => Db::raw('frozen_points - ' . number_format($points, 4, '.', '')),
                'version' => $currentVersion + 1,
                'updated_at' => date('Y-m-d H:i:s'),
            ];

            if ($deduct) {
                // 兑换成功：冻结 → 已使用
                $updateData['used_points'] = Db::raw('used_points + ' . number_format($points, 4, '.', ''));
            } else {
                // 兑换失败：冻结 → 可用
                $updateData['available_points'] = Db::raw('available_points + ' . number_format($points, 4, '.', ''));
            }

            $affected = PlayerPoints::where('id', $playerPoints->id)
                ->where('version', $currentVersion)
                ->where('frozen_points', '>=', $points)  // ✅ 确保冻结积分足够（数据库层面检查）
                ->update($updateData);

            if ($affected === 0) {
                throw new Exception("冻结积分不足或乐观锁冲突");
            }

            // ✅ 修复：始终创建记录（无论是扣除还是退回）
            if ($deduct) {
                // 兑换成功：冻结 → 已使用（这是最终扣除）
                PlayerPointsRecord::create(array_merge([
                    'player_id' => $playerId,
                    'department_id' => $playerPoints->department_id,
                    'type' => 2, // 兑换消耗
                    'source' => 'exchange',
                    'points' => -$points, // 负数表示扣除
                    'points_before' => $frozenBefore, // ✅ 记录冻结积分变化
                    'points_after' => $frozenBefore - $points,
                    'remark' => '[解冻-扣除] ' . $remark,
                ], $extraData));
            } else {
                // ✅ 新增：兑换失败，创建退回记录
                PlayerPointsRecord::create(array_merge([
                    'player_id' => $playerId,
                    'department_id' => $playerPoints->department_id,
                    'type' => 2, // 兑换消耗类型
                    'source' => 'exchange',
                    'points' => 0, // 退回不改变总积分
                    'points_before' => $availableBefore,
                    'points_after' => $availableBefore + $points,
                    'remark' => '[解冻-退回] ' . $remark,
                ], $extraData));
            }

            if ($useTransaction) {
                Db::commit();
            }

            // 4. 更新 Redis（MySQL 已成功提交，Redis 失败不影响数据一致性）
            try {
                self::unfreezePointsInRedis($playerId, $points, $deduct);
            } catch (Exception $e) {
                // Redis 更新失败不影响业务（会从 MySQL 重新加载）
                self::log()->warning('[积分] Redis解冻失败（不影响数据一致性）', [
                    'player_id' => $playerId,
                    'error' => $e->getMessage(),
                ]);
            }

            self::log()->info('[积分] 解冻积分成功', [
                'player_id' => $playerId,
                'points' => $points,
                'deduct' => $deduct,
                'remark' => $remark,
            ]);

            return true;

        } catch (Exception $e) {
            if ($useTransaction) {
                Db::rollBack();
            }

            self::log()->error('[积分] 解冻积分失败', [
                'player_id' => $playerId,
                'points' => $points,
                'error' => $e->getMessage(),
            ]);

            if (!$useTransaction) {
                throw $e;  // 嵌套调用时抛出异常
            }

            return false;
        }
    }

    /**
     * Redis 冻结积分
     */
    private static function freezePointsInRedis(int $playerId, float $points): void
    {
        $redis = Redis::connection()->client();
        $key = self::REDIS_KEY_PREFIX . $playerId;
        $points = round($points, 4);

        $lua = <<<'LUA'
local key = KEYS[1]
local points = tonumber(ARGV[1])
local ttl = tonumber(ARGV[2])
local now = ARGV[3]

local available = redis.call('HGET', key, 'available_points')
local frozen = redis.call('HGET', key, 'frozen_points')

available = (available == false) and 0 or (tonumber(available) or 0)
frozen = (frozen == false) and 0 or (tonumber(frozen) or 0)

redis.call('HSET', key, 'available_points', string.format("%.4f", math.max(0, available - points)))
redis.call('HINCRBYFLOAT', key, 'frozen_points', points)

redis.call('HSET', key, 'last_update', now)
redis.call('EXPIRE', key, ttl)

return 1
LUA;

        $config = config('points_config');
        $ttl = $config['redis_ttl'] ?? 86400 * 365;
        $redis->eval($lua, [$key, $points, $ttl, time()], 1);
    }

    /**
     * Redis 解冻积分
     */
    private static function unfreezePointsInRedis(int $playerId, float $points, bool $deduct): void
    {
        $redis = Redis::connection()->client();
        $key = self::REDIS_KEY_PREFIX . $playerId;
        $points = round($points, 4);

        $lua = <<<'LUA'
local key = KEYS[1]
local points = tonumber(ARGV[1])
local deduct = tonumber(ARGV[2])
local ttl = tonumber(ARGV[3])
local now = ARGV[4]

local available = redis.call('HGET', key, 'available_points')
local frozen = redis.call('HGET', key, 'frozen_points')
local used = redis.call('HGET', key, 'used_points')

available = (available == false) and 0 or (tonumber(available) or 0)
frozen = (frozen == false) and 0 or (tonumber(frozen) or 0)
used = (used == false) and 0 or (tonumber(used) or 0)

redis.call('HSET', key, 'frozen_points', string.format("%.4f", math.max(0, frozen - points)))

if deduct == 1 then
    redis.call('HINCRBYFLOAT', key, 'used_points', points)
else
    redis.call('HINCRBYFLOAT', key, 'available_points', points)
end

redis.call('HSET', key, 'last_update', now)
redis.call('EXPIRE', key, ttl)

return 1
LUA;

        $config = config('points_config');
        $ttl = $config['redis_ttl'] ?? 86400 * 365;
        $redis->eval($lua, [$key, $points, $deduct ? 1 : 0, $ttl, time()], 1);
    }

    /**
     * 检查积分是否足够
     *
     * @param int $playerId 玩家ID
     * @param float $points 需要的积分数
     * @return bool
     */
    public static function hasEnoughPoints(int $playerId, float $points): bool
    {
        $playerPoints = self::getPlayerPoints($playerId);
        return $playerPoints['available_points'] >= $points;
    }

    /**
     * 检查并记录今日获得积分（原子操作）
     *
     * ✅ 优化：使用 Lua 脚本原子性地检查+累加，防止并发超限
     *
     * @param int $playerId 玩家ID
     * @param float $newPoints 新增积分
     * @return bool true=累加成功，false=超限拒绝
     */
    public static function checkAndRecordDailyPoints(int $playerId, float $newPoints): bool
    {
        if ($newPoints <= 0) {
            return true;
        }

        $config = config('points_config');
        $dailyLimit = $config['daily_limit'] ?? 0;

        // 0 表示无限制
        if ($dailyLimit <= 0) {
            return true;
        }

        $redis = Redis::connection()->client();
        $key = 'gk_api:player_points_daily:' . date('Ymd') . ':' . $playerId;
        $ttl = 86400 * 2;  // 48小时

        // ✅ Lua 脚本：原子性地检查+累加
        $lua = <<<'LUA'
local key = KEYS[1]
local new_points = tonumber(ARGV[1])
local daily_limit = tonumber(ARGV[2])
local ttl = tonumber(ARGV[3])

-- 获取当前今日积分
local today_points = redis.call('GET', key)
if today_points == false then
    today_points = 0
else
    today_points = tonumber(today_points) or 0
end

-- 检查是否超限
if today_points + new_points > daily_limit then
    return {0, today_points}  -- 返回失败，当前今日积分
end

-- 累加并设置过期时间（INCRBYFLOAT 支持小数积分）
redis.call('INCRBYFLOAT', key, new_points)
redis.call('EXPIRE', key, ttl)

return {1, today_points + new_points}  -- 返回成功，累加后的今日积分
LUA;

        $result = $redis->eval($lua, [$key, $newPoints, $dailyLimit, $ttl], 1);

        if ($result[0] == 0) {
            // 超限
            self::log()->warning('[积分] 今日积分超限（原子检查）', [
                'player_id' => $playerId,
                'today_points' => $result[1],
                'new_points' => $newPoints,
                'daily_limit' => $dailyLimit,
            ]);

            return false;
        }

        // 成功累加
        return true;
    }

    /**
     * 积分转赠（原子双向操作）
     *
     * 在单一事务中扣除发送方积分、增加接收方积分，并各写一条记录：
     * - 发送方：TYPE_TRANSFER_OUT，points 为负
     * - 接收方：TYPE_TRANSFER_IN，points 为正，同步累加 total_points
     *
     * 防死锁：按 player_id 升序加锁，保证两个方向的并发转赠不会互相等待。
     *
     * @param int    $fromPlayerId     发送方玩家ID
     * @param int    $toPlayerId       接收方玩家ID
     * @param float  $points           转赠积分数
     * @param string $fromPlayerName   发送方名称（写入备注）
     * @param string $fromPlayerAccount 发送方账号（写入备注）
     * @param string $toPlayerName     接收方名称（写入备注）
     * @param string $toPlayerAccount  接收方账号（写入备注）
     * @return array ['from_available' => float, 'to_available' => float]
     * @throws Exception
     */
    public static function transferPoints(
        int    $fromPlayerId,
        int    $toPlayerId,
        float  $points,
        string $fromPlayerName,
        string $fromPlayerAccount,
        string $toPlayerName,
        string $toPlayerAccount
    ): array {
        if ($points <= 0) {
            throw new Exception('转赠积分必须大于0');
        }
        $points = round($points, 4);

        // 确保接收方积分记录存在（在事务外预创建，避免事务内创建引发死锁）
        $toPlayerInfo = self::getPlayerInfoCached($toPlayerId);
        if (!$toPlayerInfo) {
            throw new Exception('接收方玩家不存在');
        }
        $fromPlayerInfo = self::getPlayerInfoCached($fromPlayerId);
        if (!$fromPlayerInfo) {
            throw new Exception('发送方玩家不存在');
        }
        PlayerPoints::getOrCreate($toPlayerId, $toPlayerInfo['department_id']);
        PlayerPoints::getOrCreate($fromPlayerId, $fromPlayerInfo['department_id']);

        Db::beginTransaction();
        try {
            // 防死锁：按 player_id 升序加锁，同时读取数据（lockForUpdate 读取当前已提交行）
            if ($fromPlayerId < $toPlayerId) {
                $fromPoints = PlayerPoints::where('player_id', $fromPlayerId)->lockForUpdate()->first();
                $toPoints   = PlayerPoints::where('player_id', $toPlayerId)->lockForUpdate()->first();
            } else {
                $toPoints   = PlayerPoints::where('player_id', $toPlayerId)->lockForUpdate()->first();
                $fromPoints = PlayerPoints::where('player_id', $fromPlayerId)->lockForUpdate()->first();
            }

            if (!$fromPoints) {
                throw new Exception('发送方积分记录不存在');
            }
            if (!$toPoints) {
                throw new Exception('接收方积分记录不存在');
            }
            if ((float)$fromPoints->available_points < $points) {
                throw new Exception('可用积分不足');
            }

            $fromBefore = (float)$fromPoints->available_points;
            $toBefore   = (float)$toPoints->available_points;

            $pointsStr = number_format($points, 4, '.', '');

            // 扣除发送方
            PlayerPoints::where('id', $fromPoints->id)->update([
                'available_points' => Db::raw('available_points - ' . $pointsStr),
                'used_points'      => Db::raw('used_points + ' . $pointsStr),
                'version'          => $fromPoints->version + 1,
                'updated_at'       => date('Y-m-d H:i:s'),
            ]);

            // 增加接收方（total_points 同步累加，视为新入账）
            PlayerPoints::where('id', $toPoints->id)->update([
                'available_points' => Db::raw('available_points + ' . $pointsStr),
                'total_points'     => Db::raw('total_points + ' . $pointsStr),
                'version'          => $toPoints->version + 1,
                'updated_at'       => date('Y-m-d H:i:s'),
            ]);

            $recordCreatedAt = date('Y-m-d H:i:s');

            // 转出记录（保留 ID 供控制器返回 transferId）
            $fromRecord = PlayerPointsRecord::create([
                'player_id'     => $fromPlayerId,
                'department_id' => $fromPoints->department_id,
                'type'          => PlayerPointsRecord::TYPE_TRANSFER_OUT,
                'source'        => PlayerPointsRecord::SOURCE_TRANSFER,
                'points'        => -$points,
                'points_before' => $fromBefore,
                'points_after'  => $fromBefore - $points,
                'remark'        => "转赠给 {$toPlayerName}({$toPlayerAccount}) {$points}积分",
                'created_at'    => $recordCreatedAt,
            ]);

            // 转入记录
            PlayerPointsRecord::create([
                'player_id'     => $toPlayerId,
                'department_id' => $toPoints->department_id,
                'type'          => PlayerPointsRecord::TYPE_TRANSFER_IN,
                'source'        => PlayerPointsRecord::SOURCE_TRANSFER,
                'points'        => $points,
                'points_before' => $toBefore,
                'points_after'  => $toBefore + $points,
                'remark'        => "{$fromPlayerName}({$fromPlayerAccount}) 转赠 {$points}积分",
                'created_at'    => $recordCreatedAt,
            ]);

            Db::commit();

        } catch (Exception $e) {
            Db::rollBack();
            self::log()->error('[积分转赠] 失败', [
                'from' => $fromPlayerId,
                'to'   => $toPlayerId,
                'pts'  => $points,
                'err'  => $e->getMessage(),
            ]);
            throw $e;
        }

        // 事务提交后更新 Redis（失败不影响数据一致性，下次读时从 MySQL 加载）
        try {
            self::deductPointsFromRedis($fromPlayerId, $points);

            $redis  = Redis::connection()->client();
            $toKey  = self::REDIS_KEY_PREFIX . $toPlayerId;
            if ($redis->exists($toKey)) {
                $ttl = config('points_config.redis_ttl', 86400 * 365);
                $redis->hIncrByFloat($toKey, 'available_points', $points);
                $redis->hIncrByFloat($toKey, 'total_points', $points);
                $redis->hSet($toKey, 'last_update', time());
                $redis->expire($toKey, $ttl);
            }
        } catch (Exception $e) {
            self::log()->warning('[积分转赠] Redis更新失败（不影响数据一致性）', [
                'error' => $e->getMessage(),
            ]);
        }

        self::log()->info('[积分转赠] 成功', [
            'from' => $fromPlayerId,
            'to'   => $toPlayerId,
            'pts'  => $points,
        ]);

        $fromPoints = self::getPlayerPoints($fromPlayerId);
        $toPoints   = self::getPlayerPoints($toPlayerId);
        $fromNew = $fromPoints['available_points'];
        $toNew   = $toPoints['available_points'];

        // 推送积分弹窗（仅接收方需要收到推送）
        self::pushPointsPopup(
            $toPlayerId,
            'transfer_in',
            $points,
            $toNew,
            (float)($toPoints['total_points'] ?? 0),
            "{$fromPlayerName}({$fromPlayerAccount}) 转赠 {$points}积分"
        );

        return [
            'from_record_id' => $fromRecord->id,
            'created_at'     => $recordCreatedAt,
            'from_available' => $fromNew,
            'to_available'   => $toNew,
        ];
    }

    /**
     * 推送积分弹窗（WebSocket）
     *
     * 推送到玩家私有频道 player-{id}，客户端收到后弹出积分弹窗。
     * 消息结构（与 gk_admin 下珠赠送推送一致）：
     * - msg_type=player_points
     * - source=变动来源（transfer_in/steel_ball_gift 等）
     * - points=本次变动数
     * - available_points=变动后可用积分
     * - total_points=变动后总积分
     * - remark=弹窗文案
     *
     * 推送失败不影响业务，仅记录日志。
     *
     * @param int $playerId
     * @param string $source
     * @param float $points
     * @param float $availablePoints
     * @param float $totalPoints
     * @param string $remark
     * @return void
     */
    private static function pushPointsPopup(int $playerId, string $source, float $points, float $availablePoints, float $totalPoints, string $remark): void
    {
        try {
            \sendSocketMessage('player-' . $playerId, [
                'msg_type'         => 'player_points',
                'player_id'        => $playerId,
                'source'           => $source,
                'points'           => $points,
                'available_points' => $availablePoints,
                'total_points'     => $totalPoints,
                'remark'           => $remark,
                'timestamp'        => time(),
            ]);
        } catch (\Throwable $e) {
            self::log()->warning('[积分弹窗] ws推送失败', [
                'player_id' => $playerId,
                'source'    => $source,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    /**
     * @deprecated 已被 checkAndRecordDailyPoints() 替代（原子操作）
     */
    public static function checkDailyLimit(int $playerId, float $newPoints): bool
    {
        return self::checkAndRecordDailyPoints($playerId, $newPoints);
    }

    /**
     * @deprecated 已被 checkAndRecordDailyPoints() 替代（原子操作）
     */
    public static function recordDailyPoints(int $playerId, int $points): void
    {
        // 空方法，功能已合并到 checkAndRecordDailyPoints
    }

    /**
     * 检查 batch_id 是否重复
     *
     * @param string $batchId 批次ID
     * @return bool true=重复，false=未处理
     */
    private static function isDuplicateBatch(string $batchId): bool
    {
        if (empty($batchId)) {
            return false;
        }

        try {
            $redis = Redis::connection()->client();
            $key = 'gk_api:points_batch:' . $batchId;

            // 原子性占位（SET NX EX）：写入成功表示首次处理（非重复），写入失败表示 key 已存在（重复）
            // 避免 exists + setex 两步操作之间的 TOCTOU 竞态
            $claimed = $redis->set($key, time(), ['nx' => true, 'ex' => 86400]);
            if ($claimed !== false && $claimed !== null) {
                // 首次：占位成功，非重复批次
                return false;
            }

            // key 已存在：重复批次
            self::log()->info('[积分] 重复 batch_id，跳过', ['batch_id' => $batchId]);
            return true;
        } catch (\Throwable $e) {
            self::log()->error('[积分] 去重检查异常，放行', [
                'batch_id' => $batchId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * 标记 batch_id 已处理
     *
     * 设计说明：
     * - TTL 24小时（不是1小时）
     * - 原因：防止跨天重复累加（如果消息延迟24小时再到达）
     * - 内存占用：10万批次/天 × 100字节 ≈ 10MB（可接受）
     *
     * @param string $batchId 批次ID
     * @param float $pointsEarned 本批下級实际入账积分（供重复批次回读，见 getProcessedBatchPoints）
     * @return void
     */
    private static function markBatchAsProcessed(string $batchId, float $pointsEarned = 0.0): void
    {
        if (empty($batchId)) {
            return;
        }

        try {
            $redis = Redis::connection()->client();
            $key = 'gk_api:points_batch:' . $batchId;

            // 设置24小时过期
            $redis->setex($key, 86400, time());

            // 单独的积分Key：老Key的value是time()，不能混用（会把时间戳误读成巨额积分）
            $redis->setex('gk_api:points_batch_pts:' . $batchId, 86400, (string) $pointsEarned);

        } catch (Exception $e) {
            // 标记失败不影响业务（Redis 故障时仍能累加）
            self::log()->warning('[积分] 标记batch_id失败', [
                'batch_id' => $batchId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 回读批次首次处理时的实际入账积分
     *
     * 用途：消息部分失败重投时（积分已累加、推广未做完），重复批次分支
     * 据此返回首次的 points_earned，让推广积分能重试补做。
     * 无记录（老批次/从未入账）返回 0，不会误发推广。
     *
     * @param string $batchId 批次ID
     * @return float
     */
    private static function getProcessedBatchPoints(string $batchId): float
    {
        if (empty($batchId)) {
            return 0.0;
        }

        try {
            $redis = Redis::connection()->client();
            $val = $redis->get('gk_api:points_batch_pts:' . $batchId);

            return ($val === false || $val === null || $val === '') ? 0.0 : floatval($val);
        } catch (\Throwable $e) {
            self::log()->warning('[积分] 回读批次积分失败', [
                'batch_id' => $batchId,
                'error' => $e->getMessage(),
            ]);
            return 0.0;
        }
    }

    /**
     * 标记玩家为"需要同步"（批量延迟同步策略）
     *
     * 设计原因：
     * - 打码是高频操作（每秒可能上百次）
     * - Redis 实时累加（高性能，无压力）
     * - MySQL 批量更新（降低数据库压力）
     *
     * 工作原理：
     * - 使用 Redis ZSET 存储需要同步的玩家ID
     * - Score 为最后更新时间戳
     * - 定时任务每分钟批量同步一次
     *
     * @param int $playerId 玩家ID
     * @return void
     */
    private static function markPlayerAsDirty(int $playerId): void
    {
        try {
            $redis = Redis::connection()->client();
            $key = 'gk_api:player_points:dirty';
            $score = time();

            // ZADD 添加到有序集合（score=最后更新时间）
            // 如果已存在会更新 score，避免重复
            $redis->zAdd($key, $score, $playerId);

            // 设置过期时间（7天），防止 ZSET 无限增长
            // 正常情况下定时任务会清理，这是兜底
            $redis->expire($key, 86400 * 7);

        } catch (Exception $e) {
            // 标记失败不影响业务，只记录日志
            // 最坏情况：依赖 dailySummary() 每日同步
            self::log()->warning('[积分] 标记玩家为脏数据失败', [
                'player_id' => $playerId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 批量同步脏数据到 MySQL（定时任务调用）
     *
     * 执行频率：每分钟一次
     * 批量大小：每次最多 100 个玩家
     *
     * 性能优势：
     * - 高频打码时，100 个玩家可能产生 1000+ 次打码
     * - Redis 处理 1000+ 次写入（高性能）
     * - MySQL 只需 100 次 UPDATE（降低压力 10 倍以上）
     *
     * 数据一致性：
     * - 最大延迟 1 分钟
     * - Redis 故障时，MySQL 数据最多落后 1 分钟
     * - dailySummary() 每日全量同步兜底
     *
     * @param int $batchSize 每次同步的玩家数量
     * @return int 同步的玩家数
     */
    public static function syncDirtyPlayersToMySQL(int $batchSize = 500): int
    {
        $redis = Redis::connection()->client();
        $key = 'gk_api:player_points:dirty';
        $count = 0;

        try {
            self::log()->info('[积分同步] 开始批量同步脏数据');

            // 获取需要同步的玩家ID（按时间戳排序，最早的优先）
            // ZRANGE key 0 99 返回前100个
            $playerIds = $redis->zRange($key, 0, $batchSize - 1);

            if (empty($playerIds)) {
                self::log()->debug('[积分同步] 无需同步（无脏数据）');
                return 0;
            }

            self::log()->info('[积分同步] 找到脏数据玩家', [
                'count' => count($playerIds),
            ]);

            // ✅ 性能优化：批量查询所有玩家信息（避免N+1查询）
            $playerIdsInt = array_map('intval', $playerIds);
            $players = Player::whereIn('id', $playerIdsInt)
                ->select(['id', 'department_id'])
                ->get()
                ->keyBy('id');

            foreach ($playerIds as $playerId) {
                try {
                    $playerId = (int)$playerId;

                    // 从 Redis 读取最新积分
                    $redisPoints = self::getPlayerPoints($playerId);

                    if ($redisPoints['total_points'] <= 0 && $redisPoints['available_points'] <= 0) {
                        // 积分为 0，可能是新玩家还没打码，跳过
                        self::log()->debug('[积分同步] 跳过零积分玩家', [
                            'player_id' => $playerId,
                        ]);

                        // 从 dirty 集合中移除
                        $redis->zRem($key, $playerId);
                        continue;
                    }

                    // ✅ 从批量查询结果中获取玩家信息（避免单次查询）
                    $player = $players->get($playerId);
                    if (!$player) {
                        self::log()->warning('[积分同步] 玩家不存在，跳过', [
                            'player_id' => $playerId,
                        ]);

                        // 从 dirty 集合中移除
                        $redis->zRem($key, $playerId);
                        continue;
                    }

                    // 获取或创建 MySQL 记录
                    $playerPoints = PlayerPoints::getOrCreate($playerId, $player->department_id ?? 0);

                    // 使用乐观锁更新 MySQL（最多重试3次）
                    $maxRetries = 3;
                    $retryCount = 0;
                    $synced = false;

                    while ($retryCount < $maxRetries && !$synced) {
                        // ✅ 每次重试前重新读取 Redis 最新数据（防止丢失增量）
                        $redisPoints = self::getPlayerPoints($playerId);

                        // 每次重试前刷新模型数据
                        $playerPoints->refresh();
                        $currentVersion = $playerPoints->version;

                        $affected = PlayerPoints::where('id', $playerPoints->id)
                            ->where('version', $currentVersion)
                            ->update([
                                'total_points' => $redisPoints['total_points'],
                                'available_points' => $redisPoints['available_points'],
                                'frozen_points' => $redisPoints['frozen_points'],
                                'used_points' => $redisPoints['used_points'],
                                'version' => $currentVersion + 1,
                                'updated_at' => date('Y-m-d H:i:s'),
                            ]);

                        if ($affected > 0) {
                            $synced = true;
                            self::log()->debug('[积分同步] 同步成功', [
                                'player_id' => $playerId,
                                'total_points' => $redisPoints['total_points'],
                                'available_points' => $redisPoints['available_points'],
                                'retry_count' => $retryCount,
                            ]);

                            $count++;
                        } else {
                            $retryCount++;
                            if ($retryCount < $maxRetries) {
                                // 短暂延迟后重试（避免CPU空转）
                                usleep(10000); // 10ms
                            }
                        }
                    }

                    if ($synced) {
                        // 同步成功，从 dirty 集合中移除
                        $redis->zRem($key, $playerId);
                    } else {
                        // 达到最大重试次数仍失败
                        self::log()->warning('[积分同步] 乐观锁冲突超过最大重试次数', [
                            'player_id' => $playerId,
                            'max_retries' => $maxRetries,
                        ]);

                        // ⚠️ 检查是否长期失败（超过1小时的玩家）
                        $score = $redis->zScore($key, $playerId);
                        if ($score && (time() - $score) > 3600) {
                            // 超过1小时仍同步失败，记录告警并移除
                            self::log()->error('[积分同步] 玩家积分长期同步失败，已移除', [
                                'player_id' => $playerId,
                                'pending_time' => time() - $score,
                            ]);

                            $redis->zRem($key, $playerId);
                        }
                        // 否则保留在 dirty 集合，下次继续尝试
                        continue;
                    }

                } catch (Exception $e) {
                    self::log()->error('[积分同步] 同步玩家失败', [
                        'player_id' => $playerId,
                        'error' => $e->getMessage(),
                    ]);

                    // 失败的玩家不移除，下次继续尝试
                    // 但如果是数据错误（如玩家不存在），上面已经移除了
                }
            }

            self::log()->info('[积分同步] 批量同步完成', [
                'synced_count' => $count,
                'total_count' => count($playerIds),
            ]);

            return $count;

        } catch (Exception $e) {
            self::log()->error('[积分同步] 批量同步失败', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $count;
        }
    }

    // ========================================
    // 每日汇总
    // ========================================
    /**
     * SCAN 分批遍历 Redis Key（唯一使用原始 Redis 客户端 scan 的地方）
     *
     * 说明：pattern 匹配必须走 SCAN（KEYS 会阻塞线上），support\Redis 门面无扫描封装，
     * 故收口在此一处，其余地方一律复用。按批 yield，调用方可流式处理。
     *
     * ⚠️ ext-redis 语义：scan(&$iterator, $pattern, $count) 返回【本批 keys 数组】，
     * 游标经引用参数推进，遍历结束返回 false——不是 [cursor, keys] 形态
     * （早期代码按 [cursor, keys] 解析导致恒扫不到 Key，每日汇总一直为空）。
     *
     * @param string $pattern 如 gk_api:player_points:*
     * @param int $batchSize 每批数量
     * @return \Generator<string[]> 每批 Key 数组
     */
    private static function scanKeyBatches(string $pattern, int $batchSize = 500): \Generator
    {
        $redis = Redis::connection()->client();
        $iterator = null;

        while (($result = $redis->scan($iterator, $pattern, $batchSize)) !== false) {
            if ($result === null) {
                return;
            }

            // 兜底兼容 [cursor, keys] 形态的客户端（keys 必为数组，普通 Key 是字符串可安全区分）
            if (is_array($result) && count($result) === 2 && is_array($result[1] ?? null)) {
                [$iterator, $keys] = $result;
                if (!empty($keys)) {
                    yield array_values($keys);
                }
                if ($iterator == 0) {
                    return;
                }
                continue;
            }

            if (!empty($result)) {
                yield array_values($result);
            }
        }
    }

    /**
     * 扫描当日汇总 Key 对应的玩家ID列表（{prefix}{playerId} 形态的 Redis Key）
     *
     * @param string $keyPrefix 形如 gk_api:player_points_promote_daily:2026-11-24:
     * @return int[]
     */
    private static function scanDailyPlayerIds(string $keyPrefix): array
    {
        $playerIds = [];

        foreach (self::scanKeyBatches($keyPrefix . '*') as $keys) {
            foreach ($keys as $key) {
                $playerId = (int)substr($key, strlen($keyPrefix));
                if ($playerId > 0) {
                    $playerIds[] = $playerId;
                }
            }
        }

        return array_values(array_unique($playerIds));
    }

    /**
     * 每日汇总积分记录（定时任务调用）
     *
     * 功能：
     * 1. 统计昨天每个玩家获得的积分
     * 2. 插入汇总记录到 player_points_record
     * 3. 同步 Redis 数据到 MySQL
     *
     * @param string|null $date 汇总日期（默认昨天）
     * @return int 汇总的玩家数
     * @throws Exception
     */
    public static function dailySummary(?string $date = null): int
    {
        $date = $date ?? Carbon::yesterday()->toDateString();

        self::log()->info('[积分汇总] 开始每日汇总', [
            'date' => $date,
        ]);

        $count = 0;
        $totalPoints = 0;

        try {
            $redis = Redis::connection()->client();

            // 1. 扫描 Redis 获取当日有打码积分的玩家 ID
            // 以 player_points_betting_daily:{date}:* 为准，不依赖 updated_at
            // 原因：脏数据可能在午夜后才同步落库，导致 updated_at 变成今天而被遗漏
            $keyPrefix = 'gk_api:player_points_betting_daily:' . $date . ':';
            $playerIds = self::scanDailyPlayerIds($keyPrefix);

            if (empty($playerIds)) {
                self::log()->info('[积分汇总] 无打码积分玩家', ['date' => $date]);
                return 0;
            }

            self::log()->info('[积分汇总] 找到有打码积分的玩家', [
                'count' => count($playerIds),
                'date'  => $date,
            ]);

            // 2. 批量加载 MySQL 积分记录（避免 N+1）
            $playerPointsMap = PlayerPoints::query()
                ->whereIn('player_id', $playerIds)
                ->get()
                ->keyBy('player_id');

            // 3. 为每个玩家创建汇总记录
            foreach ($playerIds as $playerId) {
                try {
                    $batchId = "daily_{$date}_{$playerId}";

                    // 检查是否已存在汇总记录（防止重复执行）
                    if (PlayerPointsRecord::where('batch_id', $batchId)->exists()) {
                        self::log()->debug('[积分汇总] 跳过已汇总的玩家', [
                            'player_id' => $playerId,
                            'batch_id'  => $batchId,
                        ]);
                        continue;
                    }

                    // 从 Redis 读取当日打码积分
                    $bettingPoints = round(floatval($redis->get($keyPrefix . $playerId) ?: 0), 4);
                    if ($bettingPoints <= 0) {
                        continue;
                    }

                    // 从 Redis 获取实时积分余额
                    $redisPoints = self::getPlayerPoints($playerId);

                    // 获取或创建 MySQL 积分记录（取 department_id）
                    $playerPoints = $playerPointsMap->get($playerId);
                    if (!$playerPoints) {
                        $playerInfo = self::getPlayerInfoCached($playerId);
                        if (!$playerInfo) {
                            self::log()->warning('[积分汇总] 玩家不存在，跳过', ['player_id' => $playerId]);
                            continue;
                        }
                        $playerPoints = PlayerPoints::getOrCreate($playerId, $playerInfo['department_id']);
                    }

                    // 同步 Redis → MySQL（如有差异）
                    if ($redisPoints['total_points'] != $playerPoints->total_points ||
                        $redisPoints['available_points'] != $playerPoints->available_points) {

                        $currentVersion = $playerPoints->version;
                        $affected = PlayerPoints::where('id', $playerPoints->id)
                            ->where('version', $currentVersion)
                            ->update([
                                'total_points'     => $redisPoints['total_points'],
                                'available_points' => $redisPoints['available_points'],
                                'frozen_points'    => $redisPoints['frozen_points'],
                                'used_points'      => $redisPoints['used_points'],
                                'version'          => $currentVersion + 1,
                                'updated_at'       => date('Y-m-d H:i:s'),
                            ]);

                        if ($affected > 0) {
                            self::log()->debug('[积分汇总] 同步Redis到MySQL', [
                                'player_id'    => $playerId,
                                'total_points' => $redisPoints['total_points'],
                            ]);
                        } else {
                            self::log()->warning('[积分汇总] 乐观锁冲突，跳过同步', ['player_id' => $playerId]);
                        }
                    }

                    // 写入打码汇总记录（每日一条）
                    PlayerPointsRecord::query()->create([
                        'player_id'     => $playerId,
                        'department_id' => $playerPoints->department_id,
                        'type'          => PlayerPointsRecord::TYPE_BETTING_SUMMARY,
                        'source'        => PlayerPointsRecord::SOURCE_BETTING_SUMMARY,
                        'points'        => $bettingPoints,
                        'points_before' => max(0.0, round($redisPoints['available_points'] - $bettingPoints, 4)),
                        'points_after'  => $redisPoints['available_points'],
                        'remark'        => $date . ' 打码汇总',
                        'batch_id'      => $batchId,
                        'created_at'    => $date . ' 23:59:59',
                    ]);

                    $totalPoints += $bettingPoints;
                    $count++;

                    self::log()->info('[积分汇总] 写入打码汇总记录', [
                        'player_id'      => $playerId,
                        'betting_points' => $bettingPoints,
                        'batch_id'       => $batchId,
                    ]);

                } catch (Exception $e) {
                    self::log()->error('[积分汇总] 处理玩家失败', [
                        'player_id' => $playerId,
                        'error'     => $e->getMessage(),
                    ]);
                }
            }

            // 4. 推广积分每日汇总（与打码汇总同款：当日累加 Key → 每日一条 TYPE_PROMOTE_POINTS，
            //    不逐消息写流水，避免积分记录爆炸）
            $promotePrefix = 'gk_api:player_points_promote_daily:' . $date . ':';
            foreach (self::scanDailyPlayerIds($promotePrefix) as $playerId) {
                try {
                    $batchId = "promote_daily_{$date}_{$playerId}";

                    if (PlayerPointsRecord::where('batch_id', $batchId)->exists()) {
                        continue;
                    }

                    $promotePoints = round(floatval($redis->get($promotePrefix . $playerId) ?: 0), 4);
                    if ($promotePoints <= 0) {
                        continue;
                    }

                    $redisPoints = self::getPlayerPoints($playerId);
                    $departmentId = $playerPointsMap->get($playerId)?->department_id
                        ?? (self::getPlayerInfoCached($playerId)['department_id'] ?? 0);

                    PlayerPointsRecord::query()->create([
                        'player_id'     => $playerId,
                        'department_id' => $departmentId,
                        'type'          => PlayerPointsRecord::TYPE_PROMOTE_POINTS,
                        'source'        => PlayerPointsRecord::SOURCE_PROMOTE_POINTS,
                        'points'        => $promotePoints,
                        'points_before' => 0,
                        'points_after'  => $redisPoints['available_points'],
                        'remark'        => $date . ' 推廣積分匯總',
                        'batch_id'      => $batchId,
                        'created_at'    => $date . ' 23:59:59',
                    ]);

                    $totalPoints += $promotePoints;

                    self::log()->info('[积分汇总] 写入推广积分汇总记录', [
                        'player_id'     => $playerId,
                        'promote_points' => $promotePoints,
                        'batch_id'      => $batchId,
                    ]);
                } catch (Exception $e) {
                    self::log()->error('[积分汇总] 推广积分汇总失败', [
                        'player_id' => $playerId,
                        'error'     => $e->getMessage(),
                    ]);
                }
            }

            self::log()->info('[积分汇总] 每日汇总完成', [
                'date'         => $date,
                'player_count' => $count,
                'total_points' => $totalPoints,
            ]);

            return $count;

        } catch (Exception $e) {
            self::log()->error('[积分汇总] 汇总失败', [
                'date'  => $date,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    /**
     * 同步所有玩家的 Redis 数据到 MySQL
     *
     * 用途：定期同步确保 MySQL 数据准确
     *
     * ✅ 优化：分批处理，避免内存占用过高
     *
     * @param int $batchSize 每批处理数量
     * @return int 同步的玩家数
     */
    public static function syncAllPlayersToMySQL(int $batchSize = 100): int
    {
        self::log()->info('[积分同步] 开始同步所有玩家');

        $count = 0;
        $redis = Redis::connection()->client();
        $keyPattern = self::REDIS_KEY_PREFIX . '*';

        try {
            // ✅ SCAN 分批处理（复用 scanKeyBatches，不累积所有 key 到内存）
            foreach (self::scanKeyBatches($keyPattern, $batchSize) as $batch) {
                $count += self::processSyncBatch($batch, $redis);
            }

            self::log()->info('[积分同步] 同步完成', [
                'synced_count' => $count,
            ]);

            return $count;

        } catch (Exception $e) {
            self::log()->error('[积分同步] 同步失败', [
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * 处理一批同步任务
     *
     * @param array $keys Redis keys
     * @param mixed $redis Redis连接
     * @return int 同步成功的数量
     */
    private static function processSyncBatch(array $keys, $redis): int
    {
        $count = 0;

        // 提取有效玩家ID（Hash 存在才算）
        $playerIds = [];

        foreach ($keys as $key) {
            $playerId = (int)str_replace(self::REDIS_KEY_PREFIX, '', $key);
            if ($playerId > 0 && $redis->exists($key)) {
                $playerIds[] = $playerId;
            }
        }

        if (empty($playerIds)) {
            return 0;
        }

        // ✅ 批量查询所有玩家
        $players = Player::whereIn('id', $playerIds)
            ->select(['id', 'department_id'])
            ->get()
            ->keyBy('id');

        // 处理每个玩家
        foreach ($playerIds as $playerId) {
            try {
                $player = $players->get($playerId);
                if (!$player) {
                    self::log()->warning('[积分同步] 玩家不存在，跳过', [
                        'player_id' => $playerId,
                    ]);
                    continue;
                }

                // 获取或创建 MySQL 记录
                $playerPoints = PlayerPoints::getOrCreate($playerId, $player->department_id ?? 0);

                // 用 getPlayerPoints() 实时读取 Redis（而非批量预取的快照）
                // 原因：批量 hGetAll 是 T1 时刻的快照，save() 在 T3 执行时
                // 分钟同步可能已在 T2 写入更新数据（如玩家消费积分），
                // 快照会把已扣的 available_points 还回去，产生 ~1分钟的虚假积分
                $live = self::getPlayerPoints($playerId);

                // 乐观锁更新：version 匹配才写，避免覆盖并发事务的结果
                $currentVersion = $playerPoints->version;
                $affected = PlayerPoints::where('id', $playerPoints->id)
                    ->where('version', $currentVersion)
                    ->update([
                        // total_points/used_points 只增不减，用 max() 防止快照滞后回退
                        'total_points'     => max($playerPoints->total_points, $live['total_points']),
                        'available_points' => $live['available_points'],
                        'frozen_points'    => $live['frozen_points'],
                        'used_points'      => max($playerPoints->used_points, $live['used_points']),
                        'version'          => $currentVersion + 1,
                        'updated_at'       => date('Y-m-d H:i:s'),
                    ]);

                if ($affected === 0) {
                    self::log()->warning('[积分同步] 乐观锁冲突，跳过', ['player_id' => $playerId]);
                    continue;
                }

                $count++;

            } catch (Exception $e) {
                self::log()->error('[积分同步] 同步玩家失败', [
                    'player_id' => $playerId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $count;
    }
}
