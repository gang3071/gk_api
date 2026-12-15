<?php

namespace app\api\controller\v1;

use app\exception\PlayerCheckException;
use app\model\LotteryTicket;
use app\model\LotteryTicketActivity;
use app\model\Player;
use app\model\PlayerDeliveryRecord;
use app\model\PlayerMoneyEditLog;
use app\model\PlayerPointsRecord;
use app\model\RedPacketActivity;
use app\model\RedPacketChance;
use app\model\RedPacketSlot;
use app\service\PlayerPointsService;
use app\service\WalletService;
use support\Db;
use support\Log;
use support\Request;
use support\Response;
use Throwable;

/**
 * 紅包牆玩家端 API
 */
class RedPacketController
{
    /**
     * 取得紅包牆狀態
     * 返回活動資訊 + 所有格子狀態（已領取格子顯示獎品，未領取格子只顯示狀態）
     *
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function wall(Request $request): Response
    {
        $player = checkPlayer();
        $activityId = intval($request->input('activity_id', 0));

        if ($activityId <= 0) {
            return jsonFailResponse('缺少 activity_id 參數', [], 400);
        }

        $activity = RedPacketActivity::where('id', $activityId)
            ->where('department_id', $player->department_id)
            ->where('status', RedPacketActivity::STATUS_ACTIVE)
            ->where(function ($q) {
                $q->whereNull('end_at')->orWhere('end_at', '>=', now());
            })
            ->first();

        if (!$activity) {
            return jsonFailResponse('活動不存在或已結束', [], 404);
        }

        // 格子列表（已領取的揭露獎品，未領取的隱藏）
        $slots = RedPacketSlot::where('activity_id', $activityId)
            ->orderBy('slot_index')
            ->get(['slot_index', 'status', 'prize_type', 'prize_value', 'prize_name', 'prize_image', 'claimed_player_id', 'claimed_at'])
            ->map(function ($slot) use ($player) {
                $data = [
                    'slot_index' => $slot->slot_index,
                    'status'     => $slot->status,
                ];
                if ($slot->status === RedPacketSlot::STATUS_CLAIMED) {
                    $data['prize_type']  = $slot->prize_type;
                    $data['prize_value'] = $slot->prize_value;
                    $data['prize_name']  = $slot->prize_name;
                    $data['prize_image'] = $slot->prize_image;
                    $data['is_mine']     = intval($slot->claimed_player_id) === $player->id;
                    $data['claimed_at']  = $slot->claimed_at;
                }
                return $data;
            })
            ->values()
            ->toArray();

        // 玩家剩餘機會數
        $remainingChances = RedPacketChance::where('activity_id', $activityId)
            ->where('player_id', $player->id)
            ->where('is_used', 0)
            ->count();

        return jsonSuccessResponse('success', [
            'activity' => [
                'id'                  => $activity->id,
                'name'                => $activity->name,
                'description'         => $activity->description ?? '',
                'banner_url'          => $activity->banner_url ?? '',
                'total_slots'         => $activity->total_slots,
                'claimed_count'       => $activity->claimed_count,
                'wager_per_chance'    => floatval($activity->wager_per_chance),
                'start_at'            => $activity->start_at,
                'end_at'              => $activity->end_at,
                'remaining_chances'   => $remainingChances,
            ],
            'slots' => $slots,
        ]);
    }

    /**
     * 查詢玩家在指定活動的剩餘機會數
     *
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function chances(Request $request): Response
    {
        $player = checkPlayer();
        $activityId = intval($request->input('activity_id', 0));

        if ($activityId <= 0) {
            return jsonFailResponse('缺少 activity_id 參數', [], 400);
        }

        $activity = RedPacketActivity::where('id', $activityId)
            ->where('department_id', $player->department_id)
            ->whereIn('status', [RedPacketActivity::STATUS_ACTIVE, RedPacketActivity::STATUS_ENDED])
            ->first(['id']);

        if (!$activity) {
            return jsonFailResponse('活動不存在', [], 404);
        }

        $remaining = RedPacketChance::where('activity_id', $activityId)
            ->where('player_id', $player->id)
            ->where('is_used', 0)
            ->count();

        $total = RedPacketChance::where('activity_id', $activityId)
            ->where('player_id', $player->id)
            ->count();

        return jsonSuccessResponse('success', [
            'remaining_chances' => $remaining,
            'total_chances'     => $total,
        ]);
    }

    /**
     * 玩家選包（領取指定格子）
     *
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function claim(Request $request): Response
    {
        $player = checkPlayer();
        $activityId = intval($request->input('activity_id', 0));
        $slotIndex  = intval($request->input('slot_index', 0));

        if ($activityId <= 0 || $slotIndex <= 0) {
            return jsonFailResponse('缺少必要參數', [], 400);
        }

        try {
            $result = Db::transaction(function () use ($player, $activityId, $slotIndex) {
                // 1. 驗證活動仍在進行中（無鎖，僅快速校驗）
                $activity = RedPacketActivity::where('id', $activityId)
                    ->where('department_id', $player->department_id)
                    ->where('status', RedPacketActivity::STATUS_ACTIVE)
                    ->where(function ($q) {
                        $q->whereNull('end_at')->orWhere('end_at', '>=', now());
                    })
                    ->first();

                if (!$activity) {
                    throw new \RuntimeException('活動不存在或已結束');
                }

                // 2. FOR UPDATE 鎖定一筆未使用機會（防止並發重複消耗）
                $chance = RedPacketChance::where('activity_id', $activityId)
                    ->where('player_id', $player->id)
                    ->where('is_used', 0)
                    ->lockForUpdate()
                    ->first();

                if (!$chance) {
                    throw new \RuntimeException('您目前沒有可用的選包機會');
                }

                // 3. FOR UPDATE 鎖定目標格子（防止並發重複領取）
                $slot = RedPacketSlot::where('activity_id', $activityId)
                    ->where('slot_index', $slotIndex)
                    ->lockForUpdate()
                    ->first();

                if (!$slot) {
                    throw new \RuntimeException('格子不存在');
                }

                if ($slot->status !== RedPacketSlot::STATUS_AVAILABLE) {
                    throw new \RuntimeException('此格子已被領取，請選擇其他格子');
                }

                $now = now()->toDateTimeString();

                // 4. 標記機會已使用
                $chance->is_used     = 1;
                $chance->used_slot_id = $slot->id;
                $chance->used_at     = $now;
                $chance->save();

                // 5. 標記格子已領取
                $slot->status            = RedPacketSlot::STATUS_CLAIMED;
                $slot->claimed_player_id = $player->id;
                $slot->claimed_at        = $now;
                $slot->save();

                // 6. 活動領取計數 +1
                RedPacketActivity::where('id', $activityId)->increment('claimed_count');

                // 7. 發放獎勵
                $rewardResult = $this->issueReward($player, $activity, $slot);

                return [
                    'prize_type'    => $slot->prize_type,
                    'prize_value'   => floatval($slot->prize_value),
                    'prize_name'    => $slot->prize_name,
                    'prize_image'   => $slot->prize_image,
                    'slot_index'    => $slot->slot_index,
                    'reward_detail' => $rewardResult,
                ];
            });

            // 積分獎勵：transaction 提交後推 WebSocket 彈窗
            if ($result['prize_type'] === RedPacketSlot::PRIZE_POINTS && !empty($result['reward_detail']['points_added'])) {
                $detail = $result['reward_detail'];
                try {
                    sendSocketMessage('player-' . $player->id, [
                        'msg_type'         => 'player_points',
                        'player_id'        => $player->id,
                        'source'           => PlayerPointsRecord::SOURCE_RED_PACKET,
                        'points'           => $detail['points_added'],
                        'available_points' => $detail['available_points'],
                        'total_points'     => $detail['total_points'],
                        'remark'           => '紅包牆積分獎勵',
                        'timestamp'        => time(),
                    ]);
                } catch (Throwable $e) {
                    Log::warning('[RedPacket] WebSocket 推送積分彈窗失敗', [
                        'player_id' => $player->id,
                        'error'     => $e->getMessage(),
                    ]);
                }
            }

            return jsonSuccessResponse('恭喜領取成功！', $result);

        } catch (\RuntimeException $e) {
            return jsonFailResponse($e->getMessage(), [], 400);
        } catch (Throwable $e) {
            Log::error('[RedPacket] 選包失敗', [
                'player_id'   => $player->id,
                'activity_id' => $activityId,
                'slot_index'  => $slotIndex,
                'error'       => $e->getMessage(),
            ]);
            return jsonFailResponse('系統繁忙，請稍後再試', [], 500);
        }
    }

    // ── 私有方法 ──────────────────────────────────────────────────────────────

    /**
     * 根據獎品類型發放獎勵
     * 在 DB transaction 內呼叫，外部統一回滾
     *
     * @return array 額外描述資訊（提供給前端顯示）
     */
    private function issueReward(Player $player, RedPacketActivity $activity, RedPacketSlot $slot): array
    {
        switch ($slot->prize_type) {

            case RedPacketSlot::PRIZE_BALANCE:
                return $this->issueBalance($player, $activity, $slot);

            case RedPacketSlot::PRIZE_POINTS:
                return $this->issuePoints($player, $activity, $slot);

            case RedPacketSlot::PRIZE_LOTTERY_TICKET:
                return $this->issueLotteryTickets($player, $activity, $slot);

            case RedPacketSlot::PRIZE_PHYSICAL:
            case RedPacketSlot::PRIZE_EMPTY:
                return [];

            default:
                return [];
        }
    }

