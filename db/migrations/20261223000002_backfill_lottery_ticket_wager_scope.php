<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 回填历史摸奖券活动的打码范围：所有门店 + 所有打码来源（机台类别 + 游戏平台）
 *
 * 背景：
 *   打码范围（lottery_ticket_wager_scope）是后加的能力，历史摸奖券活动没有任何 scope 记录。
 *   而业务闸门要求「转进行中前必须已配置打码范围」（≥1 参与门店 且 ≥1 打码来源），
 *   未配置的存量活动会被自动流转拦住、后台卡片也一直显示「未选择」。
 *   本迁移把存量活动一次性补成「全选」状态，使其行为等价于改造前（全部计入）。
 *
 * 口径（与后台表单的选项来源**逐条对齐**，见 ChannelLotteryTicketActivityController::index()）：
 *   - department       → admin_users：type=4(店家) + department_id=活动所属渠道 + status=1 + 未软删
 *                        ⚠️ 门店是**按活动的 department_id 圈定**的，不是全表
 *   - machine_category → machine_category：status=1 + 未软删 + game_type.type ∈ (1 斯洛, 2 钢珠)
 *                        ⚠️ 后台弹窗只给钢珠/斯洛分组，鱼机(TYPE_FISH=3)和电子(TYPE_GAME=9)不在选项里
 *   - game_platform    → game_platform：status=1 + 未软删（全局，不分渠道）
 *
 * 安全约束（本迁移最重要的一条）：
 *   **只补「完全没有任何 scope 记录」的活动**，已有记录的活动一律跳过、绝不覆盖。
 *   这样运营手工配置过的范围不会被本迁移冲掉。
 *
 * 幂等：可重复执行。第二次跑时所有活动都已有记录，等价于 no-op。
 *
 * 缓存：scope 有 Redis 快取（gk_work:lottery_ticket:scope:{activityId}，TTL 300s）。
 *   本迁移不动 Redis（迁移不应依赖缓存中间件），回填后**最多 5 分钟**内各服务会陆续读到新值；
 *   如需立即生效，手动清除该前缀的键。
 *
 * ⚠️ 回滚说明：down() 不做自动删除。
 *   scope 表里无法区分「本迁移补的」与「运营手工配的」（两者形态完全一致），
 *   自动回滚会误删运营配置，因此拒绝执行。需要撤销时按下方 SQL 人工判断后再删。
 */
final class BackfillLotteryTicketWagerScope extends AbstractMigration
{
    /** admin_users.type = 4（店家管理员） */
    private const USER_TYPE_STORE = 4;

    /** game_type.type：1=斯洛 2=钢珠（后台弹窗只列这两类） */
    private const GAME_TYPE_SLOT       = 1;
    private const GAME_TYPE_STEEL_BALL = 2;

    private const SCOPE_DEPARTMENT       = 'department';
    private const SCOPE_MACHINE_CATEGORY = 'machine_category';
    private const SCOPE_GAME_PLATFORM    = 'game_platform';

