<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativaguardian;

use Config;

class ConfigService
{
    public const CONTEXT = 'plugin:ativaguardian';

    public static function defaults(): array
    {
        return [
            'api_enabled'            => '1',
            'api_token'              => self::generateToken(),
            // Machines silent for longer than this are shown as offline.
            'offline_after_seconds'  => '7200',
        ];
    }

    public static function installDefaults(): void
    {
        $current = Config::getConfigurationValues(self::CONTEXT);
        $defaults = self::defaults();
        $missing = array_diff_key($defaults, $current);

        if ($missing !== []) {
            Config::setConfigurationValues(self::CONTEXT, $missing);
        }
    }

    public static function generateToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function passwordVerifier(string $password): string
    {
        if (strlen($password) < 12 || strlen($password) > 256) {
            throw new \InvalidArgumentException('Use uma senha de 12 a 256 bytes.');
        }
        $salt = random_bytes(16);
        return 'pbkdf2_sha256$600000$' . bin2hex($salt) . '$'
            . hash_pbkdf2('sha256', $password, $salt, 600000, 64);
    }

    public static function get(string $key, $default = null)
    {
        $config = Config::getConfigurationValues(self::CONTEXT);
        return $config[$key] ?? $default;
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $value = self::get($key, $default);
        return in_array($value, [1, '1', true, 'true', 'on', 'yes'], true);
    }

    public static function getInt(string $key, int $default = 0): int
    {
        $value = filter_var(self::get($key, $default), FILTER_VALIDATE_INT);
        return $value === false ? $default : (int) $value;
    }

    /** Intervalo das notificacoes do Windows (s): 0 = desligado, senao 10 a 600. Padrao 12. */
    public static function notifyInterval(): int
    {
        $v = self::getInt('notify_interval', 12);
        return $v === 0 ? 0 : max(10, min(600, $v));
    }

    public static function set(array $values): void
    {
        Config::setConfigurationValues(self::CONTEXT, $values);
    }
}
