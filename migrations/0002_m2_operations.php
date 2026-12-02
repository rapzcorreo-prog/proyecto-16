<?php
declare(strict_types=1);

use App\Database\SqlFileMigration;

return new SqlFileMigration(
    dirname(__DIR__) . DIRECTORY_SEPARATOR . 'DOCUMENTACION' . DIRECTORY_SEPARATOR
        . 'Sistema16_Modulos_1_a_3_Implementacion' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR
        . '002_m2_operaciones.sql',
    '19299dc0caa68a32e43b508b48a45abfad25f956ef432312656425d7275de92b',
);
