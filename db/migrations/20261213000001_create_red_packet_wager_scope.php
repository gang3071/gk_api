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
 *
 * 性能說明：
 * - 此表讀取頻率極高（每筆打碼觸發），必須搭配 Redis 快取
 *   Key: gk_work:red_packet_scope:{activity_id}，TTL 300s
 * - game_ids 使用 JSON 型別確保格式合法，PHP 層讀取後快取，不在 DB 層做 JSON 查詢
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
            ->addColumn('scope_type', 'enum', [
                'values'  => ['machine_category', 'game_platform'],
                'null'    => false,
                'comment' => 'machine_category=實體機台類別 | game_platform=電子遊戲平台',
            ])
            ->addColumn('ref_id', 'integer', [
                'null'    => false,
                'comment' => 'machine_category 時為 machine_category.id；game_platform 時為 platform.id',
            ])
            ->addColumn('game_ids', 'json', [
                'null'    => true,
                'comment' => 'game_platform 時指定哪些遊戲參與（null 或空陣列=該平台全部遊戲）',
            ])
            ->addTimestamps()
            // 唯一索引：防止同一活動內重複設定同一來源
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
