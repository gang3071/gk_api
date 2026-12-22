<?php

namespace app\model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 紅包格子
 *
 * @property int    $id
 * @property int    $activity_id
 * @property int    $slot_index
 * @property string $prize_type    balance|points|lottery_ticket|physical|empty
 * @property float  $prize_value
 * @property string $prize_name
 * @property string $prize_image
 * @property string $status        available|claimed
 * @property int    $claimed_player_id
 * @property string $claimed_at
 * @property bool   $physical_delivered
 */
class RedPacketSlot extends Model
{
    protected $table = 'red_packet_slot';

    const STATUS_AVAILABLE = 'available';
    const STATUS_CLAIMED   = 'claimed';

    const PRIZE_BALANCE        = 'balance';
    const PRIZE_POINTS         = 'points';
    const PRIZE_LOTTERY_TICKET = 'lottery_ticket';
    const PRIZE_PHYSICAL       = 'physical';
    const PRIZE_EMPTY          = 'empty';

    /**
     * 中獎玩家（claimed_player_id）
     */
    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'claimed_player_id', 'id');
    }
}
