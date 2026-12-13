<?php
namespace Kanboard\Plugin\Tally\Schema;

use PDO;

const VERSION = 1;

function version_1(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS tally_costs (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INTEGER NOT NULL,
        request_key CHAR(32) NOT NULL,
        revision INTEGER NOT NULL DEFAULT 1,
        name VARCHAR(80) NOT NULL,
        amount_minor BIGINT NOT NULL CHECK (amount_minor >= 0),
        currency CHAR(3) NOT NULL,
        cycle VARCHAR(12) NOT NULL,
        renewal CHAR(10) NOT NULL,
        anchor_day INTEGER NOT NULL,
        previous_renewal CHAR(10),
        last_intent VARCHAR(12),
        notice INTEGER NOT NULL,
        cancelled INTEGER NOT NULL DEFAULT 0,
        UNIQUE (user_id, request_key),
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS tally_reviews (
        cost_id INTEGER NOT NULL,
        renewal CHAR(10) NOT NULL,
        reference VARCHAR(50) NOT NULL,
        task_id INTEGER,
        PRIMARY KEY (cost_id, renewal),
        FOREIGN KEY (cost_id) REFERENCES tally_costs (id) ON DELETE CASCADE,
        FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE SET NULL
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}
