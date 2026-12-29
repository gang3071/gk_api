<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddSpinRewardAmountToShiftTables extends AbstractMigration
{
    public function up(): void
    {
        $deviceDetail = $this->table('store_shift_device_detail');
        if ($deviceDetail->exists() && !$deviceDetail->hasColumn('spin_reward_amount')) {
            $deviceDetail
                ->addColumn('spin_reward_amount', 'decimal', [
                    'precision' => 10,
                    'scale'     => 2,
                    'default'   => '0.00',
                    'null'      => false,
                    'comment'   => '轉數活動獎勵金額',
                    'after'     => 'red_packet_reward_amount',
                ])
                ->save();
        }

        $handoverRecord = $this->table('store_agent_shift_handover_record');
        if ($handoverRecord->exists() && !$handoverRecord->hasColumn('spin_reward_amount')) {
            $handoverRecord
                ->addColumn('spin_reward_amount', 'decimal', [
                    'precision' => 10,
                    'scale'     => 2,
                    'default'   => '0.00',
                    'null'      => false,
                    'comment'   => '轉數活動獎勵金額',
                    'after'     => 'red_packet_reward_amount',
                ])
                ->save();
        }
    }

    public function down(): void
    {
        $deviceDetail = $this->table('store_shift_device_detail');
        if ($deviceDetail->exists() && $deviceDetail->hasColumn('spin_reward_amount')) {
            $deviceDetail->removeColumn('spin_reward_amount')->save();
        }

        $handoverRecord = $this->table('store_agent_shift_handover_record');
        if ($handoverRecord->exists() && $handoverRecord->hasColumn('spin_reward_amount')) {
            $handoverRecord->removeColumn('spin_reward_amount')->save();
        }
    }
}
