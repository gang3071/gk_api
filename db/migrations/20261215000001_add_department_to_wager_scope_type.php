<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 新增 department（門店）至 red_packet_wager_scope.scope_type 枚舉
 *
 * 原始枚舉只有 machine_category 和 game_platform，
 * 但打碼範圍功能需要支援「參與門店」篩選。
 */
final class AddDepartmentToWagerScopeType extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("
            ALTER TABLE `red_packet_wager_scope`
            MODIFY COLUMN `scope_type`
                ENUM('machine_category', 'game_platform', 'department')
                NOT NULL
                COMMENT 'machine_category=實體機台類別 | game_platform=電子遊戲平台 | department=門店'
        ");
    }

    public function down(): void
    {
        $this->execute("
            DELETE FROM `red_packet_wager_scope` WHERE `scope_type` = 'department'
        ");

        $this->execute("
            ALTER TABLE `red_packet_wager_scope`
            MODIFY COLUMN `scope_type`
                ENUM('machine_category', 'game_platform')
                NOT NULL
                COMMENT 'machine_category=實體機台類別 | game_platform=電子遊戲平台'
        ");
    }
}
