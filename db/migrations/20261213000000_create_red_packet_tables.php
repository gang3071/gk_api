<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 紅包牆活動功能：建立四張核心表
 *
 * red_packet_activity       — 活動主表
 * red_packet_prize_config   — 獎品配置模板（生成前設定）
 * red_packet_slot           — 紅包格子（生成後固定，1 活動 N 筆）
 * red_packet_chance         — 玩家選包機會記錄
 */
final class CreateRedPacketTables extends AbstractMigration
{
    public function up(): void
    {
        // ── 1. 活動主表 ────────────────────────────────────────────────────────
        if (!$this->table('red_packet_activity')->exists()) {
            $this->table('red_packet_activity', [
                'id'          => true,
                'primary_key' => 'id',
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
                'comment'     => '紅包牆活動',
            ])
            ->addColumn('department_id', 'integer', [
                'null'    => false,
                'default' => 0,
                'comment' => '所屬渠道 ID（admin_users.department_id）',
            ])
            ->addColumn('name', 'string', [
                'limit'   => 64,
                'null'    => false,
                'comment' => '活動名稱',
            ])
            ->addColumn('wager_per_chance', 'decimal', [
                'precision' => 12,
                'scale'     => 2,
                'null'      => false,
                'default'   => '0.00',
                'comment'   => '每多少元打碼獲得 1 次選包機會（0=不透過打碼觸發）',
            ])
            ->addColumn('total_slots', 'integer', [
                'null'    => false,
                'default' => 1000,
                'comment' => '紅包格子總數',
            ])
            ->addColumn('start_at', 'datetime', [
                'null'    => true,
                'comment' => '活動開始時間（null=立即生效）',
            ])
            ->addColumn('end_at', 'datetime', [
                'null'    => true,
                'comment' => '活動結束時間（null=長期有效）',
            ])
            ->addColumn('status', 'string', [
                'limit'   => 16,
                'null'    => false,
                'default' => 'draft',
                'comment' => 'draft=草稿 active=進行中 ended=已結束',
            ])
            ->addColumn('generated_at', 'datetime', [
                'null'    => true,
                'comment' => '紅包生成時間（null=尚未生成）',
            ])
            ->addTimestamps()
            ->addIndex(['department_id'], ['name' => 'idx_rpa_dept'])
            ->addIndex(['status'], ['name' => 'idx_rpa_status'])
            ->create();
        }

        // ── 2. 獎品配置模板 ────────────────────────────────────────────────────
        if (!$this->table('red_packet_prize_config')->exists()) {
            $this->table('red_packet_prize_config', [
                'id'          => true,
                'primary_key' => 'id',
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
                'comment'     => '紅包獎品配置模板（生成前設定）',
            ])
            ->addColumn('activity_id', 'integer', [
                'null'    => false,
                'comment' => '關聯 red_packet_activity.id',
            ])
            ->addColumn('prize_type', 'string', [
                'limit'   => 20,
                'null'    => false,
                'comment' => 'balance=遊戲餘額 points=積分 lottery_ticket=摸獎券 physical=實體獎品 empty=空紅包',
            ])
            ->addColumn('prize_value', 'decimal', [
                'precision' => 12,
                'scale'     => 2,
                'null'      => false,
                'default'   => '0.00',
                'comment'   => '獎品數值（balance=元, points=分, lottery_ticket=張數, physical/empty=0）',
            ])
            ->addColumn('prize_name', 'string', [
                'limit'   => 128,
                'null'    => false,
                'default' => '',
                'comment' => '獎品名稱（physical 才有意義）',
            ])
            ->addColumn('prize_description', 'string', [
                'limit'   => 255,
                'null'    => false,
                'default' => '',
                'comment' => '獎品說明（physical 選填）',
            ])
            ->addColumn('prize_image', 'string', [
                'limit'   => 255,
                'null'    => false,
                'default' => '',
                'comment' => '獎品圖片路徑（physical 選填）',
            ])
            ->addColumn('quantity', 'integer', [
                'null'    => false,
                'default' => 0,
                'comment' => '此項目分配幾個格子',
            ])
            ->addColumn('sort', 'integer', [
                'null'    => false,
                'default' => 0,
                'comment' => '排序',
            ])
            ->addTimestamps()
            ->addIndex(['activity_id'], ['name' => 'idx_rppc_activity'])
            ->create();
        }

        // ── 3. 紅包格子（生成後固定）──────────────────────────────────────────
        if (!$this->table('red_packet_slot')->exists()) {
            $this->table('red_packet_slot', [
                'id'          => true,
                'primary_key' => 'id',
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
                'comment'     => '紅包格子（生成後不可修改）',
            ])
            ->addColumn('activity_id', 'integer', [
                'null'    => false,
                'comment' => '關聯 red_packet_activity.id',
            ])
            ->addColumn('slot_index', 'integer', [
                'null'    => false,
                'comment' => '格子序號 1~N（後台隨機打散分配）',
            ])
            ->addColumn('prize_type', 'string', [
                'limit'   => 20,
                'null'    => false,
                'comment' => 'balance / points / lottery_ticket / physical / empty',
            ])
            ->addColumn('prize_value', 'decimal', [
                'precision' => 12,
                'scale'     => 2,
                'null'      => false,
                'default'   => '0.00',
                'comment'   => '獎品數值快照',
            ])
            ->addColumn('prize_name', 'string', [
                'limit'   => 128,
                'null'    => false,
                'default' => '',
                'comment' => '獎品名稱快照（physical）',
            ])
            ->addColumn('prize_image', 'string', [
                'limit'   => 255,
                'null'    => false,
                'default' => '',
                'comment' => '獎品圖片快照（physical）',
            ])
            ->addColumn('status', 'string', [
                'limit'   => 16,
                'null'    => false,
                'default' => 'available',
                'comment' => 'available=可選 claimed=已領取',
            ])
            ->addColumn('claimed_player_id', 'integer', [
                'null'    => true,
                'comment' => '領取玩家 ID',
            ])
            ->addColumn('claimed_at', 'datetime', [
                'null'    => true,
                'comment' => '領取時間',
            ])
            ->addColumn('physical_delivered', 'boolean', [
                'null'    => false,
                'default' => false,
                'comment' => '實體獎品是否已寄出/處理',
            ])
            ->addColumn('physical_delivered_at', 'datetime', [
                'null'    => true,
                'comment' => '實體獎品處理時間',
            ])
            ->addTimestamps()
            ->addIndex(['activity_id', 'slot_index'], ['name' => 'idx_rps_activity_slot', 'unique' => true])
            ->addIndex(['activity_id', 'status'], ['name' => 'idx_rps_activity_status'])
            ->addIndex(['claimed_player_id'], ['name' => 'idx_rps_player'])
            ->create();
        }

        // ── 4. 玩家選包機會記錄 ────────────────────────────────────────────────
        if (!$this->table('red_packet_chance')->exists()) {
            $this->table('red_packet_chance', [
                'id'          => true,
                'primary_key' => 'id',
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
                'comment'     => '玩家紅包選包機會',
            ])
            ->addColumn('activity_id', 'integer', [
                'null'    => false,
                'comment' => '關聯 red_packet_activity.id',
            ])
            ->addColumn('player_id', 'integer', [
                'null'    => false,
                'comment' => '玩家 ID',
            ])
            ->addColumn('source', 'string', [
                'limit'   => 20,
                'null'    => false,
                'default' => 'wager',
                'comment' => 'wager=打碼觸發 manual=後台手動補發',
            ])
            ->addColumn('used_slot_id', 'integer', [
                'null'    => true,
                'comment' => '已使用時關聯 red_packet_slot.id（null=未使用）',
            ])
            ->addColumn('used_at', 'datetime', [
                'null'    => true,
                'comment' => '使用時間',
            ])
            ->addTimestamps()
            ->addIndex(['activity_id', 'player_id'], ['name' => 'idx_rpc_activity_player'])
            ->addIndex(['player_id', 'used_slot_id'], ['name' => 'idx_rpc_player_used'])
            ->create();
        }
    }

    public function down(): void
    {
        foreach (['red_packet_chance', 'red_packet_slot', 'red_packet_prize_config', 'red_packet_activity'] as $table) {
            if ($this->table($table)->exists()) {
                $this->table($table)->drop()->save();
            }
        }
    }
}
