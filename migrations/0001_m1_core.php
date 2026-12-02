<?php
declare(strict_types=1);

use App\Database\SqlFileMigration;

return new SqlFileMigration(
    dirname(__DIR__) . DIRECTORY_SEPARATOR . 'DOCUMENTACION' . DIRECTORY_SEPARATOR
        . 'Sistema16_Modulos_1_a_3_Implementacion' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR
        . '001_m1_core.sql',
    'da21d4010944fc35e26fb6bd7946299c6f7341a2f6e4d94bfa85b3cbdfad7a63',
);