    /**
     * 發放餘額獎勵（Lua 原子加款 + 帳變記錄）
     */
    private function issueBalance(Player $player, RedPacketActivity $activity, RedPacketSlot $slot): array
    {
        $amount = floatval($slot->prize_value);
        if ($amount <= 0) {
            return [];
        }

        $beforeBalance = WalletService::getBalance($player->id);
        $afterBalance  = WalletService::add($player->id, $amount);
        $tradeno      = date('YmdHis') . rand(10000, 99999);
        $remark       = "紅包牆活動「{$activity->name}」獎勵";

        $log = new PlayerMoneyEditLog();
        $log->player_id    = $player->id;
        $log->department_id = $player->department_id;
        $log->type         = PlayerMoneyEditLog::TYPE_INCREASE;
        $log->action       = PlayerMoneyEditLog::RED_PACKET_REWARD;
        $log->tradeno      = $tradeno;
        $log->currency     = $player->currency ?? 'TWD';
        $log->money        = $amount;
        $log->inmoney      = $amount;
        $log->remark       = $remark;
        $log->user_id      = 0;
        $log->user_name    = trans('system_automatic', [], 'message');
        $log->save();

        $delivery = new PlayerDeliveryRecord();
        $delivery->player_id     = $player->id;
        $delivery->department_id = $player->department_id;
        $delivery->target        = $log->getTable();
        $delivery->target_id     = $log->id;
        $delivery->type          = PlayerDeliveryRecord::TYPE_RED_PACKET_REWARD;
        $delivery->source        = 'red_packet';
        $delivery->amount        = $amount;
        $delivery->amount_before = $beforeBalance;
        $delivery->amount_after  = $afterBalance;
        $delivery->tradeno       = $tradeno;
        $delivery->remark        = $remark;
        $delivery->save();

        return ['new_balance' => $afterBalance];
    }

