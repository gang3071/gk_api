<?php

use Phinx\Migration\AbstractMigration;

/**
 * 新增 GameArt 遊戲平台（O8 廠商底下的 provider）
 *
 * providercode = GAS
 */
class AddGameArtPlatform extends AbstractMigration
{
    /**
     * 執行遷移
     */
    public function up()
    {
        $this->execute("
            INSERT INTO `game_platform` (
                `code`,
                `name`,
                `config`,
                `ratio`,
                `logo`,
                `cate_id`,
                `display_mode`,
                `has_lobby`,
                `status`,
                `default_limit_group_id`,
                `maintenance_week`,
                `maintenance_start_time`,
                `maintenance_end_time`,
                `maintenance_status`,
                `sort`,
                `created_at`,
                `updated_at`,
                `deleted_at`,
                `player_code`,
                `player_password`,
                `picture`
            ) VALUES (
                'GAS',
                'GameArt',
                NULL,
                0.00,
                '',
                '[2]',
                3,
                0,
                1,
                NULL,
                7,
                '00:00:00',
                '23:00:00',
                1,
                16,
                NOW(),
                NOW(),
                NULL,
                NULL,
                NULL,
                '{\"zh-CN\":{\"picture\":\"\"},\"zh-TW\":{\"picture\":\"\"},\"en\":{\"picture\":\"\"},\"jp\":{\"picture\":\"\"}}'
            )
        ");
    }

    /**
     * 回復遷移
     */
    public function down()
    {
        $this->execute("DELETE FROM `game_platform` WHERE `code` = 'GAS'");
    }
}
