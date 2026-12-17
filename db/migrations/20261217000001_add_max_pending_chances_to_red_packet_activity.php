<?php

use Phinx\Migration\AbstractMigration;

class AddMaxPendingChancesToRedPacketActivity extends AbstractMigration
{
    public function change(): void
    {
        $table = $this->table($this->getTable('red_packet_activity'));
        if ($table->exists() && !$table->hasColumn('max_pending_chances')) {
            $table->addColumn('max_pending_chances', 'integer', [
                'signed'  => false,
                'default' => 0,
                'comment' => '玩家未使用次數上限（0=不限制）',
                'after'   => 'wager_per_chance',
            ])->save();
        }
    }
}
