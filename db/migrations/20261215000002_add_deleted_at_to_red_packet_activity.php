<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 為 red_packet_activity 表新增 deleted_at 欄位以支援軟刪除
 */
final class AddDeletedAtToRedPacketActivity extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('red_packet_activity');
        if (!$table->hasColumn('deleted_at')) {
            $table
                ->addColumn('deleted_at', 'timestamp', [
                    'null'    => true,
                    'default' => null,
                    'comment' => '軟刪除時間',
                    'after'   => 'updated_at',
                ])
                ->save();
        }
    }

    public function down(): void
    {
        $table = $this->table('red_packet_activity');
        if ($table->hasColumn('deleted_at')) {
            $table->removeColumn('deleted_at')->save();
        }
    }
}
