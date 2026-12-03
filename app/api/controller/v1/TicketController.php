<?php

declare(strict_types=1);

namespace app\api\controller\v1;

use app\exception\PlayerCheckException;
use app\model\AdminDevice;
use app\model\AdminUser;
use app\model\Channel;
use app\model\Currency;
use app\model\GameType;
use app\model\Machine;
use app\model\Player;
use app\model\PlayerGameLog;
use app\model\PlayerDeliveryRecord;
use app\model\PlayerRechargeRecord;
use app\model\PlayerWithdrawRecord;
use app\model\SystemSetting;
use app\model\TicketRecord;
use app\service\machine\MachineServices;
use app\service\VoucherService;
use app\service\WalletService;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Respect\Validation\Exceptions\AllOfException;
use Respect\Validation\Validator as v;
use support\Db;
use support\Log;
use support\Request;
use support\Response;
use support\exception\BusinessException;
use Throwable;
use Webman\RedisQueue\Client as queueClient;

/**
 * 出票系统 API 控制器
 */
class TicketController
{
    use \support\IdempotentTrait;

    /**
     * 核销出票 - 玩家端主动出票
     *
     * @param Request $request
     * @return Response
     * @throws Throwable
     */
    public function redeemTicket(Request $request): Response
    {
        $player = checkPlayer();

        // ==================== 阶段1：占位前检查（轻量级） ====================
        // 基础验证 - Player属性检查
        if ($player->is_coin == 1) {
            return jsonFailResponse(trans('coin_cannot_present', [], 'message'));
        }

        if ($player->status_withdraw != 1) {
            return jsonFailResponse(trans('player_withdraw_closed', [], 'message'));
        }

        // 🆕 获取客户端传入的出票金额
        $requestedAmount = $request->post('amount');
        if ($requestedAmount !== null && $requestedAmount !== '') {
            $requestedAmount = floatval($requestedAmount);

            // 金额必须大于0
            if ($requestedAmount <= 0) {
                return jsonFailResponse(trans('ticket_amount_must_positive', [], 'message'));
            }
        }

        // ==================== 阶段2：幂等性处理 ====================
        // 幂等性检查
        $requestId = $request->post('request_id');
        $idempotentResponse = $this->checkIdempotent($requestId, 'ticket-redeem', $player->id);
        if ($idempotentResponse !== null) {
            return $idempotentResponse;
        }

        // 提前占位（防止并发）
        if (!$this->reserveIdempotent($requestId, 'ticket-redeem', $player->id)) {
            // 占位失败，再次检查状态（可能已完成或正在处理）
            $response = $this->checkIdempotent($requestId, 'ticket-redeem', $player->id);
            return $response ?? jsonFailResponse(trans('request_processing', [], 'message'));
        }

        // ==================== 阶段3：占位后检查（需要查库，失败需释放占位） ====================
        // 爆机检查：玩家不能出票
        $crashCheck = checkMachineCrash($player);
        if ($crashCheck['crashed']) {
            $this->releaseIdempotent($requestId);
            return jsonFailResponse(trans('machine_crashed_cannot_wash_score', [], 'message'));
        }

        // 🔒 钱包锁定状态下，余额需达到配置分数才能出票（钱包余额 + 机台分数合计）
        if (WalletService::isWalletLocked($player->id)) {
            $issueThreshold = (int) config('welfare_ticket.issue_threshold', 5000);
            $currentBalance = WalletService::getBalance($player->id);
            $machineScores = \app\service\WalletUnlockService::calculateAllMachineScores($player->id);
            $totalBalance = (float) bcadd((string)$currentBalance, (string)$machineScores, 2);
            if ($totalBalance < $issueThreshold) {
                $this->releaseIdempotent($requestId);
                Log::warning('redeemTicket: 钱包锁定，余额不足无法出票', [
                    'player_id' => $player->id,
                    'wallet_balance' => $currentBalance,
                    'machine_scores' => $machineScores,
                    'total_balance' => $totalBalance,
                    'threshold' => $issueThreshold,
                ]);
                return jsonFailResponse(trans('ticket_locked_insufficient_balance', ['{limit}' => $issueThreshold], 'message'));
            }
        }

        // 渠道和货币验证
        /** @var Channel $channel */
        $channel = Channel::query()->where('department_id', \request()->department_id)->first();
        if ($channel->withdraw_status == 0) {
            $this->releaseIdempotent($requestId);
            return jsonFailResponse(trans('self_withdraw_closed', [], 'message'));
        }

        /** @var Currency $currency */
        $currency = Currency::query()->where('identifying', $channel->currency)->where('status',
            1)->whereNull('deleted_at')->first();
        if (empty($currency)) {
            $this->releaseIdempotent($requestId);
            return jsonFailResponse(trans('currency_no_setting', [], 'message'));
        }

        // 🔥 获取后台配置的洗分数值
        $washPointConfig = self::getWashPointConfig($player->store_admin_id);

        // 🆕 如果客户端指定了金额，验证金额是否符合洗分基数
        if ($requestedAmount !== null) {
            // 🎯 特殊处理：配置为 0 时，只允许洗整数金额
            if ($washPointConfig == 0) {
                // 检查金额是否为整数（整元）
                if (fmod($requestedAmount, 1) > 0.01) {
                    $this->releaseIdempotent($requestId);
                    return jsonFailResponse(trans('ticket_amount_must_be_integer', [], 'message'));
                }

                // 检查余额是否足够
            } else {
                // 正常配置：验证倍数关系

                // 检查金额是否小于洗分基数
                if ($requestedAmount < $washPointConfig) {
                    $this->releaseIdempotent($requestId);
                    return jsonFailResponse(trans('ticket_amount_less_than_base', [
                        '{amount}' => number_format($requestedAmount, 2),
                        '{base}' => number_format($washPointConfig, 2)
                    ], 'message'));
                }

                // 检查金额是否为洗分基数的整数倍
                $remainder = fmod($requestedAmount, $washPointConfig);
                if (abs($remainder) > 0.01) { // 允许0.01的浮点误差
                    $this->releaseIdempotent($requestId);
                    return jsonFailResponse(trans('ticket_amount_not_multiple', [
                        '{amount}' => number_format($requestedAmount, 2),
                        '{base}' => number_format($washPointConfig, 2)
                    ], 'message'));
                }

                // 检查余额是否足够
            }
            $currentBalance = WalletService::getBalance($player->id);
            if ($currentBalance < $requestedAmount) {
                $this->releaseIdempotent($requestId);
                return jsonFailResponse(trans('ticket_balance_insufficient', [
                    '{current}' => number_format($currentBalance, 2),
                    '{required}' => number_format($requestedAmount, 2)
                ], 'message'));
            }
        }

        // 在 Redis 中原子性完成：读取余额 → 根据配置计算洗分金额 → 扣款
        try {
            if ($requestedAmount !== null) {
                // 使用指定金额扣款
                $washResult = WalletService::atomicWashWithAmount($player->id, $requestedAmount, $washPointConfig);
            } else {
                // 使用自动计算（全部洗分）
                $washResult = WalletService::atomicWash($player->id, $washPointConfig);
            }
        } catch (Throwable $e) {
            // Lua 脚本执行失败 - 释放占位
            $this->releaseIdempotent($requestId);
            Log::error('TicketController: Wash operation failed', [
                'player_id' => $player->id,
                'requested_amount' => $requestedAmount ?? 'auto',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return jsonFailResponse(trans('system_error', [], 'message'));
        }

        if ($washResult['ok'] == 0) {
            // 洗分失败 - 释放占位（允许用户充值后重试）
            $this->releaseIdempotent($requestId);
            if ($washResult['error'] == 'insufficient_wash_amount') {
                // 余额不足：当前余额小于配置的洗分基数
                return jsonFailResponse(trans('insufficient_balance_wash', [
                    'min_amount' => number_format($washPointConfig, 2)
                ], 'message'));
            } else {
                return jsonFailResponse(trans('your_point_insufficient', [], 'message'));
            }
        }

        // 洗分成功，获取实际洗分金额
        $washAmount = $washResult['wash_amount'];      // 实际洗分金额
        $beforeGameAmount = $washResult['old_balance']; // 扣款前余额
        $afterGameAmount = $washResult['balance'];      // 扣款后余额

        // 计算货币金额
        $money = bcdiv((string)$washAmount, (string)$currency->ratio, 2);

        // 生成订单号
        $orderId = TicketRecord::generateOrderId();
        $qrCodeNo = TicketRecord::generateQrCodeNo();

        // 解析出票设备ID（中间件设备查询逻辑）
        $issueDeviceId = $this->resolveDeviceId($request);

        // 开始事务处理
        DB::beginTransaction();
        try {
            // 创建出票记录
            // 获取店家名称
            $storeName = '';
            if ($player->storeAdmin) {
                $storeName = $player->storeAdmin->nickname ?? $player->storeAdmin->username ?? '';
            }

            $ticket = TicketRecord::create([
                'order_id' => $orderId,
                'department_id' => $player->department_id ?? 0,
                'store_admin_id' => $player->store_admin_id ?? 0,
                'store_name' => $storeName,
                'machine_no' => 0,
                'machine_id' => 0,
                'issue_device_id' => $issueDeviceId,
                'player_id' => $player->id,
                'player_name' => $player->name ?? '',
                'score' => $washAmount,
                'qr_code' => $orderId,
                'qr_code_no' => $qrCodeNo,
                'encrypted_content' => $orderId,
                'ticket_type' => TicketRecord::TYPE_WITHDRAW,
                'status' => TicketRecord::STATUS_NORMAL,
                'print_count' => 0,
            ]);

            // 生成提现订单
            $playerWithdrawRecord = new PlayerWithdrawRecord();
            $playerWithdrawRecord->player_id = $player->id;
            $playerWithdrawRecord->talk_user_id = $player->talk_user_id;
            $playerWithdrawRecord->department_id = $player->department_id;
            $playerWithdrawRecord->tradeno = $orderId;
            $playerWithdrawRecord->player_name = $player->name ?? '';
            $playerWithdrawRecord->player_phone = $player->phone ?? '';
            $playerWithdrawRecord->rate = $currency->ratio;
            $playerWithdrawRecord->actual_rate = $currency->ratio;
            $playerWithdrawRecord->money = $money;
            $playerWithdrawRecord->point = $washAmount;
            $playerWithdrawRecord->fee = 0;
            $playerWithdrawRecord->inmoney = bcsub((string)$playerWithdrawRecord->money, (string)$playerWithdrawRecord->fee, 2);
            $playerWithdrawRecord->currency = $channel->currency;
            $playerWithdrawRecord->bank_name = '';
            $playerWithdrawRecord->account = '';
            $playerWithdrawRecord->account_name = '';
            $playerWithdrawRecord->wallet_address = '';
            $playerWithdrawRecord->qr_code = '';
            $playerWithdrawRecord->type = PlayerWithdrawRecord::TYPE_SELF;
            $playerWithdrawRecord->status = PlayerWithdrawRecord::STATUS_SUCCESS;
            $playerWithdrawRecord->bank_type = 4;
            $playerWithdrawRecord->remark = '出票核销';
            $playerWithdrawRecord->save();

            // 余额已在事务外通过 atomicWash 原子性扣除

            // 更新玩家提现统计
            $player->player_extend->withdraw_amount = bcadd((string)$player->player_extend->withdraw_amount,
                (string)$washAmount, 2);
            $player->push();

            // 写入金流明细
            $playerDeliveryRecord = new PlayerDeliveryRecord;
            $playerDeliveryRecord->player_id = $player->id;
            $playerDeliveryRecord->department_id = $player->department_id ?? 0;
            $playerDeliveryRecord->target = $ticket->getTable();
            $playerDeliveryRecord->target_id = $ticket->id;
            $playerDeliveryRecord->type = PlayerDeliveryRecord::TYPE_WITHDRAWAL;
            $playerDeliveryRecord->withdraw_status = PlayerWithdrawRecord::STATUS_SUCCESS;
            $playerDeliveryRecord->source = 'ticket_redeem';
            $playerDeliveryRecord->amount = $washAmount;
            $playerDeliveryRecord->amount_before = $beforeGameAmount;
            $playerDeliveryRecord->amount_after = $afterGameAmount;
            $playerDeliveryRecord->tradeno = $orderId;
            $playerDeliveryRecord->remark = '出票核销';
            $playerDeliveryRecord->save();

            DB::commit();

            // ✅ 事务提交后更新爆机状态
            WalletService::checkMachineCrashAfterTransaction($player->id, $afterGameAmount, $beforeGameAmount);

            // ✅ 钱包锁定状态下洗分成功后，自动解锁钱包
            if (WalletService::isWalletLocked($player->id)) {
                WalletService::unlockWallet($player->id);
                Log::info('redeemTicket: 洗分成功后自动解锁钱包', [
                    'player_id' => $player->id,
                    'wash_amount' => $washAmount,
                    'balance_after' => $afterGameAmount,
                ]);
            }

            // 保存幂等性记录（覆盖占位）
            $response = jsonSuccessResponse(trans('ticket_redeem_success', [], 'message'), [
                'order_id' => $orderId,
                'encrypted_content' => $orderId,
                'score' => $washAmount,
                'store_name' => $storeName,
            ]);
            $this->saveIdempotent($requestId, $response, 'ticket-redeem', $player->id);

            return $response;
        } catch (Exception $e) {
            // 确保事务回滚
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            // 事务失败，回退已扣除的余额（回补本身可能因 Redis 不可用而抛出，需独立捕获）
            try {
                WalletService::atomicIncrement($player->id, $washAmount);
            } catch (\Throwable $refundEx) {
                Log::critical('redeemTicket: 余额回补失败，请人工处理', [
                    'player_id'   => $player->id,
                    'wash_amount' => $washAmount,
                    'error'       => $refundEx->getMessage(),
                ]);
            }

            // 释放占位（允许重试）
            $this->releaseIdempotent($requestId);

            Log::error('redeemTicket failed, balance refunded', [
                'player_id' => $player->id,
                'wash_amount' => $washAmount,
                'error' => $e->getMessage(),
                'trace' => $e->getTrace()
            ]);

            return jsonFailResponse($e->getMessage() ?? trans('system_error', [], 'message'));
        } catch (Throwable $e) {
            // 捕获所有异常，确保事务回滚
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            // 事务失败，回退已扣除的余额（回补本身可能因 Redis 不可用而抛出，需独立捕获）
            try {
                WalletService::atomicIncrement($player->id, $washAmount);
            } catch (\Throwable $refundEx) {
                Log::critical('redeemTicket: 余额回补失败，请人工处理', [
                    'player_id'   => $player->id,
                    'wash_amount' => $washAmount,
                    'error'       => $refundEx->getMessage(),
                ]);
            }

            // 释放占位（允许重试）
            $this->releaseIdempotent($requestId);

            Log::error('redeemTicket failed (Throwable), balance refunded', [
                'player_id' => $player->id,
                'wash_amount' => $washAmount,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return jsonFailResponse(trans('system_error', [], 'message'));
        }
    }

    /**
     * 扫码开分 - 玩家端扫码上分
     *
     * @param Request $request
     * @return Response
     * @throws Throwable
     * @throws PlayerCheckException
     */
    public function scanOpenScore(Request $request): Response
    {
        $player = checkPlayer();

        $orderId = $request->post('order_id', '');
        if (empty($orderId)) {
            return jsonFailResponse(trans('ticket_order_id_empty', [], 'message'));
        }

        // 幂等性检查（如果客户端传递了 request_id）
        $requestId = $request->post('request_id');
        $idempotentResponse = $this->checkIdempotent($requestId, 'ticket-scan-open:' . $orderId, $player->id);
        if ($idempotentResponse !== null) {
            return $idempotentResponse;
        }

        // 提前占位（防止并发）
        if (!$this->reserveIdempotent($requestId, 'ticket-scan-open:' . $orderId, $player->id)) {
            // 占位失败，再次检查状态（可能已完成或正在处理）
            $response = $this->checkIdempotent($requestId, 'ticket-scan-open:' . $orderId, $player->id);
            return $response ?? jsonFailResponse(trans('request_processing', [], 'message'));
        }

        try {
            // ==================== 阶段3：占位后检查（需要查库，失败需释放） ====================
            // 爆机检查：玩家不能开分
            $crashCheck = checkMachineCrash($player);
            if ($crashCheck['crashed']) {
                $this->releaseIdempotent($requestId);
                return jsonFailResponse(trans('machine_crashed_cannot_open_score', [], 'message'));
            }

            // 🔒 获取分布式锁，防止同一二维码被并发处理
            $lockKey = 'ticket:scan_lock:' . $orderId;
            $lockTtl = 10; // 锁超时时间（秒）
            $lock = \support\Redis::set($lockKey, 1, 'EX', $lockTtl, 'NX');

            if (!$lock) {
                $this->releaseIdempotent($requestId);
                return jsonFailResponse(trans('ticket_processing', [], 'message'));
            }

            try {
                // 通过 order_id 查询出票记录
                /** @var TicketRecord $ticket */
                $ticket = TicketRecord::where('order_id', $orderId)->first();

                if (!$ticket) {
                    $this->releaseIdempotent($requestId);
                    return jsonFailResponse(trans('ticket_not_found', [], 'message'));
                }

                // 验证状态（已打印或待核销状态才能扫码）
                if ((int)$ticket->status !== TicketRecord::STATUS_NORMAL) {
                    $this->releaseIdempotent($requestId);
                    return jsonFailResponse(trans('ticket_already_used', [], 'message'));
                }

                // 🔒 检查钱包是否被锁定（福利卷/体验卷锁定后不能开分）
                if (\app\service\WalletService::isWalletLocked($player->id)) {
                    $this->releaseIdempotent($requestId);
                    return jsonFailResponse(trans('wallet_locked', [], 'message'));
                }

                // 验证玩家绑定关系
                // player_id = 0: 未绑定，任何人都能扫码
                // player_id > 0: 已绑定，只有绑定玩家能扫码
                if ((int)$ticket->player_id > 0
                    && (int)$ticket->player_id !== (int)$player->id
                ) {
                    $this->releaseIdempotent($requestId);
                    return jsonFailResponse(trans('ticket_bound_other_player', [], 'message'));
                }

                // 🔒 跨店限制：开分码只能在所属店铺使用
                if ((int)$ticket->store_admin_id > 0 && (int)$ticket->store_admin_id !== (int)$player->store_admin_id) {
                    $this->releaseIdempotent($requestId);
                    Log::warning('scanOpenScore: 跨店使用被拒绝', [
                        'player_id' => $player->id,
                        'player_store_admin_id' => $player->store_admin_id,
                        'ticket_store_admin_id' => $ticket->store_admin_id,
                        'order_id' => $orderId,
                    ]);
                    return jsonFailResponse(trans('ticket_cross_store_not_allowed', [], 'message'));
                }

                // 福利卷/体验卷特殊验证
                if ($ticket->isWelfareOrExperience()) {
                    // 检查玩家是否正在游玩机台游戏
                    $playingMachines = Machine::query()
                        ->with('machineCategory')
                        ->where('gaming_user_id', $player->id)
                        ->where('machine_source', Machine::MACHINE_SOURCE_ONLINE)
                        ->get();

                    // 初始化机台分数
                    $machineScores = 0;

                    if ($playingMachines->isNotEmpty()) {
                        $lang = request()->header('accept-language', 'zh_CN');

                        // 检查是否有机台正在开奖中（从Redis获取实时状态）
                        foreach ($playingMachines as $machine) {
                            try {
                                $services = MachineServices::createServices($machine, $lang);
                                $rewardStatus = (int)($services->reward_status ?? 0);

                                if ($rewardStatus === 1) {
                                    $this->releaseIdempotent($requestId);
                                    return jsonFailResponse(trans('ticket_machine_is_opening', ['{code}' => $machine->code], 'message'));
                                }
                            } catch (Throwable $e) {
                                Log::error('scanOpenScore: 获取机台开奖状态失败', [
                                    'player_id' => $player->id,
                                    'machine_id' => $machine->id,
                                    'error' => $e->getMessage(),
                                ]);
                                // 获取状态失败，为安全起见拒绝操作
                                $this->releaseIdempotent($requestId);
                                return jsonFailResponse(trans('system_error', [], 'message'));
                            }
                        }

                        // 所有机台都不在开奖中，计算机台上的分数（不加到钱包，只用于余额判断）
                        try {
                            $machineScores = $this->calculateAllMachineScores($player, $playingMachines);
                        } catch (Throwable $e) {
                            $this->releaseIdempotent($requestId);
                            Log::error('scanOpenScore: 计算机台分数失败', [
                                'player_id' => $player->id,
                                'order_id' => $orderId,
                                'error' => $e->getMessage(),
                                'trace' => $e->getTraceAsString(),
                            ]);
                            return jsonFailResponse(trans('system_error', [], 'message'));
                        }
                    }

                    // 检查活动是否在有效期内
                    $activityEndTime = (string) config('welfare_ticket.activity_end_time', '');
                    if (!empty($activityEndTime) && time() > strtotime($activityEndTime)) {
                        $this->releaseIdempotent($requestId);
                        return jsonFailResponse(trans('welfare_activity_expired', [], 'message'));
                    }

                    // 检查是否已过期
                    if ($ticket->isExpired()) {
                        $this->releaseIdempotent($requestId);
                        return jsonFailResponse(trans('ticket_expired', [], 'message'));
                    }

                    // 检查钱包余额：钱包余额 + 机台分数必须不超过配置值（小于等于）才能使用福利卷/体验卷
                    $openScoreLimit = (float) config('welfare_ticket.open_score_limit', 100);
                    $currentWalletBalance = WalletService::getBalance($player->id);
                    $totalBalance = bcadd((string)$currentWalletBalance, (string)$machineScores, 2);

                    if ((float)$totalBalance > $openScoreLimit) {
                        $this->releaseIdempotent($requestId);
                        return jsonFailResponse(trans('ticket_wallet_balance_too_high', ['{limit}' => $openScoreLimit], 'message'));
                    }
                }

                // 解析核销设备ID（中间件设备查询逻辑）
                $redeemDeviceId = $this->resolveDeviceId($request);

                Db::beginTransaction();

                // 上分
                $score = (float) $ticket->score;
                $previousBalance = WalletService::getBalance($player->id);

                // 获取渠道和货币信息
                $channel = Channel::query()->where('department_id', $player->department_id)->first();
                $currency = $channel ? Currency::query()->where('identifying', $channel->currency)->where('status', 1)->whereNull('deleted_at')->first() : null;
                $currencyIdentifying = $currency ? $currency->identifying : '';
                $money = $currency ? bcdiv((string)$score, (string)$currency->ratio, 2) : $score;

                // 生成充值订单
                $playerRechargeRecord = new PlayerRechargeRecord();
                $playerRechargeRecord->player_id = $player->id;
                $playerRechargeRecord->talk_user_id = $player->talk_user_id;
                $playerRechargeRecord->department_id = $player->department_id;
                $playerRechargeRecord->tradeno = $ticket->order_id;
                $playerRechargeRecord->player_name = $player->name ?? '';
                $playerRechargeRecord->player_phone = $player->phone ?? '';
                $playerRechargeRecord->money = $money;
                $playerRechargeRecord->inmoney = $money;
                $playerRechargeRecord->currency = $currencyIdentifying;
                $playerRechargeRecord->type = PlayerRechargeRecord::TYPE_ARTIFICIAL;
                $playerRechargeRecord->point = $score;
                $playerRechargeRecord->status = PlayerRechargeRecord::STATUS_RECHARGED_SUCCESS;
                $playerRechargeRecord->remark = "扫码开分: {$score}元";
                $playerRechargeRecord->finish_time = date('Y-m-d H:i:s');
                $playerRechargeRecord->user_id = 0;
                $playerRechargeRecord->user_name = '';
                $playerRechargeRecord->save();

                // ✅ Lua 原子性加款（自动同步数据库）
                $incrementResult = WalletService::atomicIncrement($player->id, $score);

                // 检查上分是否成功
                if (!isset($incrementResult['ok']) || $incrementResult['ok'] != 1) {
                    Db::rollBack();
                    return jsonFailResponse(trans('ticket_open_score_failed', [], 'message'));
                }

                $currentBalance = $incrementResult['balance'];

                // 更新出票记录状态（机台使用）
                $updateData = [
                    'status' => TicketRecord::STATUS_MACHINE_USED,
                    'scanned_at' => date('Y-m-d H:i:s'),
                    'scanned_by' => $player->id,
                    'redeem_device_id' => $redeemDeviceId,
                ];
                // 洗分票且已绑定玩家时，不更新 player_id，保留出票时的玩家绑定
                if (empty($ticket->player_id)) {
                    $updateData['player_id'] = $player->id;
                }
                $ticket->update($updateData);

                // 更新玩家充值统计
                $player->player_extend->recharge_amount = bcadd((string)$player->player_extend->recharge_amount,
                    (string)$score, 2);
                $player->push();

                // 写入金流明细
                $playerDeliveryRecord = new PlayerDeliveryRecord;
                $playerDeliveryRecord->player_id = $player->id;
                $playerDeliveryRecord->department_id = $player->department_id ?? 0;
                $playerDeliveryRecord->target = $playerRechargeRecord->getTable();
                $playerDeliveryRecord->target_id = $playerRechargeRecord->id;
                $playerDeliveryRecord->type = PlayerDeliveryRecord::TYPE_RECHARGE;
                $playerDeliveryRecord->source = 'ticket_open_score';
                $playerDeliveryRecord->amount = $score;
                $playerDeliveryRecord->amount_before = $incrementResult['old'] ?? $previousBalance;
                $playerDeliveryRecord->amount_after = $currentBalance;
                $playerDeliveryRecord->tradeno = $ticket->order_id;
                $playerDeliveryRecord->remark = "扫码开分: {$score}元";
                $playerDeliveryRecord->save();

                Db::commit();

                // ✅ 事务提交后更新爆机状态
                WalletService::checkMachineCrashAfterTransaction($player->id, $playerDeliveryRecord->amount_after, $playerDeliveryRecord->amount_before);

                // 🔒 福利卷/体验卷使用后锁定钱包
                if ($ticket->isWelfareOrExperience()) {
                    WalletService::lockWallet($player->id, 'ticket_type_' . $ticket->ticket_type);
                }

                // 保存幂等性记录（覆盖占位）
                $response = jsonSuccessResponse(trans('ticket_open_score_success', [], 'message'), [
                    'order_id' => $ticket->order_id,
                    'score' => $score,
                    'balance' => $currentBalance,
                ]);
                $this->saveIdempotent($requestId, $response, 'ticket-scan-open:' . $orderId, $player->id);

                return $response;

            } finally {
                // 🔓 释放锁
                \support\Redis::del($lockKey);

                // ✅ 事务提交后更新爆机状态
                Log::info('scanOpenScore: 锁已释放', [
                    'order_id' => $orderId,
                    'lock_key' => $lockKey,
                ]);
            }


        } catch (BusinessException $e) {
            if (Db::transactionLevel() > 0) {
                Db::rollBack();
            }
            // 释放占位（允许重试）
            $this->releaseIdempotent($requestId);
            Log::error('scanOpenScore: 业务异常', [
                'player_id' => $player->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return jsonFailResponse($e->getMessage());
        } catch (\Exception $e) {
            if (Db::transactionLevel() > 0) {
                Db::rollBack();
            }
            // 释放占位（允许重试）
            $this->releaseIdempotent($requestId);
            Log::error('scanOpenScore: 系统异常', [
                'player_id' => $player->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return jsonFailResponse(trans('ticket_open_score_failed', [], 'message') . ': ' . $e->getMessage());
        }
    }

    /**
     * 查询出票记录
     *
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function ticketRecords(Request $request): Response
    {
        $player = checkPlayer();

        $status = $request->post('status');
        $page = max(1, (int) $request->post('page', 1));
        $pageSize = max(1, min(100, (int) $request->post('page_size', 20)));

        $query = TicketRecord::where('player_id', $player->id)
            ->orderBy('created_at', 'desc');

        // 状态筛选
        if ($status !== null && $status !== '') {
            $query->where('status', (int) $status);
        }

        $total = $query->count();
        $records = $query->skip(($page - 1) * $pageSize)
            ->take($pageSize)
            ->get()
            ->map(function ($record) {
                return [
                    'id' => $record->id,
                    'order_id' => $record->order_id ?? '',
                    'score' => $record->score ?? 0,
                    'ticket_type' => $record->ticket_type ?? 0,
                    'ticket_type_name' => $record->ticket_type_name ?? '',
                    'status' => $record->status ?? 0,
                    'status_name' => $record->status_name ?? '',
                    'scanned_at' => $record->scanned_at ? $record->scanned_at->toDateTimeString() : null,
                    'created_at' => $record->created_at ? $record->created_at->toDateTimeString() : '',
                ];
            });

        return jsonSuccessResponse('success', [
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
            'records' => $records,
        ]);
    }

    /**
     * 获取体验券/福利券信息
     * 玩家登录后查询自己的打码量和券领取情况
     *
     * @param Request $request
     * @return Response
     * @throws \app\exception\PlayerCheckException
     */
    public function getVoucherInfo(Request $request): Response
    {
        $player = checkPlayer();

        // 时间区间：以每天08:00:00作为分界点
        $timeRanges = $this->get8amTimeRanges();
        ['todayStart' => $todayStart, 'todayEnd' => $todayEnd, 'yesterdayStart' => $yesterdayStart, 'yesterdayEnd' => $yesterdayEnd, 'isAfter8am' => $isAfter8am] = $timeRanges;

        // 今日/昨日打码量
        $todayStatDate = $isAfter8am ? date('Y-m-d') : date('Y-m-d', strtotime('-1 day'));
        $yesterdayStatDate = $isAfter8am ? date('Y-m-d', strtotime('-1 day')) : date('Y-m-d', strtotime('-2 days'));

        $todayBetAmount = $this->getPlayerBetAmount($player->id, $todayStart, $todayEnd, $todayStatDate);
        $yesterdayBetAmount = $this->getPlayerBetAmount($player->id, $yesterdayStart, $yesterdayEnd, $yesterdayStatDate);

        $voucherConfig = config('voucher');
        $activityValid = $this->isActivityValid();

        // ---- 体验券领取统计 ----
        $claimedExperienceCount = 0;
        $claimedExperienceTotal = 0;
        $usedExperienceCount = 0;
        $experienceBetCheckEnabled = false;

        $expConfig = $voucherConfig['experience'] ?? [];
        if (!empty($expConfig['enabled'])) {
            $claimedExperienceCount = TicketRecord::query()
                ->where('player_id', $player->id)
                ->where('ticket_type', TicketRecord::TYPE_EXPERIENCE)
                ->where('created_at', '>=', $todayStart)
                ->where('created_at', '<', $todayEnd)
                ->whereNull('deleted_at')
                ->count();

            $claimedExperienceTotal = TicketRecord::query()
                ->where('player_id', $player->id)
                ->where('ticket_type', TicketRecord::TYPE_EXPERIENCE)
                ->whereNull('deleted_at')
                ->count();

            $usedExperienceCount = TicketRecord::query()
                ->where('player_id', $player->id)
                ->where('ticket_type', TicketRecord::TYPE_EXPERIENCE)
                ->whereIn('status', [TicketRecord::STATUS_BACKEND_USED, TicketRecord::STATUS_MACHINE_USED])
                ->whereNull('deleted_at')
                ->count();

            $storeAdmin = \app\model\AdminUser::query()->find($player->store_admin_id);
            $experienceBetCheckEnabled = $storeAdmin?->experience_bet_check_enabled ?? false;
        }

        // ---- 福利券今日已领记录 ----
        $welfareConfig = $voucherConfig['welfare'] ?? [];
        $todayWelfareConfig = $voucherConfig['today_welfare'] ?? [];
        $claimedWelfareRecords = [];

        if (!empty($welfareConfig['enabled'])) {
            $claimedWelfareRecords = TicketRecord::query()
                ->where('player_id', $player->id)
                ->where('ticket_type', TicketRecord::TYPE_WELFARE)
                ->where('created_at', '>=', $todayStart)
                ->where('created_at', '<', $todayEnd)
                ->whereNull('deleted_at')
                ->select('score', 'extra_data')
                ->get()
                ->toArray();
        }

        // ---- 构建体验券/福利券选项数据 ----
        $experienceOptions = [];
        $welfareOptions = [];

        if ($activityValid) {
            // 体验券选项（固定1个）
            if (!empty($expConfig['enabled'])) {
                $score = $expConfig['score'] ?? 1000;
                $dailyLimit = $expConfig['daily_limit'] ?? 1;
                $totalLimit = $expConfig['total_limit'] ?? 5;
                $registerAfter = $expConfig['register_after'] ?? '2026-07-01 00:00:00';

                $isNewUser = $player->created_at >= $registerAfter;
                $isDailyLimitReached = $claimedExperienceCount >= $dailyLimit;
                $isTotalLimitReached = $claimedExperienceTotal >= $totalLimit;

                // 打码判定：第一张免检，第二张起需验证昨日打码
                $betThreshold = $expConfig['bet_threshold'] ?? 20000;
                $betCheckPassed = true;
                if ($experienceBetCheckEnabled && $claimedExperienceTotal > 0) {
                    $betCheckPassed = $yesterdayBetAmount >= $betThreshold;
                }

                $canPrint = $isNewUser && !$isDailyLimitReached && !$isTotalLimitReached && $betCheckPassed;

                // 禁用原因优先级
                if (!$isNewUser) {
                    $condition = trans('voucher_condition_not_new_user', [], 'message');
                } elseif ($isDailyLimitReached) {
                    $condition = trans('voucher_condition_daily_claimed', [], 'message');
                } elseif ($isTotalLimitReached) {
                    $condition = trans('voucher_condition_total_used_up', ['{used}' => $claimedExperienceTotal, '{total}' => $totalLimit], 'message');
                } elseif (!$betCheckPassed) {
                    $condition = trans('voucher_condition_bet_insufficient', ['{amount}' => number_format($betThreshold)], 'message');
                } else {
                    $condition = trans('voucher_condition_available', [], 'message');
                }

                $experienceOptions[] = [
                    'ticket_type' => TicketRecord::TYPE_EXPERIENCE,
                    'score' => $score,
                    'rule_type' => '',
                    'label' => trans('voucher_label_experience', ['{score}' => $score], 'message'),
                    'condition' => $condition,
                    'can_print' => $canPrint,
                ];
            }

            // 福利券 - 今日规则选项（置顶）
            if (!empty($todayWelfareConfig['enabled']) && !empty($todayWelfareConfig['rules'])) {
                foreach ($todayWelfareConfig['rules'] as $rule) {
                    $isQualified = $todayBetAmount >= $rule['bet_amount'];

                    // 检查该档位今日是否已领取（score匹配在printVoucherTicket已校验，此处仅按rule_type+score判断）
                    $isClaimed = false;
                    foreach ($claimedWelfareRecords as $record) {
                        $extraData = $record['extra_data'] ?? null;
                        if (is_string($extraData)) {
                            $extraData = json_decode($extraData, true);
                        }
                        if (bccomp((string)($record['score'] ?? 0), (string)$rule['score'], 2) === 0
                            && is_array($extraData)
                            && ($extraData['rule_type'] ?? '') === 'today') {
                            $isClaimed = true;
                            break;
                        }
                    }

                    $canPrint = $isQualified && !$isClaimed;
                    $ruleName = trans('voucher_rule_today', [], 'message');

                    if ($isClaimed) {
                        $condition = trans('voucher_condition_daily_claimed', [], 'message');
                    } elseif (!$isQualified) {
                        $condition = trans('voucher_condition_bet_insufficient_amount', ['{rule}' => $ruleName, '{amount}' => $this->formatBetAmount($rule['bet_amount'])], 'message');
                    } else {
                        $condition = trans('voucher_condition_bet_reach', ['{rule}' => $ruleName, '{amount}' => $this->formatBetAmount($rule['bet_amount'])], 'message');
                    }

                    $welfareOptions[] = [
                        'ticket_type' => TicketRecord::TYPE_WELFARE,
                        'score' => $rule['score'],
                        'rule_type' => 'today',
                        'label' => trans('voucher_label_welfare', ['{score}' => $rule['score']], 'message'),
                        'condition' => $condition,
                        'can_print' => $canPrint,
                    ];
                }
            }

            // 福利券 - 昨日规则选项
            if (!empty($welfareConfig['enabled']) && !empty($welfareConfig['rules'])) {
                // 找到玩家满足的最高档位分数
                $maxQualifiedScore = 0;
                foreach ($welfareConfig['rules'] as $rule) {
                    if ($yesterdayBetAmount >= $rule['bet_amount']) {
                        $maxQualifiedScore = max($maxQualifiedScore, $rule['score']);
                    }
                }

                foreach ($welfareConfig['rules'] as $rule) {
                    $isQualified = $yesterdayBetAmount >= $rule['bet_amount'];
                    $isMaxTier = $rule['score'] === $maxQualifiedScore && $maxQualifiedScore > 0;

                    // 检查该档位今日是否已领取（score为decimal类型，使用bccomp比较）
                    $isClaimed = false;
                    foreach ($claimedWelfareRecords as $record) {
                        $extraData = $record['extra_data'] ?? null;
                        if (is_string($extraData)) {
                            $extraData = json_decode($extraData, true);
                        }
                        if (bccomp((string)($record['score'] ?? 0), (string)$rule['score'], 2) === 0
                            && is_array($extraData)
                            && ($extraData['rule_type'] ?? '') === 'yesterday') {
                            $isClaimed = true;
                            break;
                        }
                    }

                    $canPrint = $isQualified && $isMaxTier && !$isClaimed;
                    $ruleName = trans('voucher_rule_yesterday', [], 'message');

                    if ($isClaimed) {
                        $condition = trans('voucher_condition_daily_claimed', [], 'message');
                    } elseif (!$isQualified) {
                        $condition = trans('voucher_condition_bet_insufficient_amount', ['{rule}' => $ruleName, '{amount}' => $this->formatBetAmount($rule['bet_amount'])], 'message');
                    } elseif (!$isMaxTier) {
                        $condition = trans('voucher_condition_higher_tier', [], 'message');
                    } else {
                        $condition = trans('voucher_condition_bet_reach', ['{rule}' => $ruleName, '{amount}' => $this->formatBetAmount($rule['bet_amount'])], 'message');
                    }

                    $welfareOptions[] = [
                        'ticket_type' => TicketRecord::TYPE_WELFARE,
                        'score' => $rule['score'],
                        'rule_type' => 'yesterday',
                        'label' => trans('voucher_label_welfare', ['{score}' => $rule['score']], 'message'),
                        'condition' => $condition,
                        'can_print' => $canPrint,
                    ];
                }
            }
        }

        return jsonSuccessResponse('success', [
            'player_id' => $player->id,
            'player_name' => $player->name ?? '',
            'player_uuid' => $player->uuid ?? '',
            'player_phone' => $player->phone ?? '',
            'player_created_at' => $player->created_at ? $player->created_at->toDateTimeString() : '',
            'today_bet_amount' => $todayBetAmount,
            'yesterday_bet_amount' => $yesterdayBetAmount,
            'claimed_experience_count' => $claimedExperienceCount,
            'claimed_experience_total' => $claimedExperienceTotal,
            'used_experience_count' => $usedExperienceCount,
            'claimed_welfare_records' => $claimedWelfareRecords,
            'experience_bet_check_enabled' => $experienceBetCheckEnabled,
            'experience_options' => $experienceOptions,
            'welfare_options' => $welfareOptions,
        ]);
    }

    /**
     * 领取体验券/福利券（出票）
     * 玩家登录后领取体验券或福利券，创建出票记录
     *
     * @param Request $request
     * @return Response
     * @throws Throwable
     */
    public function printVoucherTicket(Request $request): Response
    {
        $player = checkPlayer();

        $ticketType = (int) $request->post('ticket_type', 0);
        $score = (float) $request->post('score', 0);
        $ruleType = $request->post('rule_type', ''); // welfare 专用：today / yesterday

        // 基础参数验证
        if (!in_array($ticketType, [TicketRecord::TYPE_EXPERIENCE, TicketRecord::TYPE_WELFARE])) {
            return jsonFailResponse(trans('voucher_invalid_ticket_type', [], 'message'));
        }

        if ($score <= 0) {
            return jsonFailResponse(trans('voucher_score_must_positive', [], 'message'));
        }

        // 获取配置
        $voucherConfig = config('voucher');

        // 验证活动是否在有效期内
        if (!$this->isActivityValid()) {
            return jsonFailResponse(trans('voucher_activity_ended', [], 'message'));
        }

        // 检查门店劵类活动开关
        $storeAdmin = \app\model\AdminUser::query()->find($player->store_admin_id);
        if ($ticketType === TicketRecord::TYPE_EXPERIENCE && $storeAdmin && !($storeAdmin->experience_voucher_enabled ?? true)) {
            return jsonFailResponse(trans('voucher_activity_ended', [], 'message'));
        }
        if ($ticketType === TicketRecord::TYPE_WELFARE && $storeAdmin && !($storeAdmin->welfare_voucher_enabled ?? true)) {
            return jsonFailResponse(trans('voucher_activity_ended', [], 'message'));
        }

        // Bug1修复：防并发重复出票，覆盖计数查询+写入全流程
        $lockKey = "voucher:lock:player:{$player->id}";
        if (!\support\Redis::set($lockKey, 1, 'EX', 10, 'NX')) {
            return jsonFailResponse(trans('operation_busy', [], 'message'));
        }
        try {
        // 时间区间：以每天08:00:00作为分界点
        $timeRanges = $this->get8amTimeRanges();
        ['now' => $now, 'todayStart' => $todayStart, 'todayEnd' => $todayEnd, 'yesterdayStart' => $yesterdayStart, 'yesterdayEnd' => $yesterdayEnd, 'isAfter8am' => $isAfter8am] = $timeRanges;

        // ==================== 体验券验证 ====================
        if ($ticketType === TicketRecord::TYPE_EXPERIENCE) {
            $expConfig = $voucherConfig['experience'] ?? [];
            if (empty($expConfig['enabled'])) {
                return jsonFailResponse(trans('voucher_experience_disabled', [], 'message'));
            }

            // 检查是否是新用户
            $registerAfter = $expConfig['register_after'] ?? '2026-07-01 00:00:00';
            if ($player->created_at < $registerAfter) {
                return jsonFailResponse(trans('voucher_experience_not_new_user', [], 'message'));
            }

            // 检查每日领取次数
            $dailyLimit = $expConfig['daily_limit'] ?? 1;
            $todayCount = TicketRecord::query()
                ->where('player_id', $player->id)
                ->where('ticket_type', TicketRecord::TYPE_EXPERIENCE)
                ->where('created_at', '>=', $todayStart)
                ->where('created_at', '<', $todayEnd)
                ->whereNull('deleted_at')
                ->count();

            if ($todayCount >= $dailyLimit) {
                return jsonFailResponse(trans('voucher_experience_daily_limit', [], 'message'));
            }

            // 检查总领取次数
            $totalLimit = $expConfig['total_limit'] ?? 5;
            $totalCount = TicketRecord::query()
                ->where('player_id', $player->id)
                ->where('ticket_type', TicketRecord::TYPE_EXPERIENCE)
                ->whereNull('deleted_at')
                ->count();

            if ($totalCount >= $totalLimit) {
                return jsonFailResponse(trans('voucher_experience_total_limit', ['{limit}' => $totalLimit], 'message'));
            }

            // 体验券打码判定逻辑：第一张免检，第二张起验证昨日打码
            if ($storeAdmin && $storeAdmin->experience_bet_check_enabled && $totalCount > 0) {
                $betThreshold = $expConfig['bet_threshold'] ?? 20000;
                $yesterdayStatDate = $isAfter8am ? date('Y-m-d', strtotime('-1 day')) : date('Y-m-d', strtotime('-2 days'));
                $yesterdayBetAmount = $this->getPlayerBetAmount($player->id, $yesterdayStart, $yesterdayEnd, $yesterdayStatDate);

                if ($yesterdayBetAmount < $betThreshold) {
                    Log::info('体验券打码判定失败', [
                        'player_id' => $player->id,
                        'yesterday_bet_amount' => $yesterdayBetAmount,
                        'required_bet_amount' => $betThreshold,
                    ]);
                    return jsonFailResponse(trans('voucher_experience_bet_insufficient', ['{amount}' => number_format($betThreshold)], 'message'));
                }
            }

            // 使用配置中的固定分数
            $score = $expConfig['score'] ?? 1000;
        }

        // ==================== 福利券验证 ====================
        $welfareRuleType = '';
        if ($ticketType === TicketRecord::TYPE_WELFARE) {
            $welfareConfig = $voucherConfig['welfare'] ?? [];
            if (empty($welfareConfig['enabled'])) {
                return jsonFailResponse(trans('voucher_welfare_disabled', [], 'message'));
            }

            if (!in_array($ruleType, ['today', 'yesterday'])) {
                return jsonFailResponse(trans('voucher_welfare_rule_type_required', [], 'message'));
            }

            $welfareRuleType = $ruleType;

            if ($ruleType === 'today') {
                // 今日规则：检查今日打码量
                $todayStatDate = $isAfter8am ? date('Y-m-d') : date('Y-m-d', strtotime('-1 day'));
                $todayBetAmount = $this->getPlayerBetAmount($player->id, $todayStart, $todayEnd, $todayStatDate);

                $todayWelfareRules = $voucherConfig['today_welfare']['rules'] ?? [];
                $valid = false;
                foreach ($todayWelfareRules as $rule) {
                    if ($rule['score'] == $score && $todayBetAmount >= $rule['bet_amount']) {
                        $valid = true;
                        break;
                    }
                }
                if (!$valid) {
                    return jsonFailResponse(trans('voucher_welfare_today_bet_insufficient', [], 'message'));
                }
            } else {
                // 昨日规则：检查昨日打码量
                $yesterdayStatDate = $isAfter8am ? date('Y-m-d', strtotime('-1 day')) : date('Y-m-d', strtotime('-2 days'));
                $yesterdayBetAmount = $this->getPlayerBetAmount($player->id, $yesterdayStart, $yesterdayEnd, $yesterdayStatDate);

                $yesterdayWelfareRules = $welfareConfig['rules'] ?? [];

                // 找到用户满足的最高档位
                $maxQualifiedScore = 0;
                foreach ($yesterdayWelfareRules as $rule) {
                    if ($yesterdayBetAmount >= $rule['bet_amount'] && $rule['score'] > $maxQualifiedScore) {
                        $maxQualifiedScore = $rule['score'];
                    }
                }

                // 检查是否满足该档位
                if ($score > $maxQualifiedScore) {
                    return jsonFailResponse(trans('voucher_welfare_yesterday_bet_insufficient', [], 'message'));
                }

                // 检查是否只能领取最高档位
                if ($score < $maxQualifiedScore) {
                    return jsonFailResponse(trans('voucher_welfare_higher_tier', ['{score}' => $maxQualifiedScore], 'message'));
                }

                // 检查今日是否已领取过昨日规则的任何档位（DB 层过滤，避免 null extra_data 被跳过）
                $yesterdayClaimedCount = TicketRecord::query()
                    ->where('player_id', $player->id)
                    ->where('ticket_type', TicketRecord::TYPE_WELFARE)
                    ->where('created_at', '>=', $todayStart)
                    ->where('created_at', '<', $todayEnd)
                    ->whereNull('deleted_at')
                    ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(extra_data, '$.rule_type')) = 'yesterday'")
                    ->count();

                if ($yesterdayClaimedCount > 0) {
                    return jsonFailResponse(trans('voucher_welfare_yesterday_claimed', [], 'message'));
                }
            }

            // 检查该档位+规则类型今日是否已领取
            $todayTierCount = TicketRecord::query()
                ->where('player_id', $player->id)
                ->where('ticket_type', TicketRecord::TYPE_WELFARE)
                ->where('score', $score)
                ->where('created_at', '>=', $todayStart)
                ->where('created_at', '<', $todayEnd)
                ->whereNull('deleted_at')
                ->get()
                ->filter(function ($record) use ($welfareRuleType) {
                    if (empty($record->extra_data)) return false;
                    $extraData = is_array($record->extra_data) ? $record->extra_data : json_decode($record->extra_data, true);
                    return isset($extraData['rule_type']) && $extraData['rule_type'] === $welfareRuleType;
                })
                ->count();

            if ($todayTierCount > 0) {
                $ruleName = $welfareRuleType === 'today'
                    ? trans('voucher_rule_today', [], 'message')
                    : trans('voucher_rule_yesterday', [], 'message');
                return jsonFailResponse(trans('voucher_welfare_tier_claimed', ['{rule}' => $ruleName], 'message'));
            }
        }

        // ==================== 创建出票记录 ====================
        try {
            $orderId = TicketRecord::generateOrderId($ticketType);
            $qrCodeNo = TicketRecord::generateQrCodeNo();

            // 解析出票设备ID（中间件设备查询逻辑）
            $issueDeviceId = $this->resolveDeviceId($request);

            $storeName = '';
            if ($player->storeAdmin) {
                $storeName = $player->storeAdmin->nickname ?? $player->storeAdmin->username ?? '';
            }

            // 构建extra_data
            $extraData = null;
            if ($ticketType === TicketRecord::TYPE_WELFARE && !empty($welfareRuleType)) {
                $extraData = json_encode(['rule_type' => $welfareRuleType, 'score' => $score]);
            }

            $ticket = TicketRecord::create([
                'order_id' => $orderId,
                'department_id' => $player->department_id ?? 0,
                'store_admin_id' => $player->store_admin_id ?? 0,
                'store_name' => $storeName,
                'machine_no' => 0,
                'machine_id' => 0,
                'issue_device_id' => $issueDeviceId,
                'player_id' => $player->id,
                'player_name' => $player->name ?? '',
                'score' => $score,
                'qr_code' => $orderId,
                'qr_code_no' => $qrCodeNo,
                'encrypted_content' => $orderId,
                'ticket_type' => $ticketType,
                // 领取入口仅在储值机（/chuzhi），来源标注为储值机
                'source_type' => TicketRecord::SOURCE_TYPE_CHUZHI,
                'extra_data' => $extraData,
                'status' => TicketRecord::STATUS_NORMAL,
                'print_count' => 0,
            ]);

            $typeName = $ticketType === TicketRecord::TYPE_EXPERIENCE
                ? trans('voucher_type_experience', [], 'message')
                : trans('voucher_type_welfare', [], 'message');

            Log::info('玩家领取券成功', [
                'player_id' => $player->id,
                'ticket_type' => $ticketType,
                'score' => $score,
                'order_id' => $orderId,
                'rule_type' => $welfareRuleType,
            ]);

            return jsonSuccessResponse(trans('voucher_claim_success', ['{type}' => $typeName], 'message'), [
                'id' => $ticket->id,
                'order_id' => $orderId,
                'qr_code_no' => $orderId,
                'score' => $score,
                'ticket_type' => $ticketType,
                'ticket_type_name' => $typeName,
                'created_at' => $ticket->created_at->toDateTimeString(),
            ]);
        } catch (\Exception $e) {
            Log::error('领取券失败', [
                'player_id' => $player->id,
                'ticket_type' => $ticketType,
                'score' => $score,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return jsonFailResponse(trans('voucher_claim_failed', ['{message}' => $e->getMessage()], 'message'));
        }
        } finally {
            \support\Redis::del($lockKey);
        }
    }

    /**
     * 验证体验券/福利券领取资格（储值机，print-voucher 资格验证）
     *
     * 领取和使用的判断逻辑合并校验，同时满足才返回 true：
     * - 领取：活动有效期、店铺开关、体验券新用户/每日与总量限额/打码门槛、
     *   福利券今日与昨日档位规则（VoucherService::getClaimableCounts，与 printVoucherTicket 同口径）
     * - 使用：活动有效期内、钱包未锁定、无游玩机台处于开奖中、
     *   钱包余额+机台分数 ≤ open_score_limit（scanOpenScore 福利/体验券分支同口径）
     *
     * 返回 result（领取+使用同时满足才为 true）、claimable_count（今日可领取次数）、
     * claimed_count（今日已领取次数，体验券+福利券合计）、
     * today_bet_amount / yesterday_bet_amount（今日/昨日打码量，08:00 分界，与 getVoucherInfo 同口径）。
     *
     * result 为 false 时返回原因：reason_code（稳定 message key）+ reason（已翻译文案）；
     * 并按券种返回 experience_reason_code / welfare_reason_code（该券种可领时为空串），
     * result 为 true 时 reason / reason_code 为空串。
     *
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function voucherClaimCheck(Request $request): Response
    {
        $player = checkPlayer();

        $claimableCount = 0;
        $claimedCount = 0;

        ['todayStart' => $todayStart, 'todayEnd' => $todayEnd, 'yesterdayStart' => $yesterdayStart, 'yesterdayEnd' => $yesterdayEnd, 'isAfter8am' => $isAfter8am] = $this->get8amTimeRanges();

        // ---- 今日/昨日打码量（08:00 分界，与 getVoucherInfo 同口径） ----
        $todayStatDate = $isAfter8am ? date('Y-m-d') : date('Y-m-d', strtotime('-1 day'));
        $yesterdayStatDate = $isAfter8am ? date('Y-m-d', strtotime('-1 day')) : date('Y-m-d', strtotime('-2 days'));

        $todayBetAmount = 0.0;
        $yesterdayBetAmount = 0.0;
        try {
            $todayBetAmount = $this->getPlayerBetAmount($player->id, $todayStart, $todayEnd, $todayStatDate);
            $yesterdayBetAmount = $this->getPlayerBetAmount($player->id, $yesterdayStart, $yesterdayEnd, $yesterdayStatDate);
        } catch (Throwable $e) {
            // 打码量仅用于展示，查询失败不影响资格判定
            Log::error('voucherClaimCheck: 打码量查询失败', [
                'player_id' => $player->id,
                'error' => $e->getMessage(),
            ]);
        }

        $experienceReasonCode = '';
        $experienceReason = '';
        $welfareReasonCode = '';
        $welfareReason = '';
        $useFail = null;

        try {
            // ---- 领取资格 + 可领取次数（体验券+福利券） ----
            $detail = VoucherService::getClaimableDetail($player);
            $claimableCount = (int)($detail['experience'] ?? 0) + (int)($detail['welfare'] ?? 0);
            $experienceReasonCode = (string)($detail['experience_reason_code'] ?? '');
            $experienceReason = (string)($detail['experience_reason'] ?? '');
            $welfareReasonCode = (string)($detail['welfare_reason_code'] ?? '');
            $welfareReason = (string)($detail['welfare_reason'] ?? '');

            // ---- 今日已领取次数（08:00 分界，与领取规则同口径） ----
            $claimedCount = TicketRecord::query()
                ->where('player_id', $player->id)
                ->whereIn('ticket_type', [TicketRecord::TYPE_EXPERIENCE, TicketRecord::TYPE_WELFARE])
                ->where('created_at', '>=', $todayStart)
                ->where('created_at', '<', $todayEnd)
                ->whereNull('deleted_at')
                ->count();

            // ---- 使用资格（与领取同时满足才返回 true） ----
            $useFail = $this->checkVoucherUseEligibility($player);
            $result = $claimableCount > 0 && $useFail === null;
        } catch (Throwable $e) {
            Log::error('voucherClaimCheck: 资格校验失败', [
                'player_id' => $player->id,
                'error' => $e->getMessage(),
            ]);
            $result = false;
        }

        // ---- 不可领/不可用原因（result 为 true 时为空） ----
        $reasonCode = '';
        $reason = '';
        if (!$result) {
            if ($claimableCount <= 0) {
                // 无可领：优先提示体验券原因，其次福利券
                if ($experienceReasonCode !== '') {
                    $reasonCode = $experienceReasonCode;
                    $reason = $experienceReason;
                } else {
                    $reasonCode = $welfareReasonCode;
                    $reason = $welfareReason;
                }
            } elseif ($useFail !== null) {
                $reasonCode = $useFail['code'];
                $reason = $useFail['message'];
            }

            if ($reasonCode === '') {
                $reasonCode = 'system_error';
                $reason = trans('system_error', [], 'message');
            }
        }

        return jsonSuccessResponse('success', [
            'result' => $result,
            'claimable_count' => $claimableCount,
            'claimed_count' => $claimedCount,
            'today_bet_amount' => $todayBetAmount,
            'yesterday_bet_amount' => $yesterdayBetAmount,
            'reason_code' => $reasonCode,
            'reason' => $reason,
            'experience_reason_code' => $experienceReasonCode,
            'welfare_reason_code' => $welfareReasonCode,
        ]);
    }

    /**
     * 体验券/福利券使用资格判定（scanOpenScore 福利/体验券分支同口径）
     *
     * @param Player $player
     * @param float $excludeAmount 不计入余额门槛的金额（储值触发场景传本次投钞点数，投钞为玩家自有资金不应卡券）
     * @return array|null 可使用返回 null，否则返回 ['code' => message key, 'message' => 翻译后的失败原因]（异常按不可用处理）
     */
    private function checkVoucherUseEligibility(Player $player, float $excludeAmount = 0.0): ?array
    {
        // 活动有效期
        $activityEndTime = (string)config('welfare_ticket.activity_end_time', '');
        if (!empty($activityEndTime) && time() > strtotime($activityEndTime)) {
            Log::info('checkVoucherUseEligibility: 拦截-活动已结束', [
                'player_id' => $player->id,
                'activity_end_time' => $activityEndTime,
            ]);
            return $this->useEligibilityFail('welfare_activity_expired');
        }

        // 钱包锁定不能使用
        $walletLocked = WalletService::isWalletLocked($player->id);
        if ($walletLocked) {
            Log::info('checkVoucherUseEligibility: 拦截-钱包已锁定', ['player_id' => $player->id]);
            return $this->useEligibilityFail('wallet_locked');
        }

        // 游玩中的线上机台（与 scanOpenScore 同口径）
        $playingMachines = Machine::query()
            ->with('machineCategory')
            ->where('gaming_user_id', $player->id)
            ->where('machine_source', Machine::MACHINE_SOURCE_ONLINE)
            ->get();

        $machineScores = 0;
        if ($playingMachines->isNotEmpty()) {
            $lang = request()->header('accept-language', 'zh_CN');

            // 机台开奖中不能使用（获取状态失败按不可用处理，与 scanOpenScore 一致）
            foreach ($playingMachines as $machine) {
                try {
                    $services = MachineServices::createServices($machine, $lang);
                    if ((int)($services->reward_status ?? 0) === 1) {
                        Log::info('checkVoucherUseEligibility: 拦截-机台开奖中', [
                            'player_id' => $player->id,
                            'machine_id' => $machine->id,
                            'machine_code' => $machine->code,
                        ]);
                        return $this->useEligibilityFail('ticket_machine_is_opening', ['{code}' => $machine->code]);
                    }
                } catch (Throwable $e) {
                    Log::error('checkVoucherUseEligibility: 获取机台开奖状态失败', [
                        'player_id' => $player->id,
                        'machine_id' => $machine->id,
                        'error' => $e->getMessage(),
                    ]);
                    return $this->useEligibilityFail('system_error');
                }
            }

            $machineScores = $this->calculateAllMachineScores($player, $playingMachines);
        }

        // 钱包余额 + 机台分数不能超过使用上限
        // 储值触发场景：本次投钞金额（excludeAmount）不计入门槛——投钞是玩家自有资金，不应卡券
        $openScoreLimit = (float)config('welfare_ticket.open_score_limit', 100);
        $currentWalletBalance = WalletService::getBalance($player->id);
        $balanceForCheck = bcsub((string)$currentWalletBalance, (string)$excludeAmount, 2);
        if ((float)$balanceForCheck < 0) {
            $balanceForCheck = '0.00';
        }
        $totalBalance = bcadd($balanceForCheck, (string)$machineScores, 2);

        if ((float)$totalBalance > $openScoreLimit) {
            Log::info('checkVoucherUseEligibility: 拦截-余额超使用上限', [
                'player_id' => $player->id,
                'wallet_balance' => $currentWalletBalance,
                'exclude_deposit' => $excludeAmount,
                'balance_for_check' => (float)$balanceForCheck,
                'machine_scores' => (float)$machineScores,
                'total_balance' => (float)$totalBalance,
                'open_score_limit' => $openScoreLimit,
            ]);
            return $this->useEligibilityFail('ticket_wallet_balance_too_high', ['{limit}' => $openScoreLimit]);
        }

        Log::info('checkVoucherUseEligibility: 通过', [
            'player_id' => $player->id,
            'wallet_balance' => $currentWalletBalance,
            'exclude_deposit' => $excludeAmount,
            'balance_for_check' => (float)$balanceForCheck,
            'machine_scores' => (float)$machineScores,
            'total_balance' => (float)$totalBalance,
            'open_score_limit' => $openScoreLimit,
        ]);

        return null;
    }

    /**
     * 构建使用资格失败返回（code 为 message key）
     *
     * @param string $code
     * @param array $params
     * @return array ['code' => string, 'message' => string]
     */
    private function useEligibilityFail(string $code, array $params = []): array
    {
        return ['code' => $code, 'message' => trans($code, $params, 'message')];
    }

    /**
     * 储值机投钞 + 体验券领取并直接使用（三合一）
     *
     * 用户储值（投钞）触发体验券领取并直接使用，一个接口处理：
     * 1. 储值入库（与 storageRechargeAndWithdraw / MachineController::rechargeAndWithdraw 同口径：
     *    充值订单 TYPE_MACHINE + 钱包加款 + 投钞统计 + 金流明细 + 投钞队列消息）
     * 2. 领取体验券入库（与 printVoucherTicket 体验券分支同口径）
     * 3. 直接使用（与 scanOpenScore 体验券使用同口径：票据核销 + 充值订单 + 金流明细 + 锁钱包）；
     *    余额门槛 open_score_limit 按投钞前余额判定——本次投钞不计入（投钞是玩家自有资金，不应卡券）
     *
     * amount（投钞金额）必填。失败语义：储值独立入账——储值入账提交后，体验券领取/使用失败
     * 不回滚储值，响应返回 voucher_result=false + reason_code/reason；储值自身校验失败（金额非法、
     * 充值关闭、爆机、渠道/币种缺失）则整个接口失败、不入账。
     *
     * 响应：code=200 表示储值已入账，体验券结果看 voucher_result（true 时含 order_id/score/balance，
     * false 时含 reason_code/reason），recharge 为投钞订单信息（order_id/amount/point/balance）。
     *
     * request_id 幂等（与项目其它接口同一套 IdempotentTrait 口径，保证超时可重试）：
     * - 并发占位 30 秒内重复请求返回 request_processing（与其它接口一致）；
     * - 储值提交后立即写"储值已入账"中间记录（15 分钟），同 request_id 重试跳过储值、
     *   只补跑体验券，超时/崩溃/重试都不会重复投钞；
     * - 全部成功后保存最终响应（15 分钟），重试直接返回缓存响应（与其它接口一致）；
     * - 体验券失败不缓存最终结果，同 request_id 重试可补跑体验券（与其它接口失败可重试一致）。
     *
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function claimUseExperienceVoucher(Request $request): Response
    {
        $player = checkPlayer();

        // 兜底保护：任何未捕获异常都不允许带着未提交事务逃逸——webman 日志中间件
        // 在请求结束时检测到未提交事务会自动回滚并抛 "Uncommitted transactions found"，
        // 把真实错误掩盖掉；同时储值若已入账则补写幂等中间记录，保证重试不重复投钞。
        $committedDeposit = null;
        try {
            return $this->handleClaimUseExperience($player, $request, $committedDeposit);
        } catch (\Throwable $e) {
            if (Db::transactionLevel() > 0) {
                Db::rollBack();
            }
            if (!empty($committedDeposit)) {
                $this->saveDepositIdempotent(
                    (string)($request->post('request_id') ?? ''),
                    $committedDeposit,
                    'voucher-claim-use:' . $player->id,
                    $player->id
                );
            }
            Log::error('claimUseExperienceVoucher: 未捕获异常', [
                'player_id' => $player->id,
                'request_id' => $request->post('request_id'),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return jsonFailResponse(trans('ticket_open_score_failed', [], 'message') . ': ' . $e->getMessage());
        }
    }

    /**
     * 三合一主流程（参数校验 → 幂等 → 投钞入库 → 体验券领取使用）
     *
     * 由 claimUseExperienceVoucher 包裹兜底，本方法内异常可正常向外抛出。
     *
     * @param Player $player
     * @param Request $request
     * @param array|null $committedDeposit 出参：储值事务提交后回填充值信息（兜底补写幂等中间记录用）
     * @return Response
     */
    private function handleClaimUseExperience(Player $player, Request $request, ?array &$committedDeposit = null): Response
    {
        // ---------------------------------------- 参数校验（投钞金额必填，与 rechargeAndWithdraw 同口径） ----------------------------------------
        $validator = v::arrayType()
            ->key('amount', v::numericVal()->notEmpty()->setName(trans('amount', [], 'store_machine_message')));
        try {
            $validator->assert($request->all());
        } catch (AllOfException $e) {
            return jsonFailResponse(getValidationMessages($e));
        }
        $amount = $request->post('amount');

        // ---------------------------------------- 冪等性處理 ----------------------------------------
        // request_id 归一化为字符串（strict_types 下 ?string 参数不接受 int）
        $requestId = $request->post('request_id');
        $requestId = $requestId === null ? null : (string)$requestId;
        $operation = 'voucher-claim-use:' . $player->id;

        // 超时重试：同一 request_id 的储值已入账（中间记录）时跳过储值，只补跑体验券，避免重复投钞
        $depositCached = $this->getIdempotentRaw($requestId);
        if (is_array($depositCached) && ($depositCached['status'] ?? '') === 'deposit_done') {
            Log::info('claimUseExperienceVoucher: 储值已入账，跳过储值补跑体验券', [
                'player_id' => $player->id,
                'request_id' => $requestId,
            ]);
            return $this->finishClaimUseExperience($player, $request, (array)($depositCached['deposit'] ?? []), $requestId, $operation);
        }

        $idempotentResponse = $this->checkIdempotent($requestId, $operation, $player->id);
        if ($idempotentResponse !== null) {
            return $idempotentResponse;
        }
        if (!$this->reserveIdempotent($requestId, $operation, $player->id)) {
            $response = $this->checkIdempotent($requestId, $operation, $player->id);
            return $response ?? jsonFailResponse(trans('request_processing', [], 'message'));
        }

        // ---------------------------------------- 储值前置校验（失败不入账） ----------------------------------------
        if ($player->status_offline_open == 0) {
            $this->releaseIdempotent($requestId);
            return jsonFailResponse(trans('recharge_closed', [], 'message'));
        }

        $crashCheck = checkMachineCrash($player);
        if ($crashCheck['crashed']) {
            $this->releaseIdempotent($requestId);
            return jsonFailResponse(trans('machine_crashed_cannot_recharge', [], 'message'));
        }

        /** @var Channel $channel */
        $channel = Channel::query()->where('department_id', $player->department_id)->first();
        if (empty($channel)) {
            $this->releaseIdempotent($requestId);
            return jsonFailResponse(trans('channel_not_found', [], 'message'));
        }
        if ($channel->recharge_status == 0) {
            $this->releaseIdempotent($requestId);
            return jsonFailResponse(trans('recharge_closed', [], 'message'));
        }

        /** @var Currency $currency */
        $currency = Currency::query()->where('identifying', $channel->currency)->where('status', 1)->whereNull('deleted_at')->select(['id', 'identifying', 'ratio'])->first();
        if (empty($currency)) {
            $this->releaseIdempotent($requestId);
            return jsonFailResponse(trans('currency_no_setting', [], 'message'));
        }
        $depositPoint = bcdiv((string)$amount, (string)$currency->ratio, 2);
        if ($depositPoint <= 0) {
            $this->releaseIdempotent($requestId);
            return jsonFailResponse(trans('currency_no_setting', [], 'message'));
        }

        // ---------------------------------------- 储值入库（独立事务，提交后不因体验券失败回滚） ----------------------------------------
        try {
            Db::beginTransaction();

            $depositOrderId = createOrderNo();
            $depositRecord = new PlayerRechargeRecord();
            $depositRecord->player_id = $player->id;
            $depositRecord->talk_user_id = $player->talk_user_id;
            $depositRecord->department_id = $player->department_id;
            $depositRecord->tradeno = $depositOrderId;
            $depositRecord->player_name = $player->name ?? '';
            $depositRecord->player_phone = $player->phone ?? '';
            $depositRecord->money = $amount;
            $depositRecord->inmoney = $amount;
            $depositRecord->rate = $currency->ratio;
            $depositRecord->actual_rate = $currency->ratio;
            $depositRecord->setting_id = 0;
            $depositRecord->point = $depositPoint;
            $depositRecord->currency = $channel->currency;
            $depositRecord->type = PlayerRechargeRecord::TYPE_MACHINE;
            $depositRecord->status = PlayerRechargeRecord::STATUS_RECHARGED_SUCCESS;
            $depositRecord->finish_time = date('Y-m-d H:i:s');
            $depositRecord->save();

            $beforeBalance = WalletService::getBalance($player->id);

            // ✅ Lua 原子性加款（自动同步数据库）
            // 注意：本文件 declare(strict_types=1)，bcdiv 返回字符串，必须显式转 float
            $incrementResult = WalletService::atomicIncrement($player->id, (float)$depositPoint);
            if (!isset($incrementResult['ok']) || $incrementResult['ok'] != 1) {
                Db::rollBack();
                $this->releaseIdempotent($requestId);
                return jsonFailResponse(trans('ticket_open_score_failed', [], 'message'));
            }
            $afterBalance = $incrementResult['balance'];

            // 投钞统计（与 rechargeAndWithdraw 同口径；player_extend 缺失时跳过统计，不阻断入账）
            if ($player->player_extend) {
                $player->player_extend->machine_put_amount = bcadd((string)$player->player_extend->machine_put_amount, (string)$amount, 2);
                $player->player_extend->machine_put_point = bcadd((string)$player->player_extend->machine_put_point, (string)$depositPoint, 2);
                $player->player_extend->recharge_amount = bcadd((string)$player->player_extend->recharge_amount, (string)$depositPoint, 2);
                $player->push();
            } else {
                Log::warning('claimUseExperienceVoucher: 玩家缺少 player_extend，跳过投钞统计', [
                    'player_id' => $player->id,
                ]);
            }

            // 金流明细
            $depositDelivery = new PlayerDeliveryRecord();
            $depositDelivery->player_id = $player->id;
            $depositDelivery->department_id = $player->department_id ?? 0;
            $depositDelivery->device_id = $this->resolveDeviceId($request);
            $depositDelivery->target = $depositRecord->getTable();
            $depositDelivery->target_id = $depositRecord->id;
            $depositDelivery->type = PlayerDeliveryRecord::TYPE_MACHINE;
            $depositDelivery->source = 'storage_recharge';
            $depositDelivery->amount = $depositPoint;
            $depositDelivery->amount_before = $incrementResult['old'] ?? $beforeBalance;
            $depositDelivery->amount_after = $afterBalance;
            $depositDelivery->tradeno = $depositOrderId;
            $depositDelivery->remark = '';
            $depositDelivery->save();

            // 出参回填：提交后若后续步骤炸掉，兜底处可据此补写幂等中间记录
            $committedDeposit = [
                'order_id' => $depositOrderId,
                'amount' => (float)$amount,
                'point' => (float)$depositPoint,
                'balance' => (float)$afterBalance,
            ];

            Db::commit();
        } catch (\Throwable $e) {
            $committedDeposit = null;
            if (Db::transactionLevel() > 0) {
                Db::rollBack();
            }
            $this->releaseIdempotent($requestId);
            Log::error('claimUseExperienceVoucher: 储值入库失败', [
                'player_id' => $player->id,
                'error' => $e->getMessage(),
            ]);
            return jsonFailResponse(trans('system_error', [], 'message') . ': ' . $e->getMessage());
        }

        $rechargeData = $committedDeposit;

        // 立即写"储值已入账"中间记录（覆盖30秒占位）：超时/崩溃后同 request_id 重试可跳过储值
        $this->saveDepositIdempotent($requestId, $rechargeData, $operation, $player->id);

        Log::info('claimUseExperienceVoucher: 储值入账成功', [
            'player_id' => $player->id,
            'request_id' => $requestId,
            'deposit_order_id' => $rechargeData['order_id'] ?? '',
            'amount' => $rechargeData['amount'] ?? 0,
            'point' => $rechargeData['point'] ?? 0,
            'balance_after_deposit' => $rechargeData['balance'] ?? 0,
        ]);

        // 发送队列消息（与 rechargeAndWithdraw 同口径）
        try {
            queueClient::send('game-depositAmount', [
                'player_id' => $player->id,
                'amount' => $depositPoint,
            ]);
        } catch (\Throwable $e) {
            Log::error('claimUseExperienceVoucher: 投钞队列消息发送失败', [
                'player_id' => $player->id,
                'error' => $e->getMessage(),
            ]);
        }

        // ---------------------------------------- 体验券领取 + 使用（失败不影响储值，且可重试补跑） ----------------------------------------
        return $this->finishClaimUseExperience($player, $request, $rechargeData, $requestId, $operation);
    }

    /**
     * 体验券领取 + 使用（内部，储值入账后调用）
     *
     * 领取判定（与 printVoucherTicket 体验券分支同口径）→ 使用判定（与 scanOpenScore 体验券分支
     * 同口径）→ 同一事务入库使用。领取与使用同事务：使用失败时领取一并回滚。
     *
     * @param Player $player
     * @param Request $request
     * @param float $depositPoint 本次投钞点数（余额门槛判定时排除，见 checkVoucherUseEligibility）
     * @return array ['success' => bool, 'data' => array, 'reason_code' => string, 'reason' => string]
     */
    private function claimUseExperienceInternal(Player $player, Request $request, float $depositPoint = 0.0): array
    {
        // ---------------------------------------- 领取判定（与 printVoucherTicket 体验券分支同口径） ----------------------------------------
        if (!$this->isActivityValid()) {
            Log::info('claimUseExperienceInternal: 拦截-活动已结束', ['player_id' => $player->id]);
            return $this->voucherFail('voucher_activity_ended');
        }

        /** @var \app\model\AdminUser $storeAdmin */
        $storeAdmin = \app\model\AdminUser::query()->find($player->store_admin_id);
        if ($storeAdmin && !($storeAdmin->experience_voucher_enabled ?? true)) {
            Log::info('claimUseExperienceInternal: 拦截-店铺未开启体验券', [
                'player_id' => $player->id,
                'store_admin_id' => $player->store_admin_id,
                'experience_voucher_enabled' => $storeAdmin->experience_voucher_enabled ?? null,
            ]);
            return $this->voucherFail('voucher_activity_ended');
        }

        // 防并发重复领取（与 printVoucherTicket 同口径）
        $lockKey = "voucher:lock:player:{$player->id}";
        if (!\support\Redis::set($lockKey, 1, 'EX', 10, 'NX')) {
            return $this->voucherFail('operation_busy');
        }

        try {
            $timeRanges = $this->get8amTimeRanges();
            ['todayStart' => $todayStart, 'todayEnd' => $todayEnd, 'yesterdayStart' => $yesterdayStart, 'yesterdayEnd' => $yesterdayEnd, 'isAfter8am' => $isAfter8am] = $timeRanges;

            $voucherConfig = config('voucher');
            $expConfig = $voucherConfig['experience'] ?? [];
            if (empty($expConfig['enabled'])) {
                Log::info('claimUseExperienceInternal: 拦截-体验券功能未启用', ['player_id' => $player->id]);
                return $this->voucherFail('voucher_experience_disabled');
            }

            // 检查是否是新用户
            $registerAfter = $expConfig['register_after'] ?? '2026-07-01 00:00:00';
            if ($player->created_at < $registerAfter) {
                Log::info('claimUseExperienceInternal: 拦截-非新用户', [
                    'player_id' => $player->id,
                    'player_created_at' => (string)$player->created_at,
                    'register_after' => $registerAfter,
                ]);
                return $this->voucherFail('voucher_experience_not_new_user');
            }

            // 检查每日领取次数
            $dailyLimit = $expConfig['daily_limit'] ?? 1;
            $todayCount = TicketRecord::query()
                ->where('player_id', $player->id)
                ->where('ticket_type', TicketRecord::TYPE_EXPERIENCE)
                ->where('created_at', '>=', $todayStart)
                ->where('created_at', '<', $todayEnd)
                ->whereNull('deleted_at')
                ->count();
            if ($todayCount >= $dailyLimit) {
                Log::info('claimUseExperienceInternal: 拦截-今日领取次数已满', [
                    'player_id' => $player->id,
                    'today_claimed' => $todayCount,
                    'daily_limit' => $dailyLimit,
                ]);
                return $this->voucherFail('voucher_experience_daily_limit');
            }

            // 检查总领取次数
            $totalLimit = $expConfig['total_limit'] ?? 5;
            $totalCount = TicketRecord::query()
                ->where('player_id', $player->id)
                ->where('ticket_type', TicketRecord::TYPE_EXPERIENCE)
                ->whereNull('deleted_at')
                ->count();
            if ($totalCount >= $totalLimit) {
                Log::info('claimUseExperienceInternal: 拦截-总量已达上限', [
                    'player_id' => $player->id,
                    'total_claimed' => $totalCount,
                    'total_limit' => $totalLimit,
                ]);
                return $this->voucherFail('voucher_experience_total_limit', ['{limit}' => $totalLimit]);
            }

            // 体验券打码判定：第一张免检，第二张起验证昨日打码
            $betCheckEnabled = (bool)($storeAdmin && $storeAdmin->experience_bet_check_enabled && $totalCount > 0);
            if ($betCheckEnabled) {
                $betThreshold = $expConfig['bet_threshold'] ?? 20000;
                $yesterdayStatDate = $isAfter8am ? date('Y-m-d', strtotime('-1 day')) : date('Y-m-d', strtotime('-2 days'));
                $yesterdayBetAmount = $this->getPlayerBetAmount($player->id, $yesterdayStart, $yesterdayEnd, $yesterdayStatDate);
                if ($yesterdayBetAmount < $betThreshold) {
                    Log::info('claimUseExperienceInternal: 拦截-昨日打码不足', [
                        'player_id' => $player->id,
                        'yesterday_bet_amount' => $yesterdayBetAmount,
                        'bet_threshold' => $betThreshold,
                    ]);
                    return $this->voucherFail('voucher_experience_bet_insufficient', ['{amount}' => number_format($betThreshold)]);
                }
            }

            // 使用配置中的固定分数（与 printVoucherTicket 体验券分支一致，不接受客户端传分）
            $score = (float)($expConfig['score'] ?? 1000);

            Log::info('claimUseExperienceInternal: 领取判定通过', [
                'player_id' => $player->id,
                'today_claimed' => $todayCount,
                'daily_limit' => $dailyLimit,
                'total_claimed' => $totalCount,
                'total_limit' => $totalLimit,
                'bet_check_enabled' => $betCheckEnabled,
                'score' => $score,
            ]);

            // ---------------------------------------- 使用判定（与 scanOpenScore 体验券使用同口径） ----------------------------------------
            $crashCheck = checkMachineCrash($player);
            if ($crashCheck['crashed']) {
                Log::info('claimUseExperienceInternal: 拦截-爆机', [
                    'player_id' => $player->id,
                    'current_amount' => $crashCheck['current_amount'] ?? null,
                    'crash_amount' => $crashCheck['crash_amount'] ?? null,
                ]);
                return $this->voucherFail('machine_crashed_cannot_open_score');
            }

            $useFail = $this->checkVoucherUseEligibility($player, $depositPoint);
            if ($useFail !== null) {
                Log::info('claimUseExperienceInternal: 拦截-使用资格不通过', [
                    'player_id' => $player->id,
                    'reason_code' => $useFail['code'],
                    'reason' => $useFail['message'],
                ]);
                return $this->voucherFail($useFail['code'], [], $useFail['message']);
            }

            // ---------------------------------------- 入库 + 使用（同一事务） ----------------------------------------
            $orderId = TicketRecord::generateOrderId(TicketRecord::TYPE_EXPERIENCE);
            $qrCodeNo = TicketRecord::generateQrCodeNo();
            $issueDeviceId = $this->resolveDeviceId($request);

            $storeName = '';
            if ($player->storeAdmin) {
                $storeName = $player->storeAdmin->nickname ?? $player->storeAdmin->username ?? '';
            }

            Db::beginTransaction();

            // 1. 生成体验券入库
            $ticket = TicketRecord::create([
                'order_id' => $orderId,
                'department_id' => $player->department_id ?? 0,
                'store_admin_id' => $player->store_admin_id ?? 0,
                'store_name' => $storeName,
                'machine_no' => 0,
                'machine_id' => 0,
                'issue_device_id' => $issueDeviceId,
                'player_id' => $player->id,
                'player_name' => $player->name ?? '',
                'score' => $score,
                'qr_code' => $orderId,
                'qr_code_no' => $qrCodeNo,
                'encrypted_content' => $orderId,
                'ticket_type' => TicketRecord::TYPE_EXPERIENCE,
                // 领取入口仅在储值机（/chuzhi），来源标注为储值机
                'source_type' => TicketRecord::SOURCE_TYPE_CHUZHI,
                'extra_data' => null,
                'status' => TicketRecord::STATUS_NORMAL,
                'print_count' => 0,
            ]);

            // 2. 直接使用：上分（与 scanOpenScore 同口径）
            $previousBalance = WalletService::getBalance($player->id);

            $channel = Channel::query()->where('department_id', $player->department_id)->first();
            $currency = $channel ? Currency::query()->where('identifying', $channel->currency)->where('status', 1)->whereNull('deleted_at')->first() : null;
            $currencyIdentifying = $currency ? $currency->identifying : '';
            $money = $currency ? bcdiv((string)$score, (string)$currency->ratio, 2) : $score;

            // 使用记录：充值订单
            $playerRechargeRecord = new PlayerRechargeRecord();
            $playerRechargeRecord->player_id = $player->id;
            $playerRechargeRecord->talk_user_id = $player->talk_user_id;
            $playerRechargeRecord->department_id = $player->department_id;
            $playerRechargeRecord->tradeno = $orderId;
            $playerRechargeRecord->player_name = $player->name ?? '';
            $playerRechargeRecord->player_phone = $player->phone ?? '';
            $playerRechargeRecord->money = $money;
            $playerRechargeRecord->inmoney = $money;
            $playerRechargeRecord->currency = $currencyIdentifying;
            $playerRechargeRecord->type = PlayerRechargeRecord::TYPE_ARTIFICIAL;
            $playerRechargeRecord->point = $score;
            $playerRechargeRecord->status = PlayerRechargeRecord::STATUS_RECHARGED_SUCCESS;
            $playerRechargeRecord->remark = "体验券使用: {$score}元";
            $playerRechargeRecord->finish_time = date('Y-m-d H:i:s');
            $playerRechargeRecord->user_id = 0;
            $playerRechargeRecord->user_name = '';
            $playerRechargeRecord->save();

            // ✅ Lua 原子性加款（自动同步数据库）
            $incrementResult = WalletService::atomicIncrement($player->id, $score);
            if (!isset($incrementResult['ok']) || $incrementResult['ok'] != 1) {
                Db::rollBack();
                return $this->voucherFail('ticket_open_score_failed');
            }
            $currentBalance = $incrementResult['balance'];

            // 3. 生成使用记录：票据核销字段
            $ticket->update([
                'status' => TicketRecord::STATUS_MACHINE_USED,
                'scanned_at' => date('Y-m-d H:i:s'),
                'scanned_by' => $player->id,
                'redeem_device_id' => $issueDeviceId,
            ]);

            // 更新玩家充值统计（player_extend 缺失时跳过统计，不阻断使用）
            if ($player->player_extend) {
                $player->player_extend->recharge_amount = bcadd((string)$player->player_extend->recharge_amount, (string)$score, 2);
                $player->push();
            } else {
                Log::warning('claimUseExperienceInternal: 玩家缺少 player_extend，跳过充值统计', [
                    'player_id' => $player->id,
                ]);
            }

            // 使用记录：金流明细
            $playerDeliveryRecord = new PlayerDeliveryRecord;
            $playerDeliveryRecord->player_id = $player->id;
            $playerDeliveryRecord->department_id = $player->department_id ?? 0;
            $playerDeliveryRecord->target = $playerRechargeRecord->getTable();
            $playerDeliveryRecord->target_id = $playerRechargeRecord->id;
            $playerDeliveryRecord->type = PlayerDeliveryRecord::TYPE_RECHARGE;
            $playerDeliveryRecord->source = 'ticket_open_score';
            $playerDeliveryRecord->amount = $score;
            $playerDeliveryRecord->amount_before = $incrementResult['old'] ?? $previousBalance;
            $playerDeliveryRecord->amount_after = $currentBalance;
            $playerDeliveryRecord->tradeno = $orderId;
            $playerDeliveryRecord->remark = "体验券使用: {$score}元";
            $playerDeliveryRecord->save();

            Db::commit();

            // ✅ 事务提交后更新爆机状态
            WalletService::checkMachineCrashAfterTransaction($player->id, $currentBalance, $playerDeliveryRecord->amount_before);

            // 🔒 使用后锁定钱包（与 scanOpenScore 福利/体验券分支同口径）
            WalletService::lockWallet($player->id, 'ticket_type_' . TicketRecord::TYPE_EXPERIENCE);

            Log::info('claimUseExperienceInternal: 体验券领取并使用成功', [
                'player_id' => $player->id,
                'order_id' => $orderId,
                'ticket_id' => $ticket->id,
                'score' => $score,
                'balance' => $currentBalance,
                'wallet_locked' => true,
            ]);

            return [
                'success' => true,
                'data' => [
                    'order_id' => $orderId,
                    'score' => $score,
                    'balance' => $currentBalance,
                ],
                'reason_code' => '',
                'reason' => '',
            ];
        } catch (BusinessException $e) {
            if (Db::transactionLevel() > 0) {
                Db::rollBack();
            }
            Log::error('claimUseExperienceVoucher: 业务异常', [
                'player_id' => $player->id,
                'error' => $e->getMessage(),
            ]);
            return $this->voucherFail('ticket_open_score_failed', [], $e->getMessage());
        } catch (\Throwable $e) {
            if (Db::transactionLevel() > 0) {
                Db::rollBack();
            }
            Log::error('claimUseExperienceVoucher: 系统异常', [
                'player_id' => $player->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return $this->voucherFail('ticket_open_score_failed', [], trans('ticket_open_score_failed', [], 'message') . ': ' . $e->getMessage());
        } finally {
            \support\Redis::del($lockKey);
        }
    }

    /**
     * 构建体验券领取/使用失败返回（code 为 message key）
     *
     * @param string $code
     * @param array $params
     * @param string|null $reason 已翻译文案（缺省按 code 翻译）
     * @return array ['success' => false, 'data' => [], 'reason_code' => string, 'reason' => string]
     */
    private function voucherFail(string $code, array $params = [], ?string $reason = null): array
    {
        return [
            'success' => false,
            'data' => [],
            'reason_code' => $code,
            'reason' => $reason ?? trans($code, $params, 'message'),
        ];
    }

    /**
     * 读取幂等记录原始数据（识别"储值已入账"中间记录，供超时重试跳过储值）
     *
     * Redis 异常时不阻塞业务（返回 null 走正常流程，与 IdempotentTrait 降级策略一致）。
     *
     * @param string|null $requestId
     * @return array|null
     */
    private function getIdempotentRaw(?string $requestId): ?array
    {
        if (empty($requestId)) {
            return null;
        }

        try {
            $raw = \support\Redis::connection()->get($this->getIdempotentKeyPrefix() . $requestId);
            if ($raw === false || $raw === null) {
                return null;
            }
            $data = json_decode($raw, true);

            return is_array($data) ? $data : null;
        } catch (\Throwable $e) {
            Log::error('claimUseExperienceVoucher: 幂等记录读取失败', [
                'request_id' => $requestId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * 写入"储值已入账"中间幂等记录（覆盖占位，TTL 与最终记录一致）
     *
     * 储值提交后立即调用：进程崩溃/超时后同 request_id 重试可凭此记录跳过储值，
     * 只补跑体验券，保证同一 request_id 储值至多入账一次。
     *
     * @param string|null $requestId
     * @param array $rechargeData 储值订单信息（order_id/amount/point/balance）
     * @param string $operation
     * @param int|null $playerId
     * @return void
     */
    private function saveDepositIdempotent(?string $requestId, array $rechargeData, string $operation, ?int $playerId = null): void
    {
        if (empty($requestId)) {
            return;
        }

        try {
            $data = [
                'status' => 'deposit_done',
                'deposit' => $rechargeData,
                'operation' => $operation,
                'player_id' => $playerId,
                'created_at' => time(),
            ];
            \support\Redis::connection()->setex(
                $this->getIdempotentKeyPrefix() . $requestId,
                $this->getIdempotentTtl(),
                json_encode($data, JSON_UNESCAPED_UNICODE)
            );

            Log::info('claimUseExperienceVoucher: 储值幂等中间记录已保存', [
                'player_id' => $playerId,
                'request_id' => $requestId,
            ]);
        } catch (\Throwable $e) {
            Log::error('claimUseExperienceVoucher: 储值幂等中间记录保存失败', [
                'player_id' => $playerId,
                'request_id' => $requestId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 体验券领取+使用收尾：执行券流程并组装响应（储值已入账后的公共出口）
     *
     * 幂等口径（与项目其它接口一致）：成功保存最终响应（重试直接返回缓存）；
     * 失败不缓存最终结果、刷新"储值已入账"中间记录，同 request_id 重试跳过储值只补跑体验券。
     *
     * @param Player $player
     * @param Request $request
     * @param array $rechargeData 储值订单信息（order_id/amount/point/balance）
     * @param string|null $requestId
     * @param string $operation
     * @return Response
     */
    private function finishClaimUseExperience(Player $player, Request $request, array $rechargeData, ?string $requestId, string $operation): Response
    {
        // 券流程任何异常都不允许再向外抛出（储值已入账，必须给出明确响应）
        try {
            $voucher = $this->claimUseExperienceInternal($player, $request, (float)($rechargeData['point'] ?? 0));
        } catch (\Throwable $e) {
            Log::error('claimUseExperienceVoucher: 体验券处理异常', [
                'player_id' => $player->id,
                'request_id' => $requestId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $voucher = $this->voucherFail(
                'ticket_open_score_failed',
                [],
                trans('ticket_open_score_failed', [], 'message') . ': ' . $e->getMessage()
            );
        }

        Log::info('finishClaimUseExperience: 体验券处理结果', [
            'player_id' => $player->id,
            'request_id' => $requestId,
            'success' => $voucher['success'],
            'reason_code' => $voucher['reason_code'] ?? '',
            'reason' => $voucher['reason'] ?? '',
        ]);

        if ($voucher['success']) {
            $response = jsonSuccessResponse(trans('ticket_open_score_success', [], 'message'), array_merge($voucher['data'], [
                'voucher_result' => true,
                'reason_code' => '',
                'reason' => '',
                'recharge' => $rechargeData,
                'wallet_locked' => true,
            ]));

            // 成功才保存最终幂等记录（覆盖中间记录）
            $this->saveIdempotent($requestId, $response, $operation, $player->id);

            return $response;
        }

        // 券失败：不保存最终记录，刷新"储值已入账"中间记录，同 request_id 重试可补跑体验券
        $this->saveDepositIdempotent($requestId, $rechargeData, $operation, $player->id);

        return jsonSuccessResponse('success', [
            'voucher_result' => false,
            'reason_code' => $voucher['reason_code'],
            'reason' => $voucher['reason'],
            'balance' => (float)WalletService::getBalance($player->id),
            'wallet_locked' => WalletService::isWalletLocked($player->id),
            'recharge' => $rechargeData,
        ]);
    }

    /**
     * 扫码获取票据详情
     *
     * @param Request $request
     * @return Response
     * @throws PlayerCheckException
     */
    public function scanDetail(Request $request): Response
    {
        // 验证储值机设备
        $deviceResult = $this->validateStorageDevice($request);
        if ($deviceResult instanceof Response) {
            return $deviceResult;
        }
        /** @var AdminDevice $device */
        $device = $deviceResult;

        $orderId = $request->post('order_id', '');
        if (empty($orderId)) {
            return jsonFailResponse(trans('ticket_order_id_empty', [], 'message'));
        }

        // 通过 order_id 或 qr_code 查询票据
        /** @var TicketRecord $ticket */
        $ticket = TicketRecord::where('order_id', $orderId)
            ->orWhere('qr_code', $orderId)
            ->first();

        if (!$ticket) {
            return jsonFailResponse(trans('ticket_not_found', [], 'message'));
        }

        // 验证票据和储值机在同一店铺
        if ((int)$ticket->store_admin_id !== (int)$device->store_admin_id) {
            Log::warning('scanDetail: 票据和储值机不在同一店铺', [
                'order_id' => $orderId,
                'ticket_store_admin_id' => $ticket->store_admin_id,
                'device_store_admin_id' => $device->store_admin_id,
            ]);
            return jsonFailResponse(trans('ticket_device_store_mismatch', [], 'message'));
        }

        // 验证票据状态
        $ticketStatus = (int)$ticket->status;
        if ($ticketStatus === TicketRecord::STATUS_DISABLED) {
            return jsonFailResponse(trans('ticket_disabled', [], 'message'));
        }
        if ($ticketStatus === TicketRecord::STATUS_BACKEND_USED) {
            return jsonFailResponse(trans('ticket_backend_used', [], 'message'));
        }
        if ($ticketStatus === TicketRecord::STATUS_MACHINE_USED) {
            return jsonFailResponse(trans('ticket_machine_used', [], 'message'));
        }
        if ($ticketStatus === TicketRecord::STATUS_SPLIT) {
            return jsonFailResponse(trans('ticket_already_split', [], 'message'));
        }
        if ($ticketStatus === TicketRecord::STATUS_MERGED) {
            return jsonFailResponse(trans('ticket_already_merged', [], 'message'));
        }

        // 检查是否过期
        $isExpired = $ticket->isExpired();

        // 判断是否可以拆票/合票
        $canSplit = false;
        $canMerge = false;

        if ((int)$ticket->status === TicketRecord::STATUS_NORMAL && !$isExpired) {
            if ((int)$ticket->ticket_type === TicketRecord::TYPE_WITHDRAW) {
                // 洗分票：可拆可合
                $canSplit = true;
                $canMerge = true;
            } elseif ((int)$ticket->ticket_type === TicketRecord::TYPE_RECHARGE) {
                // 开分票：只能合不能拆
                $canMerge = true;
            }
        }

        return jsonSuccessResponse('success', [
            'id' => $ticket->id,
            'order_id' => $ticket->order_id ?? '',
            'player_id' => $ticket->player_id ?? 0,
            'qr_code' => $ticket->qr_code ?? '',
            'qr_code_no' => $ticket->qr_code_no ?? '',
            'score' => $ticket->score ?? 0,
            'ticket_type' => $ticket->ticket_type ?? 0,
            'ticket_type_name' => $ticket->ticket_type_name ?? '',
            'status' => $ticket->status ?? 0,
            'status_name' => $ticket->status_name ?? '',
            'source_type' => $ticket->source_type ?? '',
            'operation_type' => $ticket->operation_type ?? 0,
            'operation_type_name' => $ticket->operation_type_name ?? '',
            'store_name' => $ticket->store_name ?? '',
            'player_name' => $ticket->player_name ?? '',
            'created_at' => $ticket->created_at ? $ticket->created_at->toDateTimeString() : '',
            'is_expired' => $isExpired,
            'can_split' => $canSplit,
            'can_merge' => $canMerge,
        ]);
    }

    /**
     * 获取储值机版本号和下载链接
     *
     * @param Request $request
     * @return Response
     */
    public function getVersion(Request $request): Response
    {
        // 验证储值机设备
        $deviceResult = $this->validateStorageDevice($request);
        if ($deviceResult instanceof Response) {
            return $deviceResult;
        }
        /** @var AdminDevice $device */
        $device = $deviceResult;

        // 根据储值机所属渠道获取版本号
        $versionSetting = SystemSetting::where('department_id', $device->department_id)
            ->where('feature', 'ticket_machine_version')
            ->where('status', 1)
            ->first();

        // 根据储值机所属渠道获取下载链接
        $downloadSetting = SystemSetting::where('department_id', $device->department_id)
            ->where('feature', 'ticket_machine_download_url')
            ->where('status', 1)
            ->first();

        return jsonSuccessResponse('success', [
            'version' => $versionSetting ? $versionSetting->content : '',
            'download_url' => $downloadSetting ? $downloadSetting->content : '',
        ]);
    }

    /**
     * 拆票 - 将一张票拆分成两张票
     *
     * @param Request $request
     * @return Response
     * @throws Throwable
     */
    public function splitTicket(Request $request): Response
    {
        // 不需要玩家登录，使用站点和设备认证

        $ticketId = $request->post('ticket_id', 0);
        $splitScore = $request->post('split_score');

        if (empty($ticketId) || intval($ticketId) <= 0) {
            return jsonFailResponse(trans('ticket_id_required', [], 'message'));
        }

        if ($splitScore === null || $splitScore === '' || floatval($splitScore) <= 0) {
            return jsonFailResponse(trans('ticket_split_score_invalid', [], 'message'));
        }

        $splitScore = floatval($splitScore);

        // 验证设备（储值机才能执行拆票）
        $deviceResult = $this->validateStorageDevice($request);
        if ($deviceResult instanceof Response) {
            return $deviceResult;
        }
        /** @var AdminDevice $device */
        $device = $deviceResult;

        // 幂等性检查（不使用玩家ID）
        $requestId = $request->post('request_id');
        $idempotentResponse = $this->checkIdempotent($requestId, 'ticket-split:' . $ticketId, 0);
        if ($idempotentResponse !== null) {
            return $idempotentResponse;
        }

        // 提前占位（防止并发）
        if (!$this->reserveIdempotent($requestId, 'ticket-split:' . $ticketId, 0)) {
            $response = $this->checkIdempotent($requestId, 'ticket-split:' . $ticketId, 0);
            return $response ?? jsonFailResponse(trans('request_processing', [], 'message'));
        }

        // 获取分布式锁
        $lockKey = 'ticket:split_lock:' . $ticketId;
        $lockTtl = 10;
        $lock = \support\Redis::set($lockKey, 1, 'EX', $lockTtl, 'NX');

        if (!$lock) {
            $this->releaseIdempotent($requestId);
            return jsonFailResponse(trans('ticket_processing', [], 'message'));
        }

        try {
            // 查询票据（使用主键ID）
            /** @var TicketRecord $ticket */
            $ticket = TicketRecord::find($ticketId);

            if (!$ticket) {
                $this->releaseIdempotent($requestId);
                return jsonFailResponse(trans('ticket_not_found', [], 'message'));
            }

            // 验证票据是否可操作
            $validationResult = $this->validateTicketForOperation($ticket, $device, 'splitTicket');
            if ($validationResult !== null) {
                $this->releaseIdempotent($requestId);
                return $validationResult;
            }

            // 验证拆分分值
            $originalScore = (float)$ticket->score;
            if ($splitScore >= $originalScore) {
                $this->releaseIdempotent($requestId);
                return jsonFailResponse(trans('ticket_split_score_too_large', [], 'message'));
            }

            // 计算剩余分值
            $remainScore = bcsub((string)$originalScore, (string)$splitScore, 2);
            if ((float)$remainScore <= 0) {
                $this->releaseIdempotent($requestId);
                return jsonFailResponse(trans('ticket_split_score_invalid', [], 'message'));
            }

            DB::beginTransaction();

            try {
                // 创建两张新票据
                $ticket1 = $this->createNewTicket($ticket, (float)$splitScore, TicketRecord::SOURCE_TYPE_SPLIT, (int)$device->id);
                $ticket2 = $this->createNewTicket($ticket, (float)$remainScore, TicketRecord::SOURCE_TYPE_SPLIT, (int)$device->id);

                // 更新原票状态
                $ticket->update([
                    'status' => TicketRecord::STATUS_SPLIT,
                    'related_ticket_ids' => [$ticket1->id, $ticket2->id],
                    'operation_type' => TicketRecord::OPERATION_SPLIT,
                    'operated_at' => date('Y-m-d H:i:s'),
                    'operated_by' => 0,  // 无玩家登录
                ]);

                DB::commit();

                // 保存幂等性记录
                $response = jsonSuccessResponse(trans('ticket_split_success', [], 'message'), [
                    'original_ticket' => [
                        'id' => $ticket->id,
                        'order_id' => $ticket->order_id,
                        'score' => $ticket->score,
                        'status' => TicketRecord::STATUS_SPLIT,
                        'status_name' => $ticket->status_name,
                    ],
                    'new_tickets' => [
                        [
                            'id' => $ticket1->id,
                            'order_id' => $ticket1->order_id,
                            'score' => $splitScore,
                            'ticket_type' => $ticket1->ticket_type,
                            'ticket_type_name' => $ticket1->ticket_type_name,
                            'source_type' => $ticket1->source_type,
                            'qr_code' => $ticket1->qr_code,
                            'qr_code_no' => $ticket1->qr_code_no,
                            'store_name' => $ticket1->store_name,
                        ],
                        [
                            'id' => $ticket2->id,
                            'order_id' => $ticket2->order_id,
                            'score' => $remainScore,
                            'ticket_type' => $ticket2->ticket_type,
                            'ticket_type_name' => $ticket2->ticket_type_name,
                            'source_type' => $ticket2->source_type,
                            'qr_code' => $ticket2->qr_code,
                            'qr_code_no' => $ticket2->qr_code_no,
                            'store_name' => $ticket2->store_name,
                        ],
                    ],
                ]);
                $this->saveIdempotent($requestId, $response, 'ticket-split:' . $ticketId, 0);

                return $response;

            } catch (Throwable $e) {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
                throw $e;
            }

        } catch (BusinessException $e) {
            $this->releaseIdempotent($requestId);
            Log::error('splitTicket: 业务异常', [
                'ticket_id' => $ticketId,
                'error' => $e->getMessage(),
            ]);
            return jsonFailResponse($e->getMessage());
        } catch (Throwable $e) {
            $this->releaseIdempotent($requestId);
            Log::error('splitTicket: 系统异常', [
                'ticket_id' => $ticketId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return jsonFailResponse(trans('system_error', [], 'message'));
        } finally {
            \support\Redis::del($lockKey);
        }
    }

    /**
     * 合票 - 将N张票合并成一张票
     *
     * @param Request $request
     * @return Response
     * @throws Throwable
     */
    public function mergeTicket(Request $request): Response
    {
        // 不需要玩家登录，使用站点和设备认证

        $ticketIdsStr = $request->post('ticket_ids', '');
        if (empty($ticketIdsStr)) {
            return jsonFailResponse(trans('ticket_ids_required', [], 'message'));
        }

        $ticketIds = array_filter(array_map('intval', explode(',', $ticketIdsStr)));
        if (count($ticketIds) < 2) {
            return jsonFailResponse(trans('ticket_merge_min_two', [], 'message'));
        }

        // 验证设备（储值机才能执行合票）
        $deviceResult = $this->validateStorageDevice($request);
        if ($deviceResult instanceof Response) {
            return $deviceResult;
        }
        /** @var AdminDevice $device */
        $device = $deviceResult;

        // 幂等性检查（不使用玩家ID）
        $requestId = $request->post('request_id');
        $idempotentKey = 'ticket-merge:' . md5(implode(',', $ticketIds));
        $idempotentResponse = $this->checkIdempotent($requestId, $idempotentKey, 0);
        if ($idempotentResponse !== null) {
            return $idempotentResponse;
        }

        // 提前占位
        if (!$this->reserveIdempotent($requestId, $idempotentKey, 0)) {
            $response = $this->checkIdempotent($requestId, $idempotentKey, 0);
            return $response ?? jsonFailResponse(trans('request_processing', [], 'message'));
        }

        // 获取分布式锁
        $lockKey = 'ticket:merge_lock:' . md5(implode(',', $ticketIds));
        $lockTtl = 10;
        $lock = \support\Redis::set($lockKey, 1, 'EX', $lockTtl, 'NX');

        if (!$lock) {
            $this->releaseIdempotent($requestId);
            return jsonFailResponse(trans('ticket_processing', [], 'message'));
        }

        try {
            // 查询所有票据（使用主键ID）
            /** @var TicketRecord[] $tickets */
            $tickets = TicketRecord::whereIn('id', $ticketIds)->get();

            if ($tickets->count() !== count($ticketIds)) {
                $this->releaseIdempotent($requestId);
                return jsonFailResponse(trans('ticket_not_found', [], 'message'));
            }

            // 验证所有票据
            $totalScore = 0;
            $firstTicket = null;
            $playerIds = [];  // 收集所有非零的 player_id
            $hasWithdrawType = false;  // 是否包含洗分票
            $withdrawTicket = null;    // 第一张洗分票

            foreach ($tickets as $ticket) {
                // 验证票据是否可操作
                $validationResult = $this->validateTicketForOperation($ticket, $device, 'mergeTicket');
                if ($validationResult !== null) {
                    $this->releaseIdempotent($requestId);
                    return $validationResult;
                }

                // 收集票据类型
                if ((int)$ticket->ticket_type === TicketRecord::TYPE_WITHDRAW) {
                    $hasWithdrawType = true;
                    if ($withdrawTicket === null) {
                        $withdrawTicket = $ticket;
                    }
                }

                // 收集绑定的玩家ID（排除未绑定的）
                if ((int)$ticket->player_id > 0) {
                    $playerIds[(int)$ticket->player_id] = true;
                }

                $totalScore = bcadd((string)$totalScore, (string)$ticket->score, 2);

                // 使用第一张票的信息作为基础
                if ($firstTicket === null) {
                    $firstTicket = $ticket;
                }
            }

            // 验证玩家绑定关系：不同玩家的票不能合在一起
            if (count($playerIds) > 1) {
                $this->releaseIdempotent($requestId);
                Log::warning('mergeTicket: 不同玩家的票据不能合并', [
                    'ticket_ids' => $ticketIds,
                    'player_ids' => array_keys($playerIds),
                ]);
                return jsonFailResponse(trans('ticket_merge_different_players', [], 'message'));
            }

            DB::beginTransaction();

            try {
                // 确定新票类型：有洗分票则为洗分类型，全为开分票则为开分类型
                $sourceTicket = $hasWithdrawType ? $withdrawTicket : $firstTicket;

                // 使用确定的来源票据创建新票据
                $newTicket = $this->createNewTicket($sourceTicket, (float)$totalScore, TicketRecord::SOURCE_TYPE_MERGE, (int)$device->id);

                // 合票产生的新票不绑定用户
                $newTicket->update([
                    'player_id' => 0,
                    'player_name' => '',
                ]);

                // 更新原票状态
                foreach ($tickets as $ticket) {
                    $ticket->update([
                        'status' => TicketRecord::STATUS_MERGED,
                        'related_ticket_ids' => [$newTicket->id],
                        'operation_type' => TicketRecord::OPERATION_MERGE,
                        'operated_at' => date('Y-m-d H:i:s'),
                        'operated_by' => 0,  // 无玩家登录
                    ]);
                }

                DB::commit();

                // 保存幂等性记录
                $response = jsonSuccessResponse(trans('ticket_merge_success', [], 'message'), [
                    'merged_tickets' => $tickets->map(function ($t) {
                        return [
                            'id' => $t->id,
                            'order_id' => $t->order_id,
                            'status' => TicketRecord::STATUS_MERGED,
                            'status_name' => $t->status_name,
                        ];
                    })->toArray(),
                    'new_ticket' => [
                        'id' => $newTicket->id,
                        'order_id' => $newTicket->order_id,
                        'score' => $totalScore,
                        'qr_code' => $newTicket->qr_code,
                        'qr_code_no' => $newTicket->qr_code_no,
                        'encrypted_content' => $newTicket->encrypted_content,
                        'store_name' => $newTicket->store_name,
                    ],
                ]);
                $this->saveIdempotent($requestId, $response, $idempotentKey, 0);

                return $response;

            } catch (Throwable $e) {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
                throw $e;
            }

        } catch (BusinessException $e) {
            $this->releaseIdempotent($requestId);
            Log::error('mergeTicket: 业务异常', [
                'ticket_ids' => $ticketIdsStr,
                'error' => $e->getMessage(),
            ]);
            return jsonFailResponse($e->getMessage());
        } catch (Throwable $e) {
            $this->releaseIdempotent($requestId);
            Log::error('mergeTicket: 系统异常', [
                'ticket_ids' => $ticketIdsStr,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return jsonFailResponse(trans('system_error', [], 'message'));
        } finally {
            \support\Redis::del($lockKey);
        }
    }

    /**
     * 获取购票配置
     *
     * @param Request $request
     * @return Response
     */
    public function getPurchaseConfig(Request $request): Response
    {
        // 验证设备（储值机）
        $deviceResult = $this->validateStorageDevice($request);
        if ($deviceResult instanceof Response) {
            return $deviceResult;
        }
        /** @var AdminDevice $device */
        $device = $deviceResult;

        // 获取店铺的购分配置
        $setting = \app\model\PurchaseScoreSetting::getByStoreId($device->store_admin_id);

        if (!$setting) {
            return jsonFailResponse(trans('purchase_config_not_found', [], 'message'));
        }

        return jsonSuccessResponse('success', [
            'score_options' => $setting->getScoreOptions(),
            'default_score' => (int)$setting->default_scores,
        ]);
    }

    /**
     * 购票 - 储值机购买票据
     *
     * @param Request $request
     * @return Response
     * @throws Throwable
     */
    public function purchaseTicket(Request $request): Response
    {
        // 不需要玩家登录，使用站点和设备认证

        $score = $request->post('score');

        if ($score === null || $score === '' || intval($score) <= 0) {
            return jsonFailResponse(trans('purchase_score_invalid', [], 'message'));
        }

        $score = intval($score);

        // 验证设备（储值机）
        $deviceResult = $this->validateStorageDevice($request);
        if ($deviceResult instanceof Response) {
            return $deviceResult;
        }
        /** @var AdminDevice $device */
        $device = $deviceResult;

        // 幂等性检查
        $requestId = $request->post('request_id');
        $deviceCpuId = $request->header('DeviceCpuID', '');
        $idempotentKey = 'ticket-purchase:' . $deviceCpuId . ':' . $score;
        $idempotentResponse = $this->checkIdempotent($requestId, $idempotentKey, 0);
        if ($idempotentResponse !== null) {
            return $idempotentResponse;
        }

        // 提前占位
        if (!$this->reserveIdempotent($requestId, $idempotentKey, 0)) {
            $response = $this->checkIdempotent($requestId, $idempotentKey, 0);
            return $response ?? jsonFailResponse(trans('request_processing', [], 'message'));
        }

        try {
            // 获取店家信息
            $storeAdmin = AdminUser::query()->find($device->store_admin_id);
            $storeName = $storeAdmin ? ($storeAdmin->nickname ?? $storeAdmin->username ?? '') : '';

            // 生成订单号
            $orderId = TicketRecord::generateOrderId();
            $qrCodeNo = TicketRecord::generateQrCodeNo();

            // 解析出票设备ID（中间件设备查询逻辑）
            $issueDeviceId = $this->resolveDeviceId($request);

            // 创建票据记录
            $ticket = TicketRecord::create([
                'order_id' => $orderId,
                'department_id' => $device->department_id ?? 0,
                'store_admin_id' => $device->store_admin_id,
                'store_name' => $storeName,
                'machine_no' => 0,
                'machine_id' => 0,
                'issue_device_id' => $issueDeviceId,
                'player_id' => 0,
                'player_name' => '',
                'score' => $score,
                'qr_code' => $orderId,
                'qr_code_no' => $qrCodeNo,
                'encrypted_content' => $orderId,
                'ticket_type' => TicketRecord::TYPE_RECHARGE,
                'status' => TicketRecord::STATUS_NORMAL,
                'operation_type' => TicketRecord::OPERATION_PURCHASE,
                'source_type' => TicketRecord::SOURCE_TYPE_PURCHASE,
                'print_count' => 0,
            ]);

            // 保存幂等性记录
            $response = jsonSuccessResponse(trans('purchase_ticket_success', [], 'message'), [
                'id' => $ticket->id,
                'order_id' => $orderId,
                'score' => $score,
                'qr_code' => $orderId,
                'qr_code_no' => $qrCodeNo,
                'encrypted_content' => $orderId,
                'store_name' => $storeName,
                'created_at' => $ticket->created_at->toDateTimeString(),
            ]);
            $this->saveIdempotent($requestId, $response, $idempotentKey, 0);

            return $response;

        } catch (Throwable $e) {
            $this->releaseIdempotent($requestId);
            Log::error('purchaseTicket: 系统异常', [
                'device_cpu_id' => $deviceCpuId,
                'score' => $score,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return jsonFailResponse(trans('system_error', [], 'message'));
        }
    }

    /**
     * 储值机投钞
     * 逻辑与 MachineController::rechargeAndWithdraw 完全一致
     * 用于区分储值机和游戏机调用，方便归类管理
     *
     * @param Request $request
     * @return Response
     * @throws Throwable
     */
    public function storageRechargeAndWithdraw(Request $request): Response
    {
        // 验证储值机设备
        $deviceResult = $this->validateStorageDevice($request);
        if ($deviceResult instanceof Response) {
            return $deviceResult;
        }
        /** @var AdminDevice $device */
        $device = $deviceResult;

        // 跨店验证（需检查 device_collect 开关）
        $setting = \app\model\SystemSetting::query()->where('feature', 'device_collect')->where('status', 1)->first();
        if ($setting) {
            $authHeader = $request->header('Authorization', '');
            if (!empty($authHeader)) {
                try {
                    $player = checkPlayer();

                    if ($device->store_admin_id != $player->store_admin_id) {
                        return jsonFailResponse(trans('device_store_mismatch', [], 'message'), [], 403);
                    }
                } catch (\Throwable $e) {
                    // token 无效或过期，跳过跨店校验
                }
            }
        }

        // 调用 MachineController 的 rechargeAndWithdraw 方法
        $machineController = new MachineController();
        return $machineController->rechargeAndWithdraw($request, 'storage_recharge', (int)$device->id);
    }

    /**
     * 验证储值机设备
     *
     * @param Request $request 请求对象
     * @return AdminDevice|Response 返回设备对象或错误响应
     */
    private function validateStorageDevice(Request $request): AdminDevice|Response
    {
        $deviceCpuId = $request->header('DeviceCpuID', '');
        if (empty($deviceCpuId)) {
            return jsonFailResponse(trans('device_cpu_id_required', [], 'message'));
        }

        /** @var AdminDevice $device */
        $device = AdminDevice::query()->where('device_no', $deviceCpuId)->first();
        if (!$device) {
            return jsonFailResponse(trans('device_not_found', [], 'message'));
        }

        if ($device->status == 0) {
            return jsonFailResponse(trans('device_disabled', [], 'message'));
        }

        if ((int)$device->device_type !== AdminDevice::TYPE_VENDING_MACHINE) {
            return jsonFailResponse(trans('device_not_storage_machine', [], 'message'));
        }

        return $device;
    }

    /**
     * 解析当前请求的设备ID
     *
     * 设备有游戏机/储值机两种，出票可能发生在任一设备上，只需关注 device_id。
     * 复用中间件的设备查询逻辑：
     * 1. 中间件已把设备挂载到 $request->device（ChuzhiVersionMiddleware / DeviceCollectMiddleware）
     * 2. 未挂载时按 DeviceCpuID 头查询 admin_device（与中间件一致）
     *
     * @param Request $request 请求对象
     * @return int 设备ID，无法解析时返回 0
     */
    private function resolveDeviceId(Request $request): int
    {
        // 中间件已查询并挂载设备（缓存命中时为数组，未命中时为模型）
        $device = $request->device ?? null;
        if (!empty($device)) {
            $deviceId = is_array($device) ? (int)($device['id'] ?? 0) : (int)($device->id ?? 0);
            if ($deviceId > 0) {
                return $deviceId;
            }
        }

        // 未挂载时：按 DeviceCpuID 查询设备
        $deviceCpuId = $request->header('DeviceCpuID', '');
        if (!empty($deviceCpuId)) {
            $deviceId = (int)AdminDevice::query()->where('device_no', $deviceCpuId)->value('id');
            if ($deviceId > 0) {
                return $deviceId;
            }
        }

        return 0;
    }

    /**
     * 验证票据是否可操作（拆分/合并）
     *
     * @param TicketRecord $ticket 票据对象
     * @param AdminDevice $device 设备对象
     * @param string $operationType 操作类型（用于日志）
     * @return Response|null 返回错误响应或null（验证通过）
     */
    private function validateTicketForOperation(TicketRecord $ticket, AdminDevice $device, string $operationType): ?Response
    {
        // 验证票据和设备在同一店铺
        if ((int)$ticket->store_admin_id !== (int)$device->store_admin_id) {
            Log::warning("{$operationType}: 票据和设备不在同一店铺", [
                'ticket_id' => $ticket->id,
                'order_id' => $ticket->order_id,
                'ticket_store_admin_id' => $ticket->store_admin_id,
                'device_store_admin_id' => $device->store_admin_id,
            ]);
            return jsonFailResponse(trans('ticket_device_store_mismatch', [], 'message'));
        }

        // 验证票据状态
        if ((int)$ticket->status !== TicketRecord::STATUS_NORMAL) {
            return jsonFailResponse(trans('ticket_already_used', [], 'message'));
        }

        // 验证票据类型
        $ticketType = (int)$ticket->ticket_type;

        if ($ticketType === TicketRecord::TYPE_WITHDRAW) {
            // 洗分票：可拆可合
        } elseif ($ticketType === TicketRecord::TYPE_RECHARGE) {
            // 开分票：只能合不能拆
            if ($operationType === 'splitTicket') {
                return jsonFailResponse(trans('ticket_cannot_split', [], 'message'));
            }
        } else {
            return jsonFailResponse(trans('ticket_not_withdraw_type', [], 'message'));
        }

        // 检查是否过期
        if ($ticket->isExpired()) {
            return jsonFailResponse(trans('ticket_expired', [], 'message'));
        }

        return null;
    }

    /**
     * 创建新票据
     *
     * @param TicketRecord $sourceTicket 来源票据
     * @param float $score 分值
     * @param string $sourceType 来源类型（split/merge）
     * @param int $issueDeviceId 出票设备ID（执行拆分/合并的储值机）
     * @return TicketRecord
     */
    private function createNewTicket(TicketRecord $sourceTicket, float $score, string $sourceType, int $issueDeviceId = 0): TicketRecord
    {
        $orderId = TicketRecord::generateOrderId((int)$sourceTicket->ticket_type);
        $qrCodeNo = TicketRecord::generateQrCodeNo();

        return TicketRecord::create([
            'order_id' => $orderId,
            'department_id' => $sourceTicket->department_id,
            'store_admin_id' => $sourceTicket->store_admin_id,
            'store_name' => $sourceTicket->store_name ?? '',
            'machine_no' => 0,
            'machine_id' => 0,
            'issue_device_id' => $issueDeviceId,
            'player_id' => $sourceTicket->player_id,
            'player_name' => $sourceTicket->player_name ?? '',
            'score' => $score,
            'qr_code' => $orderId,
            'qr_code_no' => $qrCodeNo,
            'encrypted_content' => $orderId,
            'ticket_type' => $sourceTicket->ticket_type,
            'status' => TicketRecord::STATUS_NORMAL,
            'print_count' => 0,
            'source_ticket_id' => $sourceTicket->id,
            'source_type' => $sourceType,
            'operation_type' => TicketRecord::OPERATION_NONE,
        ]);
    }

    /**
     * 更新玩家累计统计
     *
     * @param int $playerId
     * @param string $type recharge|withdraw
     * @param float $amount
     * @return void
     */
    protected function updatePlayerExtend(int $playerId, string $type, float $amount): void
    {
        $playerExtend = \app\model\PlayerExtend::where('player_id', $playerId)->first();
        if ($playerExtend) {
            $field = $type === 'recharge' ? 'recharge_amount' : 'withdraw_amount';
            $playerExtend->increment($field, $amount);
        }
    }

    /**
     * 获取店家的洗分配置
     *
     * @param int $storeAdminId 店家管理员ID
     * @return float 洗分配置值，如果未配置或配置为0则返回默认值100
     */
    private static function getWashPointConfig(int $storeAdminId): float
    {
        // 从洗分配置表获取
        $washSetting = \app\model\WashPointSetting::query()
            ->where('admin_user_id', $storeAdminId)
            ->first();

        if ($washSetting) {
            $effectiveWashPoint = $washSetting->getEffectiveWashPoint();
            Log::debug('TicketController: Using wash point config from setting table', [
                'store_admin_id' => $storeAdminId,
                'wash_point' => $effectiveWashPoint,
            ]);
            return $effectiveWashPoint;
        }

        // 未配置时使用默认值100
        Log::debug('TicketController: Using default wash point config', [
            'store_admin_id' => $storeAdminId,
            'default_value' => 100.00,
        ]);
        return 100.00;
    }

    /**
     * 计算玩家游戏中所有机台的总分数（不加到钱包，仅用于余额判断）
     *
     * @param Player $player 玩家对象
     * @param Collection $machines 机台集合
     * @return float 机台总分数
     * @throws Throwable
     */
    private function calculateAllMachineScores(Player $player, Collection $machines): float
    {
        $totalMachineScores = 0;
        $lang = request()->header('accept-language', 'zh_CN');

        foreach ($machines as $machine) {
            try {
                // 通过机台服务类获取Redis中的实时数据
                $services = MachineServices::createServices($machine, $lang);
                $machineScore = $this->calculateMachineScoreToSettle($machine, $services);

                if ($machineScore > 0) {
                    $totalMachineScores = bcadd((string)$totalMachineScores, (string)$machineScore, 2);
                }
            } catch (Throwable $e) {
                Log::error('calculateAllMachineScores: 获取机台服务失败', [
                    'player_id' => $player->id,
                    'machine_id' => $machine->id,
                    'error' => $e->getMessage(),
                ]);
                // 继续处理其他机台
                continue;
            }
        }

        return (float)$totalMachineScores;
    }

    /**
     * 计算机台待结算的分数（从Redis获取实时数据）
     *
     * @param Machine $machine 机台对象
     * @param mixed $services 机台服务实例（Slot|Jackpot|SongSlot|SongJackpot）
     * @return float 待结算分数
     */
    private function calculateMachineScoreToSettle(Machine $machine, mixed $services): float
    {
        $scoreToSettle = 0;

        switch ($machine->type) {
            case GameType::TYPE_SLOT:
                // Slot机台：当前分数（point）通过比值转换
                $currentPoint = (int)($services->point ?? 0);
                $ratio = ($machine->odds_x > 0 && $machine->odds_y > 0)
                    ? bcdiv((string)$machine->odds_x, (string)$machine->odds_y, 6)
                    : 1;
                $scoreToSettle = bcmul((string)$currentPoint, (string)$ratio, 2);
                break;

            case GameType::TYPE_STEEL_BALL:
                // 钢珠机台：机器分数（通过比值转换） + 转数分数
                $turnUsedPoint = $machine->machineCategory->turn_used_point ?? 0;

                // 1. 当前分数（point）通过比值转换
                $currentPoint = (int)($services->point ?? 0);
                $ratio = ($machine->odds_x > 0 && $machine->odds_y > 0)
                    ? bcdiv((string)$machine->odds_x, (string)$machine->odds_y, 6)
                    : 1;
                $convertedPoint = bcmul((string)$currentPoint, (string)$ratio, 2);

                // 2. 当前转数（turn）转换成分数：当前转数 × 每转消耗游戏点数
                $currentTurn = (int)($services->turn ?? 0);
                $turnScore = bcmul((string)$currentTurn, (string)$turnUsedPoint, 2);

                // 总分数 = 转换后的分数 + 转数分数
                $scoreToSettle = bcadd($convertedPoint, $turnScore, 2);
                break;

            default:
                break;
        }

        return max(0, (float)$scoreToSettle);
    }

    /**
     * 获取以08:00为分界的时间区间
     *
     * @return array{now: Carbon, todayStart: string, todayEnd: string, yesterdayStart: string, yesterdayEnd: string, isAfter8am: bool}
     */
    private function get8amTimeRanges(): array
    {
        $now = Carbon::now();
        $today8am = Carbon::today()->setTime(8, 0, 0);
        $yesterday8am = Carbon::yesterday()->setTime(8, 0, 0);
        $tomorrow8am = Carbon::tomorrow()->setTime(8, 0, 0);

        $isAfter8am = $now->gte($today8am);

        if ($isAfter8am) {
            $todayStart = $today8am->toDateTimeString();
            $todayEnd = $tomorrow8am->toDateTimeString();
            $yesterdayStart = $yesterday8am->toDateTimeString();
            $yesterdayEnd = $today8am->toDateTimeString();
        } else {
            $todayStart = $yesterday8am->toDateTimeString();
            $todayEnd = $today8am->toDateTimeString();
            $yesterdayStart = Carbon::parse('-2 days')->setTime(8, 0, 0)->toDateTimeString();
            $yesterdayEnd = $yesterday8am->toDateTimeString();
        }

        return compact('now', 'todayStart', 'todayEnd', 'yesterdayStart', 'yesterdayEnd', 'isAfter8am');
    }

    /**
     * 查询玩家打码量（优先统计表，降级实时查询）
     *
     * @param int $playerId 玩家ID
     * @param string $startDate 开始时间
     * @param string $endDate 结束时间
     * @param string $statDate 统计表日期（Y-m-d）
     * @return float 打码量
     */
    private function getPlayerBetAmount(int $playerId, string $startDate, string $endDate, string $statDate): float
    {
        $statData = \app\model\PlayerBetStatistics::where('player_id', $playerId)
            ->where('stat_type', 'game')
            ->where('dimension', 'daily')
            ->where('stat_date', $statDate)
            ->first();

        if ($statData) {
            $gameBetAmount = floatval($statData->bet_amount);
        } else {
            $gameBetAmount = (float) \app\model\PlayGameRecord::query()
                ->where('player_id', $playerId)
                ->where('created_at', '>=', $startDate)
                ->where('created_at', '<', $endDate)
                ->sum('bet');
        }

        // 实体机台打码量（从 player_game_log 表的 chip_amount 字段汇总）
        $machineBetAmount = (float) \app\model\PlayerGameLog::query()
            ->where('player_id', $playerId)
            ->where('created_at', '>=', $startDate)
            ->where('created_at', '<', $endDate)
            ->sum('chip_amount');

        return (float) bcadd((string)$gameBetAmount, (string)$machineBetAmount, 2);
    }

    /**
     * 检查活动是否在有效期内
     *
     * @return bool true=有效, false=已结束
     */
    private function isActivityValid(): bool
    {
        $voucherConfig = config('voucher');
        $activityEndTime = $voucherConfig['activity']['end_time'] ?? '';
        $forceEnable = $voucherConfig['activity']['force_enable'] ?? false;

        if (!$forceEnable && $activityEndTime && date('Y-m-d H:i:s') > $activityEndTime) {
            return false;
        }

        return true;
    }

    /**
     * 格式化打码量显示（>=1万显示为X万）
     *
     * @param float $amount
     * @return string
     */
    private function formatBetAmount(float $amount): string
    {
        if ($amount >= 10000) {
            $wan = $amount / 10000;
            return (floor($wan) == $wan ? (int)$wan : $wan) . trans('unit_wan', [], 'message');
        }

        return number_format($amount);
    }
}
