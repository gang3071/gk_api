<?php

namespace app\model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 轉數獎勵活動
 *
 * @property int    $id
 * @property int    $department_id    所屬渠道 ID
 * @property string $name             活動名稱
 * @property int    $machine_cate_id  機台類別 ID
 * @property int    $machine_source   機台來源 1=線上 2=線下
 * @property int    $spin_threshold   每 N 轉觸發一次
 * @property int    $reward_type      1=積分 2=餘額 3=積分+餘額
 * @property float  $reward_points    贈送積分
 * @property float  $reward_amount    贈送餘額
 * @property string $start_time       開始時間（null=立即）
 * @property string $end_time         結束時間（null=長期）
 * @property int    $status           1=啟用 0=停用
 * @property int    $created_by       建立者 admin_user_id
 * @property string $created_at
 * @property string $updated_at
 * @property string $deleted_at
 */
class MachineSpinActivity extends Model
{
    use SoftDeletes;

    protected $table = 'machine_spin_activity';

    public const STATUS_DISABLED = 0;
    public const STATUS_ENABLED  = 1;

    public const REWARD_TYPE_POINTS  = 1; // 僅積分
    public const REWARD_TYPE_BALANCE = 2; // 僅餘額
    public const REWARD_TYPE_BOTH    = 3; // 積分+餘額

    protected $fillable = [
        'department_id',
        'name',
        'machine_cate_id',
        'machine_source',
        'spin_threshold',
        'reward_type',
        'reward_points',
        'reward_amount',
        'start_time',
        'end_time',
        'status',
        'created_by',
    ];

    protected $casts = [
        'department_id'   => 'integer',
        'machine_cate_id' => 'integer',
        'machine_source'  => 'integer',
        'spin_threshold'  => 'integer',
        'reward_type'     => 'integer',
        'reward_points'   => 'float',
        'reward_amount'   => 'float',
        'status'          => 'integer',
        'created_by'      => 'integer',
    ];

    public function stores()
    {
        return $this->hasMany(MachineSpinActivityStore::class, 'activity_id');
    }
}
