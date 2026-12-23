<?php

namespace app\api\controller\v1;

use app\exception\PlayerCheckException;
use app\model\LotteryTicket;
use app\model\LotteryTicketActivity;
use app\model\LotteryTicketBetProgress;
use app\model\LotteryTicketPrizeLevel;
use app\model\LotteryTicketRecord;
use app\model\LotteryTicketVipConfig;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Respect\Validation\Exceptions\AllOfException;
use Respect\Validation\Validator as v;
use support\Request;
use support\Response;
use Webman\RateLimiter\Annotation\RateLimiter;

/**
 * 摸奖券玩家端API
 */
class LotteryTicketController
{
    /**
     * 格式化金额显示（整数不显示小数位）
     * @param float $amount
     * @return float|int
     */
    private function formatAmount(float $amount): float|int
    {
        // 判断是否为整数
        if (floor($amount) == $amount) {
            // 整数：返回整数类型
            return (int)$amount;
        } else {
            // 小数：保留两位小数
            return round($amount, 2);
        }
    }

    #[RateLimiter(limit: 10)]
    /**
     * 智能获取摸奖券活动（按优先级返回）
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function getCurrentActivity(Request $request): Response
    {
        $player = checkPlayer();

        // ✅ 获取参数
        $skipEnded = (bool) $request->input('skip_ended', false);     // 是否跳过已结束活动
        $getPrevious = (bool) $request->input('get_previous', false); // 是否获取上期活动

        // ✅ 如果明确要获取上期活动
        if ($getPrevious) {
            // 1. 先获取当前活动（智能优先级，跳过已结束的活动）
            // ⭐ 门店范围过滤已在 getSmartActivity 内完成：范围外的活动视为不存在，
            //    也不会被拿来做「上期活动」的 ID 边界
            $currentActivity = $this->getSmartActivity($player->department_id, true, $player);

            // 2. 查询上期活动：比当前活动ID小的、最新的已结束活动
            $query = LotteryTicketActivity::query()
                ->where('department_id', $player->department_id)
                ->where('status', LotteryTicketActivity::STATUS_ENDED)
                ->orderBy('id', 'desc'); // 按ID降序

            // 如果有当前活动，上期活动必须比它ID小
            if ($currentActivity) {
                $query->where('id', '<', $currentActivity->id);
            }

            $activity = $query->first();

            if (!$activity) {
                return jsonSuccessResponse('success', [
                    'has_activity' => false,
                    'activity' => null,
                    'message' => '暂无上期活动'
                ]);
            }

            // ⭐ 门店范围过滤
            if (!$this->isStoreInActivityScope($activity, $player)) {
                return jsonSuccessResponse('success', [
                    'has_activity' => false,
                    'activity' => null,
                    'message' => '暂无上期活动'
                ]);
            }

            return $this->buildActivityResponse($activity, $player);
        }

        // ✅ 默认逻辑：智能获取活动（按优先级）
        // ⭐ 门店范围过滤在 getSmartActivity 内完成：范围外的活动视为不存在，
        //    不会遮挡低优先级活动，更不会把「上一期已结束活动」的降级兜底顶掉
        $activity = $this->getSmartActivity($player->department_id, $skipEnded, $player);

        if (!$activity) {
            return jsonSuccessResponse('success', [
                'has_activity' => false,
                'activity' => null
            ]);
        }

        // 构建活动响应数据
        return $this->buildActivityResponse($activity, $player);
    }

    /**
     * 玩家所在门店是否落在活动的「参与门店」打码范围内
     *
     * 口径（与发券链路一致，见 \app\service\LotteryTicketWagerScopeService::isInScope）：
     * - scope 未配置（无记录）→ 视为全部门店可见，保持存量活动零变化
     * - 配置了 department 范围 → 玩家 store_admin_id 必须命中，否则该活动对玩家不可见
     * - 只看「参与门店」维度；打码来源（machine_category / game_platform）只决定哪些打码计入门槛，
     *   不影响活动本身是否展示给玩家
     *
     * 失败安全：读取 scope 异常时按「可见」处理，宁可多显示也不要让玩家看不到本该参与的活动。
     *
     * @param LotteryTicketActivity $activity
     * @param $player
     * @return bool
     */
    private function isStoreInActivityScope(LotteryTicketActivity $activity, $player): bool
    {
        // ⭐ 已结束的活动（上期）不过滤：属于历史展示，与「我的券 / 中奖记录」同一口径。
        //   打码范围只决定「能不能参与」，不该决定「能不能看历史」。
        //   否则范围外的门店会从「能看到上期」变成「啥也没有」，丢掉 getSmartActivity 优先级5 的降级兜底。
        if ((int) $activity->status === LotteryTicketActivity::STATUS_ENDED) {
            return true;
        }

        return \app\service\LotteryTicketWagerScopeService::isStoreVisible(
            (int) $activity->id,
            $player->store_admin_id !== null ? (int) $player->store_admin_id : null
        );
    }

