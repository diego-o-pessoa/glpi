<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativausuarios;

use RuntimeException;
use Throwable;

/**
 * Backup do OneDrive de quem saiu: copia tudo da raiz do OneDrive da pessoa
 * para Backups/<Nome - data> no OneDrive de destino (normalmente o gestor).
 * A copia roda na propria Microsoft (POST /copy, item a item da raiz); o GLPI
 * so guarda os enderecos de andamento e consulta enquanto a tela esta aberta.
 * Nada e apagado da origem.
 */
final class Backup
{
    public const TABLE = 'glpi_plugin_ativausuarios_backups';

    /** status => [rotulo, classe do selo] */
    public const STATUS = [
        'running' => ['Copiando', 'is-wait'],
        'done'    => ['Concluído', 'is-ok'],
        'partial' => ['Concluído com falhas', 'is-bad'],
        'failed'  => ['Falhou', 'is-bad'],
    ];

    /** Endereco de andamento expirado: espera isso antes de dar o item como perdido. */
    private const GRACE = 600;

    public static function ensureTable(): bool
    {
        global $DB;
        if ($DB->tableExists(self::TABLE)) {
            return true;
        }
        $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `source` varchar(255) NOT NULL DEFAULT '',
            `source_name` varchar(255) NOT NULL DEFAULT '',
            `dest` varchar(255) NOT NULL DEFAULT '',
            `dest_name` varchar(255) NOT NULL DEFAULT '',
            `dest_drive` varchar(255) NOT NULL DEFAULT '',
            `folder` varchar(500) NOT NULL DEFAULT '',
            `folder_id` varchar(255) NOT NULL DEFAULT '',
            `status` varchar(20) NOT NULL DEFAULT 'running',
            `jobs` mediumtext,
            `items` int unsigned NOT NULL DEFAULT 0,
            `bytes` bigint unsigned NOT NULL DEFAULT 0,
            `percent` decimal(5,1) NOT NULL DEFAULT 0,
            `error` text,
            `users_id` int unsigned NOT NULL DEFAULT 0,
            `checked_at` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_done` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `status` (`status`),
            KEY `source` (`source`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC");
        return $DB->tableExists(self::TABLE);
    }

    /** "joao.silva" ou "joao.silva@dominio" => e-mail completo, minusculo. */
    public static function normalize(string $in): string
    {
        $in = mb_strtolower(trim($in));
        if ($in === '') {
            return '';
        }
        return str_contains($in, '@') ? $in : $in . '@' . UsersConfig::domain();
    }

    /**
     * Conferencia antes de comecar: nome, espaco usado e quantos itens na raiz.
     *
     * @return array{name: string, upn: string, used: string, items: int}
     */
    public static function check(string $upn): array
    {
        $upn = self::normalize($upn);
        if ($upn === '') {
            throw new RuntimeException('Informe o e-mail.');
        }
        $d = Graph::drive($upn);
        return [
            'name'  => self::cleanName($d['name']),
            'upn'   => $d['upn'],
            'used'  => self::size($d['used']),
            'items' => count(Graph::driveChildren($d['id'])),
        ];
    }

    /** Comeca o backup; devolve o id do registro. */
    public static function start(string $source, string $dest): int
    {
        global $DB;
        if (!self::ensureTable()) {
            throw new RuntimeException('Tabela de backups indisponível.');
        }
        $source = self::normalize($source);
        $dest = self::normalize($dest);
        if ($source === '' || $dest === '') {
            throw new RuntimeException('Informe o e-mail de quem saiu e o de destino.');
        }
        if ($source === $dest) {
            throw new RuntimeException('Origem e destino são a mesma conta.');
        }
        $running = $DB->request(['COUNT' => 'c', 'FROM' => self::TABLE, 'WHERE' => ['source' => $source, 'status' => 'running']])->current();
        if ((int) ($running['c'] ?? 0) > 0) {
            throw new RuntimeException('Já existe um backup em andamento de ' . $source . '.');
        }
        @set_time_limit(600);

        $src = Graph::drive($source);
        $dst = Graph::drive($dest);
        $items = Graph::driveChildren($src['id']);
        $name = self::cleanName($src['name']);
        $folderName = self::safe($name !== '' ? $name : explode('@', $source)[0]) . ' - ' . date('d-m-Y');

        $backups = Graph::ensureFolder($dst['id'], 'root', 'Backups');
        $folderId = Graph::ensureFolder($dst['id'], $backups, $folderName);

        $jobs = [];
        $bytes = 0;
        foreach ($items as $it) {
            $bytes += $it['size'];
            $job = ['name' => $it['name'], 'size' => $it['size'], 'folder' => $it['folder'], 'monitor' => '', 'status' => 'running', 'pct' => 0.0, 'error' => ''];
            try {
                $job['monitor'] = Graph::copyItem($src['id'], $it['id'], $dst['id'], $folderId);
            } catch (Throwable $e) {
                $job['status'] = 'failed';
                $job['error'] = $e->getMessage();
            }
            $jobs[] = $job;
        }

        $now = date('Y-m-d H:i:s');
        $DB->insert(self::TABLE, [
            'source'        => $src['upn'],
            'source_name'   => $name,
            'dest'          => $dst['upn'],
            'dest_name'     => self::cleanName($dst['name']),
            'dest_drive'    => $dst['id'],
            'folder'        => 'Backups/' . $folderName,
            'folder_id'     => $folderId,
            'status'        => 'running',
            'jobs'          => json_encode($jobs, JSON_UNESCAPED_UNICODE),
            'items'         => count($items),
            'bytes'         => $bytes,
            'users_id'      => (int) \Session::getLoginUserID(),
            'date_creation' => $now,
            'date_mod'      => $now,
        ]);
        $id = (int) $DB->insertId();
        self::refresh($id, true);
        return $id;
    }

    public static function get(int $id): ?array
    {
        global $DB;
        if ($id <= 0 || !self::ensureTable()) {
            return null;
        }
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        return $row ?: null;
    }

    /** @return list<array<string, mixed>> */
    public static function rows(): array
    {
        global $DB;
        if (!self::ensureTable()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'ORDER' => 'id DESC', 'LIMIT' => 200]) as $r) {
            $out[] = self::view($r);
        }
        return $out;
    }

    /** Tira o registro da lista (o que ja foi copiado continua no OneDrive de destino). */
    public static function delete(int $id): void
    {
        global $DB;
        $DB->delete(self::TABLE, ['id' => $id]);
    }

    /**
     * Consulta o andamento na Microsoft (no maximo a cada 4 s) e grava.
     *
     * @return array<string, mixed>|null o registro ja pronto para a tela
     */
    public static function refresh(int $id, bool $force = false): ?array
    {
        global $DB;
        $r = self::get($id);
        if ($r === null) {
            return null;
        }
        if ($r['status'] !== 'running' || (!$force && !empty($r['checked_at']) && time() - strtotime((string) $r['checked_at']) < 4)) {
            return self::view($r);
        }
        $jobs = json_decode((string) $r['jobs'], true) ?: [];
        $age = time() - strtotime((string) $r['date_creation']);
        $lost = [];
        foreach ($jobs as $i => $job) {
            if ($job['status'] !== 'running') {
                continue;
            }
            $st = $job['monitor'] !== '' ? Graph::copyStatus((string) $job['monitor']) : ['status' => 'gone', 'pct' => 0.0, 'error' => ''];
            if ($st['status'] === 'gone') {
                $lost[] = $i;
                continue;
            }
            $jobs[$i]['status'] = $st['status'];
            $jobs[$i]['pct'] = $st['status'] === 'done' ? 100.0 : max((float) $job['pct'], $st['pct']);
            $jobs[$i]['error'] = $st['error'];
        }
        // Endereco de andamento expirou: o item conta como copiado se ja estiver no destino
        if ($lost !== []) {
            $names = [];
            try {
                foreach (Graph::driveChildren((string) $r['dest_drive'], (string) $r['folder_id']) as $it) {
                    $names[mb_strtolower($it['name'])] = true;
                }
            } catch (Throwable) {
                // tenta de novo na proxima consulta
            }
            foreach ($lost as $i) {
                if (isset($names[mb_strtolower((string) $jobs[$i]['name'])])) {
                    $jobs[$i]['status'] = 'done';
                    $jobs[$i]['pct'] = 100.0;
                } elseif ($age > self::GRACE && $names !== []) {
                    $jobs[$i]['status'] = 'failed';
                    $jobs[$i]['error'] = 'Não apareceu no destino.';
                }
            }
        }

        $weight = 0;
        $doneW = 0.0;
        $running = $failed = 0;
        foreach ($jobs as $job) {
            $w = max(1, (int) $job['size']);
            $weight += $w;
            $doneW += $w * (($job['status'] === 'running' ? (float) $job['pct'] : 100.0) / 100);
            $running += $job['status'] === 'running' ? 1 : 0;
            $failed += $job['status'] === 'failed' ? 1 : 0;
        }
        $now = date('Y-m-d H:i:s');
        $fields = [
            'jobs'       => json_encode($jobs, JSON_UNESCAPED_UNICODE),
            'percent'    => $weight > 0 ? round($doneW / $weight * 100, 1) : 100,
            'checked_at' => $now,
            'date_mod'   => $now,
        ];
        if ($running === 0) {
            $fields['status'] = $failed === 0 ? 'done' : ($failed === count($jobs) ? 'failed' : 'partial');
            $fields['percent'] = 100;
            $fields['date_done'] = $now;
        }
        $DB->update(self::TABLE, $fields, ['id' => $id]);
        return self::view($fields + $r);
    }

    /** @return array<string, mixed> */
    public static function view(array $r): array
    {
        [$label, $class] = self::STATUS[(string) $r['status']] ?? [(string) $r['status'], ''];
        $jobs = json_decode((string) ($r['jobs'] ?? ''), true) ?: [];
        $ok = $bad = 0;
        foreach ($jobs as $j) {
            $ok += $j['status'] === 'done' ? 1 : 0;
            $bad += $j['status'] === 'failed' ? 1 : 0;
        }
        $uid = (int) ($r['users_id'] ?? 0);
        return [
            'id'           => (int) $r['id'],
            'source'       => (string) $r['source'],
            'source_name'  => (string) $r['source_name'],
            'dest'         => (string) $r['dest'],
            'dest_name'    => (string) $r['dest_name'],
            'folder'       => (string) $r['folder'],
            'status'       => (string) $r['status'],
            'status_label' => $label,
            'status_class' => $class,
            'percent'      => (float) $r['percent'],
            'items'        => (int) $r['items'],
            'done_items'   => $ok,
            'failed_items' => $bad,
            'size'         => self::size((int) $r['bytes']),
            'error'        => (string) ($r['error'] ?? ''),
            'by'           => $uid > 0 ? (string) getUserName($uid) : '',
            'created'      => !empty($r['date_creation']) ? date('d/m/Y H:i', strtotime((string) $r['date_creation'])) : '',
            'done'         => !empty($r['date_done']) ? date('d/m/Y H:i', strtotime((string) $r['date_done'])) : '',
            'jobs'         => array_map(static fn ($j) => [
                'name'   => (string) $j['name'],
                'folder' => (bool) $j['folder'],
                'size'   => self::size((int) $j['size']),
                'status' => (string) $j['status'],
                'pct'    => (int) round((float) $j['pct']),
                'error'  => (string) $j['error'],
            ], $jobs),
            'q'            => mb_strtolower(Names::ascii($r['source'] . ' ' . $r['source_name'] . ' ' . $r['dest'] . ' ' . $r['dest_name'])),
        ];
    }

    /** "Joao Silva - Ativa Locação" => "Joao Silva" */
    private static function cleanName(string $name): string
    {
        return trim((string) preg_replace('/\s+-\s+.*$/u', '', $name));
    }

    /** Nome valido para pasta do OneDrive. */
    private static function safe(string $name): string
    {
        $name = trim((string) preg_replace('/[\\\\\/:*?"<>|#%]+/u', ' ', $name));
        return trim((string) preg_replace('/\s+/u', ' ', $name), ' .');
    }

    public static function size(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 KB';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = min(4, (int) floor(log($bytes, 1024)));
        return number_format($bytes / (1024 ** $i), $i >= 3 ? 1 : 0, ',', '.') . ' ' . $units[$i];
    }
}
