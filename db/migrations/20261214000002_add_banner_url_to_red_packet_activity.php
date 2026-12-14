<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddBannerUrlToRedPacketActivity extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('red_packet_activity');
        if ($table->exists() && !$table->hasColumn('banner_url')) {
            $table->addColumn('banner_url', 'string', [
                'limit'   => 500,
                'null'    => true,
                'default' => null,
                'comment' => '活動宣傳圖 URL',
                'after'   => 'description',
            ])->save();
        }
    }

    public function down(): void
    {
        $table = $this->table('red_packet_activity');
        if ($table->exists() && $table->hasColumn('banner_url')) {
            $table->removeColumn('banner_url')->save();
        }
    }
}
