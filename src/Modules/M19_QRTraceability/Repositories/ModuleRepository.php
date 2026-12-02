<?php
declare(strict_types=1);
namespace App\Modules\M19_QRTraceability\Repositories;
use App\Core\Support\EntityRepository;
use App\Core\Support\EntityCatalog;
use PDO;
final readonly class ModuleRepository extends EntityRepository { public function __construct(PDO $db,EntityCatalog $catalog){parent::__construct($db,$catalog);} }
