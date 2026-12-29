<?php

namespace app\api\controller\web;

use app\exception\PlayerCheckException;
use app\model\LotteryTicket;
use app\model\LotteryTicketActivity;
use app\model\LotteryTicketBetProgress;
use app\model\LotteryTicketRecord;
use app\model\LotteryTicketVipConfig;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use support\Request;
use support\Response;
use Webman\RateLimiter\Annotation\RateLimiter;

class LotteryTicketController
{
    #[RateLimiter(limit: 10)]
    /**
     * 智能获取摸奖券活动（按优先级返回）
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function currentActivity(Request $request): Response
    {
        $player = checkPlayer();

        $getPrevious = (bool) $request->input('get_previous', false);  // 是否获取上期活动

        // 获取当前活动
        // ⭐ 门店范围过滤已在 getSmartActivity 内完成：范围外的活动视为不存在，
        //    不会遮挡低优先级活动，也不会被拿来做「上期活动」的 ID 边界
        $activity = self::getSmartActivity($player->department_id, true, $player);

        // ---------------------------------------- 上期活動 ----------------------------------------
        if ($getPrevious) {
            // 查询上期活动：比当前活动 ID 小的、最新的「玩家门店可见」已结束活动
            // ⭐ 只展示归属该玩家店家的活动（范围外的已结束活动跳过继续往前找）
            $activity = \app\service\LotteryTicketActivityService::getPreviousEndedActivity(
                $player->department_id,
                $player,
                $activity ? (int) $activity->id : null
            );
        }

        if (! $activity) {
            return apiFailResponse('success', [
                'has_activity' => false,
                'activity' => null
            ]);
        }

        return self::buildActivityResponse($activity, $player);
    }

    /**
     * 玩家所在门店是否落在活动的「参与门店」打码范围内
     *
     * 薄封装，口径见 \app\service\LotteryTicketActivityService::isActivityVisible
     * （无 scope = 全部可见 / 已结束活动同样按参与门店过滤 / 失败安全按可见处理）。
     */
    private static function isStoreInActivityScope(LotteryTicketActivity $activity, $player): bool
    {
        return \app\service\LotteryTicketActivityService::isActivityVisible($activity, $player);
    }

    /**
     * 智能获取活动（按优先级）
     *
     * 薄封装，口径见 \app\service\LotteryTicketActivityService::getCurrentActivity
     * （优先级：开奖中 > 待开奖 > 进行中 > 即将开始 > 已结束降级兜底；
     *   范围外的活动视为不存在，不遮挡低优先级活动与已结束兜底）。
     *
     * @param int $departmentId
     * @param bool $skipEnded 是否跳过已结束活动（获取最新活动）
     * @param mixed $player 玩家（用于门店范围过滤）；传 null 时不过滤
     * @return Builder|Model|null
     */
    private function getSmartActivity(int $departmentId, bool $skipEnded = false, $player = null): Builder|Model|null
    {
        return \app\service\LotteryTicketActivityService::getCurrentActivity($departmentId, $skipEnded, $player);
    }