    public function up(): void
    {
        // ── 1. 找出「完全没有 scope 记录」的摸奖券活动 ─────────────────────────
        //   只取未软删的活动；已有任何一条 scope 记录的活动整体跳过（绝不覆盖运营配置）
        $activities = $this->fetchAll(
            'SELECT a.id, a.department_id, a.name
               FROM lottery_ticket_activity a
              WHERE a.deleted_at IS NULL
                AND NOT EXISTS (
                    SELECT 1 FROM lottery_ticket_wager_scope w WHERE w.activity_id = a.id
                )
              ORDER BY a.id'
        );

        if (empty($activities)) {
            echo "  没有需要回填的摸奖券活动（全部已有打码范围），跳过。\n";
            return;
        }

        echo '  待回填活动数：' . count($activities) . "\n";

        // ── 2. 全局维度（机台类别 / 游戏平台）只查一次，所有活动共用 ──────────────
        $machineCatIds = $this->fetchMachineCategoryIds();
        $platformIds   = $this->fetchGamePlatformIds();

        if (empty($machineCatIds) && empty($platformIds)) {
            echo "  ⚠️ 未找到任何启用中的机台类别/游戏平台，回填后活动仍不满足「≥1 打码来源」闸门。\n";
        }

        // ── 3. 逐活动回填 ────────────────────────────────────────────────
        $now            = date('Y-m-d H:i:s');
        $totalInserted  = 0;
        $noStoreActs    = [];

        foreach ($activities as $activity) {
            $activityId  = (int) $activity['id'];
            $deptId      = (int) $activity['department_id'];
            $storeIds    = $this->fetchStoreIds($deptId);

            if (empty($storeIds)) {
                // 该渠道下没有启用中的店家 → 补不出 department 行
                // 口径上「无 department scope = 全部门店可见」，但业务闸门要求 ≥1 门店，活动仍会被拦
                $noStoreActs[] = $activityId . '(' . $activity['name'] . ')';
            }

            $rows = [];
            foreach ($storeIds as $storeId) {
                $rows[] = [$activityId, self::SCOPE_DEPARTMENT, (int) $storeId, $now, $now];
            }
            foreach ($machineCatIds as $catId) {
                $rows[] = [$activityId, self::SCOPE_MACHINE_CATEGORY, (int) $catId, $now, $now];
            }
            foreach ($platformIds as $platformId) {
                $rows[] = [$activityId, self::SCOPE_GAME_PLATFORM, (int) $platformId, $now, $now];
            }

            if (empty($rows)) {
                echo "  ⚠️ 活动 #{$activityId} 无任何可补的范围行，跳过。\n";
                continue;
            }

            // ── 唯一键 (activity_id, scope_type, ref_id) 兜底：INSERT IGNORE 保证幂等
            //   只拼整数与自生成时间戳，scope_type 是本类常量，全部不来自外部输入
            $values = [];
            foreach ($rows as $r) {
                $values[] = sprintf(
                    "(%d, '%s', %d, '%s', '%s')",
                    $r[0],
                    $r[1],
                    $r[2],
                    $r[3],
                    $r[4]
                );
            }

            $sql = 'INSERT IGNORE INTO lottery_ticket_wager_scope
                        (activity_id, scope_type, ref_id, created_at, updated_at)
                    VALUES ' . implode(', ', $values);

            $this->execute($sql);
            $totalInserted += count($rows);

            echo sprintf(
                "  活动 #%d「%s」：门店 %d + 机台类别 %d + 游戏平台 %d = %d 行\n",
                $activityId,
                $activity['name'],
                count($storeIds),
                count($machineCatIds),
                count($platformIds),
                count($rows)
            );
        }

        echo "\n  回填完成，共写入 {$totalInserted} 行 scope。\n";

        if (!empty($noStoreActs)) {
            echo "  ⚠️ 以下活动所属渠道没有启用中的店家，补不出「参与门店」行，\n";
            echo "     会被「转进行中需已配置打码范围」闸门继续拦住，请人工补配门店：\n";
            echo '     - ' . implode("\n     - ", $noStoreActs) . "\n";
        }

        echo "  提示：scope 有 Redis 快取（TTL 300s），最多 5 分钟内各服务陆续生效；\n";
        echo "        需立即生效可手动删除 gk_work:lottery_ticket:scope:* 键。\n";
    }

    public function down(): void
    {
        throw new RuntimeException(
            "本迁移不做自动回滚。\n" .
            "lottery_ticket_wager_scope 里无法区分「本迁移补的」与「运营手工配的」（形态完全一致），\n" .
            "自动删除会误删运营配置。\n" .
            "如需撤销，请人工确认后执行（示例，按需加条件）：\n" .
            "  -- 先看清要删什么：\n" .
            "  SELECT w.* FROM lottery_ticket_wager_scope w\n" .
            "   WHERE NOT EXISTS (SELECT 1 FROM lottery_ticket_activity a\n" .
            "                      WHERE a.id = w.activity_id AND a.updated_at > w.created_at);\n" .
            "  -- 确认无误后再 DELETE。"
        );
    }

    /**
     * 后台「打码来源 → 机台类别」选项的取值口径：
     *   status=1 且未软删，且所属 game_type 是斯洛(1)/钢珠(2)。
     *   注意 machine_category.game_id → game_type.id，且模型关系带 withTrashed()，
     *   所以这里不对 game_type 做软删过滤，与 whereHas('gameType') 行为一致。
     */
    private function fetchMachineCategoryIds(): array
    {
        $rows = $this->fetchAll(sprintf(
            'SELECT mc.id
               FROM machine_category mc
               JOIN game_type gt ON gt.id = mc.game_id
              WHERE mc.status = 1
                AND mc.deleted_at IS NULL
                AND gt.type IN (%d, %d)
              ORDER BY mc.id',
            self::GAME_TYPE_SLOT,
            self::GAME_TYPE_STEEL_BALL
        ));

        return array_map(static fn ($r) => (int) $r['id'], $rows);
    }

    /** 后台「打码来源 → 游戏平台」选项的取值口径：status=1 且未软删（全局，不分渠道） */
    private function fetchGamePlatformIds(): array
    {
        $rows = $this->fetchAll(
            'SELECT id FROM game_platform
              WHERE status = 1 AND deleted_at IS NULL
              ORDER BY id'
        );

        return array_map(static fn ($r) => (int) $r['id'], $rows);
    }

    /**
     * 后台「参与门店」选项的取值口径：
     *   admin_users：type=4(店家) + 属于活动所在渠道(department_id) + status=1 + 未软删。
     *   门店不是全表，是**按渠道圈定**的 —— 这点和机台类别/游戏平台不同。
     */
    private function fetchStoreIds(int $departmentId): array
    {
        if ($departmentId <= 0) {
            return [];
        }

        $rows = $this->fetchAll(sprintf(
            'SELECT id FROM admin_users
              WHERE type = %d
                AND department_id = %d
                AND status = 1
                AND deleted_at IS NULL
              ORDER BY id',
            self::USER_TYPE_STORE,
            $departmentId
        ));

        return array_map(static fn ($r) => (int) $r['id'], $rows);
    }
}
