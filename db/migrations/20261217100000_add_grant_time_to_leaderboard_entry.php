<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * leaderboard_entry 新增「發放時間」欄位
 *
 * - grant_time 發放時間（後台/排程建立待領取通知、grant_status -> 2 的時間；NULL=尚未發放或無通知可回填）
 *
 * 語意澄清：既有 granted_at 寫入時機是「玩家領取入帳」（領取時間），
 * 本欄位才對應「發放」動作，與 grant_way / grant_admin_id / grant_ip 同時寫入。
 *
 * 回填：已發放（grant_status 1=已領取、2=待領取）且有對應通知（notice.type=27
 * = Notice::TYPE_LEADERBOARD_REWARD）者，以通知建立時間為發放時間。
 *
 * 注意：本篇只寫 up()/down()，不可再加 change()——同時定義 change() 會抑制
 * up()/down()，回填 UPDATE 永遠不會執行（見既往 add_activity_give_amount 教訓）。
 */
final class AddGrantTimeToLeaderboardEntry extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('leaderboard_entry');

        if (!$table->hasColumn('grant_time')) {
            $table->addColumn('grant_time', 'datetime', [
                'null'    => true,
                'default' => null,
                'comment' => '發放時間（建立待領取通知的時間；領取時間看 granted_at）',
                'after'   => 'granted_at',
            ]);
            $table->update();
        }

        // 回填歷史發放時間：通知建立時間即發放時間（同一 entry 多條通知時取最早）
        $this->execute(
            'UPDATE leaderboard_entry e ' .
            'JOIN (' .
            'SELECT source_id, MIN(created_at) AS grant_ts ' .
            'FROM notice WHERE type = 27 GROUP BY source_id' .
            ') n ON n.source_id = e.id ' .
            'SET e.grant_time = n.grant_ts ' .
            'WHERE e.grant_status IN (1, 2) AND e.grant_time IS NULL'
        );
    }

    public function down(): void
    {
        $table = $this->table('leaderboard_entry');

        if ($table->hasColumn('grant_time')) {
            $table->removeColumn('grant_time');
            $table->update();
        }
    }
}
