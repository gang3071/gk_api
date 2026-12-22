<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddRedPacketRewardAmountToShiftTables extends AbstractMigration
{
    public function up(): void
    {
        $deviceDetail = $this->table('store_shift_device_detail');
        if ($deviceDetail->exists() && !$deviceDetail->hasColumn('red_packet_reward_amount')) {
            $deviceDetail
                ->addColumn('red_packet_reward_amount', 'decimal', [
                    'precision' => 10,
                    'scale'     => 2,
                    'default'   => '0.00',
                    'null'      => false,
                    'comment'   => '紅包牆獎勵金額',
                    'after'     => 'lottery_ticket_reward_amount',
                ])
                ->save();
        }

        $handoverRecord = $this->table('store_agent_shift_handover_record');
        if ($handoverRecord->exists() && !$handoverRecord->hasColumn('red_packet_reward_amount')) {
            $handoverRecord
                ->addColumn('red_packet_reward_amount', 'decimal', [
                    'precision' => 10,
                    'scale'     => 2,
                    'default'   => '0.00',
                    'null'      => false,
                    'comment'   => '紅包牆獎勵金額',
                    'after'     => 'lottery_ticket_reward_amount',
                ])
                ->save();
        }
    }

    public function down(): void
    {
        $deviceDetail = $this->table('store_shift_device_detail');
        if ($deviceDetail->exists() && $deviceDetail->hasColumn('red_packet_reward_amount')) {
            $deviceDetail->removeColumn('red_packet_reward_amount')->save();
        }

        $handoverRecord = $this->table('store_agent_shift_handover_record');
        if ($handoverRecord->exists() && $handoverRecord->hasColumn('red_packet_reward_amount')) {
            $handoverRecord->removeColumn('red_packet_reward_amount')->save();
        }
    }
}
