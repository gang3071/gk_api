<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 新增紅包牆菜單
 *
 * 子站（type=2，渠道後台）菜單結構：
 * - red_packet_manage（父菜單，掛在 channel_manage 下）
 *   - red_packet_activity_list（活動管理：CRUD、獎品配置、生成紅包）
 *   - red_packet_winning_records（中獎記錄查看）
 *
 * 門店（type=4）菜單結構：
 * - store_red_packet_records（掛在店家父菜單下，僅展示中獎記錄）
 */
final class AddRedPacketMenus extends AbstractMigration
{
    private const TYPE_CHANNEL = 2;
    private const TYPE_STORE   = 4;

    public function up(): void
    {
        $now = date('Y-m-d H:i:s');

        // ── 子站菜單 ───────────────────────────────────────────────────────────

        // 找到 channel_manage 的 ID 作為父菜單的 pid
        $channelManage = $this->fetchRow(
            "SELECT id FROM admin_menus WHERE name = 'channel_manage' AND type = " . self::TYPE_CHANNEL . " LIMIT 1"
        );
        $channelManagePid = $channelManage ? (int)$channelManage['id'] : 33;

        // 插入子站父菜單：紅包牆管理
        $parentExists = $this->fetchRow(
            "SELECT id FROM admin_menus WHERE name = 'red_packet_manage' AND type = " . self::TYPE_CHANNEL . " LIMIT 1"
        );
        if (!$parentExists) {
            $this->execute("
                INSERT INTO admin_menus (name, icon, url, plugin, pid, sort, status, open, type, created_at, updated_at)
                VALUES ('red_packet_manage', 'GiftOutlined', '', '', {$channelManagePid}, 7, 1, 0, " . self::TYPE_CHANNEL . ", '{$now}', '{$now}')
            ");
            $parentExists = $this->fetchRow(
                "SELECT id FROM admin_menus WHERE name = 'red_packet_manage' AND type = " . self::TYPE_CHANNEL . " LIMIT 1"
            );
            echo "✓ 創建子站父菜單: red_packet_manage\n";
        } else {
            echo "- 已存在: red_packet_manage\n";
        }
        $channelParentId = (int)$parentExists['id'];

        // 插入子站子菜單：活動管理
        $exists = $this->fetchRow(
            "SELECT id FROM admin_menus WHERE name = 'red_packet_activity_list' AND type = " . self::TYPE_CHANNEL . " LIMIT 1"
        );
        if (!$exists) {
            $this->execute("
                INSERT INTO admin_menus (name, icon, url, plugin, pid, sort, status, open, type, created_at, updated_at)
                VALUES (
                    'red_packet_activity_list',
                    'far fa-circle',
                    'ex-admin/addons-webman-controller-ChannelRedPacketActivityController/index',
                    '',
                    {$channelParentId}, 1, 1, 1, " . self::TYPE_CHANNEL . ", '{$now}', '{$now}'
                )
            ");
            echo "✓ 創建子站菜單: red_packet_activity_list\n";
        }

        // 插入子站子菜單：中獎記錄
        $exists = $this->fetchRow(
            "SELECT id FROM admin_menus WHERE name = 'red_packet_winning_records' AND type = " . self::TYPE_CHANNEL . " LIMIT 1"
        );
        if (!$exists) {
            $this->execute("
                INSERT INTO admin_menus (name, icon, url, plugin, pid, sort, status, open, type, created_at, updated_at)
                VALUES (
                    'red_packet_winning_records',
                    'far fa-circle',
                    'ex-admin/addons-webman-controller-ChannelRedPacketActivityController/records',
                    '',
                    {$channelParentId}, 2, 1, 1, " . self::TYPE_CHANNEL . ", '{$now}', '{$now}'
                )
            ");
            echo "✓ 創建子站菜單: red_packet_winning_records\n";
        }

        // ── 門店菜單 ───────────────────────────────────────────────────────────

        // 找到店家父菜單 ID（從 store_player_list 的 pid 推導）
        $storePlayerMenu = $this->fetchRow(
            "SELECT pid FROM admin_menus
             WHERE url = 'ex-admin/addons-webman-controller-StorePlayerController/index'
             AND plugin = 'webman'
             LIMIT 1"
        );
        $storeParentPid = $storePlayerMenu ? (int)$storePlayerMenu['pid'] : 0;

        // 計算 sort：在現有店家菜單最後面
        $maxSort = $this->fetchRow(
            "SELECT IFNULL(MAX(sort), 0) AS max_sort FROM admin_menus WHERE pid = {$storeParentPid} AND type = " . self::TYPE_STORE
        );
        $storeSort = (int)($maxSort['max_sort'] ?? 0) + 1;

        // 插入門店菜單：中獎記錄（僅查看）
        $exists = $this->fetchRow(
            "SELECT id FROM admin_menus WHERE name = 'store_red_packet_records' AND type = " . self::TYPE_STORE . " LIMIT 1"
        );
        if (!$exists) {
            $this->execute("
                INSERT INTO admin_menus (name, icon, url, plugin, pid, sort, status, open, type, created_at, updated_at)
                VALUES (
                    'store_red_packet_records',
                    'far fa-circle',
                    'ex-admin/addons-webman-controller-StoreRedPacketController/index',
                    'webman',
                    {$storeParentPid}, {$storeSort}, 1, 1, " . self::TYPE_STORE . ", '{$now}', '{$now}'
                )
            ");
            echo "✓ 創建門店菜單: store_red_packet_records\n";
        } else {
            echo "- 已存在: store_red_packet_records\n";
        }

        echo "\n紅包牆菜單遷移完成！\n";
        echo "⚠️  注意：需在角色管理中為渠道管理員和門店管理員角色分配對應菜單權限\n";
    }

    public function down(): void
    {
        $menus = [
            ['name' => 'red_packet_winning_records', 'type' => self::TYPE_CHANNEL],
            ['name' => 'red_packet_activity_list',   'type' => self::TYPE_CHANNEL],
            ['name' => 'red_packet_manage',           'type' => self::TYPE_CHANNEL],
            ['name' => 'store_red_packet_records',    'type' => self::TYPE_STORE],
        ];

        foreach ($menus as $menu) {
            $this->execute(
                "DELETE FROM admin_menus WHERE name = '{$menu['name']}' AND type = {$menu['type']}"
            );
            echo "✓ 已刪除菜單: {$menu['name']}\n";
        }

        // 清理孤立角色菜單關聯
        $this->execute(
            "DELETE FROM admin_role_menus WHERE menu_id NOT IN (SELECT id FROM admin_menus)"
        );

        echo "\n紅包牆菜單回滾完成！\n";
    }
}
