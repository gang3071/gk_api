<?php

use Phinx\Migration\AbstractMigration;

/**
 * 创建店家游戏平台（游戏厂商）禁用表
 *
 * 店家维度的游戏平台开关（游戏厂商禁用功能），
 * 语义参考 player_disabled_game（玩家百家禁用）：
 * - 存在 status=1 的记录 = 该店家禁用此游戏平台（厂商）
 * - 取消禁用 = 删除记录
 *
 * 使用位置：
 * - gk_admin StoreMachineController 游戏厂商禁用开关（店家管理）
 * - gk_api GamePlatformController 平台/游戏列表与进入游戏过滤
 */
class CreateStoreDisabledPlatform extends AbstractMigration
{
    /**
     * 执行迁移
     */
    public function up()
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS `store_disabled_platform` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
                `store_admin_id` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '店家AdminUser ID（admin_users.id）',
                `platform_id` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '游戏平台（厂商）ID（game_platform.id）',
                `status` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '状态：1=禁用生效，0=取消禁用',
                `created_at` DATETIME NULL DEFAULT NULL COMMENT '创建时间',
                `updated_at` DATETIME NULL DEFAULT NULL COMMENT '更新时间',
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_store_platform` (`store_admin_id`, `platform_id`),
                KEY `idx_platform` (`platform_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='店家游戏平台（厂商）禁用表';
        ");
    }

    /**
     * 回滚迁移
     */
    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS `store_disabled_platform`");
    }
}
