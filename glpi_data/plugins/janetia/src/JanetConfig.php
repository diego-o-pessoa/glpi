<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

use Config;
use GLPIKey;
use Session;
use Throwable;

/**
 * Configuracao da Janet IA (glpi_configs, contexto plugin:janetia).
 * Token da conta e chave da API ficam criptografados pelo GLPI (secure config)
 * e so vao para a CLI como variavel de ambiente na hora de rodar.
 */
final class JanetConfig
{
    public const CONTEXT = 'plugin:janetia';

    public const SECRETS = ['oauth_token', 'api_key'];

    public const DEFAULTS = [
        // token = CLAUDE_CODE_OAUTH_TOKEN (claude setup-token), apikey = ANTHROPIC_API_KEY,
        // login = credenciais do "claude auth login" feito no terminal do container
        'auth_mode'   => 'token',
        'oauth_token' => '',
        'api_key'     => '',
        'model'       => 'claude-opus-5-5',
        'effort'      => 'medium',
        // Etapa 2: subagentes e aprendizado (modelo mais barato) e limites de gasto
        'sub_model'      => 'claude-haiku-5-5',
        'subagents'      => '1',
        'learn'          => '1',
        'limit_question' => '1',
        'limit_day'      => '10',
        // Etapa 4: resumos automaticos (hora HH:MM, vazio = desligado) e o modelo deles
        'digest_morning' => '08:00',
        'digest_evening' => '17:30',
        'digest_model'   => 'claude-haiku-5-5',
        // Artigo da base de conhecimento a partir do chamado finalizado
        'article'        => '1',
        'article_model'  => 'claude-haiku-5-5',
        'triage'         => '1',
        'triage_model'   => 'claude-haiku-5-5',
        // Chat (navegador e Ativa Atendimento): desligado, a Janet aparece so com os botoes
        'chat'           => '0',
        // O que ela faz sozinha (resumos do dia, artigos, triagem): desligado, so trabalha quando clicam
        'auto'           => '0',
        // Validacao da 1a resposta: ai = avalia antes do envio, notice = so o aviso fixo, off = desligada
        'reply_mode'     => 'ai',
        'reply_model'    => 'claude-haiku-5-5',
        'reply_limit'    => '10',
    ];

    /** Modelos oferecidos (id => [nome, observacao]). */
    public const MODELS = [
        'claude-opus-5-5'   => ['Claude Opus 5.5', 'Padrão. Melhor equilíbrio entre qualidade e custo.'],
        'claude-sonnet-5-5' => ['Claude Sonnet 5.5', 'Mais rápido e mais barato, bom para o dia a dia.'],
        'claude-haiku-5-5'  => ['Claude Haiku 5.5', 'O mais rápido e barato, para perguntas simples.'],
        'claude-fable-5-2'  => ['Claude Fable 5.2', 'O mais capaz, para tarefas difíceis (mais caro).'],
        'claude-opus-5'     => ['Claude Opus 5', 'Geração anterior.'],
        'claude-sonnet-5'   => ['Claude Sonnet 5', 'Geração anterior.'],
        'claude-opus-4-8'   => ['Claude Opus 4.8', 'Geração anterior.'],
        'claude-haiku-4-5'  => ['Claude Haiku 4.5', 'Geração anterior (não aceita esforço).'],
    ];

    /** Niveis de esforco (--effort). */
    public const EFFORTS = [
        'low'    => ['Baixo', 'Respostas rápidas e curtas.'],
        'medium' => ['Médio', 'Padrão do Opus 5.5 e do Haiku 5.5.'],
        'high'   => ['Alto', 'Pensa mais antes de responder.'],
        'xhigh'  => ['Muito alto', 'Para tarefas longas e complexas.'],
        'max'    => ['Máximo', 'O mais cuidadoso, mais lento e mais caro.'],
    ];

    /** Modelos que nao aceitam --effort. */
    public const NO_EFFORT = ['claude-haiku-4-5'];

