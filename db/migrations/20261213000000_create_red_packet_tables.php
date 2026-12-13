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
 *
 * 性能設計說明：
 * - red_packet_activity 用複合索引 (department_id, status) 覆蓋最高頻查詢
 * - red_packet_slot 用 ENUM 節省空間，增加覆蓋索引 (activity_id, status, slot_index)
 * - red_packet_chance 用 is_used 欄位取代 IS NULL 判斷，複合索引更高效
 * - red_packet_activity.claimed_count 避免頻繁 COUNT(*) 聚合
 * - 高頻打碼觸發場景必須搭配 Redis 快取活躍活動列表（TTL 60s）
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
            ->addColumn('claimed_count', 'integer', [
                'null'    => false,
                'default' => 0,
                'comment' => '已領取格子數（領取時原子 +1，避免頻繁 COUNT(*) 聚合）',
            ])
            ->addColumn('chance_issued_count', 'integer', [
                'null'    => false,
                'default' => 0,
                'comment' => '已發放機會總數（打碼觸發時 +1，與 Redis 計數器雙重保護）',
            ])
            ->addColumn('start_at', 'datetime', [
                'null'    => true,
                'comment' => '活動開始時間（null=立即生效）',
            ])
            ->addColumn('end_at', 'datetime', [
                'null'    => true,
                'comment' => '活動結束時間（null=長期有效）',
            ])
            ->addColumn('status', 'enum', [
                'values'  => ['draft', 'active', 'ended'],
                'null'    => false,
                'default' => 'draft',
                'comment' => 'draft=草稿 active=進行中 ended=已結束',
            ])
            ->addColumn('generated_at', 'datetime', [
                'null'    => true,
                'comment' => '紅包生成時間（null=尚未生成）',
            ])
            ->addTimestamps()
            // 複合索引：覆蓋「查詢此渠道活躍中活動」的最高頻查詢
            // WHERE department_id=X AND status='active'
            ->addIndex(['department_id', 'status'], ['name' => 'idx_rpa_dept_status'])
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
                'comment'     => '紅包獎品配置模板（生成前設定，生成後不可修改）',
            ])
            ->addColumn('activity_id', 'integer', [
                'null'    => false,
                'comment' => '關聯 red_packet_activity.id',
            ])
            ->addColumn('prize_type', 'enum', [
                'values'  => ['balance', 'points', 'lottery_ticket', 'physical', 'empty'],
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
            ->addColumn('prize_type', 'enum', [
                'values'  => ['balance', 'points', 'lottery_ticket', 'physical', 'empty'],
                'null'    => false,
                'comment' => '獎品類型快照',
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
            ->addColumn('status', 'enum', [
                'values'  => ['available', 'claimed'],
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
            // 唯一索引：防止同一活動內 slot_index 重複
            ->addIndex(['activity_id', 'slot_index'], ['name' => 'idx_rps_activity_slot', 'unique' => true])
            // 覆蓋索引：查詢紅包牆狀態時 SELECT slot_index, status WHERE activity_id=X
            // status 在前：方便統計未領/已領；slot_index 在後：覆蓋 SELECT 所需欄位
            ->addIndex(['activity_id', 'status', 'slot_index'], ['name' => 'idx_rps_wall_cover'])
            // 物品獎品後台管理：查詢待處理物品
            ->addIndex(['activity_id', 'prize_type', 'physical_delivered'], ['name' => 'idx_rps_physical'])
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
            ->addColumn('source', 'enum', [
                'values'  => ['wager', 'manual'],
                'null'    => false,
                'default' => 'wager',
                'comment' => 'wager=打碼觸發 manual=後台手動補發',
            ])
            ->addColumn('is_used', 'integer', [
                'limit'   => \Phinx\Db\Adapter\MysqlAdapter::INT_TINY,
                'null'    => false,
                'default' => 0,
                'comment' => '0=未使用 1=已使用（取代 IS NULL 判斷，索引效率更高）',
            ])
            ->addColumn('used_slot_id', 'integer', [
                'null'    => true,
                'comment' => '已使用時關聯 red_packet_slot.id',
            ])
            ->addColumn('used_at', 'datetime', [
                'null'    => true,
                'comment' => '使用時間',
            ])
            ->addTimestamps()
            // 核心複合索引：覆蓋「查詢玩家未使用機會」的 SELECT FOR UPDATE
            // WHERE activity_id=X AND player_id=Y AND is_used=0 LIMIT 1 FOR UPDATE
            ->addIndex(['activity_id', 'player_id', 'is_used'], ['name' => 'idx_rpc_activity_player_used'])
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