    /**
     * 构建活动响应数据
     * @param LotteryTicketActivity $activity
     * @param $player
     * @return Response
     */
    private function buildActivityResponse(LotteryTicketActivity $activity, $player): Response
    {
        // 计算倒计时
        $countdown = self::calculateCountdown($activity);

        // 總摸獎券清單
        $ticketsAll = LotteryTicket::query()
            ->where('activity_id', $activity->id)
            ->where('player_id', $player->id)
            ->orderBy('id', 'desc')
            ->pluck('ticket_no')
            ->toArray();
        // ---------------------------------------- 打码进度 ----------------------------------------
        $betProgress = LotteryTicketBetProgress::query()
            ->where('activity_id', $activity->id)
            ->where('player_id', $player->id)
            ->where('vip_level_id', $player->vip_level_id ?? 0)
            ->first();

        $amountRequired = $betProgress->bet_amount_required ?? 0;
        $amountCurrent = $betProgress->current_bet_amount ?? 0;

        $vipConfig = LotteryTicketVipConfig::query()
            ->where('activity_id', $activity->id)
            ->where('vip_level_id', $player->vip_level_id ?? 0)
            ->where('status', 1)
            ->first();

        if (empty($betProgress)) {
            $amountRequired = $vipConfig->bet_amount_required ?? 0;
        }

        if ($vipConfig) {
            $betAmountFormatted = number_format((float)$vipConfig->bet_amount_required, 0, '.', ',');
            $ticketCount = (int)$vipConfig->ticket_count;
            $drawDesc = trans('ticket_kind_draw_desc_dynamic', [
                '{bet_amount}' => $betAmountFormatted,
                '{ticket_count}' => $ticketCount,
            ], 'message');
        } else {
            $drawDesc = trans('ticket_kind_draw_desc', [], 'message');
        }

        // ---------------------------------------- 中奖明细 / 总获奖金额 ----------------------------------------
        // 中奖单号与中奖金额合并为明细数组；一次查询同时产出明细与合计（原 pluck+sum 是两条查询）
        $winRecords = LotteryTicketRecord::query()
            ->where('activity_id', $activity->id)
            ->where('player_id', $player->id)
            ->where('prize_type', '!=', LotteryTicketRecord::PRIZE_TYPE_EMPTY)
            ->orderBy('id', 'desc')
            ->get(['ticket_no', 'prize_amount']);

        $ticketsWin = [];
        $amountPrize = 0;
        foreach ($winRecords as $winRecord) {
            $amountPrize += (float) $winRecord->prize_amount;
            $ticketsWin[] = [
                'ticket_no' => $winRecord->ticket_no,
                'prize_amount' => self::formatAmount((float) $winRecord->prize_amount),
            ];
        }

        // ---------------------------------------- 本期總派发獎金 ----------------------------------------
        // 全活动口径：本期中奖记录（排除未中奖）的奖金合计，与 amountPrize（个人口径）同源
        $totalDistributedPrize = LotteryTicketRecord::query()
            ->where('activity_id', $activity->id)
            ->where('prize_type', '!=', LotteryTicketRecord::PRIZE_TYPE_EMPTY)
            ->sum('prize_amount');
        // ---------------------------------------- 上期結果 ----------------------------------------
        $winners = 0;
        $array = [LotteryTicketActivity::STATUS_DRAWING, LotteryTicketActivity::STATUS_ENDED];

        if (in_array($activity->status, $array)) {
            $winners = LotteryTicketRecord::query()
                ->where('activity_id', $activity->id)
                ->where('prize_type', '!=', LotteryTicketRecord::PRIZE_TYPE_EMPTY)
                ->count();
        }

        return apiSuccessResponse('success', [
            'has_activity' => true,
            'activity' => [
                'id' => $activity->id,
                'name' => $activity->name,
                'description' => $activity->description,
                'draw_completed_at' => $activity->draw_completed_at,
                'total_prize_amount' => $activity->total_prize_amount,
                'distributed_prize_amount' => self::formatAmount((float) $totalDistributedPrize), // 本期總派发獎金
                'status' => $activity->status,
                'statusText' => self::getActivityStatusText($activity->status),
                'countdown' => $countdown,
                'winners' => $winners
            ],
            'tickets' => [
                'all' => $ticketsAll,
                'allCount' => count($ticketsAll),
                // 中奖明细：单号 + 金额一一对应，如 [{"ticket_no": "T001", "prize_amount": 100}]
                'win' => $ticketsWin,
                'winCount' => count($ticketsWin),
            ],
            'amountRequired' => self::formatAmount($amountRequired),
            'amountCurrent' => self::formatAmount($amountCurrent),
            'amountPrize' => self::formatAmount($amountPrize),
            'desc' => $drawDesc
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
                        'formatted' => self::formatCountdown($diff)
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
                        'formatted' => self::formatCountdown($diff)
                    ];
                }
                break;

            case LotteryTicketActivity::STATUS_PENDING_DRAW:
                // 待开奖，显示等待开奖提示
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
            LotteryTicketActivity::STATUS_PENDING_DRAW => '待開獎',
            LotteryTicketActivity::STATUS_DRAWING => '開獎中',
            LotteryTicketActivity::STATUS_ENDED => '已結束',
            LotteryTicketActivity::STATUS_CLOSED => '已關閉',
            default => '未知狀態',
        };
    }

    /**
     * 我的獎券
     *
     * 自動取得當前摸獎活動中玩家持有的未使用獎券號清單。
     * @return Response
     * @throws PlayerCheckException
     */
    public function myTickets(): Response
    {
        $player = checkPlayer();

        $activity = self::getSmartActivity($player->department_id, true, $player);

        if (! $activity) {
            return apiSuccessResponse('success', [
                'ticketNumbers' => [],
                'ticketCount' => 0,
                'validUntil' => null,
            ]);
        }

        $ticketNumbers = LotteryTicket::query()
            ->where('player_id', $player->id)
            ->where('activity_id', $activity->id)
            ->where('status', LotteryTicket::STATUS_UNUSED)
            ->orderBy('ticket_no', 'asc')
            ->pluck('ticket_no')
            ->toArray();

        return apiSuccessResponse('success', [
            'ticketNumbers' => $ticketNumbers,
            'ticketCount' => count($ticketNumbers),
            'validUntil' => $activity->end_time,
        ]);
    }

    #[RateLimiter(limit: 10)]
    /**
     * 中奖记录
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function winningRecords(Request $request): Response
    {
        $player = checkPlayer();

        $activityId = $request->input('activity_id');
        $scope      = $request->input('scope', 'mine'); // mine | all
        $page       = (int) $request->input('page', 1);
        $size       = min((int) $request->input('size', 20), 100);

        $query = LotteryTicketRecord::query()
            ->when($scope === 'mine', fn($q) => $q->where('player_id', $player->id))
            ->when(!empty($activityId), fn($q) => $q->where('activity_id', $activityId))
            ->when($scope === 'all', fn($q) => $q->with(['player:id,name,store_admin_id', 'player.storeAdmin:id,nickname']));

        $total   = $query->count();
        $records = $query->orderBy('prize_amount', 'desc')
            ->orderBy('created_at', 'desc')
            ->forPage($page, $size)
            ->get();

        $list = [];
        /** @var LotteryTicketRecord $record */
        foreach ($records as $record) {
            $item = [
                'id'             => $record->id,
                'activity_id'    => $record->activity_id,
                'activity_name'  => $record->activity_name,
                'ticket_no'      => $record->ticket_no,
                'prize_type'     => $record->prize_type,
                'prize_name'     => $record->prize_name,
                'prize_amount'   => self::formatAmount((float) $record->prize_amount),
                'status'         => $record->status,
                'granted_at'     => $record->granted_at,
                'distributed_at' => $record->distributed_at,
                'created_at'     => $record->created_at,
            ];

            if ($scope === 'all') {
                $playerName        = $record->player?->name ?? '';
                $item['player_id']   = $record->player_id;
                $item['player_name'] = self::maskPlayerName($playerName);
                $item['store_name']  = $record->player?->storeAdmin?->nickname ?? '';
            }

            $list[] = $item;
        }

        return apiSuccessResponse('success', [
            'records' => $list,
            'total'   => $total,
            'page'    => $page,
            'size'    => $size,
            'scope'   => $scope,
        ]);
    }

    #[RateLimiter(limit: 10)]
    /**
     * 打码进度
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function betProgress(Request $request): Response
    {
        $player     = checkPlayer();
        $activityId = $request->input('activity_id');

        if (empty($activityId)) {
            return apiFailResponse('activity_id 不能为空');
        }

        $activity = LotteryTicketActivity::query()
            ->where('id', $activityId)
            ->where('department_id', $player->department_id)
            ->first();

        if (!$activity) {
            return apiFailResponse('活动不存在或无权访问');
        }

        // ⭐ 门店范围过滤：活动对玩家门店不可见时，打码进度同样不可见，
        //   否则会出现「说没活动却显示进度」的矛盾
        if (! self::isStoreInActivityScope($activity, $player)) {
            return apiFailResponse('活动不存在或无权访问');
        }

        $query = LotteryTicketBetProgress::query()
            ->where('activity_id', $activityId)
            ->where('player_id', $player->id);

        if ($player->vip_level_id !== null) {
            $query->where('vip_level_id', $player->vip_level_id);
        } else {
            $query->whereNull('vip_level_id');
        }

        /** @var LotteryTicketBetProgress $betProgress */
        $betProgress = $query->first();

        if (!$betProgress) {
            $vipConfig = LotteryTicketVipConfig::query()
                ->where('activity_id', $activityId)
                ->where('vip_level_id', $player->vip_level_id ?: 0)
                ->where('status', 1)
                ->first();

            $betAmountRequired  = $vipConfig->bet_amount_required ?? 0;
            $ticketCountPerCycle = $vipConfig->ticket_count ?? 0;

            return apiSuccessResponse('success', [
                'activity_id'          => (int) $activityId,
                'player_id'            => $player->id,
                'vip_level_id'         => $player->vip_level_id,
                'bet_amount_required'  => self::formatAmount((float) $betAmountRequired),
                'current_bet_amount'   => 0,
                'progress_percent'     => 0.0,
                'remaining_bet_amount' => self::formatAmount((float) $betAmountRequired),
                'cycles_completed'     => 0,
                'total_tickets_issued' => 0,
                'ticket_count_per_cycle' => $ticketCountPerCycle,
                'total_bet_amount'     => 0,
                'updated_at'           => null,
            ]);
        }

        $currentCycleBet    = fmod((float) $betProgress->current_bet_amount, (float) $betProgress->bet_amount_required);
        $currentCyclePercent = $betProgress->bet_amount_required > 0
            ? ($currentCycleBet / $betProgress->bet_amount_required) * 100
            : 0;
        $currentCycleRemaining = max(0, $betProgress->bet_amount_required - $currentCycleBet);

        return apiSuccessResponse('success', [
            'activity_id'            => $betProgress->activity_id,
            'player_id'              => $betProgress->player_id,
            'vip_level_id'           => $betProgress->vip_level_id,
            'bet_amount_required'    => self::formatAmount((float) $betProgress->bet_amount_required),
            'current_bet_amount'     => self::formatAmount((float) $currentCycleBet),
            'progress_percent'       => $currentCyclePercent,
            'remaining_bet_amount'   => self::formatAmount((float) $currentCycleRemaining),
            'cycles_completed'       => $betProgress->cycles_completed,
            'total_tickets_issued'   => $betProgress->total_tickets_issued,
            'ticket_count_per_cycle' => $betProgress->ticket_count_per_cycle,
            'total_bet_amount'       => self::formatAmount((float) $betProgress->current_bet_amount),
            'updated_at'             => $betProgress->updated_at,
        ]);
    }

    /**
     * 玩家名称脱敏
     */
    private function maskPlayerName(string $name): string
    {
        if (empty($name)) {
            return '';
        }
        return mb_strlen($name) <= 2
            ? mb_substr($name, 0, 1) . '*'
            : mb_substr($name, 0, 1) . '***';
    }

    /**
     * 格式化金额显示（整数不显示小数位）
     * @param float $amount
     * @return float|int
     */
    private function formatAmount(float $amount): float|int
    {
        if (floor($amount) == $amount) {
            // 整数：返回整数类型
            return (int)$amount;
        } else {
            // 小数：保留两位小数
            return round($amount, 2);
        }
    }
}