    public static function get(string $key): string
    {
        $values = Config::getConfigurationValues(self::CONTEXT, [$key]);
        $value = $values[$key] ?? null;
        // Hora vazia guardada = resumo desligado (nao volta para o padrao)
        if ($value === '' && in_array($key, ['digest_morning', 'digest_evening'], true)) {
            return '';
        }
        if ($value === null || $value === '') {
            return (string) (self::DEFAULTS[$key] ?? '');
        }
        if (in_array($key, self::SECRETS, true)) {
            try {
                return (string) (new GLPIKey())->decrypt((string) $value);
            } catch (Throwable) {
                return '';
            }
        }
        return (string) $value;
    }

    /** @param array<string, mixed> $values */
    public static function set(array $values): void
    {
        $out = [];
        foreach ($values as $k => $v) {
            if (array_key_exists($k, self::DEFAULTS) && is_scalar($v)) {
                $out[$k] = trim((string) $v);
            }
        }
        if (isset($out['model']) && !isset(self::MODELS[$out['model']])) {
            unset($out['model']);
        }
        if (isset($out['effort']) && !isset(self::EFFORTS[$out['effort']])) {
            unset($out['effort']);
        }
        if (isset($out['sub_model']) && !isset(self::MODELS[$out['sub_model']])) {
            unset($out['sub_model']);
        }
        if (isset($out['digest_model']) && !isset(self::MODELS[$out['digest_model']])) {
            unset($out['digest_model']);
        }
        if (isset($out['article_model']) && !isset(self::MODELS[$out['article_model']])) {
            unset($out['article_model']);
        }
        if (isset($out['triage_model']) && !isset(self::MODELS[$out['triage_model']])) {
            unset($out['triage_model']);
        }
        if (isset($out['reply_model']) && !isset(self::MODELS[$out['reply_model']])) {
            unset($out['reply_model']);
        }
        if (isset($out['reply_mode']) && !in_array($out['reply_mode'], ['ai', 'notice', 'off'], true)) {
            unset($out['reply_mode']);
        }
        // Limite do mes sempre maior que zero: aqui nao existe "sem limite"
        if (isset($out['reply_limit'])) {
            $n = round((float) str_replace(',', '.', $out['reply_limit']), 2);
            if ($n > 0) {
                $out['reply_limit'] = (string) $n;
            } else {
                unset($out['reply_limit']);
            }
        }
        foreach (['digest_morning', 'digest_evening'] as $k) {
            if (isset($out[$k]) && $out[$k] !== '') {
                if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $out[$k], $hm)) {
                    unset($out[$k]);
                    continue;
                }
                $out[$k] = sprintf('%02d:%02d', (int) $hm[1], (int) $hm[2]);
            }
        }
        foreach (['subagents', 'learn', 'article', 'triage', 'chat', 'auto'] as $k) {
            if (isset($out[$k])) {
                $out[$k] = $out[$k] === '1' ? '1' : '0';
            }
        }
        foreach (['limit_question', 'limit_day'] as $k) {
            if (isset($out[$k])) {
                $n = (float) str_replace(',', '.', $out[$k]);
                $out[$k] = (string) max(0, round($n, 2));
            }
        }
        if (isset($out['auth_mode']) && !in_array($out['auth_mode'], ['token', 'apikey', 'login'], true)) {
            unset($out['auth_mode']);
        }
        // Token/chave vazio no formulario = manter o atual
        foreach (self::SECRETS as $k) {
            if (($out[$k] ?? '') === '') {
                unset($out[$k]);
            }
        }
        if ($out !== []) {
            Config::setConfigurationValues(self::CONTEXT, $out);
        }
    }

    /** Apaga o token e a chave guardados. */
    public static function forget(): void
    {
        Config::deleteConfigurationValues(self::CONTEXT, self::SECRETS);
    }

    public static function model(): string
    {
        $m = self::get('model');
        return isset(self::MODELS[$m]) ? $m : self::DEFAULTS['model'];
    }

    public static function effort(): string
    {
        $e = self::get('effort');
        return isset(self::EFFORTS[$e]) ? $e : self::DEFAULTS['effort'];
    }

    /** Modelo dos subagentes e do aprendizado. */
    public static function subModel(): string
    {
        $m = self::get('sub_model');
        return isset(self::MODELS[$m]) ? $m : self::DEFAULTS['sub_model'];
    }

    /** Modelo dos resumos automaticos (manha e fim do dia). */
    public static function digestModel(): string
    {
        $m = self::get('digest_model');
        return isset(self::MODELS[$m]) ? $m : self::DEFAULTS['digest_model'];
    }

    /** Propor artigo quando um chamado e finalizado? */
    public static function article(): bool
    {
        return self::auto() && self::get('article') === '1';
    }

    public static function articleModel(): string
    {
        $m = self::get('article_model');
        return isset(self::MODELS[$m]) ? $m : self::DEFAULTS['article_model'];
    }

    /** Sugerir responsavel, categoria e prioridade nos chamados novos? */
    public static function triage(): bool
    {
        return self::auto() && self::get('triage') === '1';
    }

    public static function triageModel(): string
    {
        $m = self::get('triage_model');
        return isset(self::MODELS[$m]) ? $m : self::DEFAULTS['triage_model'];
    }

    /** Validacao da 1a resposta: ai, notice ou off (nao depende do trabalho automatico). */
    public static function replyMode(): string
    {
        return self::get('reply_mode');
    }

    public static function replyModel(): string
    {
        $m = self::get('reply_model');
        return isset(self::MODELS[$m]) ? $m : self::DEFAULTS['reply_model'];
    }

    /** Limite de gasto da validacao por mes, em US$. */
    public static function replyLimit(): float
    {
        return (float) self::get('reply_limit') ?: (float) self::DEFAULTS['reply_limit'];
    }

    /** Hora do resumo (HH:MM) ou '' = desligado. */
    public static function digestTime(string $kind): string
    {
        if (!self::auto()) {
            return '';
        }
        $t = self::get($kind === 'evening' ? 'digest_evening' : 'digest_morning');
        return preg_match('/^\d{2}:\d{2}$/', $t) ? $t : '';
    }

    public static function subagents(): bool
    {
        return self::get('subagents') === '1';
    }

    public static function learn(): bool
    {
        return self::get('learn') === '1';
    }

    /** Limite de gasto por pergunta em US$ (0 = sem limite). */
    public static function limitQuestion(): float
    {
        return max(0.0, (float) self::get('limit_question'));
    }

    /** Limite de gasto por pessoa por dia em US$ (0 = sem limite). */
    public static function limitDay(): float
    {
        return max(0.0, (float) self::get('limit_day'));
    }

    /** Trabalha sozinha? Desligado, a IA so roda quando alguem clica (Status Report). */
    public static function auto(): bool
    {
        return self::get('auto') === '1';
    }

    /** Chat ligado? Desligado, fica so a tela de botoes (Status Report). */
    public static function chat(): bool
    {
        return self::get('chat') === '1';
    }

    /** Tela que o menu abre. */
    public static function home(): string
    {
        return self::url(self::chat() ? 'chat.php' : 'report.php');
    }

    public static function canConfigure(): bool
    {
        return (bool) Session::haveRight('config', UPDATE);
    }

    /** Quem conversa com a Janet IA: o T.I. (setor das melhorias) e quem configura o GLPI. */
    public static function canUse(): bool
    {
        if ((bool) Session::haveRight('config', UPDATE)) {
            return true;
        }
        return class_exists(\GlpiPlugin\Ativacentral\Vault::class) && \GlpiPlugin\Ativacentral\Vault::isTI();
    }

    /** Quem mexe no conhecimento geral (vale para todos). */
    public static function canManage(): bool
    {
        return self::canUse();
    }

    /** CLI instalada e conta configurada (token, chave ou login). */
    public static function ready(): bool
    {
        if (!Cli::installed()) {
            return false;
        }
        $mode = self::get('auth_mode');
        return $mode === 'login' || ($mode === 'token' && self::get('oauth_token') !== '') || ($mode === 'apikey' && self::get('api_key') !== '');
    }

    public static function url(string $page): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . '/plugins/janetia/front/' . $page;
    }
}
