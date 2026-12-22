<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 修复 lottery_ticket.ticket_no 唯一索引口径（摸奖券方案 §4-C0）
 *
 * 背景缺陷：
 * - 索引 idx_ticket_no_unique(ticket_no) 是【全局】唯一，但券号是【按活动】
 *   Redis::incr("lottery_activity:{id}:ticket_sequence") 生成的 6 位纯数字
 *   （LotteryTicketIssueService.php / RedPacketController.php 共用同一计数器）。
 * - checkActivityTimeConflict 只挡同部门，跨部门并发活动双方都发 000001 → 必撞唯一键。
 * - 更糟：重复键自愈取 max(ticket_no) WHERE activity_id = 本活动，与全局唯一索引口径不符，
 *   自愈后仍会反复撞号。
 *
 * 修法（方案定稿）：唯一索引改为 (activity_id, ticket_no) 复合唯一。
 * - 券号在单个活动内唯一（发号计数器本就是按活动的），跨活动允许重复。
 * - 改后，重复键自愈的 per-activity max(ticket_no) 口径与索引口径一致，不再反复撞。
 * - 全部按 ticket_no 的查询（录入/开奖/列表）本就带 activity_id 条件，语义不受影响。
 *
 * ⚠️ Phinx 坑：只写 up()/down()，不写 change()（否则 up/down 被忽略）。
 * ⚠️ Phinx 坑：同版本号前缀的第二个迁移会被静默跳过——本版本号 20261223000001 已确认唯一。
 */
final class FixLotteryTicketNoUnique extends AbstractMigration
{
    private const TABLE             = 'lottery_ticket';
    private const OLD_INDEX_NAME    = 'idx_ticket_no_unique';
    private const NEW_INDEX_NAME    = 'idx_activity_ticket_no_unique';

    public function up(): void
    {
        $table = $this->table(self::TABLE);

        // 1) 先查重号：新索引口径下 (activity_id, ticket_no) 不允许重复。
        //    正常情况下存量数据不可能重号（旧全局唯一索引更严），这里防御性检查，
        //    用清晰报错代替建索引时晦涩的 Duplicate entry。
        $duplicates = $this->fetchAll(
            'SELECT activity_id, ticket_no, COUNT(*) AS cnt'
            . ' FROM `' . self::TABLE . '`'
            . ' GROUP BY activity_id, ticket_no'
            . ' HAVING COUNT(*) > 1'
            . ' LIMIT 20'
        );
        if (!empty($duplicates)) {
            throw new \RuntimeException(
                'lottery_ticket 存在 (activity_id, ticket_no) 重号，需先人工处理再改索引：'
                . json_encode($duplicates, JSON_UNESCAPED_UNICODE)
            );
        }

        // 2) 全局唯一 → (activity_id, ticket_no) 复合唯一
        if ($table->hasIndex(['ticket_no'])) {
            $table->removeIndex(['ticket_no']);
        }
        if (!$table->hasIndex(['activity_id', 'ticket_no'])) {
            $table->addIndex(['activity_id', 'ticket_no'], [
                'unique' => true,
                'name'   => self::NEW_INDEX_NAME,
            ]);
        }
        $table->update();
    }

    public function down(): void
    {
        $table = $this->table(self::TABLE);

        // 回滚：恢复 ticket_no 全局唯一
        // 注意：若运行期已产生跨活动重复券号，回滚会因唯一冲突失败——属预期，需人工处理
        if ($table->hasIndex(['activity_id', 'ticket_no'])) {
            $table->removeIndex(['activity_id', 'ticket_no']);
        }
        if (!$table->hasIndex(['ticket_no'])) {
            $table->addIndex(['ticket_no'], [
                'unique' => true,
                'name'   => self::OLD_INDEX_NAME,
            ]);
        }
        $table->update();
    }
}
