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
use app\service\LotteryTicketWagerScopeService;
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
        $player   = checkPlayer();
        $page     = max(1, intval($request->input('page', 1)));
        $pageSize = 30;

        // 由服務端根據玩家門店自動查找對應進行中活動，客戶端無需傳 activity_id
        $activity = $this->findActiveActivityForPlayer($player);

        if (!$activity) {
            return jsonFailResponse('目前沒有進行中的紅包牆活動', [], 404);
        }

        $activityId = $activity->id;
        $totalSlots = $activity->total_slots;
        $totalPages = $totalSlots > 0 ? (int)ceil($totalSlots / $pageSize) : 1;

        // 格子列表分頁（每頁 30 筆，按 slot_index 排序）
        $slots = RedPacketSlot::where('activity_id', $activityId)
            ->orderBy('slot_index')
            ->forPage($page, $pageSize)
            ->get(['slot_index', 'status', 'prize_type', 'prize_value', 'prize_name', 'prize_image', 'claimed_player_id', 'claimed_at'])
            ->map(function ($slot) use ($player) {
                $data = [
                    'slot_index' => $slot->slot_index,
                    'status'     => $slot->status,
                ];
                if ($slot->status === RedPacketSlot::STATUS_CLAIMED) {
                    $data['prize_type']  = $slot->prize_type;
                    // 摸奖券为张数，返回时去掉小数点只保留整数
                    $data['prize_value'] = intval($slot->prize_value);
                    $data['prize_name']  = $slot->prize_name;
                    $data['prize_image'] = $slot->prize_image;
                    $data['is_mine']     = intval($slot->claimed_player_id) === $player->id;
                    $data['claimed_at']  = $slot->claimed_at;
                }
                return $data;
            })
            ->values()
            ->toArray();

        // 玩家剩餘機會數（僅統計此活動的未使用次數，活動已結束時次數已在 endActivity 中刪除）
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
                'total_slots'         => $totalSlots,
                'claimed_count'       => $activity->claimed_count,
                'wager_per_chance'    => floatval($activity->wager_per_chance),
                'start_at'            => $activity->start_at,
                'end_at'              => $activity->end_at,
                'remaining_chances'   => $remainingChances,
            ],
            'slots'       => $slots,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => $totalPages,
        ]);
    }

    /**
     * 查詢玩家在當前門店進行中活動的可用紅包機會總數，同時返回進行中活動資訊
     * 用於首頁角標顯示與活動入口展示
     *
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function availableChances(Request $request): Response
    {
        $player = checkPlayer();

        // 查找玩家門店對應的進行中活動
        $activity = $this->findActiveActivityForPlayer($player);

        if (!$activity) {
            return jsonSuccessResponse('success', [
                'has_active_activity' => false,
                'available_chances'   => 0,
                'activity'            => null,
            ]);
        }

        // 統計玩家在該活動的可用機會數
        $available = RedPacketChance::where('activity_id', $activity->id)
            ->where('player_id', $player->id)
            ->where('is_used', 0)
            ->count();

        return jsonSuccessResponse('success', [
            'has_active_activity' => true,
            'available_chances'   => $available,
            'activity'            => [
                'id'               => $activity->id,
                'name'             => $activity->name,
                'banner_url'       => $activity->banner_url ?? '',
                'total_slots'      => $activity->total_slots,
                'claimed_count'    => $activity->claimed_count,
                'wager_per_chance' => floatval($activity->wager_per_chance),
                'start_at'         => $activity->start_at,
                'end_at'           => $activity->end_at,
            ],
        ]);
    }

    /**
     * 查詢指定活動的介紹（description）
     *
     * 從 wall() 的 activity.description 單獨拆出的輕量接口：
     * 前端帶 activity_id 直接取該活動的介紹文案，無需拉取整面格子資料。
     * 讀側口徑與 winningRecords 一致：withTrashed + 渠道隔離（已結束/已刪除期數仍可回看介紹）；
     * 門店 scope 只在參與（claim）時限制，介紹文案不做門店過濾。
     *
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function activityDescription(Request $request): Response
    {
        $player     = checkPlayer();
        $activityId = intval($request->input('activity_id', 0));

        if ($activityId <= 0) {
            return jsonFailResponse('缺少必要參數', [], 400);
        }

        $activity = RedPacketActivity::withTrashed()
            ->where('id', $activityId)
            ->where('department_id', $player->department_id)
            ->first(['id', 'description']);

        if (!$activity) {
            return jsonFailResponse('活動不存在', [], 404);
        }

        return jsonSuccessResponse('success', [
            'activity_id' => $activity->id,
            'description' => $activity->description ?? '',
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
        $player     = checkPlayer();
        $activityId = intval($request->input('activity_id', 0));
        $slotIndex  = intval($request->input('slot_index', 0));

        if ($activityId <= 0 || $slotIndex <= 0) {
            return jsonFailResponse('缺少必要參數', [], 400);
        }

        try {
            // 事務：僅做 DB 狀態標記，不觸碰 Redis（Redis 寫入不受事務保護，不可在此執行）
            [$activity, $slot] = Db::transaction(function () use ($player, $activityId, $slotIndex) {
                // 1. 驗證客戶端指定的活動仍在進行中（客戶端從 wall() 取得 activity_id）
                // 帶入 activity_id 可防止活動切換時客戶端誤對新活動的格子下單
                $activity = RedPacketActivity::where('id', $activityId)
                    ->where('department_id', $player->department_id)
                    ->where('status', RedPacketActivity::STATUS_ACTIVE)
                    ->first();

                if (!$activity) {
                    throw new \RuntimeException('活動不存在或已結束，請重新進入紅包牆');
                }

                // 1.5 驗證此活動的門店 scope 包含該玩家（防止提交其他門店的 activity_id）
                $playerActivity = $this->findActiveActivityForPlayer($player);
                if (!$playerActivity || $playerActivity->id !== $activityId) {
                    throw new \RuntimeException('此活動不適用於您的帳號');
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

                // 3.5 快速狀態確認（快照讀，非並發安全的嚴格 barrier）
                // 真正防止「claim 與 endActivity 競爭」的保護來自 step 2 的 lockForUpdate：
                //   endActivity 的 DELETE WHERE is_used=0 必須等待 step 2 持有的行鎖釋放，
                //   claim commit 後 chance.is_used=1，endActivity 的 DELETE 不匹配，合法領取完成。
                // 此 exists() 是額外的防禦層，可提前拒絕已明確結束的活動，但在事務啟動後
                // 才提交的 endActivity 仍可能因 REPEATABLE READ 快照而被忽略。
                $activityStillActive = RedPacketActivity::where('id', $activityId)
                    ->where('status', RedPacketActivity::STATUS_ACTIVE)
                    ->exists();
                if (!$activityStillActive) {
                    throw new \RuntimeException('活動已結束，無法完成領取');
                }

                $now = date('Y-m-d H:i:s');

                // 4. 標記機會已使用
                $chance->is_used      = 1;
                $chance->used_slot_id = $slot->id;
                $chance->used_at      = $now;
                $chance->save();

                // 5. 標記格子已領取
                $slot->status            = RedPacketSlot::STATUS_CLAIMED;
                $slot->claimed_player_id = $player->id;
                $slot->claimed_at        = $now;
                $slot->save();

                // 6. 活動領取計數 +1
                RedPacketActivity::where('id', $activityId)->increment('claimed_count');

                return [$activity, $slot];
            });

            // 7. 事務 commit 後才發放獎勵
            // issueReward 包含 Redis 寫入（WalletService::add、lottery ticket sequence），
            // 必須在 commit 後執行，確保 DB rollback 不會導致 Redis 餘額已加卻無法還原（雙重入帳）
            try {
                $rewardResult = $this->issueReward($player, $activity, $slot);
            } catch (Throwable $e) {
                // 事務已 commit，此錯誤不會還原 slot/chance，需人工補發
                Log::critical('[RedPacket] 獎勵發放失敗（事務已提交，需人工處理）', [
                    'player_id'   => $player->id,
                    'activity_id' => $activity->id,
                    'slot_id'     => $slot->id,
                    'prize_type'  => $slot->prize_type,
                    'prize_value' => $slot->prize_value,
                    'error'       => $e->getMessage(),
                ]);
                return jsonFailResponse('獎勵發放異常，請聯繫客服處理', [], 500);
            }

            // 積分獎勵：推 WebSocket 彈窗
            if ($slot->prize_type === RedPacketSlot::PRIZE_POINTS && !empty($rewardResult['points_added'])) {
                try {
//                    sendSocketMessage('player-' . $player->id, [
//                        'msg_type'         => 'player_points',
//                        'player_id'        => $player->id,
//                        'source'           => PlayerPointsRecord::SOURCE_RED_PACKET,
//                        'points'           => $rewardResult['points_added'],
//                        'available_points' => $rewardResult['available_points'],
//                        'total_points'     => $rewardResult['total_points'],
//                        'remark'           => '紅包牆積分獎勵',
//                        'timestamp'        => time(),
//                    ]);
                } catch (Throwable $e) {
                    Log::warning('[RedPacket] WebSocket 推送積分彈窗失敗', [
                        'player_id' => $player->id,
                        'error'     => $e->getMessage(),
                    ]);
                }
            }

            // 廣播紅包被拆開事件（所有在該活動頁面的玩家均可收到，用於展示拆包特效）
            try {
                sendSocketMessage('red-packet-' . $activity->id, [
                    'msg_type'    => 'red_packet_claimed',
                    'activity_id' => $activity->id,
                    'slot_index'  => $slot->slot_index,
                    'prize_type'  => $slot->prize_type,
                    'prize_value' => floatval($slot->prize_value),
                    'prize_name'  => $slot->prize_name,
                    'prize_image' => $slot->prize_image,
                    'player_name' => $player->name ?: ('玩家' . substr($player->uuid, -4)),
                    'player_uuid' => $player->uuid,
                    'claimed_at'  => $slot->claimed_at,
                    'timestamp'   => time(),
                ]);
            } catch (Throwable $e) {
                Log::warning('[RedPacket] WebSocket 廣播拆包事件失敗', [
                    'activity_id' => $activity->id,
                    'slot_index'  => $slot->slot_index,
                    'error'       => $e->getMessage(),
                ]);
            }

            // 推送可用紅包機會數量變更（消耗 1 次機會）
            $this->pushRedPacketChancesUpdate($player);

            return jsonSuccessResponse('恭喜領取成功！', [
                'prize_type'    => $slot->prize_type,
                'prize_value'   => floatval($slot->prize_value),
                'prize_name'    => $slot->prize_name,
                'prize_image'   => $slot->prize_image,
                'slot_index'    => $slot->slot_index,
                'reward_detail' => $rewardResult,
            ]);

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

    /**
     * 紅包牆中獎記錄（按活動期數查詢）
     *
     * 根據傳入 activity_id 顯示該期所有已開出的獎品，每筆包含：
     * 中獎用戶名稱、所屬店家、中獎的獎品、數量
     *
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function winningRecords(Request $request): Response
    {
        $player     = checkPlayer();
        $activityId = intval($request->input('activity_id', 0));
        $page       = max(1, intval($request->input('page', 1)));
        $size       = min(max(1, intval($request->input('size', 20))), 100);

        if ($activityId <= 0) {
            return jsonFailResponse('缺少必要參數', [], 400);
        }

        // 活動必須屬於玩家所在渠道；withTrashed 讓已結束/已刪除的期數仍可回看中獎記錄
        $activity = RedPacketActivity::withTrashed()
            ->where('id', $activityId)
            ->where('department_id', $player->department_id)
            ->first(['id', 'name', 'department_id', 'start_at', 'end_at', 'status']);

        if (!$activity) {
            return jsonFailResponse('活動不存在', [], 404);
        }

        // 僅取已開出（claimed）且有實際獎品的格子（空红包不算中奖），按開獎時間倒序（新中獎在前）
        $query = RedPacketSlot::query()
            ->where('activity_id', $activityId)
            ->where('status', RedPacketSlot::STATUS_CLAIMED)
            ->whereNotNull('claimed_player_id')
//            ->where('prize_type', '!=', RedPacketSlot::PRIZE_EMPTY)
            ->with(['player:id,name,store_admin_id', 'player.storeAdmin:id,nickname']);

        $total = (clone $query)->count();

        $slots = $query
            ->orderBy('claimed_at', 'desc')
            ->orderBy('id', 'desc')
            ->forPage($page, $size)
            ->get();

        $list = [];
        /** @var RedPacketSlot $slot */
        foreach ($slots as $slot) {
            $list[] = [
                'id'           => $slot->id,
                'slot_index'   => $slot->slot_index,
                'player_name'  => $slot->player?->name ?? '',                  // 中獎用戶名稱
                'store_name'   => $slot->player?->storeAdmin?->nickname ?? '', // 所屬店家
                'prize_type'   => $slot->prize_type,
                'prize_name'   => $slot->prize_name,                           // 中獎的獎品
                'prize_value'  => intval($slot->prize_value),                  // 數量（lottery_ticket=張數, balance=元, points=分）
                'prize_image'  => $slot->prize_image,
                'claimed_at'   => $slot->claimed_at,
            ];
        }

        return jsonSuccessResponse('success', [
            'activity_id'   => $activity->id,
            'activity_name' => $activity->name,
            'records'       => $list,
            'total'         => $total,
            'page'          => $page,
            'size'          => $size,
        ]);
    }

    // ── 私有方法 ──────────────────────────────────────────────────────────────

    /**
     * 推送玩家可用紅包機會數量變更 WebSocket 通知
     * 查詢該玩家所在門店進行中活動的未使用機會數並推送
     */
    private function pushRedPacketChancesUpdate(Player $player): void
    {
        try {
            $activity  = $this->findActiveActivityForPlayer($player);
            $available = $activity
                ? RedPacketChance::where('activity_id', $activity->id)
                    ->where('player_id', $player->id)
                    ->where('is_used', 0)
                    ->count()
                : 0;

            sendSocketMessage('player-' . $player->id, [
                'msg_type'          => 'red_packet_chances',
                'player_id'         => $player->id,
                'available_chances' => $available,
                'timestamp'         => time(),
            ]);
        } catch (Throwable $e) {
            Log::warning('[RedPacket] WebSocket 推送紅包機會更新失敗', [
                'player_id' => $player->id,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    /**
     * 查找玩家門店對應的進行中活動
     * - 活動無門店 scope → 適用所有門店
     * - 活動有門店 scope → 僅適用 scope 內的門店（ref_id = player.store_admin_id）
     * - 不同門店可同時有不同的進行中活動
     */
    private function findActiveActivityForPlayer(Player $player): ?RedPacketActivity
    {
        $storeAdminId = intval($player->store_admin_id ?? 0);

        $query = RedPacketActivity::where('department_id', $player->department_id)
            ->where('status', RedPacketActivity::STATUS_ACTIVE);

        if ($storeAdminId > 0) {
            // 有門店的玩家：匹配「全渠道活動（無 department scope）」或「此門店的活動」
            $query->where(function ($q) use ($storeAdminId) {
                $q->whereNotExists(function ($sub) {
                        $sub->select(Db::raw(1))
                            ->from('red_packet_wager_scope')
                            ->whereColumn('red_packet_wager_scope.activity_id', 'red_packet_activity.id')
                            ->where('red_packet_wager_scope.scope_type', 'department');
                    })
                  ->orWhereExists(function ($sub) use ($storeAdminId) {
                        $sub->select(Db::raw(1))
                            ->from('red_packet_wager_scope')
                            ->whereColumn('red_packet_wager_scope.activity_id', 'red_packet_activity.id')
                            ->where('red_packet_wager_scope.scope_type', 'department')
                            ->where('red_packet_wager_scope.ref_id', $storeAdminId);
                    });
            });
        } else {
            // 無門店的玩家（store_admin_id=0）：只匹配全渠道活動（無任何 department scope 記錄）
            $query->whereNotExists(function ($sub) {
                $sub->select(Db::raw(1))
                    ->from('red_packet_wager_scope')
                    ->whereColumn('red_packet_wager_scope.activity_id', 'red_packet_activity.id')
                    ->where('red_packet_wager_scope.scope_type', 'department');
            });
        }

        // M1: 加 ORDER BY 保證多個符合條件活動時結果確定（取最新建立的）
        return $query->orderBy('id', 'desc')->first();
    }

    /**
     * 根據獎品類型發放獎勵
     * 必須在 Db::transaction() commit 之後呼叫（含 Redis 寫入，不受 DB rollback 保護）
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
            Log::warning('[RedPacket] 餘額獎勵 prize_value 為 0，跳過發放（請檢查 slot 資料）', [
                'slot_id'    => $slot->id,
                'slot_index' => $slot->slot_index,
                'player_id'  => $player->id,
                'prize_name' => $slot->prize_name,
            ]);
            return [];
        }

        // tradeno 以 slot->id 為基礎：每個 slot 只能被領取一次，天然唯一，避免 rand() 同秒碰撞
        $tradeno      = 'rp_' . $slot->id;
        $beforeBalance = WalletService::getBalance($player->id);
        $afterBalance  = WalletService::add($player->id, $amount);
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
            Log::warning('[RedPacket] 積分獎勵 prize_value 為 0，跳過發放（請檢查 slot 資料）', [
                'slot_id'    => $slot->id,
                'slot_index' => $slot->slot_index,
                'player_id'  => $player->id,
                'prize_name' => $slot->prize_name,
            ]);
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
     * 與 gk_admin LotteryTicketIssueService 共用同一 Redis 計數器 lottery_activity:{id}:ticket_sequence
     * 避免兩個系統各自發號造成 (activity_id, ticket_no) unique index 衝突
     */
    private function issueLotteryTickets(Player $player, RedPacketActivity $activity, RedPacketSlot $slot): array
    {
        $totalCount = max(1, intval($slot->prize_value));

        $expiredAt = $activity->end_at
            ? date('Y-m-d H:i:s', min(strtotime($activity->end_at), strtotime('+30 days')))
            : date('Y-m-d H:i:s', strtotime('+30 days'));

        $now = date('Y-m-d H:i:s');

        // 找有效的摸獎券活動：進行中且打碼時間段內（與 gk_admin LotteryTicketIssueService 同口徑，
        // start_time/end_time 雙檢兜住狀態流轉任務 5 秒輪詢的邊緣誤差），
        // 並綁定當時門店內的那一个活動：未配置參與門店範圍 = 全部門店兜底口徑（與原行為逐行等价），
        // 配置了範圍則取包含玩家門店的活動（多活動並行時避免誤配到別門店的活動）。
        $lotteryActivity = LotteryTicketActivity::where('department_id', $player->department_id)
            ->where('status', LotteryTicketActivity::STATUS_ONGOING)
            ->where('start_time', '<=', $now)
            ->where('end_time', '>=', $now)
            ->orderBy('id', 'desc')
            ->get(['id'])
            ->first(function ($candidate) use ($player) {
                $scope = LotteryTicketWagerScopeService::getScope((int)$candidate->id);
                return empty($scope['department'])
                    || in_array((int)$player->store_admin_id, $scope['department'], true);
            });

        if (!$lotteryActivity) {
            // 無進行中且打碼時間段內的摸獎券活動，不發放
            return ['tickets_issued' => 0];
        }

        $activityId = $lotteryActivity->id;

        // 【打碼範圍】參與門店校驗（摸獎券方案 §4-A8 最小增量）：
        // 僅當該摸獎券活動顯式配置了 department範圍時才生效；未配置 scope 時本段為無操作，
        // 後續發號/落庫路徑與原行為逐行等價（紅包牆已測試完成，既有邏輯不動）。
        // 非打碼來源的發券只受「參與門店」約束，不受「打碼來源」約束（方案 §9-Q11）。
        $wagerScope = LotteryTicketWagerScopeService::getScope($activityId);
        if (!empty($wagerScope['department'])
            && !in_array((int)$player->store_admin_id, $wagerScope['department'], true)) {
            Log::warning('[RedPacket] 摸獎券活動參與門店不含玩家所屬門店，不發放摸獎券', [
                'activity_id'    => $activityId,
                'player_id'      => $player->id,
                'store_admin_id' => (int)$player->store_admin_id,
            ]);
            return ['tickets_issued' => 0];
        }

        // 使用與 gk_admin 相同的 Redis 計數器，原子分配序號範圍
        $redisKey   = "lottery_activity:{$activityId}:ticket_sequence";
        $redis      = \support\Redis::connection()->client();

        $baseSeq  = intval($redis->incrby($redisKey, $totalCount));
        $startSeq = $baseSeq - $totalCount + 1;

        // 超過上限 999999：回退計數，不發放
        if ($baseSeq > 999999) {
            $redis->decrby($redisKey, $totalCount);
            Log::warning('[RedPacket] 摸獎券活動序號已用盡', [
                'activity_id' => $activityId,
                'player_id'   => $player->id,
            ]);
            return ['tickets_issued' => 0];
        }

        $rows = [];
        for ($i = 0; $i < $totalCount; $i++) {
            $rows[] = [
                'player_id'     => $player->id,
                'department_id' => $player->department_id,
                'activity_id'   => $activityId,
                'ticket_no'     => str_pad($startSeq + $i, 6, '0', STR_PAD_LEFT),
                'status'        => LotteryTicket::STATUS_UNUSED,
                'source'        => LotteryTicket::SOURCE_RED_PACKET,
                'expired_at'    => $expiredAt,
                'created_at'    => $now,
                'updated_at'    => $now,
            ];
        }

        try {
            Db::table('lottery_ticket')->insert($rows);
        } catch (\Throwable $e) {
            // 插入衝突（Redis 計數器落後於 DB）：從 DB 最大值修復 Redis，不回退
            if (str_contains($e->getMessage(), '1062') || str_contains($e->getMessage(), 'Duplicate entry')) {
                $maxNo = Db::table('lottery_ticket')
                    ->where('activity_id', $activityId)
                    ->max(Db::raw('CAST(ticket_no AS UNSIGNED)'));
                if ($maxNo) {
                    $redis->set($redisKey, intval($maxNo));
                }
                Log::warning('[RedPacket] 摸獎券序號衝突，Redis 已從 DB 最大值修復', [
                    'activity_id' => $activityId,
                    'db_max'      => $maxNo,
                ]);
            }
            throw $e;
        }

        return ['tickets_issued' => $totalCount];
    }
}
