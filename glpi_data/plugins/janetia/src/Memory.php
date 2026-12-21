<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

/**
 * Memoria da Janet no MySQL. users_id = pessoa (so ela ve); users_id 0 =
 * conhecimento geral (vale para todos: como o GLPI e a Ativa funcionam).
 * O que e pessoal de alguem nunca vai para o geral.
 */
final class Memory
{
    public const KINDS = [
        'pessoal'      => 'Pessoal',
        'preferencia'  => 'Preferência',
        'conhecimento' => 'Conhecimento',
        'procedimento' => 'Procedimento',
        'correcao'     => 'Correção',
    ];

    /** Texto sem acento, minusculo, sem pontuacao (para comparar e buscar). */
    public static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e', 'è' => 'e', 'í' => 'i', 'ì' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ò' => 'o', 'ú' => 'u', 'ü' => 'u', 'ù' => 'u', 'ç' => 'c']);
        $s = (string) preg_replace('/[^a-z0-9#@.\- ]+/', ' ', $s);
        return trim((string) preg_replace('/\s+/', ' ', $s));
    }

    /**
     * Grava (ou atualiza, se ja existir igual) uma memoria.
     *
     * @return array{id:int, novo:bool}
     */
    public static function save(int $me, string $content, string $kind = 'pessoal', bool $general = false, int $messageId = 0): array
    {
        global $DB;
        Schema::ensure();
        $content = trim(mb_substr($content, 0, 2000));
        if ($content === '') {
            throw new \InvalidArgumentException('Memória vazia.');
        }
        $kind = isset(self::KINDS[$kind]) ? $kind : 'pessoal';
        if ($general && $kind === 'pessoal') {
            $kind = 'conhecimento';
        }
        $owner = $general ? 0 : $me;
        $norm = mb_substr(self::norm($content), 0, 500);
        $now = date('Y-m-d H:i:s');
        $same = $DB->request(['SELECT' => ['id'], 'FROM' => Schema::MEMORIES, 'WHERE' => ['users_id' => $owner, 'norm' => $norm, 'is_active' => 1], 'LIMIT' => 1])->current();
        if ($same) {
            $DB->update(Schema::MEMORIES, ['date_mod' => $now, 'kind' => $kind], ['id' => (int) $same['id']]);
            return ['id' => (int) $same['id'], 'novo' => false];
        }
        $DB->insert(Schema::MEMORIES, [
            'users_id' => $owner, 'kind' => $kind, 'content' => $content, 'norm' => $norm,
            'messages_id' => $messageId, 'created_by' => $me, 'is_active' => 1,
            'date_creation' => $now, 'date_mod' => $now,
        ]);
        return ['id' => (int) $DB->insertId(), 'novo' => true];
    }

    /**
     * Memorias da pessoa e gerais, as mais usadas/recentes primeiro.
     *
     * @return list<array<string, mixed>>
     */
    public static function listFor(int $me, int $limit = 200, bool $withGeneral = true): array
    {
        global $DB;
        Schema::ensure();
        $out = [];
        foreach ($DB->request([
            'FROM'  => Schema::MEMORIES,
            'WHERE' => ['users_id' => $withGeneral ? [$me, 0] : $me, 'is_active' => 1],
            'ORDER' => ['uses DESC', 'date_mod DESC'],
            'LIMIT' => $limit,
        ]) as $r) {
            $out[] = [
                'id' => (int) $r['id'], 'escopo' => (int) $r['users_id'] === 0 ? 'geral' : 'pessoal',
                'tipo' => (string) $r['kind'], 'texto' => (string) $r['content'],
                'data' => substr((string) $r['date_mod'], 0, 10),
            ];
        }
        return $out;
    }

    /**
     * Busca pelas palavras (sem acento); marca como usadas.
     *
     * @return list<array<string, mixed>>
     */
    public static function search(int $me, string $text, int $limit = 20): array
    {
        global $DB;
        $words = array_values(array_filter(explode(' ', self::norm($text)), static fn ($w) => mb_strlen($w) >= 3));
        $all = self::listFor($me, 1000);
        if ($words === []) {
            return array_slice($all, 0, $limit);
        }
        $scored = [];
        foreach ($all as $m) {
            $n = self::norm($m['texto']);
            $score = 0;
            foreach ($words as $w) {
                // Radical simples: sem plural e sem a/o final
                $stem = (string) preg_replace('/(s|es|a|o)$/', '', $w);
                if (str_contains($n, $stem !== '' && mb_strlen($stem) >= 3 ? $stem : $w)) {
                    $score++;
                }
            }
            if ($score > 0) {
                $scored[] = [$score, $m];
            }
        }
        usort($scored, static fn ($a, $b) => $b[0] <=> $a[0]);
        $out = array_map(static fn ($x) => $x[1], array_slice($scored, 0, $limit));
        if ($out !== []) {
            $ids = array_column($out, 'id');
            $DB->update(Schema::MEMORIES, ['uses' => new \Glpi\DBAL\QueryExpression('`uses` + 1'), 'last_used' => date('Y-m-d H:i:s')], ['id' => $ids]);
        }
        return $out;
    }

    /** Esquece: a pessoal so a dona; a geral so o T.I./administrador. */
    public static function forget(int $me, int $id, bool $canGeneral): bool
    {
        global $DB;
        Schema::ensure();
        $row = $DB->request(['FROM' => Schema::MEMORIES, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        if (!$row) {
            return false;
        }
        $owner = (int) $row['users_id'];
        if (!($owner === $me || ($owner === 0 && $canGeneral))) {
            return false;
        }
        $DB->update(Schema::MEMORIES, ['is_active' => 0, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
        return true;
    }

    /** Muda o texto de uma memoria (mesma regra do esquecer). */
    public static function edit(int $me, int $id, string $content, bool $canGeneral): bool
    {
        global $DB;
        Schema::ensure();
        $row = $DB->request(['FROM' => Schema::MEMORIES, 'WHERE' => ['id' => $id, 'is_active' => 1], 'LIMIT' => 1])->current();
        $content = trim(mb_substr($content, 0, 2000));
        if (!$row || $content === '') {
            return false;
        }
        $owner = (int) $row['users_id'];
        if (!($owner === $me || ($owner === 0 && $canGeneral))) {
            return false;
        }
        $DB->update(Schema::MEMORIES, ['content' => $content, 'norm' => mb_substr(self::norm($content), 0, 500), 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
        return true;
    }

    /**
     * Traz uma vez para o banco a memoria da Janet antiga (arquivos .md em
     * GLPI_PLUGIN_DOC_DIR/ativacentral/Memória): fatos gerais ("Fato - X.md")
     * viram conhecimento geral; na pasta de cada pessoa ("Nome (Atendente)",
     * id em .usuario) os dados pessoais e os lembretes viram memoria pessoal.
     * As perguntas aprendidas (receitas da Janet antiga) nao servem para a IA.
     *
     * @return int quantas memorias foram criadas
     */
    public static function migrateOld(): int
    {
        $marker = 'old_memory_v1';
        $done = \Config::getConfigurationValues(JanetConfig::CONTEXT, [$marker]);
        if (($done[$marker] ?? '') !== '') {
            return 0;
        }
        \Config::setConfigurationValues(JanetConfig::CONTEXT, [$marker => date('Y-m-d H:i:s')]);
        $root = GLPI_PLUGIN_DOC_DIR . '/ativacentral/Memória';
        if (!is_dir($root)) {
            return 0;
        }
        $field = static function (string $text, string $name): string {
            return preg_match('/^-\s+' . $name . ':\s*(.*)$/mu', $text, $m) ? trim($m[1]) : '';
        };
        $n = 0;
        $add = static function (int $owner, string $content, string $kind) use (&$n): void {
            try {
                // created_by = a propria pessoa (geral: 0, veio da Janet antiga)
                if (self::save($owner, $content, $kind, $owner === 0)['novo']) {
                    $n++;
                }
            } catch (\Throwable) {
            }
        };
        foreach (glob($root . '/Fato - *.md') ?: [] as $file) {
            $text = (string) @file_get_contents($file);
            $key = $field($text, 'Assunto');
            $value = $field($text, 'Resposta');
            if ($key !== '' && $value !== '') {
                $add(0, $key . ': ' . $value, 'conhecimento');
            }
        }
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $uid = (int) trim((string) @file_get_contents($dir . '/.usuario'));
            if ($uid <= 0) {
                continue;
            }
            foreach (glob($dir . '/*.md') ?: [] as $file) {
                $text = (string) @file_get_contents($file);
                if (basename($file) === 'Lembretes.md') {
                    preg_match_all('/^-\s+(.+)$/mu', $text, $m);
                    foreach ($m[1] as $line) {
                        $add($uid, 'Pediu para lembrar: ' . trim($line), 'pessoal');
                    }
                    continue;
                }
                $key = $field($text, 'Assunto');
                $value = $field($text, 'Valor');
                if ($key === '' || $value === '') {
                    continue;
                }
                $add($uid, self::norm($key) === 'apelido' ? 'Apelido (como gosta que a Janet chame): ' . $value : $key . ': ' . $value, 'pessoal');
            }
        }
        return $n;
    }
}
