<?php

use Phinx\Migration\AbstractMigration;

/**
 * 交班设备明细表新增「当班余额」
 *
 * 手动交班 / 自动交班时快照记录每台设备（用户）在交班时的钱包余额，
 * 导出交班明细时在「活动外赠」列后展示。
 * 旧记录未记录快照，字段为 NULL（导出显示为空）。
 */
class AddHandoverBalanceToShiftDeviceDetail extends AbstractMigration
{
    public function change()
    {
        $this->table('store_shift_device_detail')
            ->addColumn('handover_balance', 'decimal', [
                'null' => true,
                'default' => null,
                'precision' => 15,
                'scale' => 2,
                'comment' => '当班余额（交班时记录的用户余额快照）',
            ])
            ->update();
    }
}
