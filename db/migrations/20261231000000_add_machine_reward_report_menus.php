<?php

use Phinx\Migration\AbstractMigration;

/**
 * 機台大賞報表同步到渠道/代理/門店後台
 *
 * 總站已有機台大賞報表（MachineLotteryRecordController），本次新增三個後台的
 * 對應頁面菜單：
 * - 渠道（type=2）：ChannelMachineLotteryRecordController，掛在「機台管理」下
 * - 代理（type=3）：AgentMachineLotteryRecordController，掛在「報表中心」下
 * - 門店（type=4）：StoreMachineLotteryRecordController，掛在「報表中心」下
 *
 * 菜單名稱沿用 'machine_reward_report'（menu.php 四語翻譯已存在）。
 * 只建菜單，菜單可見性與功能權限由後台角色管理界面手動勾選。
 */
final class AddMachineRewardReportMenus extends AbstractMigration
{
    public function up(): void
    {
        $menus = [
            // ---------------------------------------- 渠道 ----------------------------------------
            [
                'name'         => 'machine_reward_report',
                'url'          => 'ex-admin/addons-webman-controller-ChannelMachineLotteryRecordController/index',
                'type'         => 2,
                'parent_name'  => 'channel_machine_manage',
                'sort'         => 100,
            ],
            // ---------------------------------------- 代理 ----------------------------------------
            [
                'name'         => 'machine_reward_report',
                'url'          => 'ex-admin/addons-webman-controller-AgentMachineLotteryRecordController/index',
                'type'         => 3,
                'parent_name'  => 'report_center',
                'sort'         => 100,
            ],
            // ---------------------------------------- 門店 ----------------------------------------
            [
                'name'         => 'machine_reward_report',
                'url'          => 'ex-admin/addons-webman-controller-StoreMachineLotteryRecordController/index',
                'type'         => 4,
                'parent_name'  => 'report_center',
                'sort'         => 100,
            ],
        ];

        foreach ($menus as $menu) {
            $exist = $this->fetchRow(
                "SELECT id FROM `admin_menus` WHERE `url` = '" . $menu['url'] . "' AND `type` = " . (int)$menu['type'] . " ORDER BY id DESC LIMIT 1"
            );
            if (!empty($exist)) {
                continue;
            }

            $parent = $this->fetchRow(
                "SELECT id FROM `admin_menus` WHERE `name` = '" . $menu['parent_name'] . "' AND `type` = " . (int)$menu['type'] . " ORDER BY id DESC LIMIT 1"
            );
            $pid = !empty($parent['id']) ? (int)$parent['id'] : 0;
            if ($pid === 0) {
                echo "  ! type={$menu['type']} 未找到父菜單 {$menu['parent_name']}，菜單將掛到根節點\n";
            }

            $this->execute("
                INSERT INTO `admin_menus` (`name`, `icon`, `url`, `plugin`, `pid`, `sort`, `type`, `status`, `open`, `created_at`, `updated_at`)
                VALUES ('{$menu['name']}', 'far fa-circle', '{$menu['url']}', '', {$pid}, " . (int)$menu['sort'] . ", " . (int)$menu['type'] . ", 1, 0, NOW(), NOW())
            ");
        }
    }

    public function down(): void
    {
        $this->execute("
            DELETE FROM `admin_menus`
            WHERE `type` IN (2, 3, 4)
              AND `url` IN (
                'ex-admin/addons-webman-controller-ChannelMachineLotteryRecordController/index',
                'ex-admin/addons-webman-controller-AgentMachineLotteryRecordController/index',
                'ex-admin/addons-webman-controller-StoreMachineLotteryRecordController/index'
              )
        ");
    }
}
