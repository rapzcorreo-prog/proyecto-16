<?php
declare(strict_types=1);

namespace App\Modules;

/** @deprecated Use App\Core\Support\ValidationException. */
class_alias(\App\Core\Support\ValidationException::class, __NAMESPACE__ . '\\ValidationException');
