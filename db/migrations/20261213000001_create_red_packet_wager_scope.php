<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 紅包活動打碼來源範圍配置
 *
 * 控制哪些打碼來源才能累積紅包門檻：
 *   - machine_category：實體機台按類別篩選
 *   - game_platform：電子遊戲按平台篩選，可細化到指定遊戲
 *
 * 若活動無任何 scope 記錄，視為「全部打碼來源均計算」。
 */
final class CreateRedPacketWagerScope extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->table('red_packet_wager_scope')->exists()) {
            $this->table('red_packet_wager_scope', [
                'id'          => true,
                'primary_key' => 'id',
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
                'comment'     => '紅包活動打碼來源範圍配置',
            ])
            ->addColumn('activity_id', 'integer', [
                'null'    => false,
                'comment' => '關聯 red_packet_activity.id',
            ])
            ->addColumn('scope_type', 'string', [
                'limit'   => 20,
                'null'    => false,
                'comment' => 'machine_category=實體機台類別 | game_platform=電子遊戲平台',
            ])
            ->addColumn('ref_id', 'integer', [
                'null'    => false,
                'comment' => 'scope_type=machine_category 時為 machine_category.id；scope_type=game_platform 時為 platform.id',
            ])
            ->addColumn('game_ids', 'text', [
                'null'    => true,
                'comment' => 'JSON 陣列，scope_type=game_platform 時指定哪些遊戲參與（null 或空陣列=該平台全部遊戲）',
            ])
            ->addTimestamps()
            ->addIndex(['activity_id', 'scope_type'], ['name' => 'idx_rpws_activity_type'])
            ->addIndex(['activity_id', 'scope_type', 'ref_id'], ['name' => 'idx_rpws_unique', 'unique' => true])
            ->create();
        }
    }

    public function down(): void
    {
        if ($this->table('red_packet_wager_scope')->exists()) {
            $this->table('red_packet_wager_scope')->drop()->save();
        }
    }
}
