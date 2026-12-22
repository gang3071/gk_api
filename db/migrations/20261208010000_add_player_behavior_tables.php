<?php

use Phinx\Migration\AbstractMigration;

/**
 * 玩家行為分析：建立日彙總 / 明細 / 結果 / 任務日誌表
 */
final class AddPlayerBehaviorTables extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("
            CREATE TABLE IF NOT EXISTS `player_behavior_daily` (
              `id`               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              `player_id`        INT UNSIGNED    NOT NULL,
              `store_admin_id`   INT UNSIGNED    NOT NULL,
              `department_id`    INT UNSIGNED    NOT NULL,
              `stat_date`        DATE            NOT NULL,
              `login_cnt`        SMALLINT        NOT NULL DEFAULT 0,
              `last_login_at`    DATETIME        NULL,
              `machine_cnt`      INT             NOT NULL DEFAULT 0,
              `machine_open_amt` DECIMAL(12,2)   NOT NULL DEFAULT 0,
              `last_machine_at`  DATETIME        NULL,
              `game_cnt`         INT             NOT NULL DEFAULT 0,
              `game_bet_amt`     DECIMAL(12,2)   NOT NULL DEFAULT 0,
              `game_win_amt`     DECIMAL(12,2)   NOT NULL DEFAULT 0,
              `last_game_at`     DATETIME        NULL,
              `created_at`       DATETIME        DEFAULT CURRENT_TIMESTAMP,
              `updated_at`       DATETIME        DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY `uk_player_date` (`player_id`, `stat_date`),
              KEY `idx_store_date` (`store_admin_id`, `stat_date`),
              KEY `idx_dept_date` (`department_id`, `stat_date`),
              KEY `idx_stat_date` (`stat_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='玩家行為日統計（保留90天）'
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS `player_machine_daily` (
              `id`           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              `player_id`    INT UNSIGNED    NOT NULL,
              `stat_date`    DATE            NOT NULL,
              `machine_id`   INT UNSIGNED    NOT NULL,
              `machine_type` TINYINT         NOT NULL,
              `use_cnt`      INT             NOT NULL DEFAULT 0,
              `open_amt`     DECIMAL(12,2)   NOT NULL DEFAULT 0,
              `created_at`   DATETIME        DEFAULT CURRENT_TIMESTAMP,
              `updated_at`   DATETIME        DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY `uk_player_date_machine` (`player_id`, `stat_date`, `machine_id`),
              KEY `idx_player_date` (`player_id`, `stat_date`),
              KEY `idx_stat_date` (`stat_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='玩家實體機台日明細（保留90天）'
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS `player_platform_daily` (
              `id`          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              `player_id`   INT UNSIGNED    NOT NULL,
              `stat_date`   DATE            NOT NULL,
              `platform_id` INT UNSIGNED    NOT NULL,
              `game_cnt`    INT             NOT NULL DEFAULT 0,
              `bet_amt`     DECIMAL(12,2)   NOT NULL DEFAULT 0,
              `win_amt`     DECIMAL(12,2)   NOT NULL DEFAULT 0,
              `created_at`  DATETIME        DEFAULT CURRENT_TIMESTAMP,
              `updated_at`  DATETIME        DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY `uk_player_date_platform` (`player_id`, `stat_date`, `platform_id`),
              KEY `idx_player_date` (`player_id`, `stat_date`),
              KEY `idx_stat_date` (`stat_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='玩家電子遊戲廠商日明細（保留90天）'
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS `player_behavior_summary` (
              `player_id`                    INT UNSIGNED    NOT NULL,
              `store_admin_id`               INT UNSIGNED    NOT NULL,
              `department_id`                INT UNSIGNED    NOT NULL,
              `player_source`                TINYINT         NOT NULL DEFAULT 0,
              `last_active_at`               DATETIME        NULL,
              `last_login_at`                DATETIME        NULL,
              `last_machine_at`              DATETIME        NULL,
              `last_game_at`                 DATETIME        NULL,
              `inactive_days`                SMALLINT        NOT NULL DEFAULT 0,
              `login_days_7d`                SMALLINT        NOT NULL DEFAULT 0,
              `machine_cnt_7d`               INT             NOT NULL DEFAULT 0,
              `game_cnt_7d`                  INT             NOT NULL DEFAULT 0,
              `login_days_30d`               SMALLINT        NOT NULL DEFAULT 0,
              `machine_cnt_30d`              INT             NOT NULL DEFAULT 0,
              `machine_open_30d`             DECIMAL(12,2)   NOT NULL DEFAULT 0,
              `game_cnt_30d`                 INT             NOT NULL DEFAULT 0,
              `game_bet_30d`                 DECIMAL(12,2)   NOT NULL DEFAULT 0,
              `game_win_30d`                 DECIMAL(12,2)   NOT NULL DEFAULT 0,
              `login_days_90d`               SMALLINT        NOT NULL DEFAULT 0,
              `top_slot_cnt_machine_id`      INT UNSIGNED    NULL,
              `top_slot_cnt_machine_name`    VARCHAR(100)    NULL,
              `top_slot_cnt`                 INT             NOT NULL DEFAULT 0,
              `top_slot_amt_machine_id`      INT UNSIGNED    NULL,
              `top_slot_amt_machine_name`    VARCHAR(100)    NULL,
              `top_slot_amt`                 DECIMAL(12,2)   NOT NULL DEFAULT 0,
              `top_steel_cnt_machine_id`     INT UNSIGNED    NULL,
              `top_steel_cnt_machine_name`   VARCHAR(100)    NULL,
              `top_steel_cnt`                INT             NOT NULL DEFAULT 0,
              `top_steel_amt_machine_id`     INT UNSIGNED    NULL,
              `top_steel_amt_machine_name`   VARCHAR(100)    NULL,
              `top_steel_amt`                DECIMAL(12,2)   NOT NULL DEFAULT 0,
              `top_cnt_platform_id`          INT UNSIGNED    NULL,
              `top_cnt_platform_name`        VARCHAR(100)    NULL,
              `top_cnt_game_cnt`             INT             NOT NULL DEFAULT 0,
              `top_bet_platform_id`          INT UNSIGNED    NULL,
              `top_bet_platform_name`        VARCHAR(100)    NULL,
              `top_bet_amt`                  DECIMAL(12,2)   NOT NULL DEFAULT 0,
              `behavior_tag`                 TINYINT         NOT NULL DEFAULT 0,
              `player_created_at`            DATETIME        NULL,
              `is_test`                      TINYINT         NOT NULL DEFAULT 0,
              `stat_date`                    DATE            NULL,
              `created_at`                   DATETIME        DEFAULT CURRENT_TIMESTAMP,
              `updated_at`                   DATETIME        DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`player_id`),
              KEY `idx_store_tag` (`store_admin_id`, `behavior_tag`),
              KEY `idx_store_active` (`store_admin_id`, `last_active_at`),
              KEY `idx_store_inactive` (`store_admin_id`, `inactive_days`),
              KEY `idx_dept_tag` (`department_id`, `behavior_tag`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='玩家行為彙總（每日更新）'
        ");

        $this->execute("
            CREATE TABLE IF NOT EXISTS `behavior_job_log` (
              `id`            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              `stat_date`     DATE         NOT NULL,
              `step`          TINYINT      NOT NULL,
              `status`        TINYINT      NOT NULL DEFAULT 0,
              `affected_rows` INT          NOT NULL DEFAULT 0,
              `cost_seconds`  INT          NOT NULL DEFAULT 0,
              `error_msg`     TEXT         NULL,
              `created_at`    DATETIME     DEFAULT CURRENT_TIMESTAMP,
              `updated_at`    DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY `uk_date_step` (`stat_date`, `step`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='行為分析定時任務執行日誌'
        ");
    }

    public function down(): void
    {
        foreach ([
            'behavior_job_log',
            'player_behavior_summary',
            'player_platform_daily',
            'player_machine_daily',
            'player_behavior_daily',
        ] as $table) {
            $this->execute("DROP TABLE IF EXISTS `{$table}`");
        }
    }
}
