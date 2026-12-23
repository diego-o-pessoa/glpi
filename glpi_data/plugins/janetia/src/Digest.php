<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

use Config;
use CronTask;
use Toolbox;

/**
 * Resumos automaticos da Janet (etapa 4): de segunda a sexta, no horario
 * configurado, a Janet monta para cada pessoa do T.I. o resumo da manha (o que
 * tem para hoje) e o do fim do dia (o que foi feito, o que ficou parado e o
 * que vence amanha). Cada resumo e uma conversa nova da pessoa, feita com as
 * mesmas ferramentas e o perfil dela; quando fica pronto chega no sino (e no
 * Windows, pelo Ativa Guardian ou pelo Ativa Atendimento) e a pessoa pode
 * continuar a conversa dali.
 */
final class Digest
{
    private const CRON_KEY = 'digest_cron_v1';

    /** Janela depois da hora marcada em que ainda vale mandar (cron parado nao manda resumo velho). */
    private const WINDOW = 3 * 3600;

    /** Resumos rodando ao mesmo tempo (cada um abre a CLI do Claude). */
    private const PARALLEL = 3;

    public const KINDS = [
        'morning' => ['Resumo da manhã', 'Seu resumo da manhã está pronto'],
        'evening' => ['Resumo do fim do dia', 'Seu resumo do fim do dia está pronto'],
    ];

    public static function ensureCron(): void
    {
        $cfg = Config::getConfigurationValues(JanetConfig::CONTEXT, [self::CRON_KEY]);
        if (!empty($cfg[self::CRON_KEY])) {
            return;
        }
        try {
            CronTask::register(self::class, 'Digest', 5 * MINUTE_TIMESTAMP, [
                'state'   => CronTask::STATE_WAITING,
                'comment' => 'Janet IA - resumo da manhã e do fim do dia do T.I.',
            ]);
            Config::setConfigurationValues(JanetConfig::CONTEXT, [self::CRON_KEY => '1']);
        } catch (\Throwable $e) {
            Toolbox::logInFile('janetia', 'Registro da ação Digest: ' . $e->getMessage() . "\n");
        }
    }

    public static function cronInfo(string $name): array
    {
        return $name === 'Digest' ? ['description' => 'Janet IA: resumos da manhã e do fim do dia e artigos dos chamados finalizados'] : [];
    }

    /** 1 = mandou ou comecou algum resumo, 0 = nada a fazer. */
    public static function cronDigest(CronTask $task): int
    {
        Schema::ensure();
        $did = self::finish() + Article::tick() + Triage::tick();
        if (!JanetConfig::ready()) {
            return $did > 0 ? 1 : 0;
        }
        $w = (int) date('N');
        if ($w <= 5) {
            foreach (array_keys(self::KINDS) as $kind) {
                $at = JanetConfig::digestTime($kind);
                if ($at === '') {
                    continue;
                }
                $start = strtotime(date('Y-m-d') . ' ' . $at . ':00');
                if (time() < $start || time() > $start + self::WINDOW) {
                    continue;
                }
                foreach (self::recipients() as $uid) {
                    if (self::running() >= self::PARALLEL) {
                        break 2;
                    }
                    if (self::has($uid, $kind)) {
                        continue;
                    }
                    try {
                        self::start($uid, $kind);
                        $did++;
                    } catch (\Throwable $e) {
                        Toolbox::logInFile('janetia', 'Resumo ' . $kind . ' de ' . $uid . ': ' . $e->getMessage() . "\n");
                    }
                }
            }
        }
        $task->addVolume($did);
        return $did > 0 ? 1 : 0;
    }

