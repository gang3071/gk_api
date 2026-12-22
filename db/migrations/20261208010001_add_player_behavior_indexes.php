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
        // 使用 ALGORITHM=INPLACE, LOCK=NONE 实现在线 DDL，避免长时间持锁导致超时
        if (!$this->indexExists('play_game_record', 'idx_behavior_created')) {
            $this->execute(
                'ALTER TABLE play_game_record '
                . 'ADD INDEX idx_behavior_created (created_at, type, settlement_status, player_id, platform_id, bet, diff) '
                . 'ALGORITHM=INPLACE, LOCK=NONE'
            );
        }

        if (!$this->indexExists('player_game_log', 'idx_behavior_created')) {
            $this->execute(
                'ALTER TABLE player_game_log '
                . 'ADD INDEX idx_behavior_created (created_at, is_system, open_point, player_id, machine_id) '
                . 'ALGORITHM=INPLACE, LOCK=NONE'
            );
        }

        if (!$this->indexExists('player_login_record', 'idx_behavior_created')) {
            $this->execute(
                'ALTER TABLE player_login_record '
                . 'ADD INDEX idx_behavior_created (created_at, player_id) '
                . 'ALGORITHM=INPLACE, LOCK=NONE'
            );
        }
    }

    private function indexExists(string $tableName, string $indexName): bool
    {
        $row = $this->fetchRow(
            "SHOW INDEX FROM `{$tableName}` WHERE Key_name = '{$indexName}'"
        );
        return $row !== false && $row !== null;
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
