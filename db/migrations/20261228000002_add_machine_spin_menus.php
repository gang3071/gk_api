<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 新增轉數獎勵活動菜單
 *
 * 渠道後台：
 * - spin_reward_manage（父菜單，掛在 channel_manage 下）
 *   - spin_reward_activity_list（活動管理）
 *   - spin_reward_records（贈送記錄）
 *
 * 門店後台：
 * - store_spin_reward_records（掛在店家父菜單下，僅查看贈送記錄）
 */
final class AddMachineSpinMenus extends AbstractMigration
{
    private const TYPE_CHANNEL = 2;
    private const TYPE_STORE   = 4;

    public function up(): void
    {
        $now = date('Y-m-d H:i:s');

        // ── 渠道後台菜單 ───────────────────────────────────────────────
        $channelManage = $this->fetchRow(
            "SELECT id FROM admin_menus WHERE name = 'channel_manage' AND type = " . self::TYPE_CHANNEL . " LIMIT 1"
        );
        $channelManagePid = $channelManage ? (int)$channelManage['id'] : 33;

        $parentExists = $this->fetchRow(
            "SELECT id FROM admin_menus WHERE name = 'spin_reward_manage' AND type = " . self::TYPE_CHANNEL . " LIMIT 1"
        );
        if (!$parentExists) {
            $this->execute("
                INSERT INTO admin_menus (name, icon, url, plugin, pid, sort, status, open, type, created_at, updated_at)
                VALUES ('spin_reward_manage', 'TrophyOutlined', '', '', {$channelManagePid}, 8, 1, 0, " . self::TYPE_CHANNEL . ", '{$now}', '{$now}')
            ");
            $parentExists = $this->fetchRow(
                "SELECT id FROM admin_menus WHERE name = 'spin_reward_manage' AND type = " . self::TYPE_CHANNEL . " LIMIT 1"
            );
        }
        $channelParentId = (int)$parentExists['id'];

        $children = [
            [
                'name' => 'spin_reward_activity_list',
                'url'  => 'ex-admin/addons-webman-controller-ChannelMachineSpinActivityController/index',
                'sort' => 1,
            ],
            [
                'name' => 'spin_reward_records',
                'url'  => 'ex-admin/addons-webman-controller-ChannelMachineSpinActivityController/records',
                'sort' => 2,
            ],
        ];
        foreach ($children as $child) {
            $exists = $this->fetchRow(
                "SELECT id FROM admin_menus WHERE name = '{$child['name']}' AND type = " . self::TYPE_CHANNEL . " LIMIT 1"
            );
            if (!$exists) {
                $this->execute("
                    INSERT INTO admin_menus (name, icon, url, plugin, pid, sort, status, open, type, created_at, updated_at)
                    VALUES (
                        '{$child['name']}',
                        'far fa-circle',
                        '{$child['url']}',
                        '',
                        {$channelParentId}, {$child['sort']}, 1, 1, " . self::TYPE_CHANNEL . ", '{$now}', '{$now}'
                    )
                ");
            }
        }

        // ── 門店後台菜單 ───────────────────────────────────────────────
        $storePlayerMenu = $this->fetchRow(
            "SELECT pid FROM admin_menus
             WHERE url = 'ex-admin/addons-webman-controller-StorePlayerController/index'
             AND plugin = 'webman'
             LIMIT 1"
        );
        $storeParentPid = $storePlayerMenu ? (int)$storePlayerMenu['pid'] : 0;

        $maxSort = $this->fetchRow(
            "SELECT IFNULL(MAX(sort), 0) AS max_sort FROM admin_menus WHERE pid = {$storeParentPid} AND type = " . self::TYPE_STORE
        );
        $storeSort = (int)($maxSort['max_sort'] ?? 0) + 1;

        $exists = $this->fetchRow(
            "SELECT id FROM admin_menus WHERE name = 'store_spin_reward_records' AND type = " . self::TYPE_STORE . " LIMIT 1"
        );
        if (!$exists) {
            $this->execute("
                INSERT INTO admin_menus (name, icon, url, plugin, pid, sort, status, open, type, created_at, updated_at)
                VALUES (
                    'store_spin_reward_records',
                    'far fa-circle',
                    'ex-admin/addons-webman-controller-StoreSpinRewardRecordController/index',
                    'webman',
                    {$storeParentPid}, {$storeSort}, 1, 1, " . self::TYPE_STORE . ", '{$now}', '{$now}'
                )
            ");
        }
    }

    public function down(): void
    {
        $menus = [
            ['name' => 'spin_reward_records', 'type' => self::TYPE_CHANNEL],
            ['name' => 'spin_reward_activity_list', 'type' => self::TYPE_CHANNEL],
            ['name' => 'spin_reward_manage', 'type' => self::TYPE_CHANNEL],
            ['name' => 'store_spin_reward_records', 'type' => self::TYPE_STORE],
        ];
        foreach ($menus as $menu) {
            $this->execute(
                "DELETE FROM admin_menus WHERE name = '{$menu['name']}' AND type = {$menu['type']}"
            );
        }
        $this->execute(
            "DELETE FROM admin_role_menus WHERE menu_id NOT IN (SELECT id FROM admin_menus)"
        );
    }
}
