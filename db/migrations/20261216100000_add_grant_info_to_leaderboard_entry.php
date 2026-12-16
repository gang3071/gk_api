<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * leaderboard_entry 補上發放來源記錄
 *
 * - grant_way      發放方式：0=未發放 1=自動發放（排程任務） 2=手動發放（後台點擊）
 * - grant_admin_id 發放人 admin_users.id（自動發放=0）
 * - grant_ip       發放IP（自動發放為空字串）
 *
 * 只在「發放」動作（建立待領取通知、grant_status -> 2）時寫入，
 * 玩家領取（-> 1）與既有資料不受影響，歷史列三欄皆為預設值（未發放）。
 */
final class AddGrantInfoToLeaderboardEntry extends AbstractMigration
{
    public function change(): void
    {
        $table = $this->table('leaderboard_entry');

        if (!$table->hasColumn('grant_way')) {
            $table->addColumn('grant_way', 'integer', [
                'limit'   => MysqlAdapter::INT_TINY,
                'null'    => false,
                'default' => 0,
                'comment' => '發放方式：0=未發放 1=自動發放 2=手動發放',
                'after'   => 'granted_at',
            ]);
        }

        if (!$table->hasColumn('grant_admin_id')) {
            $table->addColumn('grant_admin_id', 'integer', [
                'null'    => false,
                'default' => 0,
                'comment' => '發放人 admin_users.id（自動發放=0）',
                'after'   => 'grant_way',
            ]);
        }

        if (!$table->hasColumn('grant_ip')) {
            $table->addColumn('grant_ip', 'string', [
                'limit'   => 45,
                'null'    => false,
                'default' => '',
                'comment' => '發放IP（自動發放為空）',
                'after'   => 'grant_admin_id',
            ]);
        }

        $table->update();
    }
}
