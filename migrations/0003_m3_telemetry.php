<?php
declare(strict_types=1);

use App\Database\SqlFileMigration;

return new SqlFileMigration(
    dirname(__DIR__) . DIRECTORY_SEPARATOR . 'DOCUMENTACION' . DIRECTORY_SEPARATOR
        . 'Sistema16_Modulos_1_a_3_Implementacion' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR
        . '003_m3_telemetria.sql',
    '316b86a8941ede00bfcbf9a1aa83a3ef9be6766b38900454a23b48d5b6381dff',
);
