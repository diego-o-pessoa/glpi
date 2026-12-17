<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

/**
 * Janet (teste): memoria em arquivos .md, sem IA.
 * Pasta "Memória" em GLPI_PLUGIN_DOC_DIR/ativacentral:
 * - raiz: o que vale para todos (perguntas aprendidas "Pergunta - ...md",
 *   fatos "Fato - ...md" e "Não entendidas.md");
 * - "Nome (Atendente)/": o que e pessoal de cada atendente (apelido, "meu X
 *   e Y", lembretes). A pasta guarda o id em ".usuario" para achar a pessoa
 *   mesmo se o nome mudar.
 * Formato simples para ler de volta: linhas "- Campo: valor" e a lista
 * "## Jeitos de perguntar" com cada jeito entre crases.
 */
final class JanetMemory
{
    public static function root(): string
    {
        return GLPI_PLUGIN_DOC_DIR . '/ativacentral/Memória';
    }

    private static function dir(string $path): string
    {
        if (!is_dir($path)) {
            @mkdir($path, 0775, true);
        }
        return $path;
    }

    /** Nome de arquivo seguro (sem barras, pontos no inicio, tamanho limitado). */
    public static function safeName(string $name): string
    {
        $name = (string) preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', ' ', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name), " .");
        return mb_substr($name !== '' ? $name : 'sem nome', 0, 90);
    }

