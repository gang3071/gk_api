<?php

use Phinx\Migration\AbstractMigration;

/**
 * 修正 GameArt（GAS）game_content 的繁/簡體名稱
 *
 * 原因：20261209000000 執行時 JSON 路徑寫成 $.names.zh-TW（非法，含連字號），
 *       MySQL 無法解析，導致 zh-TW / zh-CN / jp 的 game_content.name 全部
 *       fallback 成英文。本遷移以正確路徑 $.names."zh-TW" 重新 UPDATE。
 */
class FixGameArtGameContentNames extends AbstractMigration
{
    public function up(): void
    {
        $platform = $this->fetchRow("SELECT id FROM `game_platform` WHERE `code` = 'GAS' LIMIT 1");
        if (!$platform) {
            $this->output->writeln('<error>找不到 GameArt（GAS）平台</error>');
            return;
        }
        $platformId = (int)$platform['id'];

        $langPathMap = [
            'zh-TW' => '$.names."zh-TW"',
            'zh-CN' => '$.names."zh-CN"',
            'jp'    => '$.names."zh-TW"',
        ];

        foreach ($langPathMap as $lang => $jsonPath) {
            $this->execute("
                UPDATE `game_content` gc
                JOIN `game` g ON g.`id` = gc.`game_id`
                JOIN `game_extend` ge ON ge.`id` = g.`game_extend_id`
                SET gc.`name` = JSON_UNQUOTE(JSON_EXTRACT(ge.`org_data`, '{$jsonPath}')),
                    gc.`updated_at` = NOW()
                WHERE g.`platform_id` = {$platformId}
                  AND gc.`lang` = '{$lang}'
                  AND g.`deleted_at` IS NULL
                  AND JSON_UNQUOTE(JSON_EXTRACT(ge.`org_data`, '{$jsonPath}')) IS NOT NULL
                  AND JSON_UNQUOTE(JSON_EXTRACT(ge.`org_data`, '{$jsonPath}')) != ''
            ");

            $affected = $this->fetchRow("SELECT ROW_COUNT() AS c");
            $this->output->writeln(sprintf(
                '<info>[%s] 更新 %d 筆 game_content</info>',
                $lang, $affected['c']
            ));
        }
    }

    public function down(): void
    {
        $platform = $this->fetchRow("SELECT id FROM `game_platform` WHERE `code` = 'GAS' LIMIT 1");
        if (!$platform) return;
        $platformId = (int)$platform['id'];

        // 回退：把 zh-TW / zh-CN / jp 的名稱還原成英文（來自 $.names.en）
        foreach (['zh-TW', 'zh-CN', 'jp'] as $lang) {
            $this->execute("
                UPDATE `game_content` gc
                JOIN `game` g ON g.`id` = gc.`game_id`
                JOIN `game_extend` ge ON ge.`id` = g.`game_extend_id`
                SET gc.`name` = JSON_UNQUOTE(JSON_EXTRACT(ge.`org_data`, '$.names.en')),
                    gc.`updated_at` = NOW()
                WHERE g.`platform_id` = {$platformId}
                  AND gc.`lang` = '{$lang}'
                  AND g.`deleted_at` IS NULL
            ");
        }

        $this->output->writeln('<info>已回退 GameArt game_content 名稱為英文</info>');
    }
}
