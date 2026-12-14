<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 新增店家後台「玩家行為分析」菜單
 * 掛在 report_center（店家後台 type=4）底下。
 */
final class AddPlayerBehaviorMenu extends AbstractMigration
{
    /** 店家後台 */
    private const TYPE_STORE = 4;

    /** 菜單名稱 */
    private const MENU_NAME = 'player_behavior';

    /** 父節點名稱 */
    private const PARENT_NAME = 'report_center';

    public function up(): void
    {
        $now = date('Y-m-d H:i:s');

        // 父節點（報表中心）
        $parent = $this->query(
            "SELECT id FROM admin_menus
             WHERE name = '" . self::PARENT_NAME . "' AND type = " . self::TYPE_STORE . "
             ORDER BY id DESC LIMIT 1"
        )->fetch();
        $pid = $parent ? (int)$parent['id'] : 0;

        // 已存在則跳過（可重複執行）
        $existing = $this->query(
            "SELECT id FROM admin_menus
             WHERE name = '" . self::MENU_NAME . "' AND type = " . self::TYPE_STORE . "
             LIMIT 1"
        )->fetch();

        if ($existing) {
            echo "- 菜單已存在，跳過: " . self::MENU_NAME . "\n";
            return;
        }

        $this->execute("
            INSERT INTO admin_menus (name, icon, url, plugin, pid, sort, status, open, type, created_at, updated_at)
            VALUES (
                '" . self::MENU_NAME . "',
                'el-icon-data-analysis',
                'ex-admin/addons-webman-controller-StorePlayerBehaviorController/index',
                '',
                {$pid},
                100,
                1,
                0,
                " . self::TYPE_STORE . ",
                '{$now}',
                '{$now}'
            )
        ");

        echo "✓ 新增菜單: " . self::MENU_NAME . " (type=" . self::TYPE_STORE . ", pid={$pid})\n";
    }

    public function down(): void
    {
        $this->execute("
            DELETE FROM admin_menus
            WHERE name = '" . self::MENU_NAME . "'
              AND type = " . self::TYPE_STORE . "
        ");

        // 清理孤兒角色菜單關聯
        $this->execute("
            DELETE FROM admin_role_menus
            WHERE menu_id NOT IN (SELECT id FROM admin_menus)
        ");

        echo "✓ 已刪除菜單: " . self::MENU_NAME . "\n";
    }
}
