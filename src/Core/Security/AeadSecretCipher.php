<?php
declare(strict_types=1);

namespace App\Core\Security;

use RuntimeException;

/** Prepared authenticated encryption service. It is not wired to existing is_secret fields. */
final readonly class AeadSecretCipher
{
    public function __construct(private SecretKeyProvider $keys)
    {
    }

    public function encrypt(string $plaintext, string $context): string
    {
        $keyInfo = $this->keys->current();
        $key = $keyInfo['key'] ?? '';
        if (strlen($key) !== 32 || ($keyInfo['id'] ?? '') === '') {
            throw new RuntimeException('La clave externa no cumple el formato AES-256 requerido.');
        }
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $context, 16);
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('No se pudo cifrar el secreto.');
        }
        return base64_encode(json_encode([
            'v' => 1,
            'kid' => $keyInfo['id'],
            'nonce' => base64_encode($nonce),
            'tag' => base64_encode($tag),
            'ciphertext' => base64_encode($ciphertext),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function decrypt(string $encoded, string $context): string
    {
        $json = base64_decode($encoded, true);
        $payload = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($payload) || ($payload['v'] ?? null) !== 1 || !is_string($payload['kid'] ?? null)) {
            throw new RuntimeException('El valor cifrado no tiene un formato reconocido.');
        }
        $nonce = base64_decode((string) ($payload['nonce'] ?? ''), true);
        $tag = base64_decode((string) ($payload['tag'] ?? ''), true);
        $ciphertext = base64_decode((string) ($payload['ciphertext'] ?? ''), true);
        if (!is_string($nonce) || strlen($nonce) !== 12 || !is_string($tag) || strlen($tag) !== 16 || !is_string($ciphertext)) {
            throw new RuntimeException('El valor cifrado está incompleto.');
        }
        $key = $this->keys->byId($payload['kid']);
        if (strlen($key) !== 32) {
            throw new RuntimeException('La clave externa no está disponible o no es válida.');
        }
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $context);
        if ($plaintext === false) {
            throw new RuntimeException('El secreto no se autenticó; se rechazó su descifrado.');
        }
        return $plaintext;
    }
}
