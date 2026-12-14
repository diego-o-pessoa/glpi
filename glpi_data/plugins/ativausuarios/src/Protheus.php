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

    public static function test(): string
    {
        $n = (int) self::pdo()->query("SELECT COUNT(*) FROM SRA010 WHERE D_E_L_E_T_ <> '*'")->fetchColumn();
        return 'Conectado em ' . UsersConfig::database() . ' (' . (UsersConfig::get('sql_env') === 'hml' ? 'homologação' : 'produção') . '): ' . $n . ' funcionário(s) na SRA010.';
    }
}