    /**
     * 發放積分獎勵
     */
    private function issuePoints(Player $player, RedPacketActivity $activity, RedPacketSlot $slot): array
    {
        $points = floatval($slot->prize_value);
        if ($points <= 0) {
            return [];
        }

        $result = PlayerPointsService::addPoints(
            $player->id,
            $points,
            PlayerPointsRecord::TYPE_RED_PACKET,
            PlayerPointsRecord::SOURCE_RED_PACKET,
            "紅包牆活動「{$activity->name}」積分獎勵"
        );

        return [
            'points_added'     => $points,
            'total_points'     => $result['total_points'] ?? 0,
            'available_points' => $result['available_points'] ?? 0,
        ];
    }

    /**
     * 發放摸獎券
     */
    private function issueLotteryTickets(Player $player, RedPacketActivity $activity, RedPacketSlot $slot): array
    {
        $totalCount = max(1, intval($slot->prize_value));

        $expiredAt = $activity->end_at
            ? date('Y-m-d H:i:s', min(strtotime($activity->end_at), strtotime('+30 days')))
            : date('Y-m-d H:i:s', strtotime('+30 days'));

        $now = now()->toDateTimeString();

        // 嘗試取得有效摸獎券活動並鎖定（使用循序券號系統）
        $lotteryActivity = LotteryTicketActivity::where('department_id', $player->department_id)
            ->whereIn('status', [
                LotteryTicketActivity::STATUS_NOT_STARTED,
                LotteryTicketActivity::STATUS_ONGOING,
                LotteryTicketActivity::STATUS_PENDING_DRAW,
                LotteryTicketActivity::STATUS_DRAWING,
            ])
            ->orderBy('id', 'desc')
            ->lockForUpdate()
            ->first(['id', 'current_ticket_no', 'max_ticket_no']);

        if ($lotteryActivity) {
            $startNo  = intval($lotteryActivity->current_ticket_no);
            $maxNo    = intval($lotteryActivity->max_ticket_no ?? 1000000);
            $issueCount = min($totalCount, $maxNo - $startNo);

            if ($issueCount > 0) {
                $rows = [];
                for ($i = 0; $i < $issueCount; $i++) {
                    $rows[] = [
                        'player_id'     => $player->id,
                        'department_id' => $player->department_id,
                        'activity_id'   => $lotteryActivity->id,
                        'ticket_no'     => str_pad($startNo + $i, 6, '0', STR_PAD_LEFT),
                        'status'        => LotteryTicket::STATUS_UNUSED,
                        'source'        => LotteryTicket::SOURCE_ACTIVITY,
                        'expired_at'    => $expiredAt,
                        'created_at'    => $now,
                        'updated_at'    => $now,
                    ];
                }
                Db::table('lottery_ticket')->insert($rows);
                LotteryTicketActivity::where('id', $lotteryActivity->id)
                    ->increment('current_ticket_no', $issueCount);

                return ['tickets_issued' => $issueCount];
            }
        }

        // 無活躍摸獎券活動或活動券號已滿：發放 activity_id=0 的預留票
        // 使用 random_int()（cryptographically secure）避免 rand() 的可預測性
        $rows = [];
        for ($i = 0; $i < $totalCount; $i++) {
            $rows[] = [
                'player_id'     => $player->id,
                'department_id' => $player->department_id,
                'activity_id'   => 0,
                'ticket_no'     => str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT),
                'status'        => LotteryTicket::STATUS_UNUSED,
                'source'        => LotteryTicket::SOURCE_ACTIVITY,
                'expired_at'    => $expiredAt,
                'created_at'    => $now,
                'updated_at'    => $now,
            ];
        }
        Db::table('lottery_ticket')->insert($rows);

        return ['tickets_issued' => $totalCount];
    }
}
