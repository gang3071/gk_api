<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 玩家紅包活動打碼進度表
 *
 * 用途：作為 Redis 計數器的 DB checkpoint，當 Redis 重啟時可恢復
 * 恢復邏輯：remainder = wager_checkpoint % wager_per_chance（上次發放機會後的零頭）
 * Redis 崩潰最多損失：wager_per_chance - 1 分（即上次 checkpoint 至崩潰的零頭）
 *
 * 寫入時機：每次成功發放機會時 upsert（非每次打碼，不影響性能）
 */
final class CreateRedPacketPlayerWager extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->table('red_packet_player_wager')->exists()) {
            $this->table('red_packet_player_wager', [
                'id'          => true,
                'primary_key' => 'id',
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
                'comment'     => '玩家紅包打碼進度（Redis checkpoint）',
            ])
            ->addColumn('activity_id', 'integer', [
                'null'    => false,
                'comment' => '關聯 red_packet_activity.id',
            ])
            ->addColumn('player_id', 'integer', [
                'null'    => false,
                'comment' => '玩家 ID',
            ])
            ->addColumn('wager_checkpoint', 'biginteger', [
                'null'    => false,
                'default' => 0,
                'signed'  => false,
                'comment' => '最後一次發放機會時的累積打碼量（單位：分），用於 Redis 重啟後恢復',
            ])
            ->addColumn('chances_issued', 'integer', [
                'null'    => false,
                'default' => 0,
                'signed'  => false,
                'comment' => '此玩家在此活動已獲得的機會總數',
            ])
            ->addTimestamps()
            ->addIndex(['activity_id', 'player_id'], ['name' => 'uk_rpw_act_player', 'unique' => true])
            ->create();
        }
    }

    public function down(): void
    {
        if ($this->table('red_packet_player_wager')->exists()) {
            $this->table('red_packet_player_wager')->drop()->save();
        }
    }
}
