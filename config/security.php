<?php
/**
 * Utilidades de Seguridad y Cifrado Reversible
 * Implementa cifrado autenticado moderno con Sodium (crypto_secretbox / XSalsa20-Poly1305)
 * con fallback retrocompatible a AES-256-CBC para datos pre-migración.
 */

require_once __DIR__ . '/env.php';

class Security {
    /**
     * Obtiene la clave binaria de 32 bytes para Sodium / AES desde APP_ENCRYPTION_KEY (.env)
     */
    private static function getKey(): string {
        $hex = trim((string) (env_get('APP_ENCRYPTION_KEY') ?? ''));
        if (strlen($hex) < 64 || !ctype_xdigit(substr($hex, 0, 64))) {
            throw new RuntimeException('APP_ENCRYPTION_KEY no configurada o inválida en .env.');
        }
        $bin = hex2bin(substr($hex, 0, 64));
        if ($bin === false) {
            throw new RuntimeException('No se pudo decodificar APP_ENCRYPTION_KEY.');
        }
        return $bin;
    }

    /**
     * Cifra una cadena de texto de forma segura usando Sodium (crypto_secretbox)
     * Formato devuelto: sod:<base64(nonce_24b + ciphertext)>
     * 
     * @param string|null $data El texto plano a cifrar
     * @return string La cadena cifrada lista para guardarse en la DB
     */
    public static function encrypt($data): string {
        if ($data === null || $data === '') {
            return '';
        }

        try {
            $key = self::getKey();
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $ciphertext = sodium_crypto_secretbox((string)$data, $nonce, $key);
            
            return 'sod:' . base64_encode($nonce . $ciphertext);
        } catch (Throwable $e) {
            error_log("Security::encrypt error: " . $e->getMessage());
            return '';
        }
    }

    /**
     * Descifra una cadena cifrada. Soporta:
     * 1. Formato Sodium prefijado 'sod:<base64>'
     * 2. Formato antiguo AES-256-CBC '<base64>' (fallback retrocompatible)
     * 
     * @param string|null $encryptedData El bloque cifrado recuperado de la DB
     * @return string El texto en texto plano
     */
    public static function decrypt($encryptedData): string {
        if (empty($encryptedData)) {
            return '';
        }

        $key = self::getKey();

        // 1. Caso formato Sodium con prefijo 'sod:'
        if (str_starts_with($encryptedData, 'sod:')) {
            try {
                $payload = base64_decode(substr($encryptedData, 4), true);
                if ($payload === false || strlen($payload) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                    return '';
                }

                $nonce = substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $ciphertext = substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

                $plain = sodium_crypto_secretbox_open($ciphertext, $nonce, $key);
                return $plain !== false ? $plain : '';
            } catch (Throwable $e) {
                error_log("Security::decrypt (sodium) error: " . $e->getMessage());
                return '';
            }
        }

        // 2. Intentar decodificar Base64 general
        $rawData = base64_decode($encryptedData, true);
        if ($rawData === false) {
            return '';
        }

        // 2a. Probar si es Sodium sin prefijo (nonce 24 bytes + al menos 16 bytes MAC)
        if (strlen($rawData) >= (SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + 16)) {
            try {
                $nonce = substr($rawData, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $ciphertext = substr($rawData, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $plainSodium = @sodium_crypto_secretbox_open($ciphertext, $nonce, $key);
                if ($plainSodium !== false) {
                    return $plainSodium;
                }
            } catch (Throwable) {
                // Continuar a fallback AES
            }
        }

        // 2b. Fallback a AES-256-CBC clásico
        try {
            $method = 'aes-256-cbc';
            $ivLength = openssl_cipher_iv_length($method);
            if (strlen($rawData) > $ivLength) {
                $iv = substr($rawData, 0, $ivLength);
                $encrypted = substr($rawData, $ivLength);
                $decrypted = openssl_decrypt($encrypted, $method, $key, OPENSSL_RAW_DATA, $iv);
                if ($decrypted !== false) {
                    return $decrypted;
                }
            }
        } catch (Throwable $e) {
            error_log("Security::decrypt (aes-fallback) error: " . $e->getMessage());
        }

        return '';
    }
}
