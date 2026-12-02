<?php
declare(strict_types=1);

use App\Modules\M05_UserAccess\Services\AuthorizationPolicy;
use App\Modules\M05_UserAccess\Services\PasswordHasher;
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException('M05 security check failed: ' . $message);
    }
};

$passwords = new PasswordHasher();
$password = 'local-demo-password-2026';
$hash = $passwords->hash($password);
$assert($hash !== $password, 'stores a password hash rather than plaintext');
$assert($passwords->verify($password, $hash), 'verifies the matching password');
$assert(!$passwords->verify('incorrect-password', $hash), 'rejects an incorrect password');
$assert(!$passwords->verify('', $hash), 'rejects an empty password');
$assert(!$passwords->needsRehash($hash), 'accepts a hash using the active default algorithm');

$emptyRejected = false;
try {
    $passwords->hash('');
} catch (InvalidArgumentException) {
    $emptyRejected = true;
}
$assert($emptyRejected, 'does not create a hash for an empty password');

$authorization = new AuthorizationPolicy();
$permissions = ['M01:companies:read', 'M03:alerts:acknowledge'];
$assert($authorization->allows($permissions, 'M01:companies:read'), 'allows an exact granted permission');
$assert(!$authorization->allows($permissions, 'M01:companies:delete'), 'denies an ungranted permission');
$assert(!$authorization->allows($permissions, ''), 'denies an empty permission request');
$assert(!$authorization->allows(['*'], 'M01:companies:read'), 'does not treat wildcard grants as implicit permission');

echo 'OK: ' . $checks . " comprobaciones independientes de esquema para M05.\n";
