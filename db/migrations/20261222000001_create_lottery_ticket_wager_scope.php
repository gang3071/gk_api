<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 摸獎券活動打碼範圍配置
 *
 * 控制哪些參與門店 / 打碼來源才累積摸獎券打碼量：
 *   - department：參與門店，ref_id = admin_users.id（店家，type=4）
 *   - machine_category：實體機台按類別篩選，ref_id = machine_category.id
 *   - game_platform：電子遊戲按平台篩選，ref_id = game_platform.id
 *
 * ref_id 為多態外鍵，語義由 scope_type 決定（見各欄位註釋）。
 * 若活動無任何 scope 記錄，視為「全部打碼均計算」（存量活動兜底口徑）。
 *
 * 性能說明：
 * - 此表讀取頻率高（打碼統計/發券判定），必須搭配 Redis 快取
 *   Key: gk_work:lottery_ticket:scope:{activity_id}，TTL 300s
 *   admin 側只負責 del（保存/刪除活動後清），寫入方懶載入重建
 * - game_ids 使用 JSON 型別確保格式合法（預留，本期恆 NULL，與紅包牆一致）
 */
final class CreateLotteryTicketWagerScope extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->table('lottery_ticket_wager_scope')->exists()) {
            $this->table('lottery_ticket_wager_scope', [
                'id'          => false,
                'primary_key' => ['id'],
                'engine'      => 'InnoDB',
                'collation'   => 'utf8mb4_unicode_ci',
                'comment'     => '摸獎券活動打碼範圍配置',
            ])
            ->addColumn('id', 'biginteger', [
                'identity' => true,
                'signed'   => false,
                'comment'  => '主鍵ID',
            ])
            ->addColumn('activity_id', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '關聯 lottery_ticket_activity.id',
            ])
            ->addColumn('scope_type', 'string', [
                'limit'   => 32,
                'null'    => false,
                'comment' => 'department=參與門店(admin_users.id，店家 type=4) | machine_category=實體機台類別(machine_category.id) | game_platform=電子遊戲平台(game_platform.id)',
            ])
            ->addColumn('ref_id', 'integer', [
                'null'    => false,
                'signed'  => false,
                'comment' => '多態外鍵，語義由 scope_type 決定：department 時為 admin_users.id（店家，type=4）；machine_category 時為 machine_category.id；game_platform 時為 game_platform.id',
            ])
            ->addColumn('game_ids', 'json', [
                'null'    => true,
                'comment' => 'game_platform 時指定哪些遊戲參與（預留，本期恆 NULL，null 或空陣列=該平台全部遊戲）',
            ])
            ->addTimestamps()
            // 唯一索引：防止同一活動內重複設定同一範圍項
            ->addIndex(['activity_id', 'scope_type', 'ref_id'], ['name' => 'idx_ltws_unique', 'unique' => true])
            ->addIndex(['activity_id'], ['name' => 'idx_ltws_activity'])
            ->create();
        }
    }

    public function down(): void
    {
        if ($this->table('lottery_ticket_wager_scope')->exists()) {
            $this->table('lottery_ticket_wager_scope')->drop()->save();
        }
    }
}
