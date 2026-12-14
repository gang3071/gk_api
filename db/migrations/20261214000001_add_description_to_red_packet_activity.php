<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 紅包牆活動表新增 description 欄位（玩法說明）
 */
final class AddDescriptionToRedPacketActivity extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('red_packet_activity');
        if ($table->exists() && !$table->hasColumn('description')) {
            $table->addColumn('description', 'text', [
                'null'    => true,
                'default' => null,
                'comment' => '活動玩法說明（富文字/純文字，前台展示用）',
                'after'   => 'name',
            ])->save();
        }
    }

    public function down(): void
    {
        $table = $this->table('red_packet_activity');
        if ($table->exists() && $table->hasColumn('description')) {
            $table->removeColumn('description')->save();
        }
    }
}
