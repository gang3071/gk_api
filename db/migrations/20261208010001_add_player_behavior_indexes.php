<?php

use Phinx\Migration\AbstractMigration;

/**
 * 玩家行為分析：原始流水表補覆蓋索引
 *
 */
final class AddPlayerBehaviorIndexes extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('play_game_record');
        if (!$table->hasIndex('idx_behavior_created')) {
            $table->addIndex(
                ['created_at', 'type', 'settlement_status', 'player_id', 'platform_id', 'bet', 'diff'],
                ['name' => 'idx_behavior_created']
            )->save();
        }

        $table = $this->table('player_game_log');
        if (!$table->hasIndex('idx_behavior_created')) {
            $table->addIndex(
                ['created_at', 'is_system', 'open_point', 'player_id', 'machine_id'],
                ['name' => 'idx_behavior_created']
            )->save();
        }

        $table = $this->table('player_login_record');
        if (!$table->hasIndex('idx_behavior_created')) {
            $table->addIndex(
                ['created_at', 'player_id'],
                ['name' => 'idx_behavior_created']
            )->save();
        }
    }

    public function down(): void
    {
        foreach (['play_game_record', 'player_game_log', 'player_login_record'] as $tableName) {
            $table = $this->table($tableName);
            if ($table->hasIndex('idx_behavior_created')) {
                $table->removeIndexByName('idx_behavior_created')->save();
            }
        }
    }
}