    /** Pasta do atendente: "Nome (Atendente)". */
    public static function userDir(int $userId): string
    {
        $root = self::dir(self::root());
        $name = self::safeName(UserNames::clean((string) getUserName($userId))) . ' (Atendente)';
        // Ja existe uma pasta com o id desta pessoa (nome mudou)? Usa ela
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (is_file($d . '/.usuario') && (int) trim((string) @file_get_contents($d . '/.usuario')) === $userId) {
                if (basename($d) !== $name && !is_dir($root . '/' . $name)) {
                    @rename($d, $root . '/' . $name);
                    return $root . '/' . $name;
                }
                return $d;
            }
        }
        $dir = self::dir($root . '/' . $name);
        @file_put_contents($dir . '/.usuario', (string) $userId);
        return $dir;
    }

    // ---------------------------------------------------------------- leitura

    /** @return array{title:string, fields:array<string,string>, patterns:list<string>, lines:list<string>} */
    public static function parse(string $file): array
    {
        $out = ['title' => '', 'fields' => [], 'patterns' => [], 'lines' => []];
        $section = '';
        foreach (preg_split('/\R/u', (string) @file_get_contents($file)) ?: [] as $line) {
            if (preg_match('/^#\s+(.+)$/u', $line, $m)) {
                $out['title'] = trim($m[1]);
            } elseif (preg_match('/^##\s+(.+)$/u', $line, $m)) {
                $section = Janet::norm($m[1]);
            } elseif (preg_match('/^-\s+`(.+)`\s*$/u', $line, $m) && str_starts_with($section, 'jeitos')) {
                $out['patterns'][] = $m[1];
            } elseif (preg_match('/^-\s+([^:]{1,40}):\s*(.*)$/u', $line, $m) && !str_starts_with($section, 'jeitos') && !str_starts_with($section, 'anota')) {
                $out['fields'][Janet::norm($m[1])] = trim($m[2]);
            } elseif (preg_match('/^-\s+(.+)$/u', $line, $m)) {
                $out['lines'][] = trim($m[1]);
            }
        }
        return $out;
    }

    /** Perguntas aprendidas (para todos). @return list<array{file:string, recipe:array<string,string>, patterns:list<string>}> */
    public static function questions(): array
    {
        $list = [];
        foreach (glob(self::dir(self::root()) . '/Pergunta - *.md') ?: [] as $file) {
            $p = self::parse($file);
            if (($p['fields']['fonte'] ?? '') !== '' && $p['patterns'] !== []) {
                $list[] = ['file' => $file, 'recipe' => $p['fields'], 'patterns' => $p['patterns']];
            }
        }
        return $list;
    }

    /** Fatos gerais "X = Y". @return array<string, array{key:string, value:string, file:string}> chave normalizada */
    public static function facts(): array
    {
        $out = [];
        foreach (glob(self::dir(self::root()) . '/Fato - *.md') ?: [] as $file) {
            $p = self::parse($file);
            $key = $p['fields']['assunto'] ?? '';
            if ($key !== '') {
                $out[Janet::norm($key)] = ['key' => $key, 'value' => $p['fields']['resposta'] ?? '', 'file' => $file, 'patterns' => $p['patterns']];
            }
        }
        return $out;
    }

    /** Fatos pessoais "meu X e Y" (inclui Apelido). @return array<string, array{key:string, value:string, file:string}> */
    public static function personal(int $userId): array
    {
        $out = [];
        foreach (glob(self::userDir($userId) . '/*.md') ?: [] as $file) {
            if (basename($file) === 'Lembretes.md') {
                continue;
            }
            $p = self::parse($file);
            $key = $p['fields']['assunto'] ?? '';
            if ($key !== '') {
                $out[Janet::norm($key)] = ['key' => $key, 'value' => $p['fields']['valor'] ?? '', 'file' => $file, 'patterns' => $p['patterns']];
            }
        }
        return $out;
    }

    /** @return list<string> */
    public static function reminders(int $userId): array
    {
        $file = self::userDir($userId) . '/Lembretes.md';
        if (!is_file($file)) {
            return [];
        }
        // Linha inteira (o horario no fim tem ":" e nao e campo)
        preg_match_all('/^-\s+(.+)$/mu', (string) file_get_contents($file), $m);
        return array_map('trim', $m[1]);
    }

    // --------------------------------------------------------------- gravacao

    private static function stamp(int $userId): string
    {
        return UserNames::clean((string) getUserName($userId)) . ' em ' . date('d/m/Y H:i');
    }

    /**
     * Grava uma pergunta aprendida. Mesma receita ja guardada = so junta o
     * jeito novo de perguntar no arquivo dela.
     *
     * @param array<string,string> $recipe
     * @return array{file:string, created:bool}
     */
    public static function saveQuestion(array $recipe, string $pattern, string $taught, int $userId, array $variants = []): array
    {
        $title = Janet::recipeTitle($recipe);
        $file = self::dir(self::root()) . '/Pergunta - ' . self::safeName($title) . '.md';
        if (is_file($file)) {
            $p = self::parse($file);
            $new = array_values(array_diff(array_unique(array_merge([$pattern], $variants)), $p['patterns']));
            if ($new !== []) {
                $text = rtrim((string) file_get_contents($file)) . "\n";
                $add = implode('', array_map(static fn ($x) => '- `' . $x . "`\n", $new));
                $text = preg_replace('/(## Jeitos de perguntar\R(?:-\s+`.*`\R?)*)/u', '$1' . str_replace(['\\', '$'], ['\\\\', '\\$'], $add), $text, 1) ?? $text;
                if (!in_array($pattern, $p['patterns'], true)) {
                    $text .= "\n> Jeito novo ensinado por " . self::stamp($userId) . ': "' . str_replace("\n", ' ', $taught) . "\"\n";
                }
                file_put_contents($file, $text);
            }
            return ['file' => $file, 'created' => false];
        }
        $all = array_values(array_unique(array_merge([$pattern], $variants)));
        $md = '# ' . $title . "\n\n"
            . "## Como responder\n"
            . '- Fonte: ' . $recipe['fonte'] . "\n"
            . '- Filtro: ' . ($recipe['filtro'] ?? '') . "\n"
            . '- Valor: ' . ($recipe['valor'] ?? '') . "\n"
            . '- Situação: ' . ($recipe['situacao'] ?? '') . "\n"
            . '- Resultado: ' . ($recipe['resultado'] ?? 'contar') . "\n\n"
            . "## Jeitos de perguntar\n"
            . implode('', array_map(static fn ($x) => '- `' . $x . "`\n", $all)) . "\n"
            . "## Anotações\n"
            . '- Ensinado por ' . self::stamp($userId) . "\n"
            . "- O primeiro jeito foi o ensinado; os outros a Janet gerou sozinha\n"
            . '- O que foi dito: "' . str_replace("\n", ' ', $taught) . "\"\n";
        file_put_contents($file, $md);
        return ['file' => $file, 'created' => true];
    }

    /**
     * Tira um jeito de perguntar que respondeu errado ("Não era isso").
     * Sem nenhum jeito sobrando, o arquivo vai embora.
     */
    public static function removePattern(string $file, string $pattern): bool
    {
        if (!is_file($file) || !str_starts_with(basename($file), 'Pergunta - ')) {
            return false;
        }
        $lines = preg_split('/\R/u', (string) file_get_contents($file)) ?: [];
        $out = [];
        $removed = false;
        foreach ($lines as $line) {
            if (!$removed && trim($line) === '- `' . $pattern . '`') {
                $removed = true;
                continue;
            }
            $out[] = $line;
        }
        if (!$removed) {
            return false;
        }
        $text = implode("\n", $out);
        if (!preg_match('/^-\s+`.+`\s*$/mu', $text)) {
            return @unlink($file);
        }
        file_put_contents($file, rtrim($text) . "\n> Jeito `" . $pattern . "` tirado em " . date('d/m/Y H:i') . " (respondeu errado)\n");
        return true;
    }

    /** Secao com os jeitos de perguntar (gerados pela Janet). */
    private static function asks(array $patterns): string
    {
        return $patterns === [] ? '' : "\n## Jeitos de perguntar\n" . implode('', array_map(static fn ($x) => '- `' . $x . "`\n", $patterns));
    }

    public static function saveFact(string $key, string $value, int $userId, array $patterns = []): string
    {
        $file = self::dir(self::root()) . '/Fato - ' . self::safeName($key) . '.md';
        file_put_contents($file, '# ' . $key . "\n\n- Assunto: " . $key . "\n- Resposta: " . $value . "\n" . self::asks($patterns) . "\n## Anotações\n- Ensinado por " . self::stamp($userId) . "\n");
        return $file;
    }

    public static function savePersonal(int $userId, string $key, string $value, array $patterns = []): string
    {
        $file = self::userDir($userId) . '/' . self::safeName(mb_strtoupper(mb_substr($key, 0, 1)) . mb_substr($key, 1)) . '.md';
        file_put_contents($file, '# ' . $key . "\n\n- Assunto: " . $key . "\n- Valor: " . $value . "\n" . self::asks($patterns) . "\n## Anotações\n- Guardado em " . date('d/m/Y H:i') . "\n");
        return $file;
    }

    public static function addReminder(int $userId, string $text): string
    {
        $file = self::userDir($userId) . '/Lembretes.md';
        if (!is_file($file)) {
            file_put_contents($file, "# Lembretes\n\n");
        }
        file_put_contents($file, '- ' . str_replace("\n", ' ', $text) . ' (' . date('d/m/Y H:i') . ")\n", FILE_APPEND);
        return $file;
    }

    public static function logUnknown(string $question, int $userId): void
    {
        $file = self::dir(self::root()) . '/Não entendidas.md';
        if (!is_file($file)) {
            file_put_contents($file, "# Perguntas que a Janet não entendeu\n\nServe para ver o que ainda falta ensinar.\n\n");
        }
        file_put_contents($file, '- ' . date('d/m/Y H:i') . ' · ' . UserNames::clean((string) getUserName($userId)) . ': "' . str_replace("\n", ' ', $question) . "\"\n", FILE_APPEND);
    }

    // ------------------------------------------------------------- tela/arvore

    /** Caminho relativo valido dentro da Memória, ou '' (nada fora da pasta). */
    public static function resolve(string $rel): string
    {
        $root = realpath(self::dir(self::root()));
        $full = realpath(self::root() . '/' . ltrim($rel, '/'));
        if ($root === false || $full === false || !str_starts_with($full, $root . DIRECTORY_SEPARATOR) || !is_file($full) || !str_ends_with($full, '.md')) {
            return '';
        }
        return $full;
    }

    public static function rel(string $file): string
    {
        return ltrim(substr($file, strlen(self::root())), '/');
    }

    /** Arvore para a tela: pastas dos atendentes e arquivos gerais. */
    public static function tree(int $me): array
    {
        $root = self::dir(self::root());
        self::userDir($me);
        $files = static function (string $dir): array {
            $out = [];
            foreach (glob($dir . '/*.md') ?: [] as $f) {
                $out[] = ['name' => basename($f, '.md'), 'rel' => self::rel($f), 'at' => date('d/m H:i', (int) filemtime($f))];
            }
            usort($out, static fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
            return $out;
        };
        $folders = [];
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            $id = is_file($d . '/.usuario') ? (int) trim((string) @file_get_contents($d . '/.usuario')) : 0;
            $folders[] = ['name' => basename($d), 'mine' => $id === $me, 'files' => $files($d)];
        }
        usort($folders, static fn ($a, $b) => [$a['mine'] ? 0 : 1, $a['name']] <=> [$b['mine'] ? 0 : 1, $b['name']]);
        return ['folders' => $folders, 'files' => $files($root)];
    }
}
