<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Creates / upgrades the Oracul tables. Idempotent: safe to run on every deploy.
 *
 * - oracul_user: Telegram users (allowlist + personal settings);
 * - oracul_room: one council discussion (seats, settings, live engine state, Telegram topic);
 * - oracul_message: every message of a room as a full CouncilMessage JSON + delivery state;
 * - oracul_job: the job queue that drives the server engine (no daemons: web kicks + cron);
 * - oracul_login_token: one-time login links sent by the bot for a desktop browser;
 * - oracul_tg_update: processed Telegram update ids (webhook retries are ignored).
 */
#[AsCommand(name: 'oracul:migrate', description: 'Create or upgrade Oracul MySQL tables')]
final class MigrateCommand extends Command
{
  private const TABLE_OPTIONS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

  public function __construct(
    private readonly Connection $db,
  ) {
    parent::__construct();
  }

  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $opts = self::TABLE_OPTIONS;

    $statements = [
      <<<SQL
CREATE TABLE IF NOT EXISTS oracul_user (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tg_id BIGINT NOT NULL,
  username VARCHAR(64) NULL,
  first_name VARCHAR(128) NULL,
  allowed TINYINT(1) NOT NULL DEFAULT 0,
  settings JSON NULL,
  created_at DATETIME(3) NOT NULL,
  updated_at DATETIME(3) NOT NULL,
  UNIQUE KEY uniq_tg (tg_id)
) {$opts}
SQL,
      <<<SQL
CREATE TABLE IF NOT EXISTS oracul_room (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  uid VARCHAR(64) NOT NULL,
  owner_tg_id BIGINT NOT NULL,
  question TEXT NOT NULL,
  seats JSON NOT NULL,
  settings JSON NOT NULL,
  state JSON NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'idle',
  current_round INT NOT NULL DEFAULT 1,
  run_id INT NOT NULL DEFAULT 0,
  tg_thread_id BIGINT NULL,
  version BIGINT NOT NULL DEFAULT 0,
  created_at DATETIME(3) NOT NULL,
  updated_at DATETIME(3) NOT NULL,
  UNIQUE KEY uniq_uid (uid),
  KEY idx_owner (owner_tg_id, updated_at),
  KEY idx_thread (owner_tg_id, tg_thread_id)
) {$opts}
SQL,
      <<<SQL
CREATE TABLE IF NOT EXISTS oracul_message (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  room_id BIGINT UNSIGNED NOT NULL,
  uid VARCHAR(160) NOT NULL,
  role VARCHAR(16) NOT NULL,
  visibility VARCHAR(10) NOT NULL DEFAULT 'public',
  payload JSON NOT NULL,
  voice_status VARCHAR(10) NOT NULL DEFAULT 'none',
  tg_status VARCHAR(10) NOT NULL DEFAULT 'none',
  tg_message_id BIGINT NULL,
  tg_voice_message_id BIGINT NULL,
  created_at DATETIME(3) NOT NULL,
  UNIQUE KEY uniq_room_uid (room_id, uid),
  KEY idx_room (room_id, id)
) {$opts}
SQL,
      <<<SQL
CREATE TABLE IF NOT EXISTS oracul_job (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  room_id BIGINT UNSIGNED NULL,
  run_id INT NOT NULL DEFAULT 0,
  type VARCHAR(32) NOT NULL,
  lane VARCHAR(64) NOT NULL DEFAULT '',
  payload JSON NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending',
  priority INT NOT NULL DEFAULT 0,
  attempts INT NOT NULL DEFAULT 0,
  max_attempts INT NOT NULL DEFAULT 3,
  run_after DATETIME(3) NOT NULL,
  locked_at DATETIME(3) NULL,
  last_error TEXT NULL,
  created_at DATETIME(3) NOT NULL,
  updated_at DATETIME(3) NOT NULL,
  KEY idx_claim (status, run_after),
  KEY idx_lane (lane, status, id),
  KEY idx_room (room_id, status)
) {$opts}
SQL,
      <<<SQL
CREATE TABLE IF NOT EXISTS oracul_login_token (
  token CHAR(48) NOT NULL PRIMARY KEY,
  tg_id BIGINT NOT NULL,
  expires_at DATETIME(3) NOT NULL,
  used_at DATETIME(3) NULL,
  created_at DATETIME(3) NOT NULL
) {$opts}
SQL,
      <<<SQL
CREATE TABLE IF NOT EXISTS oracul_tg_update (
  update_id BIGINT NOT NULL PRIMARY KEY,
  created_at DATETIME(3) NOT NULL
) {$opts}
SQL,
      <<<SQL
CREATE TABLE IF NOT EXISTS oracul_usage (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tg_id BIGINT NOT NULL,
  room_id BIGINT UNSIGNED NULL,
  message_id BIGINT UNSIGNED NULL,
  kind VARCHAR(12) NOT NULL,
  alias VARCHAR(64) NOT NULL DEFAULT '',
  model VARCHAR(96) NOT NULL DEFAULT '',
  priced_as VARCHAR(96) NOT NULL DEFAULT '',
  tokens_in INT NOT NULL DEFAULT 0,
  tokens_out INT NOT NULL DEFAULT 0,
  units DECIMAL(14,3) NOT NULL DEFAULT 0,
  cost_usd DECIMAL(16,8) NOT NULL DEFAULT 0,
  created_at DATETIME(3) NOT NULL,
  KEY idx_user (tg_id, created_at),
  KEY idx_room (room_id, message_id),
  KEY idx_message (message_id)
) {$opts}
SQL,
      <<<SQL
CREATE TABLE IF NOT EXISTS oracul_user_secret (
  tg_id BIGINT NOT NULL PRIMARY KEY,
  ciphertext MEDIUMTEXT NOT NULL,
  updated_at DATETIME(3) NOT NULL
) {$opts}
SQL,
    ];

    foreach ($statements as $sql) {
      $this->db->executeStatement($sql);
    }

    // Columns added after the first release (MySQL has no ADD COLUMN IF NOT EXISTS)
    $this->addColumn('oracul_user', 'balance_usd', 'DECIMAL(16,8) NOT NULL DEFAULT 0 AFTER settings', $output);

    $output->writeln('<info>Oracul tables are up to date.</info>');

    return Command::SUCCESS;
  }

  private function addColumn(string $table, string $column, string $definition, OutputInterface $output): void
  {
    $exists = (int) $this->db->fetchOne(
      'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
      [$table, $column]
    );
    if ($exists > 0) {
      return;
    }
    $this->db->executeStatement(sprintf('ALTER TABLE %s ADD COLUMN %s %s', $table, $column, $definition));
    $output->writeln(sprintf('  + %s.%s', $table, $column));
  }
}
