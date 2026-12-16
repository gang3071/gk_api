<?php

namespace app\model;

use app\traits\HasDateTimeFormatter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Class StoreDisabledPlatform
 * 店家禁用游戏平台表（游戏厂商禁用开关）
 *
 * 语义参考 player_disabled_game：
 * - 存在 status=1 的记录 = 该店家禁用此游戏平台（厂商）
 * - 取消禁用 = 删除记录
 *
 * @property int id 主键
 * @property int store_admin_id 店家AdminUser ID（admin_users.id）
 * @property int platform_id 游戏平台（厂商）ID
 * @property int status 状态(0:取消禁用,1:禁用生效)
 * @property string created_at 创建时间
 * @property string updated_at 最后一次修改时间
 *
 * @property AdminUser storeAdmin 店家后台账号
 * @property GamePlatform gamePlatform 游戏平台
 * @package app\model
 */
class StoreDisabledPlatform extends Model
{
    use HasDateTimeFormatter;

    protected $table = 'store_disabled_platform';

    protected $fillable = ['store_admin_id', 'platform_id', 'status'];

    /**
     * 店家后台账号
     * @return BelongsTo
     */
    public function storeAdmin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'store_admin_id', 'id');
    }

    /**
     * 游戏平台
     * @return BelongsTo
     */
    public function gamePlatform(): BelongsTo
    {
        return $this->belongsTo(GamePlatform::class, 'platform_id', 'id');
    }
}
