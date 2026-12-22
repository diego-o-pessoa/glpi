<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

use GlpiPlugin\Ativacentral\Improvements;
use GlpiPlugin\Ativacentral\TicketCategories;
use GlpiPlugin\Ativacentral\TicketNumbers;
use Ticket;
use Toolbox;

/**
 * Artigo da base de conhecimento a partir do chamado finalizado. Quando alguem
 * do T.I. finaliza, o chamado entra na fila; a acao automatica Digest (a cada
 * 5 min) pede para a Janet ler o chamado e decidir se a solucao vale um artigo.
 * Se vale, ela propoe (artigo_criar) numa conversa nova de quem finalizou, com
 * aviso no sino: nada e publicado sem o clique da pessoa. Se nao vale, a
 * conversa some sem incomodar ninguem.
 */
final class Article
{
    /** Ferramentas da passada automatica (so leitura + a proposta). */
    public const TOOLS = ['ver_chamado', 'base_conhecimento', 'artigo_criar', 'artigo_completar'];

    private const PARALLEL = 2;

    /** Chamados avaliados por dia (segura o gasto numa finalizacao em massa). */
    private const PER_DAY = 40;

    /** Solucao curta ("feito", "resolvido por telefone") nao ensina nada. */
    private const MIN_SOLUTION = 60;

    /** Chamado parado na fila ha mais que isso nao e mais avaliado. */
    private const QUEUE_TTL = 86400;

    public static function onSolutionAdd(\ITILSolution $sol): void
    {
        try {
            if (($sol->fields['itemtype'] ?? '') !== 'Ticket' || !JanetConfig::article() || !JanetConfig::ready()) {
                return;
            }
            $uid = (int) ($sol->fields['users_id'] ?? 0);
            $id = (int) $sol->fields['items_id'];
            if ($uid <= 0 || !Digest::isRecipient($uid) || mb_strlen(Tools::text((string) $sol->fields['content'], 1000)) < self::MIN_SOLUTION) {
                return;
            }
            $t = new Ticket();
            if (!$t->getFromDB($id) || Improvements::isImprovement($id) || TicketCategories::split((int) $t->fields['itilcategories_id'])[0] === 'Administrativo') {
                return;
            }
            global $DB;
            Schema::ensure();
            if (countElementsInTable(Schema::ARTICLES, ['tickets_id' => $id]) > 0) {
                return;
            }
            $now = date('Y-m-d H:i:s');
            $DB->insert(Schema::ARTICLES, ['tickets_id' => $id, 'users_id' => $uid, 'status' => 'queued', 'date_creation' => $now, 'date_mod' => $now]);
        } catch (\Throwable $e) {
            // Nunca atrapalha a finalizacao do chamado
            Toolbox::logInFile('janetia', 'Artigo do chamado: ' . $e->getMessage() . "\n");
        }
    }

    /** Rodada da acao automatica: termina as que rodaram e comeca as da fila. */
    public static function tick(): int
    {
        try {
            return self::finish() + self::startQueued();
        } catch (\Throwable $e) {
            Toolbox::logInFile('janetia', 'Fila de artigos: ' . $e->getMessage() . "\n");
            return 0;
        }
    }

