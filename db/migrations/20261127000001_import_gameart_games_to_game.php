<?php

use Phinx\Migration\AbstractMigration;

/**
 * 將 GameArt（GAS）的 game_extend 遊戲匯入 game / game_content
 *
 * 背景：
 * - O8 /api/games 同步只會寫入 game_extend（廠商原始清單）
 * - 前台與「總後台 → 電子遊戲 → 遊戲列表」使用的是 game + game_content
 * - 本 migration 為 GameArt 建立 game 與四語系 game_content
 */
class ImportGameArtGamesToGame extends AbstractMigration
{
    /**
     * 執行遷移
     */
    public function up()
    {
        $now = date('Y-m-d H:i:s');

        $platform = $this->fetchRow("SELECT id FROM `game_platform` WHERE `code` = 'GAS' LIMIT 1");
        if (!$platform) {
            $this->output->writeln('<error>找不到 GameArt（GAS）平台，請先執行 20261127000000_add_gameart_platform.php</error>');
            return;
        }
        $platformId = (int)$platform['id'];

        // 1) game_extend -> game（只補尚未建立的，避免重複）
        $this->execute("
            INSERT INTO `game` (
                `platform_id`,
                `cate_id`,
                `game_extend_id`,
                `status`,
                `sort`,
                `is_new`,
                `is_hot`,
                `is_ios`,
                `display_mode`,
                `channel_hidden`,
                `created_at`,
                `updated_at`
            )
            SELECT
                {$platformId} AS `platform_id`,
                2 AS `cate_id`,
                ge.`id` AS `game_extend_id`,
                1 AS `status`,
                COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(ge.`org_data`, '$.order')) AS UNSIGNED), 0) AS `sort`,
                ge.`is_new`,
                ge.`is_hot`,
                1 AS `is_ios`,
                3 AS `display_mode`,
                JSON_ARRAY('') AS `channel_hidden`,
                '{$now}' AS `created_at`,
                '{$now}' AS `updated_at`
            FROM `game_extend` ge
            LEFT JOIN `game` g
                ON g.`game_extend_id` = ge.`id`
               AND g.`platform_id` = {$platformId}
               AND g.`deleted_at` IS NULL
            WHERE ge.`platform_id` = {$platformId}
              AND g.`id` IS NULL
        ");

        // 2) game -> game_content（四語系；名稱先用 game_extend.name）
        foreach (['zh-TW', 'zh-CN', 'en', 'jp'] as $lang) {
            $this->execute("
                INSERT INTO `game_content` (
                    `game_id`,
                    `platform_id`,
                    `name`,
                    `lang`,
                    `description`,
                    `picture`,
                    `created_at`,
                    `updated_at`
                )
                SELECT
                    g.`id` AS `game_id`,
                    {$platformId} AS `platform_id`,
                    ge.`name`,
                    '{$lang}' AS `lang`,
                    '' AS `description`,
                    '' AS `picture`,
                    '{$now}' AS `created_at`,
                    '{$now}' AS `updated_at`
                FROM `game` g
                JOIN `game_extend` ge ON ge.`id` = g.`game_extend_id`
                LEFT JOIN `game_content` gc
                    ON gc.`game_id` = g.`id`
                   AND gc.`lang` = '{$lang}'
                WHERE g.`platform_id` = {$platformId}
                  AND g.`deleted_at` IS NULL
                  AND gc.`id` IS NULL
            ");
        }

        $gameCount = $this->fetchRow("SELECT COUNT(*) AS c FROM `game` WHERE `platform_id` = {$platformId} AND `deleted_at` IS NULL");
        $contentCount = $this->fetchRow("
            SELECT COUNT(*) AS c FROM `game_content` gc
            JOIN `game` g ON g.`id` = gc.`game_id`
            WHERE g.`platform_id` = {$platformId} AND g.`deleted_at` IS NULL
        ");

        $this->output->writeln(sprintf('<info>GameArt：game=%d, game_content=%d</info>', $gameCount['c'], $contentCount['c']));
    }

    /**
     * 回復遷移（保留 game_extend，只刪 game / game_content）
     */
    public function down()
    {
        $platform = $this->fetchRow("SELECT id FROM `game_platform` WHERE `code` = 'GAS' LIMIT 1");
        if (!$platform) {
            return;
        }
        $platformId = (int)$platform['id'];

        $this->execute("
            DELETE gc FROM `game_content` gc
            JOIN `game` g ON g.`id` = gc.`game_id`
            WHERE g.`platform_id` = {$platformId}
        ");
        $this->execute("DELETE FROM `game` WHERE `platform_id` = {$platformId}");

        $this->output->writeln('<info>已移除 GameArt 的 game / game_content</info>');
    }
}
