<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Db\Adapter\MysqlAdapter;

/**
 * 轉數獎勵活動功能：建立四張核心表
 *
 * machine_spin_activity        — 活動配置主表
 * machine_spin_activity_store  — 活動參與店家
 * player_spin_session          — 玩家當局轉數 Session
 * player_spin_reward_record    — 活動獎勵發放記錄
 */
final class CreateMachineSpinTables extends AbstractMigration
{
    public function up(): void
    {
        // 1. 活動配置主表
        if (!$this->table('machine_spin_activity')->exists()) {
            $this->table('machine_spin_activity', [
                'id'          => true,
                'primary_key' => 'id',
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
                'comment'     => '轉數獎勵活動',
            ])
            ->addColumn('department_id', 'integer', [
                'null'    => false,
                'signed'  => false,
                'default' => 0,
                'comment' => '所屬渠道 ID',
            ])
            ->addColumn('name', 'string', [
                'limit'   => 100,
                'null'    => false,
                'comment' => '活動名稱',
            ])
            ->addColumn('machine_cate_id', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '機台類別 ID（machine_category.id，限 Slot/鋼珠）',
            ])
            ->addColumn('machine_source', 'integer', [
                'null'    => false,
                'signed'  => false,
                'limit'   => MysqlAdapter::INT_TINY,
                'comment' => '機台來源 1=線上 2=線下',
            ])
            ->addColumn('spin_threshold', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '觸發所需累計轉數（每 N 轉發一次）',
            ])
            ->addColumn('reward_type', 'integer', [
                'null'    => false,
                'signed'  => false,
                'limit'   => MysqlAdapter::INT_TINY,
                'default' => 1,
                'comment' => '獎勵類型 1=僅積分 2=僅餘額 3=積分+餘額',
            ])
            ->addColumn('reward_points', 'decimal', [
                'precision' => 10,
                'scale'     => 2,
                'null'      => false,
                'default'   => '0.00',
                'comment'   => '贈送積分數（reward_type=1 或 3 時有效）',
            ])
            ->addColumn('reward_amount', 'decimal', [
                'precision' => 10,
                'scale'     => 2,
                'null'      => false,
                'default'   => '0.00',
                'comment'   => '贈送餘額（reward_type=2 或 3 時有效）',
            ])
            ->addColumn('start_time', 'datetime', [
                'null'    => true,
                'comment' => '開始時間（null=立即生效）',
            ])
            ->addColumn('end_time', 'datetime', [
                'null'    => true,
                'comment' => '結束時間（null=長期）',
            ])
            ->addColumn('status', 'integer', [
                'null'    => false,
                'signed'  => false,
                'limit'   => MysqlAdapter::INT_TINY,
                'default' => 1,
                'comment' => '1=啟用 0=停用',
            ])
            ->addColumn('created_by', 'integer', [
                'null'    => false,
                'signed'  => false,
                'default' => 0,
                'comment' => '建立者 admin_user_id',
            ])
            ->addTimestamps()
            ->addColumn('deleted_at', 'datetime', [
                'null'    => true,
                'comment' => '軟刪除時間',
            ])
            ->addIndex(['department_id', 'machine_cate_id', 'machine_source', 'status'], [
                'name' => 'idx_dept_cate_source_status',
            ])
            ->create();
        }

        // 2. 活動參與店家表
        if (!$this->table('machine_spin_activity_store')->exists()) {
            $this->table('machine_spin_activity_store', [
                'id'          => true,
                'primary_key' => 'id',
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
                'comment'     => '轉數獎勵活動參與店家',
            ])
            ->addColumn('activity_id', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '關聯 machine_spin_activity.id',
            ])
            ->addColumn('store_admin_id', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '店家 AdminUser.id（TYPE_STORE）',
            ])
            ->addTimestamps()
            ->addIndex(['activity_id', 'store_admin_id'], [
                'name'   => 'uk_activity_store',
                'unique' => true,
            ])
            ->addIndex(['store_admin_id'], ['name' => 'idx_store'])
            ->create();
        }

        // 3. 玩家當局轉數 Session 表
        if (!$this->table('player_spin_session')->exists()) {
            $this->table('player_spin_session', [
                'id'          => false,
                'primary_key' => ['id'],
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
                'comment'     => '玩家轉數獎勵當局 Session',
            ])
            ->addColumn('id', 'biginteger', [
                'null'     => false,
                'signed'   => false,
                'identity' => true,
            ])
            ->addColumn('player_id', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '玩家 ID',
            ])
            ->addColumn('machine_id', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '機台 ID',
            ])
            ->addColumn('activity_id', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '活動 ID',
            ])
            ->addColumn('spin_count', 'integer', [
                'null'    => false,
                'signed'  => false,
                'default' => 0,
                'comment' => '當局累計轉數',
            ])
            ->addColumn('reward_times', 'integer', [
                'null'    => false,
                'signed'  => false,
                'default' => 0,
                'comment' => '本局已發獎次數',
            ])
            ->addColumn('session_started_at', 'datetime', [
                'null'    => false,
                'comment' => '本局開始時間',
            ])
            ->addColumn('last_spin_at', 'datetime', [
                'null'    => true,
                'comment' => '最後一次轉數更新時間',
            ])
            ->addColumn('ended_at', 'datetime', [
                'null'    => true,
                'comment' => 'Session 結束時間',
            ])
            ->addColumn('end_reason', 'integer', [
                'null'    => true,
                'signed'  => false,
                'limit'   => MysqlAdapter::INT_TINY,
                'comment' => '結束原因 1=棄台 2=下分 3=機台掉線/中斷',
            ])
            ->addColumn('status', 'integer', [
                'null'    => false,
                'signed'  => false,
                'limit'   => MysqlAdapter::INT_TINY,
                'default' => 1,
                'comment' => '1=進行中 0=已結束',
            ])
            ->addTimestamps()
            ->addIndex(['player_id', 'machine_id', 'status'], ['name' => 'idx_player_machine_active'])
            ->addIndex(['activity_id'], ['name' => 'idx_activity'])
            ->create();
        }

        // 4. 轉數獎勵發放記錄
        if (!$this->table('player_spin_reward_record')->exists()) {
            $this->table('player_spin_reward_record', [
                'id'          => false,
                'primary_key' => ['id'],
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
                'comment'     => '玩家轉數獎勵發放記錄',
            ])
            ->addColumn('id', 'biginteger', [
                'null'     => false,
                'signed'   => false,
                'identity' => true,
            ])
            ->addColumn('player_id', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '玩家 ID',
            ])
            ->addColumn('activity_id', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '活動 ID',
            ])
            ->addColumn('machine_id', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '機台 ID',
            ])
            ->addColumn('session_id', 'biginteger', [
                'null'    => false,
                'signed'  => false,
                'comment' => '關聯 player_spin_session.id',
            ])
            ->addColumn('spin_count_trigger', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '觸發時的累計轉數（門檻倍數）',
            ])
            ->addColumn('reward_times', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '本局第幾次發獎（從 1 起）',
            ])
            ->addColumn('reward_type', 'integer', [
                'null'    => false,
                'signed'  => false,
                'limit'   => MysqlAdapter::INT_TINY,
                'comment' => '獎勵類型 1=積分 2=餘額 3=積分+餘額',
            ])
            ->addColumn('reward_points', 'decimal', [
                'precision' => 10,
                'scale'     => 2,
                'null'      => false,
                'default'   => '0.00',
                'comment'   => '實際發放積分',
            ])
            ->addColumn('reward_amount', 'decimal', [
                'precision' => 10,
                'scale'     => 2,
                'null'      => false,
                'default'   => '0.00',
                'comment' => '實際發放餘額',
            ])
            ->addColumn('delivery_record_id', 'biginteger', [
                'null'    => true,
                'signed'  => false,
                'comment' => '關聯 player_delivery_record.id',
            ])
            ->addColumn('points_record_id', 'biginteger', [
                'null'    => true,
                'signed'  => false,
                'comment' => '關聯 player_points_record.id',
            ])
            ->addColumn('created_at', 'datetime', [
                'null'    => true,
                'comment' => '發放時間',
            ])
            ->addIndex(['player_id', 'created_at'], ['name' => 'idx_player'])
            ->addIndex(['activity_id'], ['name' => 'idx_activity'])
            ->addIndex(['session_id'], ['name' => 'idx_session'])
            ->create();
        }
    }

    public function down(): void
    {
        foreach (['player_spin_reward_record', 'player_spin_session', 'machine_spin_activity_store', 'machine_spin_activity'] as $table) {
            if ($this->table($table)->exists()) {
                $this->table($table)->drop()->save();
            }
        }
    }
}
