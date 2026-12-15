<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativausuarios;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Consulta do colaborador no Protheus (SQL Server, so leitura): SRA010 (funcionarios)
 * com a funcao em SRJ010. Precisa da extensao pdo_sqlsrv no container do GLPI.
 */
final class Protheus
{
    public static function driverReady(): bool
    {
        return extension_loaded('pdo_sqlsrv');
    }

    private static function pdo(): PDO
    {
        if (!self::driverReady()) {
            throw new RuntimeException('Driver do SQL Server (pdo_sqlsrv) não instalado no servidor do GLPI.');
        }
        if (!UsersConfig::protheusConfigured()) {
            throw new RuntimeException('Banco do Protheus não configurado.');
        }
        $dsn = 'sqlsrv:Server=' . UsersConfig::sqlServer()
            . ';Database=' . UsersConfig::database() . ';LoginTimeout=8;TrustServerCertificate=1';
        try {
            return new PDO($dsn, UsersConfig::get('sql_user'), UsersConfig::get('sql_password'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException('Sem conexão com o banco do Protheus: ' . mb_substr($e->getMessage(), 0, 200));
        }
    }

    /**
     * Colaborador(es) com a matricula (a mesma matricula pode existir em mais de uma filial).
     *
     * @return list<array{registration: string, branch_code: string, name: string, admission: string, role: string}>
     */
    public static function find(string $registration, string $branchCode = ''): array
    {
        $registration = trim($registration);
        if ($registration === '' || !preg_match('/^[0-9A-Za-z]{1,10}$/', $registration)) {
            throw new RuntimeException('Matrícula inválida.');
        }
        $sql = "SELECT sra.RA_MAT, sra.RA_FILIAL, sra.RA_NOMECMP, sra.RA_NOME, sra.RA_ADMISSA, srj.RJ_DESC
                  FROM SRA010 sra
             LEFT JOIN SRJ010 srj ON srj.RJ_FILIAL = SUBSTRING(sra.RA_FILIAL, 1, 3)
                                 AND srj.RJ_FUNCAO = sra.RA_CODFUNC
                                 AND srj.D_E_L_E_T_ <> '*'
                 WHERE sra.RA_MAT = :mat AND sra.D_E_L_E_T_ <> '*'";
        $args = [':mat' => $registration];
        if (trim($branchCode) !== '') {
            $sql .= ' AND sra.RA_FILIAL = :fil';
            $args[':fil'] = trim($branchCode);
        }
        $sql .= ' ORDER BY sra.RA_ADMISSA DESC';
        try {
            $st = self::pdo()->prepare($sql);
            $st->execute($args);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException('Erro na consulta ao Protheus: ' . mb_substr($e->getMessage(), 0, 200));
        }
        $out = [];
        foreach ($rows as $r) {
            $name = trim((string) ($r['RA_NOMECMP'] ?? ''));
            if ($name === '') {
                $name = trim((string) ($r['RA_NOME'] ?? ''));
            }
            $adm = trim((string) ($r['RA_ADMISSA'] ?? ''));
            $out[] = [
                'registration' => trim((string) $r['RA_MAT']),
                'branch_code'  => trim((string) $r['RA_FILIAL']),
                'name'         => Names::title($name),
                'admission'    => preg_match('/^\d{8}$/', $adm) ? substr($adm, 0, 4) . '-' . substr($adm, 4, 2) . '-' . substr($adm, 6, 2) : '',
                'role'         => Names::title(trim((string) ($r['RJ_DESC'] ?? ''))),
            ];
        }
        return $out;
    }

    /**
     * Desligados (RA_SITFOLH = D) com a data de demissao, do mais recente para o
     * mais antigo; marca quem tem outro registro ativo (readmitido/transferido)
     * pelo CPF. Cache de 10 min.
     *
     * @return list<array{registration: string, branch_code: string, name: string, cpf: string, admission: string, dismissal: string, role: string, sector: string, active_elsewhere: bool}>
     */
    public static function dismissed(bool $fresh = false): array
    {
        global $GLPI_CACHE;
        $key = 'ativausuarios_dismissed_' . md5(UsersConfig::sqlServer() . '|' . UsersConfig::database());
        if (!$fresh && isset($GLPI_CACHE)) {
            try {
                $cached = $GLPI_CACHE->get($key);
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (Throwable) {
                // sem cache
            }
        }
        $base = "SELECT sra.RA_MAT, sra.RA_FILIAL, sra.RA_NOMECMP, sra.RA_NOME, sra.RA_CIC, sra.RA_ADMISSA, sra.RA_DEMISSA, srj.RJ_DESC%s,
                        CASE WHEN EXISTS (SELECT 1 FROM SRA010 x
                                           WHERE x.RA_CIC = sra.RA_CIC AND x.RA_CIC <> '' AND x.D_E_L_E_T_ <> '*'
                                             AND x.RA_SITFOLH <> 'D' AND x.R_E_C_N_O_ <> sra.R_E_C_N_O_) THEN 1 ELSE 0 END AS ACTIVE_ELSE
                   FROM SRA010 sra
              LEFT JOIN SRJ010 srj ON srj.RJ_FILIAL = SUBSTRING(sra.RA_FILIAL, 1, 3)
                                  AND srj.RJ_FUNCAO = sra.RA_CODFUNC
                                  AND srj.D_E_L_E_T_ <> '*'
                   %s
                  WHERE sra.RA_SITFOLH = 'D' AND sra.D_E_L_E_T_ <> '*'
               ORDER BY sra.RA_DEMISSA DESC, sra.RA_NOME";
        // Setor pelo centro de custo (CTT010); sem a tabela, consulta sem ele
        $withCc = sprintf($base, ', cc.CTT_DESC01', "OUTER APPLY (SELECT TOP 1 c.CTT_DESC01 FROM CTT010 c WHERE c.CTT_CUSTO = sra.RA_CC AND c.D_E_L_E_T_ <> '*' ORDER BY c.CTT_FILIAL) cc");
        $plain = sprintf($base, '', '');
        $pdo = self::pdo();
        try {
            $rows = $pdo->query($withCc)->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            try {
                $rows = $pdo->query($plain)->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                throw new RuntimeException('Erro na consulta ao Protheus: ' . mb_substr($e->getMessage(), 0, 200));
            }
        }
        $date = static function ($v): string {
            $v = trim((string) $v);
            return preg_match('/^\d{8}$/', $v) ? substr($v, 0, 4) . '-' . substr($v, 4, 2) . '-' . substr($v, 6, 2) : '';
        };
        $out = [];
        foreach ($rows as $r) {
            $name = trim((string) ($r['RA_NOMECMP'] ?? ''));
            if ($name === '') {
                $name = trim((string) ($r['RA_NOME'] ?? ''));
            }
            $out[] = [
                'registration'     => trim((string) $r['RA_MAT']),
                'branch_code'      => trim((string) $r['RA_FILIAL']),
                'name'             => Names::title($name),
                'cpf'              => trim((string) ($r['RA_CIC'] ?? '')),
                'admission'        => $date($r['RA_ADMISSA'] ?? ''),
                'dismissal'        => $date($r['RA_DEMISSA'] ?? ''),
                'role'             => Names::title(trim((string) ($r['RJ_DESC'] ?? ''))),
                'sector'           => Names::title(trim((string) ($r['CTT_DESC01'] ?? ''))),
                'active_elsewhere' => (int) ($r['ACTIVE_ELSE'] ?? 0) === 1,
            ];
        }
        if (isset($GLPI_CACHE)) {
            try {
                $GLPI_CACHE->set($key, $out, 600);
            } catch (Throwable) {
                // sem cache
            }
        }
        return $out;
    }

    /**
     * Admitidos (ativos, RA_SITFOLH <> D) nos ultimos $days dias (0 = todos os ativos), do mais recente
     * para o mais antigo, com cargo e setor. Cache de 10 min.
     *
     * @return list<array{registration: string, branch_code: string, name: string, cpf: string, admission: string, role: string, sector: string}>
     */
    public static function admitted(int $days = 365, bool $fresh = false): array
    {
        global $GLPI_CACHE;
        $days = max(0, min(3650, $days));
        $key = 'ativausuarios_admitted_' . $days . '_' . md5(UsersConfig::sqlServer() . '|' . UsersConfig::database());
        if (!$fresh) {
            try {
                $cached = $GLPI_CACHE?->get($key);
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (Throwable) {
                // sem cache
            }
        }
        $since = $days > 0 ? " AND sra.RA_ADMISSA >= '" . date('Ymd', strtotime('-' . $days . ' days')) . "'" : '';
        $base = "SELECT sra.RA_MAT, sra.RA_FILIAL, sra.RA_NOMECMP, sra.RA_NOME, sra.RA_CIC, sra.RA_ADMISSA, srj.RJ_DESC%s
                   FROM SRA010 sra
              LEFT JOIN SRJ010 srj ON srj.RJ_FILIAL = SUBSTRING(sra.RA_FILIAL, 1, 3)
                                  AND srj.RJ_FUNCAO = sra.RA_CODFUNC
                                  AND srj.D_E_L_E_T_ <> '*'
                   %s
                  WHERE sra.RA_SITFOLH <> 'D' AND sra.D_E_L_E_T_ <> '*'" . $since . "
               ORDER BY sra.RA_ADMISSA DESC, sra.RA_NOME";
        $withCc = sprintf($base, ', cc.CTT_DESC01', "OUTER APPLY (SELECT TOP 1 c.CTT_DESC01 FROM CTT010 c WHERE c.CTT_CUSTO = sra.RA_CC AND c.D_E_L_E_T_ <> '*' ORDER BY c.CTT_FILIAL) cc");
        $plain = sprintf($base, '', '');
        $pdo = self::pdo();
        try {
            $rows = $pdo->query($withCc)->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            try {
                $rows = $pdo->query($plain)->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                throw new RuntimeException('Erro na consulta ao Protheus: ' . mb_substr($e->getMessage(), 0, 200));
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $name = trim((string) ($r['RA_NOMECMP'] ?? ''));
            if ($name === '') {
                $name = trim((string) ($r['RA_NOME'] ?? ''));
            }
            $adm = trim((string) ($r['RA_ADMISSA'] ?? ''));
            $out[] = [
                'registration' => trim((string) $r['RA_MAT']),
                'branch_code'  => trim((string) $r['RA_FILIAL']),
                'name'         => Names::title($name),
                'cpf'          => trim((string) ($r['RA_CIC'] ?? '')),
                'admission'    => preg_match('/^\d{8}$/', $adm) ? substr($adm, 0, 4) . '-' . substr($adm, 4, 2) . '-' . substr($adm, 6, 2) : '',
                'role'         => Names::title(trim((string) ($r['RJ_DESC'] ?? ''))),
                'sector'       => Names::title(trim((string) ($r['CTT_DESC01'] ?? ''))),
            ];
        }
        try {
            $GLPI_CACHE?->set($key, $out, 600);
        } catch (Throwable) {
            // sem cache
        }
        return $out;
    }

    /**
     * Todos os registros da SRA010 (ativos e desligados) com CPF, para seguir a
     * mesma pessoa entre registros (promovido/transferido/readmitido ganha outra
     * matricula). Cache de 10 min.
     *
     * @return list<array{registration: string, branch_code: string, name: string, cpf: string, admission: string, dismissal: string, active: bool}>
     */
    public static function people(): array
    {
        global $GLPI_CACHE;
        $key = 'ativausuarios_people_' . md5(UsersConfig::sqlServer() . '|' . UsersConfig::database());
        try {
            $cached = $GLPI_CACHE?->get($key);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable) {
            // sem cache
        }
        try {
            $rows = self::pdo()->query("SELECT RA_MAT, RA_FILIAL, RA_NOMECMP, RA_NOME, RA_CIC, RA_ADMISSA, RA_DEMISSA, RA_SITFOLH FROM SRA010 WHERE D_E_L_E_T_ <> '*'")->fetchAll(PDO::FETCH_ASSOC);
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException('Erro na consulta ao Protheus: ' . mb_substr($e->getMessage(), 0, 200));
        }
        $date = static function ($v): string {
            $v = trim((string) $v);
            return preg_match('/^\d{8}$/', $v) ? substr($v, 0, 4) . '-' . substr($v, 4, 2) . '-' . substr($v, 6, 2) : '';
        };
        $out = [];
        foreach ($rows as $r) {
            $name = trim((string) ($r['RA_NOMECMP'] ?? ''));
            $active = trim((string) ($r['RA_SITFOLH'] ?? '')) !== 'D';
            $out[] = [
                'registration' => trim((string) $r['RA_MAT']),
                'branch_code'  => trim((string) $r['RA_FILIAL']),
                'name'         => Names::title($name !== '' ? $name : trim((string) ($r['RA_NOME'] ?? ''))),
                'cpf'          => trim((string) ($r['RA_CIC'] ?? '')),
                'admission'    => $date($r['RA_ADMISSA'] ?? ''),
                'dismissal'    => $active ? '' : $date($r['RA_DEMISSA'] ?? ''),
                'active'       => $active,
            ];
        }
        try {
            $GLPI_CACHE?->set($key, $out, 600);
        } catch (Throwable) {
            // sem cache
        }
        return $out;
    }

    /** Nomes dos colaboradores ativos (RA_SITFOLH <> D), cache de 10 min. @return list<string> */
    public static function activeNames(): array
    {
        global $GLPI_CACHE;
        $key = 'ativausuarios_active_' . md5(UsersConfig::sqlServer() . '|' . UsersConfig::database());
        try {
            $cached = $GLPI_CACHE?->get($key);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable) {
            // sem cache
        }
        try {
            $rows = self::pdo()->query("SELECT RA_NOMECMP, RA_NOME FROM SRA010 WHERE RA_SITFOLH <> 'D' AND D_E_L_E_T_ <> '*'")->fetchAll(PDO::FETCH_ASSOC);
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException('Erro na consulta ao Protheus: ' . mb_substr($e->getMessage(), 0, 200));
        }
        $out = [];
        foreach ($rows as $r) {
            $n = trim((string) ($r['RA_NOMECMP'] ?? ''));
            $out[] = $n !== '' ? $n : trim((string) ($r['RA_NOME'] ?? ''));
        }
        try {
            $GLPI_CACHE?->set($key, $out, 600);
        } catch (Throwable) {
            // sem cache
        }
        return $out;
    }

    public static function forgetDismissed(): void
    {
        global $GLPI_CACHE;
        try {
            $GLPI_CACHE?->delete('ativausuarios_dismissed_' . md5(UsersConfig::sqlServer() . '|' . UsersConfig::database()));
            $GLPI_CACHE?->delete('ativausuarios_active_' . md5(UsersConfig::sqlServer() . '|' . UsersConfig::database()));
            $GLPI_CACHE?->delete('ativausuarios_people_' . md5(UsersConfig::sqlServer() . '|' . UsersConfig::database()));
            foreach ([0, 30, 60, 90, 180, 365] as $d) {
                $GLPI_CACHE?->delete('ativausuarios_admitted_' . $d . '_' . md5(UsersConfig::sqlServer() . '|' . UsersConfig::database()));
            }
        } catch (Throwable) {
            // sem cache
        }
    }

    public static function test(): string
    {
        $n = (int) self::pdo()->query("SELECT COUNT(*) FROM SRA010 WHERE D_E_L_E_T_ <> '*'")->fetchColumn();
        return 'Conectado em ' . UsersConfig::database() . ' (' . (UsersConfig::get('sql_env') === 'hml' ? 'homologação' : 'produção') . '): ' . $n . ' funcionário(s) na SRA010.';
    }
}
