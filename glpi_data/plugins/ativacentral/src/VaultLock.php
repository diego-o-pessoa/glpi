<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Config;
use Session;

/**
 * Senha do cofre: uma senha fixa (a mesma para todo o T.I.) pedida antes de
 * abrir o Cofre de acessos. Fica so o hash (password_hash) na configuracao do
 * plugin; quem administra o cofre (Vault::canManage) define e troca.
 * Depois de digitar, o cofre fica aberto na sessao enquanto houver uso
 * (fecha sozinho depois de IDLE segundos parado ou pelo botao Bloquear).
 * 5 erros seguidos travam a pessoa por 15 minutos. Tudo vai para o historico.
 */
final class VaultLock
{
    private const KEY = 'vault_password_hash';
    private const IDLE = 900;
    private const MAX_FAIL = 5;
    private const BLOCK = 900;

    public static function hasPassword(): bool
    {
        return self::hash() !== '';
    }

    private static function hash(): string
    {
        return (string) (Config::getConfigurationValues('plugin:ativacentral', [self::KEY])[self::KEY] ?? '');
    }

    /** Cofre aberto nesta sessao (e renova o prazo de inatividade). */
    public static function isUnlocked(): bool
    {
        $at = (int) ($_SESSION['ac_vault_unlock'] ?? 0);
        if ($at <= 0 || time() - $at > self::IDLE || !self::hasPassword()) {
            unset($_SESSION['ac_vault_unlock']);
            return false;
        }
        $_SESSION['ac_vault_unlock'] = time();
        return true;
    }

    public static function lock(): void
    {
        unset($_SESSION['ac_vault_unlock']);
    }

    /** Minutos que faltam do bloqueio por erros (0 = liberado). */
    public static function blockedMinutes(): int
    {
        $f = self::failures();
        return $f['until'] > time() ? (int) ceil(($f['until'] - time()) / 60) : 0;
    }

    /** @throws \InvalidArgumentException */
    public static function unlock(string $password): void
    {
        if (!self::hasPassword()) {
            throw new \InvalidArgumentException('A senha do cofre ainda não foi definida.');
        }
        if (($m = self::blockedMinutes()) > 0) {
            throw new \InvalidArgumentException('Muitas tentativas erradas. Tente de novo em ' . $m . ' min.');
        }
        if (!password_verify($password, self::hash())) {
            $f = self::failures();
            $f['count']++;
            if ($f['count'] >= self::MAX_FAIL) {
                $f = ['count' => 0, 'until' => time() + self::BLOCK];
            }
            self::setFailures($f);
            Vault::log(0, 'lock_fail', 'Senha do cofre');
            throw new \InvalidArgumentException($f['until'] > time()
                ? 'Senha errada. Muitas tentativas: tente de novo em ' . (int) (self::BLOCK / 60) . ' min.'
                : 'Senha errada.');
        }
        self::setFailures(['count' => 0, 'until' => 0]);
        $_SESSION['ac_vault_unlock'] = time();
        Vault::log(0, 'unlock', 'Senha do cofre');
    }

    /**
     * Define ou troca a senha fixa (so quem administra o cofre).
     *
     * @throws \InvalidArgumentException
     */
    public static function setPassword(string $password, string $confirm): void
    {
        if (!Vault::canManage()) {
            throw new \InvalidArgumentException('Só quem administra o cofre pode definir a senha.');
        }
        if (mb_strlen($password) < 8) {
            throw new \InvalidArgumentException('A senha do cofre precisa ter pelo menos 8 caracteres.');
        }
        if ($password !== $confirm) {
            throw new \InvalidArgumentException('As duas senhas não são iguais.');
        }
        $first = !self::hasPassword();
        Config::setConfigurationValues('plugin:ativacentral', [self::KEY => password_hash($password, PASSWORD_DEFAULT)]);
        $_SESSION['ac_vault_unlock'] = time();
        Vault::log(0, $first ? 'lock_set' : 'lock_change', 'Senha do cofre');
    }

    /** @return array{count: int, until: int} */
    private static function failures(): array
    {
        global $GLPI_CACHE;
        $v = $GLPI_CACHE?->get('ac_vault_fail_' . (int) Session::getLoginUserID());
        return is_array($v) ? ['count' => (int) ($v['count'] ?? 0), 'until' => (int) ($v['until'] ?? 0)] : ['count' => 0, 'until' => 0];
    }

    private static function setFailures(array $f): void
    {
        global $GLPI_CACHE;
        $GLPI_CACHE?->set('ac_vault_fail_' . (int) Session::getLoginUserID(), $f, self::BLOCK + 60);
    }
}