    /**
     * Quem recebe: o setor do T.I. (o das melhorias em Gestores) e os gestores
     * dele, ativos, menos quem desligou os resumos no painel "O que eu sei".
     *
     * @return list<int>
     */
    public static function recipients(): array
    {
        global $DB;
        if (!class_exists(\GlpiPlugin\Ativacentral\Managers::class)) {
            return [];
        }
        $ids = array_values(array_unique(array_merge(
            \GlpiPlugin\Ativacentral\Managers::improvementTeam(),
            \GlpiPlugin\Ativacentral\Managers::improvementApprovers()
        )));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_users', 'WHERE' => ['id' => $ids, 'is_active' => 1, 'is_deleted' => 0], 'ORDER' => 'id']) as $r) {
            if (self::enabledFor((int) $r['id'])) {
                $out[] = (int) $r['id'];
            }
        }
        return $out;
    }

    public static function enabledFor(int $uid): bool
    {
        $k = 'digest_off_' . $uid;
        return empty(Config::getConfigurationValues(JanetConfig::CONTEXT, [$k])[$k]);
    }

    public static function setEnabled(int $uid, bool $on): void
    {
        Config::setConfigurationValues(JanetConfig::CONTEXT, ['digest_off_' . $uid => $on ? '' : '1']);
    }

    /** A pessoa esta entre quem recebe (setor do T.I. ou gestor dele)? */
    public static function isRecipient(int $uid): bool
    {
        if (!class_exists(\GlpiPlugin\Ativacentral\Managers::class)) {
            return false;
        }
        return in_array($uid, array_merge(\GlpiPlugin\Ativacentral\Managers::improvementTeam(), \GlpiPlugin\Ativacentral\Managers::improvementApprovers()), true);
    }

    private static function has(int $uid, string $kind): bool
    {
        global $DB;
        return (bool) $DB->request(['COUNT' => 'n', 'FROM' => Schema::DIGESTS, 'WHERE' => ['users_id' => $uid, 'day' => date('Y-m-d'), 'kind' => $kind]])->current()['n'];
    }

    private static function running(): int
    {
        global $DB;
        return (int) $DB->request(['COUNT' => 'n', 'FROM' => Schema::DIGESTS, 'WHERE' => ['status' => 'running']])->current()['n'];
    }

    /**
     * Perfil central com que a Janet consulta pela pessoa: o padrao dela se for
     * central, senao o que ve todos os chamados, senao o primeiro central.
     *
     * @return array{id:int, name:string, admin:bool}|null
     */
    public static function profileFor(int $uid): ?array
    {
        global $DB;
        $default = (int) ($DB->request(['SELECT' => ['profiles_id'], 'FROM' => 'glpi_users', 'WHERE' => ['id' => $uid]])->current()['profiles_id'] ?? 0);
        $best = null;
        $bestScore = -1;
        foreach ($DB->request([
            'SELECT'    => ['p.id', 'p.name', 'r.rights AS ticket', 'c.rights AS config'],
            'DISTINCT'  => true,
            'FROM'      => 'glpi_profiles_users AS pu',
            'INNER JOIN' => ['glpi_profiles AS p' => ['ON' => ['p' => 'id', 'pu' => 'profiles_id']]],
            'LEFT JOIN' => [
                'glpi_profilerights AS r' => ['ON' => ['p' => 'id', 'r' => 'profiles_id', ['AND' => ['r.name' => 'ticket']]]],
                'glpi_profilerights AS c' => ['ON' => ['p' => 'id', 'c' => 'profiles_id', ['AND' => ['c.name' => 'config']]]],
            ],
            'WHERE'     => ['pu.users_id' => $uid, 'p.interface' => 'central'],
            'ORDER'     => 'p.id ASC',
        ]) as $r) {
            $id = (int) $r['id'];
            $score = ($id === $default ? 4 : 0) + ((((int) ($r['ticket'] ?? 0)) & \Ticket::READALL) !== 0 ? 2 : 0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = ['id' => $id, 'name' => (string) $r['name'], 'admin' => (((int) ($r['config'] ?? 0)) & UPDATE) !== 0];
            }
        }
        return $best;
    }

    /**
     * Comeca o resumo de uma pessoa agora (acao automatica ou "Mandar agora"
     * da configuracao). Grava a linha antes para nao repetir no mesmo dia.
     */
    public static function start(int $uid, string $kind, bool $again = false): int
    {
        global $DB;
        Schema::ensure();
        if (!isset(self::KINDS[$kind])) {
            throw new \InvalidArgumentException('Tipo de resumo inválido.');
        }
        $profile = self::profileFor($uid);
        if ($profile === null) {
            throw new \RuntimeException('A pessoa não tem perfil do Super-Admin.');
        }
        $day = date('Y-m-d');
        if ($again) {
            $DB->delete(Schema::DIGESTS, ['users_id' => $uid, 'day' => $day, 'kind' => $kind]);
        } elseif (self::has($uid, $kind)) {
            throw new \RuntimeException('Resumo já feito hoje.');
        }
        $DB->insert(Schema::DIGESTS, ['users_id' => $uid, 'day' => $day, 'kind' => $kind, 'status' => 'running', 'date_creation' => date('Y-m-d H:i:s')]);
        $rowId = (int) $DB->insertId();
        if ($rowId <= 0) {
            throw new \RuntimeException('Resumo já feito hoje.');
        }
        $limit = JanetConfig::limitDay();
        if ($limit > 0 && Chat::spentToday($uid) >= $limit) {
            $DB->update(Schema::DIGESTS, ['status' => 'skipped', 'error' => 'limite de gasto do dia'], ['id' => $rowId]);
            return 0;
        }
        [$label, ] = self::KINDS[$kind];
        try {
            $r = Chat::startDigest($uid, $profile['id'], $profile['name'], $profile['admin'],
                $label . ' · ' . date('d/m'), $label, self::instruction($kind), JanetConfig::digestModel());
        } catch (\Throwable $e) {
            $DB->update(Schema::DIGESTS, ['status' => 'error', 'error' => $e->getMessage()], ['id' => $rowId]);
            throw $e;
        }
        $DB->update(Schema::DIGESTS, ['conversations_id' => $r['conversation'], 'jobs_id' => $r['job']], ['id' => $rowId]);
        return $r['conversation'];
    }

    /** Termina os resumos que acabaram de rodar e avisa no sino. */
    private static function finish(): int
    {
        global $DB;
        $n = 0;
        foreach ($DB->request(['FROM' => Schema::DIGESTS, 'WHERE' => ['status' => 'running']]) as $d) {
            $uid = (int) $d['users_id'];
            $job = (int) $d['jobs_id'];
            if ($job <= 0) {
                // Comecou e nao chegou a criar o job ha mais de 15 min: falhou
                if (strtotime((string) $d['date_creation']) < time() - 900) {
                    $DB->update(Schema::DIGESTS, ['status' => 'error', 'error' => 'não começou'], ['id' => (int) $d['id']]);
                }
                continue;
            }
            try {
                $res = Chat::poll($uid, $job);
            } catch (\Throwable $e) {
                $DB->update(Schema::DIGESTS, ['status' => 'error', 'error' => $e->getMessage()], ['id' => (int) $d['id']]);
                continue;
            }
            if (empty($res['done'])) {
                continue;
            }
            $ok = ($res['status'] ?? '') === 'done';
            $DB->update(Schema::DIGESTS, ['status' => $ok ? 'done' : 'error', 'error' => $ok ? null : (string) ($res['message']['meta']['error'] ?? $res['error'] ?? 'erro'),
                'date_sent' => $ok ? date('Y-m-d H:i:s') : null], ['id' => (int) $d['id']]);
            if ($ok) {
                self::notify($uid, (string) $d['kind'], (int) $d['conversations_id'], (string) ($res['message']['content'] ?? ''));
                $n++;
            }
        }
        return $n;
    }

    /** Aviso no sino (e no Windows) com a primeira linha util do resumo. */
    private static function notify(int $uid, string $kind, int $conversationId, string $text): void
    {
        if (!class_exists(\GlpiPlugin\Ativacentral\NotificationsMenu::class)) {
            return;
        }
        $sub = '';
        $lines = array_values(array_filter(array_map(
            static fn ($l) => trim((string) preg_replace(['/\[([^\]]+)\]\([^)]*\)/', '/[*_`>|]+/', '/^(#+|[-•])\s*/u'], ['$1', '', ''], (string) $l)),
            preg_split('/\R/', $text) ?: []
        ), static fn ($l) => $l !== ''));
        foreach ($lines as $i => $line) {
            // Pula a saudacao e as secoes vazias ("Vencem hoje: nada.")
            if (mb_strlen($line) < 6 || preg_match('/^(bom dia|boa tarde|boa noite|ol[áa])\b/iu', $line) || preg_match('/^(nada|nenhum[a]?)\b/iu', $line) || preg_match('/:\s*(nada|nenhum[a]?)\b[^:]*$/iu', $line)) {
                continue;
            }
            // Titulo da secao sozinho: junta com o primeiro item
            if (!str_contains($line, ':') && mb_strlen($line) <= 40 && isset($lines[$i + 1])) {
                $line .= ': ' . $lines[$i + 1];
            }
            $sub = rtrim($line, ':');
            break;
        }
        \GlpiPlugin\Ativacentral\NotificationsMenu::pushFeed($uid, 'janet', self::KINDS[$kind][1] ?? 'Resumo da Janet',
            mb_substr($sub, 0, 200), JanetConfig::url('chat.php?c=' . $conversationId));
    }

    /** Situacao de hoje por pessoa (tela de configuracao). @return list<array<string, mixed>> */
    public static function today(): array
    {
        global $DB;
        Schema::ensure();
        $rows = [];
        foreach ($DB->request(['FROM' => Schema::DIGESTS, 'WHERE' => ['day' => date('Y-m-d')]]) as $d) {
            $rows[(int) $d['users_id']][(string) $d['kind']] = $d;
        }
        $out = [];
        $ids = array_values(array_unique(array_merge(self::recipients(), array_keys($rows))));
        foreach ($ids as $uid) {
            $state = static function (?array $d): string {
                if ($d === null) {
                    return '—';
                }
                return match ((string) $d['status']) {
                    'done'    => 'enviado ' . date('H:i', strtotime((string) $d['date_sent'])),
                    'running' => 'montando…',
                    'skipped' => 'pulado (' . $d['error'] . ')',
                    default   => 'erro: ' . mb_substr((string) $d['error'], 0, 120),
                };
            };
            $out[] = ['id' => $uid, 'name' => Tools::personName($uid), 'on' => self::enabledFor($uid),
                'morning' => $state($rows[$uid]['morning'] ?? null), 'evening' => $state($rows[$uid]['evening'] ?? null)];
        }
        usort($out, static fn ($a, $b) => strcmp($a['name'], $b['name']));
        return $out;
    }

    /** O que a Janet recebe como pedido (a pessoa ve so a etiqueta). */
    private static function instruction(string $kind): string
    {
        $common = "\n\nRegras deste resumo:\n"
            . "- É um resumo automático: não proponha ações (nada de chamado_* ou tarefa_criar) e não faça perguntas no fim.\n"
            . "- Curto: cabe numa tela. Use títulos em negrito curtos e listas; cada chamado, melhoria ou tarefa com o link dele.\n"
            . "- Chamados e melhorias sempre separados: conte e liste cada um à parte, nunca some os dois.\n"
            . "- Seção sem nada: não escreva nem o título dela. Se não houver nada em lugar nenhum, diga isso em uma frase positiva.\n"
            . "- Não repita números de outras seções nem explique de onde vieram os dados.\n";
        if ($kind === 'evening') {
            return "Monte o meu resumo do fim do dia de hoje. Use a ferramenta meu_dia e, se precisar, aprovacoes_pendentes.\n"
                . "Ordem: 1) uma frase de abertura com o que eu entreguei hoje (resolvidos, respostas, tarefas concluídas); "
                . "2) **Ficou parado com você** (os mais antigos primeiro, no máximo 5, com há quantos dias estão parados); "
                . "3) **Vence amanhã**; 4) **Esperando sua aprovação**, se houver; "
                . "5) termine com **Para amanhã cedo:** 1 a 3 itens mais urgentes."
                . $common;
        }
        return "Monte o meu resumo da manhã de hoje. Use a ferramenta meu_resumo e, se precisar, buscar_chamados, buscar_tarefas e aprovacoes_pendentes.\n"
            . "Ordem: 1) uma saudação curta com o meu primeiro nome e o dia da semana; "
            . "2) **Atrasados com você** e **Vencem hoje** (chamados, melhorias e tarefas de projeto); "
            . "3) **Fila sem responsável** (quantos e os mais antigos, no máximo 5); "
            . "4) **Esperando sua aprovação**, se houver; "
            . "5) termine com **Por onde começar:** 1 a 3 itens, os mais urgentes primeiro, com o motivo em poucas palavras."
            . $common;
    }
}
