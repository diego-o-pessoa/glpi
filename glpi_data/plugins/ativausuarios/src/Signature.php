<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativausuarios;

use RuntimeException;
use Session;

/**
 * Assinatura de e-mail (PNG) no modelo da Ativa: o mesmo desenho do AssinAtiva
 * (Python/PIL) refeito em GD. Cada assinatura fica guardada para editar depois
 * (ex.: incluir ramal) em glpi_plugin_ativausuarios_signatures.
 */
final class Signature
{
    public const TABLE = 'glpi_plugin_ativausuarios_signatures';

    /** Filiais da assinatura (cidade/UF e telefone fixo). */
    public const BRANCHES = [
        '1' => ['Matriz/SP', '(16) 3603-8114'],
        '2' => ['Cuiabá/MT', '(65) 3665-4224'],
        '3' => ['Uberlândia/MG', '(34) 3226-2223'],
        '4' => ['Limeira/SP', '(19) 3444-6753'],
        '5' => ['Campo Grande/MS', '(67) 3354-6060'],
        '6' => ['Araçatuba/SP', '(18) 3621-0669'],
        '7' => ['Londrina/PR', '(43) 3343-1604'],
        '8' => ['Ribeirão Preto/SP', '(16) 3603-8114'],
        '9' => ['Personalizado', ''],
    ];

    private const BLUE = [9, 83, 160];
    private const GREEN = [78, 173, 64];
    private const X = 449;
    private const SPACING = -0.03;

