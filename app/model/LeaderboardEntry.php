<?php

namespace app\model;

use app\traits\HasDateTimeFormatter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int id 主鍵
 * @property int leaderboard_id 對應 leaderboard.id
 * @property int player_id 玩家ID
 * @property int store_admin_id 店家ID
 * @property int rank 名次
 * @property float score 分數（遊戲量，元）
 * @property float prize_amount 可領獎勵金額（元；沒獎=0）
 * @property int grant_status 發放狀態：0=未發放 1=已領取 2=待領取
 * @property string granted_at 領取時間（玩家領取入帳時間）
 * @property string grant_time 發放時間（建立待領取通知時間；與 grant_way/grant_admin_id/grant_ip 同時寫入）
 * @property string created_at 建立時間
 * @property string updated_at 更新時間
 *
 * @package app\model
 */
class LeaderboardEntry extends Model
{
    use HasDateTimeFormatter;

    const GRANT_STATUS_UNISSUED = 0;  // 未發放
    const GRANT_STATUS_ISSUED = 1;  // 已領取
    const GRANT_STATUS_CLAIMABLE = 2;  // 待領取

    protected $table = 'leaderboard_entry';

    protected $guarded = [];

    /**
     * 玩家
     */
    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'player_id')->withTrashed();
    }

    /**
     * 所屬榜單期別
     */
    public function leaderboard(): BelongsTo
    {
        return $this->belongsTo(Leaderboard::class, 'leaderboard_id');
    }
}