    private static function set(int $id, array $fields): void
    {
        global $DB;
        $DB->update(Schema::ARTICLES, $fields + ['date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
    }

    private static function startQueued(): int
    {
        global $DB;
        if (!JanetConfig::article() || !JanetConfig::ready()) {
            return 0;
        }
        $running = countElementsInTable(Schema::ARTICLES, ['status' => 'running']);
        $today = countElementsInTable(Schema::ARTICLES, ['jobs_id' => ['>', 0], 'date_mod' => ['>=', date('Y-m-d 00:00:00')]]);
        $n = 0;
        foreach ($DB->request(['FROM' => Schema::ARTICLES, 'WHERE' => ['status' => 'queued'], 'ORDER' => 'id', 'LIMIT' => 20]) as $r) {
            if ($running >= self::PARALLEL || $today >= self::PER_DAY) {
                break;
            }
            $id = (int) $r['id'];
            $uid = (int) $r['users_id'];
            $t = new Ticket();
            $limit = JanetConfig::limitDay();
            $profile = Digest::profileFor($uid);
            $skip = match (true) {
                strtotime((string) $r['date_creation']) < time() - self::QUEUE_TTL => 'ficou mais de um dia na fila',
                !$t->getFromDB((int) $r['tickets_id']) || (int) $t->fields['is_deleted'] === 1 => 'chamado excluído',
                (int) $t->fields['status'] < Ticket::SOLVED => 'chamado reaberto',
                $profile === null => 'quem finalizou não tem perfil do Super-Admin',
                $limit > 0 && Chat::spentToday($uid) >= $limit => 'limite de gasto do dia',
                default => '',
            };
            if ($skip !== '') {
                self::set($id, ['status' => 'skipped', 'note' => $skip]);
                continue;
            }
            self::set($id, ['status' => 'running']);
            try {
                $label = TicketNumbers::label((int) $t->getID());
                $job = Chat::startDigest($uid, $profile['id'], $profile['name'], $profile['admin'], 'Artigo do chamado ' . $label,
                    'Artigo a partir do chamado ' . $label, self::instruction(ltrim($label, '#')), JanetConfig::articleModel(), 'article', true);
                self::set($id, ['conversations_id' => $job['conversation'], 'jobs_id' => $job['job']]);
                $running++;
                $today++;
                $n++;
            } catch (\Throwable $e) {
                self::set($id, ['status' => 'error', 'note' => $e->getMessage()]);
            }
        }
        return $n;
    }

    private static function finish(): int
    {
        global $DB;
        Schema::ensure();
        $n = 0;
        foreach ($DB->request(['FROM' => Schema::ARTICLES, 'WHERE' => ['status' => 'running']]) as $r) {
            $id = (int) $r['id'];
            $uid = (int) $r['users_id'];
            $conv = (int) $r['conversations_id'];
            if ((int) $r['jobs_id'] <= 0) {
                if (strtotime((string) $r['date_mod']) < time() - 900) {
                    self::set($id, ['status' => 'error', 'note' => 'não começou']);
                }
                continue;
            }
            $res = Chat::poll($uid, (int) $r['jobs_id']);
            if (empty($res['done'])) {
                continue;
            }
            $act = $DB->request(['FROM' => Schema::ACTIONS, 'WHERE' => ['jobs_id' => (int) $r['jobs_id'], 'status' => 'pending', 'type' => ['article', 'articleadd']], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
            if (!$act) {
                $failed = ($res['status'] ?? '') !== 'done';
                $why = $failed ? (string) ($res['message']['meta']['error'] ?? $res['error'] ?? 'erro') : Tools::text((string) preg_replace(['/\[([^\]]+)\]\([^)]*\)/', '/[*`]+/'], ['$1', ''], (string) ($res['message']['content'] ?? '')), 300);
                self::set($id, ['status' => $failed ? 'error' : 'none', 'note' => $why, 'conversations_id' => 0]);
                // Sem artigo: a conversa (que ninguem viu) sai
                Chat::delete(0, $conv);
                continue;
            }
            $DB->update(Schema::CONVERSATIONS, ['users_id' => $uid, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $conv, 'users_id' => 0]);
            self::set($id, ['status' => 'proposed', 'note' => (string) $act['title']]);
            if (class_exists(\GlpiPlugin\Ativacentral\NotificationsMenu::class)) {
                \GlpiPlugin\Ativacentral\NotificationsMenu::pushFeed($uid, 'janet', $act['type'] === 'articleadd' ? 'A Janet sugere completar um artigo' : 'A Janet escreveu um artigo para você aprovar',
                    mb_substr((string) preg_replace('/^(Publicar artigo: |Completar o artigo )/', '', (string) $act['title']), 0, 200), JanetConfig::url('chat.php?c=' . $conv));
            }
            $n++;
        }
        return $n;
    }

    /** Ultimos chamados avaliados (tela de configuracao). @return list<array<string, string>> */
    public static function recent(): array
    {
        global $DB;
        Schema::ensure();
        $out = [];
        foreach ($DB->request(['FROM' => Schema::ARTICLES, 'ORDER' => 'id DESC', 'LIMIT' => 10]) as $r) {
            $state = ['queued' => 'na fila', 'running' => 'escrevendo…', 'proposed' => 'proposto', 'none' => 'não vale artigo', 'skipped' => 'pulado', 'error' => 'erro'][(string) $r['status']] ?? (string) $r['status'];
            if ($r['status'] === 'proposed') {
                $last = $DB->request(['SELECT' => ['status'], 'FROM' => Schema::ACTIONS, 'WHERE' => ['conversations_id' => (int) $r['conversations_id'], 'type' => ['article', 'articleadd']], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
                $state = ['done' => 'publicado', 'cancelled' => 'recusado'][(string) ($last['status'] ?? '')] ?? 'esperando aprovação';
            }
            $out[] = ['ticket' => TicketNumbers::label((int) $r['tickets_id']), 'url' => \GlpiPlugin\Ativacentral\TicketView::url((int) $r['tickets_id']),
                'who' => Tools::personName((int) $r['users_id']), 'state' => $state, 'note' => mb_substr((string) $r['note'], 0, 160)];
        }
        return $out;
    }

    private static function instruction(string $number): string
    {
        return "Finalizei o chamado #{$number}. Veja se a solução dele vale um artigo na base de conhecimento.\n\n"
            . "1. Abra o chamado com ver_chamado (numero {$number}) e leia a conversa e a solução.\n"
            . "2. Vale artigo só se: o problema pode acontecer de novo com outras pessoas, e a conversa mostra COMO foi resolvido, com passos que outra pessoa do T.I. consegue repetir (o que foi feito e em qual tela, rotina ou comando). "
            . "Não vale: pedido atendido sem passo a passo (acesso liberado, senha trocada, equipamento entregue), solução vaga (só 'corrigido', sem dizer onde), caso único, dúvida respondida em uma frase.\n"
            . "3. Se vale, procure em base_conhecimento o mesmo assunto. Já existe um que cobre: não proponha nada. Existe mas falta algo importante: use artigo_completar. Não existe: use artigo_criar com chamado = {$number}. Uma proposta só.\n"
            . "4. No artigo, escreva só o que está no chamado: não invente causa, passo, menu ou caminho que não apareça lá. "
            . "Nunca coloque nome de pessoa, e-mail, telefone, senha, IP, número de documento ou dado de cliente. Texto genérico, que sirva para qualquer caso igual.\n\n"
            . "Resposta final: se propôs, uma ou duas frases dizendo sobre o que é o artigo, que a pessoa pode publicar ou pedir ajuste pelo cartão. Não repita título, visibilidade nem conteúdo: o cartão já mostra. "
            . "Se não vale, uma frase curta com o motivo.";
    }
}