    public static function ensureTable(): bool
    {
        global $DB;
        if ($DB->tableExists(self::TABLE)) {
            return true;
        }
        $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `name` varchar(255) NOT NULL DEFAULT '',
            `role` varchar(255) NOT NULL DEFAULT '',
            `branch` varchar(4) NOT NULL DEFAULT '1',
            `local` varchar(100) NOT NULL DEFAULT '',
            `branch_phone` varchar(50) NOT NULL DEFAULT '',
            `email` varchar(255) NOT NULL DEFAULT '',
            `phone` varchar(50) NOT NULL DEFAULT '',
            `ramal` varchar(50) NOT NULL DEFAULT '',
            `requests_id` int unsigned NOT NULL DEFAULT 0,
            `users_id` int unsigned NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `email` (`email`),
            KEY `requests_id` (`requests_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC");
        return $DB->tableExists(self::TABLE);
    }

    /** Campos limpos de um formulario/linha. @return array<string, string> */
    public static function clean(array $in): array
    {
        $t = static fn (string $k, int $max): string => mb_substr(trim(strip_tags((string) ($in[$k] ?? ''))), 0, $max);
        $branch = (string) ($in['branch'] ?? '1');
        return [
            'name'         => $t('name', 60),
            'role'         => $t('role', 80),
            'branch'       => isset(self::BRANCHES[$branch]) ? $branch : '1',
            'local'        => $t('local', 60),
            'branch_phone' => $t('branch_phone', 30),
            'email'        => mb_strtolower($t('email', 120)),
            'phone'        => $t('phone', 30),
            'ramal'        => $t('ramal', 30),
        ];
    }

    /** Filial da assinatura pelo nome de uma filial/local ("Ativa Locação - Limeira"). */
    public static function branchFor(string $text): string
    {
        $plain = mb_strtolower(Names::ascii($text));
        foreach (self::BRANCHES as $key => [$local]) {
            $city = mb_strtolower(Names::ascii(explode('/', $local)[0]));
            if ($key !== '9' && $city !== '' && str_contains($plain, $city)) {
                return (string) $key;
            }
        }
        return '1';
    }

    /** @return array<string, mixed>|null */
    public static function get(int $id): ?array
    {
        global $DB;
        if ($id <= 0 || !self::ensureTable()) {
            return null;
        }
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        return $row ?: null;
    }

    public static function forRequest(int $requestId): int
    {
        global $DB;
        if ($requestId <= 0 || !self::ensureTable()) {
            return 0;
        }
        $row = $DB->request(['SELECT' => 'id', 'FROM' => self::TABLE, 'WHERE' => ['requests_id' => $requestId], 'LIMIT' => 1])->current();
        return (int) ($row['id'] ?? 0);
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        global $DB;
        if (!self::ensureTable()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'ORDER' => ['name']]) as $r) {
            $local = $r['branch'] === '9' ? (string) $r['local'] : self::BRANCHES[(string) $r['branch']][0] ?? '';
            $out[] = $r + [
                'local_label' => $local,
                'updated'     => !empty($r['date_mod']) ? date('d/m/Y', strtotime((string) $r['date_mod'])) : '',
                'q'           => mb_strtolower(Names::ascii($r['name'] . ' ' . $r['email'] . ' ' . $r['role'] . ' ' . $local . ' ' . $r['ramal'])),
            ];
        }
        return $out;
    }

    public static function save(array $in, int $requestId = 0): int
    {
        global $DB;
        if (!self::ensureTable()) {
            throw new RuntimeException('Não foi possível preparar a tabela de assinaturas.');
        }
        $f = self::clean($in);
        if ($f['name'] === '') {
            throw new RuntimeException('Informe o nome da assinatura.');
        }
        $now = date('Y-m-d H:i:s');
        $f['users_id'] = (int) Session::getLoginUserID();
        $f['date_mod'] = $now;
        $id = (int) ($in['id'] ?? 0);
        if ($id <= 0 && $requestId > 0) {
            $id = self::forRequest($requestId);
        }
        if ($id > 0 && self::get($id) !== null) {
            $DB->update(self::TABLE, $f, ['id' => $id]);
            return $id;
        }
        $DB->insert(self::TABLE, $f + ['requests_id' => $requestId, 'date_creation' => $now]);
        return (int) $DB->insertId();
    }

    public static function delete(int $id): void
    {
        global $DB;
        if (self::ensureTable()) {
            $DB->delete(self::TABLE, ['id' => $id]);
        }
    }

    public static function fileName(array $d): string
    {
        $base = Names::clean(str_replace(' ', '_', mb_strtolower(Names::ascii((string) ($d['name'] ?? 'assinatura')))));
        return ($base !== '' ? str_replace('.', '_', $base) : 'assinatura') . '_assinatura.png';
    }

    /** Desenha a assinatura e devolve o PNG. */
    public static function render(array $in): string
    {
        $d = self::clean($in);
        $dir = PLUGIN_ATIVAUSUARIOS_DIR . '/resources';
        $img = @imagecreatefromjpeg($dir . '/model.jpg');
        if ($img === false) {
            throw new RuntimeException('Modelo da assinatura não encontrado.');
        }
        imagealphablending($img, true);
        $blue = imagecolorallocate($img, ...self::BLUE);
        $green = imagecolorallocate($img, ...self::GREEN);
        $fName = $dir . '/fonts/Rubik-Bold.ttf';
        $fRole = $dir . '/fonts/Nunito-Bold.ttf';
        $fInfo = $dir . '/fonts/Nunito-Regular.ttf';

        $custom = $d['branch'] === '9';
        if ($custom) {
            $local = $d['local'];
            $branchPhone = $d['branch_phone'];
            if ($branchPhone === '') {
                foreach (self::BRANCHES as $k => [$l, $p]) {
                    if ($k !== '9' && mb_strtolower($l) === mb_strtolower($local)) {
                        $branchPhone = $p;
                    }
                }
            }
        } else {
            [$local, $branchPhone] = self::BRANCHES[$d['branch']];
        }
        $email = $d['email'] !== '' ? $d['email'] : Names::login($d['name']) . '@' . UsersConfig::domain();
        $roleLine = trim($d['role'] . ($local !== '' ? ($d['role'] !== '' ? ' - ' : '') . $local : ''));
        $tel = implode(' / ', array_filter([$branchPhone, $d['phone']], static fn ($v) => $v !== ''));
        $ramal = '';
        if ($d['ramal'] !== '') {
            $ramal = (strlen((string) preg_replace('/\D/', '', $d['ramal'])) > 5 ? 'Whatsapp: ' : 'Ramal: ') . $d['ramal'];
        }

        self::text($img, 44, $d['name'], $fName, 65, $blue);
        if ($custom) {
            // Personalizado: linhas uma embaixo da outra a partir do cargo
            $y = 119;
            foreach ([[$roleLine, $fRole, $green], [$email, $fInfo, $blue], [$tel !== '' ? 'Tel.: ' . $tel : '', $fInfo, $blue], [$ramal, $fInfo, $blue]] as [$txt, $font, $color]) {
                if ($txt !== '') {
                    self::text($img, $y, $txt, $font, 29, $color);
                    $y += 42;
                }
            }
        } else {
            self::text($img, 119, $roleLine, $fRole, 29, $green);
            self::text($img, 166, $email, $fInfo, 29, $blue);
            if ($tel !== '') {
                self::text($img, 208, 'Tel.: ' . $tel, $fInfo, 29, $blue);
            }
            if ($ramal !== '') {
                self::text($img, 246, $ramal, $fInfo, 29, $blue);
            }
        }
        ob_start();
        imagepng($img, null, 6);
        imagedestroy($img);
        return (string) ob_get_clean();
    }

    /**
     * Texto letra a letra com espacamento de -3% (como o AssinAtiva). $top e o topo
     * da linha (ascendente da fonte, como o PIL); o GD desenha pela linha de base.
     */
    private static function text(\GdImage $img, int $top, string $text, string $font, int $px, int $color): void
    {
        if ($text === '') {
            return;
        }
        $pt = $px * 0.75;
        $x = (float) self::X;
        $baseline = $top + self::ascent($font, $px);
        foreach (mb_str_split($text) as $ch) {
            imagettftext($img, $pt, 0, (int) round($x), $baseline, $color, $font, $ch);
            $box = imagettfbbox($pt, 0, $font, $ch);
            $w = (float) max($box[2], $box[4]);
            $x += $w + $w * self::SPACING;
        }
    }

    /** Ascendente da fonte em px (como o font.getmetrics() do PIL). */
    private static function ascent(string $font, int $px): int
    {
        $ratio = str_contains($font, 'Rubik') ? 61 / 65 : 30 / 29;
        return (int) round($px * $ratio);
    }
}
