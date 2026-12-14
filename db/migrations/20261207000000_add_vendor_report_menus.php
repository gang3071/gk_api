<?php

use Phinx\Migration\AbstractMigration;

/**
 * 添加廠商數據菜單
 */
final class AddVendorReportMenus extends AbstractMigration
{
    public function up(): void
    {
        // ---------------------------------------- 總站 ----------------------------------------
        $exist = $this->query("SELECT id FROM `admin_menus` WHERE `name` = 'game_vendor_report' AND `type` = 1 ORDER BY id DESC LIMIT 1")->fetch();

        if (empty($exist)) {
            $parentMenu = $this->query("SELECT id FROM `admin_menus` WHERE `name` = 'report_center' AND `type` = 1 ORDER BY id DESC LIMIT 1")->fetch();
            $pid = !empty($parentMenu['id']) ? (int)$parentMenu['id'] : 0;

            $this->execute("
                INSERT INTO `admin_menus` (`name`, `icon`, `url`, `plugin`, `pid`, `sort`, `type`, `status`, `open`, `created_at`, `updated_at`)
                VALUES ('game_vendor_report', 'far fa-circle', 'ex-admin/addons-webman-controller-AdminGameVendorReportController/index', '', {$pid}, 100, 1, 1, 0, NOW(), NOW())
            ");
        }

        // ---------------------------------------- 渠道 ----------------------------------------
        $exist = $this->query("SELECT id FROM `admin_menus` WHERE `name` = 'game_vendor_report' AND `type` = 2 ORDER BY id DESC LIMIT 1")->fetch();

        if (empty($exist)) {
            $parentMenu = $this->query("SELECT id FROM `admin_menus` WHERE `name` = 'computer_game' AND `type` = 2 ORDER BY id DESC LIMIT 1")->fetch();
            $pid = !empty($parentMenu['id']) ? (int)$parentMenu['id'] : 0;

            $this->execute("
                INSERT INTO `admin_menus` (`name`, `icon`, `url`, `plugin`, `pid`, `sort`, `type`, `status`, `open`, `created_at`, `updated_at`)
                VALUES ('game_vendor_report', 'far fa-circle', 'ex-admin/addons-webman-controller-ChannelGameVendorReportController/index', '', {$pid}, 100, 2, 1, 0, NOW(), NOW())
            ");
        }

        // ---------------------------------------- 代理 ----------------------------------------
        $exist = $this->query("SELECT id FROM `admin_menus` WHERE `name` = 'game_vendor_report' AND `type` = 3 ORDER BY id DESC LIMIT 1")->fetch();

        if (empty($exist)) {
            $parentMenu = $this->query("SELECT id FROM `admin_menus` WHERE `name` = 'report_center' AND `type` = 3 ORDER BY id DESC LIMIT 1")->fetch();
            $pid = !empty($parentMenu['id']) ? (int)$parentMenu['id'] : 0;

            $this->execute("
                INSERT INTO `admin_menus` (`name`, `icon`, `url`, `plugin`, `pid`, `sort`, `type`, `status`, `open`, `created_at`, `updated_at`)
                VALUES ('game_vendor_report', 'far fa-circle', 'ex-admin/addons-webman-controller-AgentGameVendorReportController/index', '', {$pid}, 100, 3, 1, 0, NOW(), NOW())
            ");
        }

        // ---------------------------------------- 門店 ----------------------------------------
        $exist = $this->query("SELECT id FROM `admin_menus` WHERE `name` = 'game_vendor_report' AND `type` = 4 ORDER BY id DESC LIMIT 1")->fetch();

        if (empty($exist)) {
            $parentMenu = $this->query("SELECT id FROM `admin_menus` WHERE `name` = 'report_center' AND `type` = 4 ORDER BY id DESC LIMIT 1")->fetch();
            $pid = !empty($parentMenu['id']) ? (int)$parentMenu['id'] : 0;

            $this->execute("
                INSERT INTO `admin_menus` (`name`, `icon`, `url`, `plugin`, `pid`, `sort`, `type`, `status`, `open`, `created_at`, `updated_at`)
                VALUES ('game_vendor_report', 'far fa-circle', 'ex-admin/addons-webman-controller-StoreGameVendorReportController/index', '', {$pid}, 100, 4, 1, 0, NOW(), NOW())
            ");
        }
    }

    public function down(): void
    {
        $this->execute("DELETE FROM `admin_menus` WHERE `name` = 'game_vendor_report'");
    }
}
