<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

/**
 * Anexos: o GLPI so aceita extensoes cadastradas em Tipos de documento, entao
 * .log, .txt de sistemas etc. eram recusados. Aqui entra um tipo com regra
 * (regex, suportada por Document::isValidDoc) que libera qualquer extensao,
 * menos as que executam codigo, e esses tipos perigosos ficam bloqueados.
 */
final class DocumentTypes
{
    private const MARK = 'doctypes_open_v1';
    private const SIZE_MARK = 'doc_max_size_v1';
    private const NAME = 'Outros arquivos (Ativa)';

    /** Extensoes que podem executar codigo no Windows ou no servidor. */
    public const BLOCKED = [
        'exe', 'com', 'scr', 'pif', 'bat', 'cmd', 'msi', 'msp', 'mst', 'dll', 'cpl', 'sys', 'drv', 'ocx',
        'ps1', 'psm1', 'psd1', 'ps1xml', 'vbs', 'vbe', 'js', 'jse', 'wsf', 'wsh', 'wsc', 'hta', 'jar',
        'reg', 'lnk', 'inf', 'scf', 'url', 'application', 'gadget', 'appx', 'msix', 'iso', 'img', 'vhd', 'vhdx',
        'sh', 'bash', 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'asp', 'aspx', 'jsp',
        'cgi', 'pl', 'py', 'pyc', 'rb', 'htaccess', 'html', 'htm', 'xhtml', 'shtml', 'svg', 'swf',
    ];

    /** Mesma lista em regex curta (a coluna ext tem 255 caracteres). */
    public const RULE = '/^(?!(?:exe|com|scr|pif|bat|cmd|ms[ipt]|dll|cpl|sys|drv|ocx|ps[dm]?1(xml)?|vb[se]|jse?|ws[fhc]|hta|jar|reg|lnk|inf|scf|url|appx?|msix|iso|img|vhdx?|sh|bash|ph(p\\d?|tml|ar)|aspx?|jsp|cgi|pl|pyc?|rb|htaccess|x?s?html?|svg|swf|gadget)$)[a-z0-9_-]{1,15}$/';

    /**
     * Limite geral dos anexos de 2 para 5 MB (1x). Depois disso vale o que estiver
     * em Configurar > Geral > Gestao; limite que ja era maior nao muda.
     */
    public static function raiseSizeOnce(): void
    {
        global $CFG_GLPI;
        if (!empty(\Config::getConfigurationValues('plugin:ativacentral', [self::SIZE_MARK])[self::SIZE_MARK])) {
            return;
        }
        if ((int) ($CFG_GLPI['document_max_size'] ?? 0) < 5) {
            \Config::setConfigurationValues('core', ['document_max_size' => 5]);
            $CFG_GLPI['document_max_size'] = 5;
        }
        \Config::setConfigurationValues('plugin:ativacentral', [self::SIZE_MARK => date('Y-m-d H:i:s')]);
    }

    public static function ensure(): void
    {
        global $DB;
        $cfg = \Config::getConfigurationValues('plugin:ativacentral', [self::MARK]);
        if (!empty($cfg[self::MARK])) {
            return;
        }
        $rule = self::RULE;
        $now = date('Y-m-d H:i:s');
        $row = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_documenttypes', 'WHERE' => ['name' => self::NAME], 'LIMIT' => 1])->current();
        if ($row) {
            $DB->update('glpi_documenttypes', ['ext' => $rule, 'is_uploadable' => 1, 'date_mod' => $now], ['id' => (int) $row['id']]);
        } else {
            $DB->insert('glpi_documenttypes', [
                'name' => self::NAME, 'ext' => $rule, 'icon' => '', 'mime' => 'application/octet-stream',
                'is_uploadable' => 1, 'date_mod' => $now, 'date_creation' => $now,
                'comment' => 'Libera qualquer extensão nos anexos, menos as que executam código. Criado pelo Ativa Central.',
            ]);
        }
        // Tipos perigosos ja cadastrados deixam de aceitar envio
        $DB->update('glpi_documenttypes', ['is_uploadable' => 0, 'date_mod' => $now], ['ext' => self::BLOCKED]);
        \Config::setConfigurationValues('plugin:ativacentral', [self::MARK => $now]);
    }
}