    /**
     * 同一优先级内挑选第一个「玩家门店可见」的活动
     *
     * ⭐ 范围外的活动视为不存在：跳过后继续看下一个候选 / 更低优先级。
     *   否则一个范围外的新活动会把「上一期已结束活动」的降级兜底整个遮挡掉，
     *   玩家端就只剩「当前没有摸奖券活动」。
     *
     * @param Builder $query 已按状态排好序的活动查询
     * @param mixed $player 玩家；传 null 时不过滤
     * @return LotteryTicketActivity|null
     */
    private function pickVisibleActivity(Builder $query, $player): ?LotteryTicketActivity
    {
        foreach ($query->get() as $candidate) {
            if ($player === null || $this->isStoreInActivityScope($candidate, $player)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * 智能获取活动（按优先级）
     * ✅ 去除缓存，保证玩家获取最新活动状态
     * ✅ 增加异常处理，防止数据库异常导致雪崩
     * @param int $departmentId
     * @param bool $skipEnded 是否跳过已结束活动（获取最新活动）
     * @param mixed $player 玩家（用于门店范围过滤）；传 null 时不过滤
     * @return Builder|Model|null
     */
    private function getSmartActivity(int $departmentId, bool $skipEnded = false, $player = null): Builder|Model|null
    {
        try {
            // 优先级1: 开奖中的活动
            $activity = $this->pickVisibleActivity(LotteryTicketActivity::query()
                ->where('department_id', $departmentId)
                ->where('status', LotteryTicketActivity::STATUS_DRAWING)
                ->orderBy('id', 'desc'), $player);

            if (!$activity) {
                // 优先级2: 待开奖的活动（活动已结束，等待开奖）
                $activity = $this->pickVisibleActivity(LotteryTicketActivity::query()
                    ->where('department_id', $departmentId)
                    ->where('status', LotteryTicketActivity::STATUS_PENDING_DRAW)
                    ->orderBy('id', 'desc'), $player);
            }

            if (!$activity) {
                // 优先级3: 进行中的活动（打码中）
                $activity = $this->pickVisibleActivity(LotteryTicketActivity::query()
                    ->where('department_id', $departmentId)
                    ->where('status', LotteryTicketActivity::STATUS_ONGOING)
                    ->orderBy('id', 'desc'), $player);
            }

            if (!$activity) {
                // 优先级4: 即将开始的活动（7天内）
                $activity = $this->pickVisibleActivity(LotteryTicketActivity::query()
                    ->where('department_id', $departmentId)
                    ->where('status', LotteryTicketActivity::STATUS_NOT_STARTED)
                    ->where('start_time', '<=', date('Y-m-d H:i:s', strtotime('+7 days')))
                    ->orderBy('id', 'desc'), $player);
            }
            // ✅ 优先级5: 已结束的活动（降级展示，避免空白）
            // 当没有任何活跃活动时，展示最近结束的活动，让用户查看历史记录
            // ⭐ 已结束活动不做门店范围过滤（历史展示口径，见 isStoreInActivityScope）
            if (!$activity && !$skipEnded) {
                $activity = LotteryTicketActivity::query()
                    ->where('department_id', $departmentId)
                    ->where('status', LotteryTicketActivity::STATUS_ENDED)
                    ->orderBy('id', 'desc')
                    ->first();
            }

            return $activity;

        } catch (\Exception $e) {
            // ✅ 异常处理：记录日志，返回null，不影响主流程
            \support\Log::error('[摸奖券] 智能活动查询失败', [
                'department_id' => $departmentId,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);

            // 降级：返回null
            return null;
        }
    }

    /**
     * 构建活动响应数据（优化版）
     * @param LotteryTicketActivity $activity
     * @param $player
     * @return Response
     */
    private function buildActivityResponse(LotteryTicketActivity $activity, $player): Response
    {
        // 优化1: 奖品等级缓存（1小时，活动期间不变）
        $cacheKey = "lottery_activity:{$activity->id}:prize_levels";
        $prizeLevels = \support\Cache::get($cacheKey);

        if ($prizeLevels === null) {
            $prizeLevels = LotteryTicketPrizeLevel::query()
                ->where('activity_id', $activity->id)
                ->orderBy('level_rank')
                ->select(['level_rank', 'level_name', 'prize_amount', 'prize_count'])
                ->get()
                ->map(function ($level) {
                    return [
                        'level_rank' => $level->level_rank,
                        'level_name' => $level->level_name,
                        'prize_amount' => $this->formatAmount((float)$level->prize_amount),
                        'prize_count' => $level->prize_count,
                    ];
                })
                ->toArray();

            \support\Cache::set($cacheKey, $prizeLevels, 3600);
        }

        // 优化1.5: VIP配置缓存（1小时，活动期间不变）
        $vipConfigCacheKey = "lottery_activity:{$activity->id}:vip_configs";
        $vipConfigs = \support\Cache::get($vipConfigCacheKey);

        if ($vipConfigs === null) {
            $vipConfigs = \app\model\LotteryTicketVipConfig::query()
                ->with('vipLevel:id,name') // ✅ 修正：使用 name 字段而不是 level
                ->where('activity_id', $activity->id)
                ->where('status', 1) // 只返回启用的配置
                ->orderBy('vip_level_id')
                ->get()
                ->map(function ($config) {
                    return [
                        'vip_level_id' => $config->vip_level_id,
                        'vip_level_name' => $config->vipLevel ? $config->vipLevel->name : ('VIP' . $config->vip_level_id), // ✅ 修正：使用 name 属性
                        'bet_amount_required' => $this->formatAmount((float) $config->bet_amount_required),
                        'ticket_count' => $config->ticket_count,
                    ];
                })
                ->toArray();

            \support\Cache::set($vipConfigCacheKey, $vipConfigs, 3600);
        }

        // 优化2: 合并奖券统计查询（2次COUNT合并为1次）
        $ticketStats = LotteryTicket::query()
            ->selectRaw('
                COUNT(CASE WHEN status IN (0,1,3,4) THEN 1 END) as total_count,
                COUNT(CASE WHEN status = 3 THEN 1 END) as win_count
            ')
            ->where('activity_id', $activity->id)
            ->where('player_id', $player->id)
            ->first();

        $myTicketCount = $ticketStats->total_count ?? 0;
        $myWinCount = $ticketStats->win_count ?? 0;

        // ✅ 获取玩家在当期活动的总获奖金额（包含未发放的中奖金额）
        $myTotalPrizeAmount = LotteryTicketRecord::query()
            ->where('activity_id', $activity->id)
            ->where('player_id', $player->id)
            ->where('prize_type', '!=', LotteryTicketRecord::PRIZE_TYPE_EMPTY) // 排除未中奖的记录
            ->sum('prize_amount');

        // ✅ 获取玩家的VIP配置（基础打码量和发券数）
        $vipConfig = \app\model\LotteryTicketVipConfig::query()
            ->where('activity_id', $activity->id)
            ->where('vip_level_id', $player->vip_level_id ?? 0)
            ->where('status', 1)
            ->first();

        // 如果没有找到VIP配置，使用默认值
        $baseBetAmount = $vipConfig ? $vipConfig->bet_amount_required : 0;
        $baseTicketCount = $vipConfig ? $vipConfig->ticket_count : 0;

        // ✅ 获取玩家打码进度（处理vip_level_id可能为null的情况）
        $query = LotteryTicketBetProgress::query()
            ->where('activity_id', $activity->id)
            ->where('player_id', $player->id);

        // ✅ 处理vip_level_id为null的情况
        if ($player->vip_level_id !== null) {
            $query->where('vip_level_id', $player->vip_level_id);
        } else {
            $query->whereNull('vip_level_id');
        }
        /** @var LotteryTicketBetProgress $betProgress */
        $betProgress = $query->first();

        // 如果有打码进度记录，使用记录中的数据；否则返回基础配置
        if ($betProgress) {
            // ✅ 计算当前周期内的打码进度（对基础打码量取模）
            $currentCycleBetAmount = fmod((float) $betProgress->current_bet_amount, (float) $betProgress->bet_amount_required);
            $currentCyclePercent = $betProgress->bet_amount_required > 0
                ? ($currentCycleBetAmount / $betProgress->bet_amount_required) * 100
                : 0;
            $currentCycleRemaining = max(0, $betProgress->bet_amount_required - $currentCycleBetAmount);

            $progress = [
                'bet_amount_required' => $this->formatAmount((float) $betProgress->bet_amount_required),
                'current_bet_amount' => $this->formatAmount((float) $betProgress->current_bet_amount),  // ✅ 当前周期打码量
                'progress_percent' => (float) $currentCyclePercent,      // ✅ 当前周期进度百分比
                'remaining_bet_amount' => $this->formatAmount((float) $currentCycleRemaining), // ✅ 当前周期剩余打码量
                'cycles_completed' => $betProgress->cycles_completed,
                'total_tickets_issued' => $betProgress->total_tickets_issued,
                'ticket_count_per_cycle' => $betProgress->ticket_count_per_cycle,
                'total_bet_amount' => $this->formatAmount((float) $betProgress->current_bet_amount), // ✅ 累计总打码量
            ];
        } else {
            // 没有打码进度记录，返回初始状态（使用VIP配置的基础值）
            $progress = [
                'bet_amount_required' => $this->formatAmount((float) $baseBetAmount),
                'current_bet_amount' => 0,
                'progress_percent' => 0.00,
                'remaining_bet_amount' => $this->formatAmount((float) $baseBetAmount),
                'cycles_completed' => 0,
                'total_tickets_issued' => 0,
                'ticket_count_per_cycle' => $baseTicketCount,
                'total_bet_amount' => 0, // ✅ 累计总打码量
            ];
        }

        // 计算倒计时
        $countdown = $this->calculateCountdown($activity);

        return jsonSuccessResponse('success', [
            'has_activity' => true,
            'activity' => [
                'id' => $activity->id,
                'name' => $activity->name,
                'description' => $activity->description,
                'cover_image' => $activity->cover_image,
                'start_time' => $activity->start_time,
                'end_time' => $activity->end_time,
                'status' => $activity->status,
                'status_text' => $this->getActivityStatusText($activity->status),
                'my_ticket_count' => $myTicketCount,
                'my_win_count' => $myWinCount,
                'my_total_prize_amount' => $this->formatAmount((float)$myTotalPrizeAmount), // ✅ 我的总获奖金额
                'countdown' => $countdown,

                // ✅ 开奖状态（线下摇球，无ball_result字段）
                'has_drawn' => in_array($activity->status, [
                    LotteryTicketActivity::STATUS_DRAWING,
                    LotteryTicketActivity::STATUS_ENDED,
                ]),

                // ✅ 直播相关（只在直播中时返回播放地址）
                'stream_name' => $activity->live_url ?? null,  // ⭐ 流名称（备用）
                'play_urls' => $this->generatePlayUrls($activity->live_url, $activity->live_status ?? 0),  // ⭐ 完整播放地址（仅直播中时生成）
                'live_status' => $activity->live_status ?? 0,
                'live_status_text' => $this->getLiveStatusText($activity->live_status ?? 0),

                // ✅ 中奖总人数（已开奖时显示）
                'total_winners' => in_array($activity->status, [
                    LotteryTicketActivity::STATUS_DRAWING,
                    LotteryTicketActivity::STATUS_ENDED,
                ])
                    ? LotteryTicketRecord::where('activity_id', $activity->id)->count()
                    : 0,
            ],
            'prize_levels' => $prizeLevels,
            'vip_configs' => $vipConfigs,
            'bet_progress' => $progress,
        ]);
    }

    /**
     * 计算倒计时
     * @param LotteryTicketActivity $activity
     * @return array|null
     */
    private function calculateCountdown(LotteryTicketActivity $activity): ?array
    {
        $now = time();

        switch ($activity->status) {
            case LotteryTicketActivity::STATUS_NOT_STARTED:
                // 距离开始时间
                $targetTime = strtotime($activity->start_time);
                $diff = $targetTime - $now;

                if ($diff > 0) {
                    return [
                        'type' => 'start',
                        'label' => '距離活動開始',
                        'seconds' => $diff,
                        'formatted' => $this->formatCountdown($diff)
                    ];
                }
                break;

            case LotteryTicketActivity::STATUS_ONGOING:
                // 距离结束时间
                $targetTime = strtotime($activity->end_time);
                $diff = $targetTime - $now;

                if ($diff > 0) {
                    return [
                        'type' => 'end',
                        'label' => '距離活動結束',
                        'seconds' => $diff,
                        'formatted' => $this->formatCountdown($diff)
                    ];
                }
                break;

            case LotteryTicketActivity::STATUS_PENDING_DRAW:
                // ⭐ 待开奖，显示等待开奖提示
                return [
                    'type' => 'pending_draw',
                    'label' => '等待開獎',
                    'seconds' => 0,
                    'formatted' => '等待開獎中'
                ];

            case LotteryTicketActivity::STATUS_DRAWING:
                // 开奖中，无倒计时
                return [
                    'type' => 'drawing',
                    'label' => '開獎進行中',
                    'seconds' => 0,
                    'formatted' => '開獎中'
                ];

            case LotteryTicketActivity::STATUS_ENDED:
                // 已结束，无倒计时
                return [
                    'type' => 'ended',
                    'label' => '活動已結束',
                    'seconds' => 0,
                    'formatted' => '已結束'
                ];
        }

        return null;
    }

    /**
     * 格式化倒计时
     * @param int $seconds
     * @return string
     */
    private function formatCountdown(int $seconds): string
    {
        $days = floor($seconds / 86400);
        $hours = floor(($seconds % 86400) / 3600);
        $minutes = floor(($seconds % 3600) / 60);

        if ($days > 0) {
            return sprintf('%d天%02d時%02d分', $days, $hours, $minutes);
        } elseif ($hours > 0) {
            return sprintf('%02d時%02d分', $hours, $minutes);
        } else {
            return sprintf('%02d分', $minutes);
        }
    }

    /**
     * 获取活动状态文本
     * @param int $status
     * @return string
     */
    private function getActivityStatusText(int $status): string
    {
        return match($status) {
            LotteryTicketActivity::STATUS_NOT_STARTED => '即將開始',
            LotteryTicketActivity::STATUS_ONGOING => '進行中',
            LotteryTicketActivity::STATUS_PENDING_DRAW => '待開獎',  // ⭐ 新增
            LotteryTicketActivity::STATUS_DRAWING => '開獎中',
            LotteryTicketActivity::STATUS_ENDED => '已結束',
            LotteryTicketActivity::STATUS_CLOSED => '已關閉',
            default => '未知狀態',
        };
    }

    /**
     * 生成完整的直播播放地址（只在直播中时生成）
     * @param string|null $streamName 流名称
     * @param int $liveStatus 直播状态
     * @return array|null
     */
    private function generatePlayUrls(?string $streamName, int $liveStatus): ?array
    {
        // ✅ 只在直播中（live_status = 1）时才返回播放地址
        if ($liveStatus !== LotteryTicketActivity::LIVE_STATUS_ONGOING) {
            return [
                'webrtc' => '', // 推荐：超低延迟 <1秒
                'flv' => '',       // 备选：HTTP-FLV
                'hls' => '',       // 备选：HLS（兼容性好）
                'expire_time' => '',
                'expire_timestamp' => '',
                'region' => '', // CN（大陆）或 Global（全球）
                'license' => '',
                'license_key' => '',
            ];
        }

        if (empty($streamName)) {
            return [
                'webrtc' => '', // 推荐：超低延迟 <1秒
                'flv' => '',       // 备选：HTTP-FLV
                'hls' => '',       // 备选：HLS（兼容性好）
                'expire_time' => '',
                'expire_timestamp' => '',
                'region' => '', // CN（大陆）或 Global（全球）
                'license' => '',
                'license_key' => '',
            ];
        }

        try {
            // ⭐ 自动根据 APP_ENV 选择线路（传 null）
            // - APP_ENV=pro: 走海外线路（useCnDomain=false）
            // - APP_ENV=其他: 走大陆线路（useCnDomain=true）
            $urls = generateLotteryLiveUrls(1, $streamName, 30, null);

            return [
                'webrtc' => $urls['webrtc'], // 推荐：超低延迟 <1秒
                'flv' => $urls['flv'],       // 备选：HTTP-FLV
                'hls' => $urls['hls'],       // 备选：HLS（兼容性好）
                'expire_time' => $urls['expire_time'],
                'expire_timestamp' => $urls['expire_timestamp'],
                'region' => $urls['region'], // CN（大陆）或 Global（全球）
                'license' => $urls['license'] ?? '', // 播放器 License URL
                'license_key' => $urls['license_key'] ?? '', // 播放器 License Key
            ];
        } catch (\Exception $e) {
            // 生成播放地址失败时记录日志
            \support\Log::warning('生成摸奖券直播播放地址失败', [
                'stream_name' => $streamName,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * 获取直播状态文本
     * @param int $status
     * @return string
     */
    private function getLiveStatusText(int $status): string
    {
        return match($status) {
            LotteryTicketActivity::LIVE_STATUS_NOT_STARTED => '未開播',
            LotteryTicketActivity::LIVE_STATUS_ONGOING => '直播中',
            LotteryTicketActivity::LIVE_STATUS_ENDED => '已結束',
            default => '未開播',
        };
    }

    #[RateLimiter(limit: 10)]
    /**
     * 获取我的奖券列表
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function myTickets(Request $request): Response
    {
        $player = checkPlayer();
        $data = $request->all();

        $validator = v::key('activity_id', v::intVal()->setName('活动ID'))
            ->key('page', v::intVal()->setName('页码'), false)
            ->key('size', v::intVal()->setName('每页数量'), false);

        try {
            $validator->assert($data);
        } catch (AllOfException $e) {
            return jsonFailResponse(getValidationMessages($e));
        }

        // ✅ 验证活动访问权限
        $activity = LotteryTicketActivity::query()
            ->where('id', $data['activity_id'])
            ->where('department_id', $player->department_id)
            ->first();

        if (!$activity) {
            return jsonFailResponse('活动不存在或无权访问');
        }

        $page = $data['page'] ?? 1;
        $size = min($data['size'] ?? 20, 100);

        // ✅ COUNT查询（不包含JOIN）
        $total = LotteryTicket::query()
            ->where('activity_id', $data['activity_id'])
            ->where('player_id', $player->id)
            ->whereIn('status', [
                LotteryTicket::STATUS_UNUSED,  // 未使用
                LotteryTicket::STATUS_USED,    // 已使用（包含中奖和未中奖）
                LotteryTicket::STATUS_EXPIRED  // 已过期
            ])
            ->count();

        // ✅ 数据查询（包含JOIN和排序）
        // ✅ 排序规则：中奖的奖券排在前面，按中奖金额降序，未中奖的按创建时间倒序
        $tickets = LotteryTicket::query()
            ->where('lottery_ticket.activity_id', $data['activity_id'])
            ->where('lottery_ticket.player_id', $player->id)
            ->whereIn('lottery_ticket.status', [
                LotteryTicket::STATUS_UNUSED,
                LotteryTicket::STATUS_USED,
                LotteryTicket::STATUS_EXPIRED
            ])
            ->with(['winningRecord']) // 预加载中奖记录关联
            ->leftJoin('lottery_ticket_record', 'lottery_ticket.id', '=', 'lottery_ticket_record.ticket_id')
            ->select('lottery_ticket.*', 'lottery_ticket_record.prize_amount as record_prize_amount')
            ->orderByRaw('CASE WHEN lottery_ticket_record.id IS NOT NULL THEN 0 ELSE 1 END') // 中奖的排前面
            ->orderByRaw('lottery_ticket_record.prize_amount DESC') // 中奖的按金额降序（大奖在前）
            ->orderBy('lottery_ticket.created_at', 'desc') // 最后按创建时间倒序
            ->forPage($page, $size)
            ->get();

        $list = [];
        foreach ($tickets as $ticket) {
            // ✅ 优化：直接使用预加载的关联数据，无需再查询
            $winningRecord = $ticket->winningRecord;
            $isWinning = !empty($winningRecord);

            $list[] = [
                'id' => $ticket->id,
                'ticket_no' => $ticket->ticket_no,
                'source' => $ticket->source,
                'source_text' => $this->getSourceText($ticket->source),
                'status' => $ticket->status,
                'status_text' => $this->getStatusText($ticket->status),
                'is_winning' => $isWinning,  // ✅ 通过预加载的中奖记录判断
                'prize_type' => $winningRecord->prize_type ?? null,
                'prize_name' => $winningRecord->prize_name ?? '',
                'prize_amount' => $this->formatAmount((float)($winningRecord->prize_amount ?? 0)),
                'issued_at' => $ticket->issued_at,
                'used_at' => $ticket->used_at,
                'expired_at' => $ticket->expired_at,
                'created_at' => $ticket->created_at,
            ];
        }

        return jsonSuccessResponse('success', [
            'tickets' => $list,
            'total' => $total,
            'page' => $page,
            'size' => $size,
        ]);
    }

    /**
     * 获取奖券来源文本（✅ 已统一为字符串类型）
     */
    private function getSourceText(string $source): string
    {
        return match ($source) {
            LotteryTicket::SOURCE_RECHARGE => '充值赠送',
            LotteryTicket::SOURCE_MANUAL => '手动发放',
            LotteryTicket::SOURCE_ACTIVITY => '活动赠送',
            'betting' => '打码获得',  // 兼容旧数据
            default => '未知来源',
        };
    }

    /**
     * 获取奖券状态文本（✅ 已统一常量）
     */
    private function getStatusText(int $status): string
    {
        return match ($status) {
            LotteryTicket::STATUS_UNUSED => '未使用',
            LotteryTicket::STATUS_USED => '已使用',
            LotteryTicket::STATUS_EXPIRED => '已过期',
            default => '未知',
        };
    }

    #[RateLimiter(limit: 10)]
    /**
     * 获取中奖记录
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function winningRecords(Request $request): Response
    {
        $player = checkPlayer();
        $data = $request->all();

        $validator = v::key('activity_id', v::intVal()->setName('活动ID'), false)
            ->key('page', v::intVal()->setName('页码'), false)
            ->key('size', v::intVal()->setName('每页数量'), false)
            ->key('scope', v::in(['all', 'mine'])->setName('查询范围'), false);

        try {
            $validator->assert($data);
        } catch (AllOfException $e) {
            return jsonFailResponse(getValidationMessages($e));
        }

        $page = $data['page'] ?? 1;
        $size = min($data['size'] ?? 20, 100);
        $scope = $data['scope'] ?? 'mine'; // 默认只查询当前玩家

        $query = LotteryTicketRecord::query()
            ->when($scope === 'mine', function ($query) use ($player) {
                // 只查询当前玩家的中奖记录
                $query->where('player_id', $player->id);
            })
            ->when(!empty($data['activity_id']), function ($query) use ($data) {
                $query->where('activity_id', $data['activity_id']);
            })
            ->when($scope === 'all', function ($query) {
                // 查询所有记录时，预加载玩家信息及店家信息
                $query->with(['player:id,name,store_admin_id', 'player.storeAdmin:id,nickname']);
            });

        $total = $query->count();
        // ✅ 排序规则：按中奖金额降序（大奖在前），同金额按创建时间倒序
        $records = $query->orderBy('prize_amount', 'desc')
            ->orderBy('created_at', 'desc')
            ->forPage($page, $size)
            ->get();

        $list = [];
        /** @var LotteryTicketRecord $record */
        foreach ($records as $record) {
            $item = [
                'id' => $record->id,
                'activity_id' => $record->activity_id,
                'activity_name' => $record->activity_name,
                'ticket_no' => $record->ticket_no,
                'prize_type' => $record->prize_type,
                'prize_name' => $record->prize_name,
                'prize_amount' => $this->formatAmount((float)$record->prize_amount),
                'status' => $record->status,
                'status_text' => $this->getRecordStatusText($record->status),
                'granted_at' => $record->granted_at,
                'distributed_at' => $record->distributed_at,
                'created_at' => $record->created_at,
            ];

            // 当查询所有记录时，包含玩家信息（脱敏处理）和店名
            if ($scope === 'all') {
                $item['player_id'] = $record->player_id;
                // 玩家名称脱敏
                $playerName = $record->player?->name ?? '';
                $item['player_name'] = $this->maskPlayerName($playerName);
                // 店名
                $item['store_name'] = $record->player?->storeAdmin?->nickname ?? '';
            }

            $list[] = $item;
        }

        return jsonSuccessResponse('success', [
            'records' => $list,
            'total' => $total,
            'page' => $page,
            'size' => $size,
            'scope' => $scope,
        ]);
    }

    /**
     * 获取中奖记录状态文本
     */
    private function getRecordStatusText(int $status): string
    {
        return match ($status) {
            LotteryTicketRecord::STATUS_PENDING => '待发放',
            LotteryTicketRecord::STATUS_CLAIMED => '已发放',
            LotteryTicketRecord::STATUS_EXPIRED => '已过期',
            LotteryTicketRecord::STATUS_CANCELLED => '已取消',
            LotteryTicketRecord::STATUS_PROCESSING => '发放中',
            LotteryTicketRecord::STATUS_FAILED => '发放失败',
            default => '未知',
        };
    }

    /**
     * 玩家名称脱敏处理
     */
    private function maskPlayerName(string $name): string
    {
        if (empty($name)) {
            return '';
        }

        $nameLength = mb_strlen($name);
        if ($nameLength <= 2) {
            // 1-2个字：显示第1个字 + *，如 "张*"
            return mb_substr($name, 0, 1) . '*';
        } else {
            // 3个字及以上：显示第1个字 + ***，如 "王***"
            return mb_substr($name, 0, 1) . '***';
        }
    }

    #[RateLimiter(limit: 10)]
    /**
     * 获取打码进度
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function betProgress(Request $request): Response
    {
        $player = checkPlayer();
        $data = $request->all();

        $validator = v::key('activity_id', v::intVal()->setName('活动ID'));

        try {
            $validator->assert($data);
        } catch (AllOfException $e) {
            return jsonFailResponse(getValidationMessages($e));
        }

        // ✅ 验证活动访问权限
        $activity = LotteryTicketActivity::query()
            ->where('id', $data['activity_id'])
            ->where('department_id', $player->department_id)
            ->first();

        if (!$activity) {
            return jsonFailResponse(trans('lottery_activity_not_found', [], 'message'));
        }

        // ⭐ 门店范围过滤：活动对玩家门店不可见时，打码进度同样不可见，
        //   否则会出现「current-activity 说没活动，bet-progress 却有进度」的矛盾
        if (!$this->isStoreInActivityScope($activity, $player)) {
            return jsonFailResponse(trans('lottery_activity_not_found', [], 'message'));
        }

        // ✅ 处理vip_level_id可能为null的情况
        $query = LotteryTicketBetProgress::query()
            ->where('activity_id', $data['activity_id'])
            ->where('player_id', $player->id);

        if ($player->vip_level_id !== null) {
            $query->where('vip_level_id', $player->vip_level_id);
        } else {
            $query->whereNull('vip_level_id');
        }
        /** @var LotteryTicketBetProgress $betProgress */
        $betProgress = $query->first();

        // ✅ 如果没有打码进度记录，返回初始状态（从活动配置获取打码要求）
        if (!$betProgress) {
            // 获取该玩家 VIP 等级对应的打码配置
            $vipConfig = LotteryTicketVipConfig::query()
                ->where('activity_id', $data['activity_id'])
                ->where('vip_level_id', $player->vip_level_id ?: 0)
                ->first();

            // 如果没有配置，使用活动默认配置
            $betAmountRequired = $vipConfig ? $vipConfig->bet_amount_required : $activity->bet_amount_required;
            $ticketCountPerCycle = $vipConfig ? $vipConfig->tickets_per_round : $activity->tickets_per_round;

            return jsonSuccessResponse('success', [
                'activity_id' => $data['activity_id'],
                'player_id' => $player->id,
                'vip_level_id' => $player->vip_level_id,
                'bet_amount_required' => $this->formatAmount((float)($betAmountRequired ?? 0)),
                'current_bet_amount' => 0,
                'progress_percent' => 0,
                'remaining_bet_amount' => $this->formatAmount((float)($betAmountRequired ?? 0)),
                'cycles_completed' => 0,
                'total_tickets_issued' => 0,
                'ticket_count_per_cycle' => $ticketCountPerCycle ?? 0,
                'total_bet_amount' => 0, // ✅ 累计总打码量
                'status' => 0, // 0 = 未开始
                'updated_at' => null,
            ]);
        }

        // ✅ 计算当前周期内的打码进度（对基础打码量取模）
        $currentCycleBetAmount = fmod((float) $betProgress->current_bet_amount, (float) $betProgress->bet_amount_required);
        $currentCyclePercent = $betProgress->bet_amount_required > 0
            ? ($currentCycleBetAmount / $betProgress->bet_amount_required) * 100
            : 0;
        $currentCycleRemaining = max(0, $betProgress->bet_amount_required - $currentCycleBetAmount);

        return jsonSuccessResponse('success', [
            'activity_id' => $betProgress->activity_id,
            'player_id' => $betProgress->player_id,
            'vip_level_id' => $betProgress->vip_level_id,
            'bet_amount_required' => $this->formatAmount((float)$betProgress->bet_amount_required),
            'current_bet_amount' => $this->formatAmount((float)$betProgress->current_bet_amount),       // ✅ 当前周期打码量
            'progress_percent' => $currentCyclePercent,            // ✅ 当前周期进度百分比
            'remaining_bet_amount' => $this->formatAmount((float)$currentCycleRemaining),      // ✅ 当前周期剩余打码量
            'cycles_completed' => $betProgress->cycles_completed,
            'total_tickets_issued' => $betProgress->total_tickets_issued,
            'ticket_count_per_cycle' => $betProgress->ticket_count_per_cycle,
            'total_bet_amount' => $this->formatAmount((float)$betProgress->current_bet_amount), // ✅ 累计总打码量
            'status' => $betProgress->status,
            'updated_at' => $betProgress->updated_at,
        ]);
    }
}
