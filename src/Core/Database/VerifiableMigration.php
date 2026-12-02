<?php
declare(strict_types=1);

namespace App\Core\Database;

interface VerifiableMigration extends Migration
{
    public function verify(): void;
}
