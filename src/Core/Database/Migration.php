<?php
declare(strict_types=1);

namespace App\Core\Database;

use PDO;

interface Migration
{
    public function up(PDO $connection): void;
}
