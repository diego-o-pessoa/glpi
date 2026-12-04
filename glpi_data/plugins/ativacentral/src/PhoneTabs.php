<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Contract;
use Contract_Item;
use Infocom;
use Item_DeviceSimcard;
use Item_Line;
use Line;
use Phone;

/**
 * Tela do celular: gravacao das abas Chip e linha (linha e chip separados:
 * a linha pode ficar no telefone sem chip, por Item_Line), Compra e garantia
 * (Infocom) e Contratos (Contract_Item). POST tab_action.
 */
final class PhoneTabs
{
    /** Campos da aba Compra e garantia (Infocom). */
    public const DATES = ['order_date', 'buy_date', 'delivery_date', 'use_date', 'warranty_date', 'decommission_date'];

    /** @throws \InvalidArgumentException */
    public static function action(Phone $phone, array $post): string
    {
        $id = (int) $phone->getID();
        return match ((string) ($post['tab_action'] ?? '')) {
            'line_save'       => self::lineSave($id, $post),
            'line_remove'     => self::lineRemove($id, (int) ($post['line_id'] ?? 0)),
            'chip_save'       => self::chipSave($id, $post),
            'chip_remove'     => self::chipRemove($id, (int) ($post['chip_id'] ?? 0)),
            'finance_save'    => self::financeSave($phone, $post),
            'contract_link'   => self::contractLink($id, (int) ($post['contracts_id'] ?? 0)),
            'contract_unlink' => self::contractUnlink($id, (int) ($post['link_id'] ?? 0)),
            default           => throw new \InvalidArgumentException('Ação inválida.'),
        };
    }

    private static function str(array $post, string $key, int $max = 255): string
    {
        return mb_substr(trim((string) ($post[$key] ?? '')), 0, $max);
    }

    // ------------------------------------------------------------------
    // Linhas
    // ------------------------------------------------------------------

    /** Chips instalados no telefone. @return list<int> */
    private static function phoneChips(int $phoneId): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_items_devicesimcards', 'WHERE' => ['itemtype' => 'Phone', 'items_id' => $phoneId, 'is_deleted' => 0]]) as $r) {
            $out[] = (int) $r['id'];
        }
        return $out;
    }

    /** Liga a linha direto no telefone (sem chip). */
    private static function linkDirect(int $phoneId, int $lineId): void
    {
        global $DB;
        if (!countElementsInTable('glpi_items_lines', ['lines_id' => $lineId, 'itemtype' => 'Phone', 'items_id' => $phoneId])) {
            // Uma linha fica num telefone so
            $DB->delete('glpi_items_lines', ['lines_id' => $lineId, 'itemtype' => 'Phone']);
            (new Item_Line())->add(['lines_id' => $lineId, 'itemtype' => 'Phone', 'items_id' => $phoneId]);
        }
    }

    private static function unlinkDirect(int $phoneId, int $lineId): void
    {
        global $DB;
        $DB->delete('glpi_items_lines', ['lines_id' => $lineId, 'itemtype' => 'Phone', 'items_id' => $phoneId]);
    }

    /** Coloca a linha no chip do telefone (0 = sem chip, fica direto no telefone). */
    private static function placeLine(int $phoneId, int $lineId, int $chipId): void
    {
        $chips = self::phoneChips($phoneId);
        $sim = new Item_DeviceSimcard();
        // Tira a linha dos chips deste telefone que nao sao o escolhido
        foreach ($chips as $cid) {
            if ($cid !== $chipId && $sim->getFromDB($cid) && (int) $sim->fields['lines_id'] === $lineId) {
                $sim->update(['id' => $cid, 'lines_id' => 0]);
            }
        }
        if ($chipId > 0 && in_array($chipId, $chips, true)) {
            Telephony::detachLine($lineId, $chipId);
            $sim->update(['id' => $chipId, 'lines_id' => $lineId]);
            self::unlinkDirect($phoneId, $lineId);
            return;
        }
        self::linkDirect($phoneId, $lineId);
    }

    /** Nova linha, linha existente ou edicao (line_id). */
    private static function lineSave(int $phoneId, array $post): string
    {
        $lineId = (int) ($post['line_id'] ?? 0);
        $mode = (string) ($post['mode'] ?? 'new');
        $line = new Line();
        $operator = self::str($post, 'operator') !== '' ? self::str($post, 'operator') : self::str($post, 'operator_other');
        if ($lineId > 0 || $mode === 'new') {
            $number = self::str($post, 'number', 64);
            if ($number === '') {
                throw new \InvalidArgumentException('Informe o número da linha.');
            }
            $input = [
                'name'             => self::str($post, 'plan') !== '' ? self::str($post, 'plan') : Telephony::fmtNumber($number),
                'caller_num'       => Telephony::fmtNumber($number),
                'lineoperators_id' => Telephony::operatorId($operator, 0),
            ];
            if ($lineId > 0) {
                if (!$line->getFromDB($lineId) || !$line->can($lineId, UPDATE)) {
                    throw new \InvalidArgumentException('Linha não encontrada.');
                }
                $line->update(['id' => $lineId] + $input);
                $msg = 'Linha salva.';
            } else {
                if (!Line::canCreate()) {
                    throw new \InvalidArgumentException('Sem permissão para criar linha.');
                }
                $owner = new Phone();
                $lineId = Telephony::createLine($number, $operator, $owner->getFromDB($phoneId) ? (int) $owner->fields['users_id'] : 0);
                if ($lineId <= 0) {
                    throw new \InvalidArgumentException('Não foi possível criar a linha.');
                }
                $line->update(['id' => $lineId] + $input);
                $msg = 'Linha adicionada.';
            }
        } else {
            $lineId = (int) ($post['existing'] ?? 0);
            if ($lineId <= 0 || !$line->getFromDB($lineId)) {
                throw new \InvalidArgumentException('Escolha a linha.');
            }
            $msg = 'Linha adicionada.';
        }
        self::placeLine($phoneId, $lineId, (int) ($post['chip'] ?? 0));
        return $msg;
    }

    private static function lineRemove(int $phoneId, int $lineId): string
    {
        self::unlinkDirect($phoneId, $lineId);
        $sim = new Item_DeviceSimcard();
        foreach (self::phoneChips($phoneId) as $cid) {
            if ($sim->getFromDB($cid) && (int) $sim->fields['lines_id'] === $lineId) {
                $sim->update(['id' => $cid, 'lines_id' => 0]);
            }
        }
        return 'Linha tirada do celular (continua cadastrada).';
    }

    // ------------------------------------------------------------------
    // Chips
    // ------------------------------------------------------------------

    private static function chipSave(int $phoneId, array $post): string
    {
        $chipId = (int) ($post['chip_id'] ?? 0);
        $mode = (string) ($post['mode'] ?? 'new');
        $sim = new Item_DeviceSimcard();
        $fields = [
            'pin' => self::str($post, 'pin', 64),
            'puk' => self::str($post, 'puk', 64),
        ];
        if ($chipId > 0) {
            if (!$sim->getFromDB($chipId) || (int) $sim->fields['items_id'] !== $phoneId) {
                throw new \InvalidArgumentException('Chip não está neste celular.');
            }
            $iccid = preg_replace('/\s+/', '', self::str($post, 'iccid', 64)) ?? '';
            $sim->update(['id' => $chipId, 'serial' => $iccid] + $fields);
            $msg = 'Chip salvo.';
        } elseif ($mode === 'new') {
            $iccid = self::str($post, 'iccid', 64);
            if ($iccid === '') {
                throw new \InvalidArgumentException('Informe o ICCID do chip.');
            }
            $chipId = Telephony::createChip($iccid, 'Phone', $phoneId);
            $sim->update(['id' => $chipId] + $fields);
            $msg = 'Chip adicionado.';
        } else {
            $chipId = (int) ($post['existing'] ?? 0);
            if ($chipId <= 0 || !$sim->getFromDB($chipId)) {
                throw new \InvalidArgumentException('Escolha o chip.');
            }
            $sim->update(['id' => $chipId, 'itemtype' => 'Phone', 'items_id' => $phoneId]);
            $msg = 'Chip adicionado.';
        }
        // Linha do chip: 'keep', 0 ou id
        $line = (string) ($post['line'] ?? 'keep');
        if ($line !== 'keep') {
            $lineId = max(0, (int) $line);
            if ($lineId > 0) {
                Telephony::detachLine($lineId, $chipId);
                self::unlinkDirect($phoneId, $lineId);
            } elseif ($sim->getFromDB($chipId) && (int) $sim->fields['lines_id'] > 0) {
                // Linha sai do chip mas continua no celular
                self::linkDirect($phoneId, (int) $sim->fields['lines_id']);
            }
            $sim->update(['id' => $chipId, 'lines_id' => $lineId]);
        }
        return $msg;
    }

    private static function chipRemove(int $phoneId, int $chipId): string
    {
        $sim = new Item_DeviceSimcard();
        if ($chipId <= 0 || !$sim->getFromDB($chipId) || (int) $sim->fields['items_id'] !== $phoneId) {
            throw new \InvalidArgumentException('Chip não está neste celular.');
        }
        $sim->update(['id' => $chipId, 'items_id' => 0]);
        return 'Chip tirado do celular (continua cadastrado, com a linha dele).';
    }

    // ------------------------------------------------------------------
    // Compra e garantia
    // ------------------------------------------------------------------

    public static function parseMoney(string $raw): float
    {
        $raw = preg_replace('/[^\d,.\-]/', '', $raw) ?? '';
        if ($raw === '') {
            return 0.0;
        }
        if (str_contains($raw, ',')) {
            $raw = str_replace(['.', ','], ['', '.'], $raw);
        } elseif (substr_count($raw, '.') > 1) {
            $raw = str_replace('.', '', $raw);
        }
        return round((float) $raw, 2);
    }

    private static function financeSave(Phone $phone, array $post): string
    {
        $input = [
            'suppliers_id'      => max(0, (int) ($post['suppliers_id'] ?? 0)),
            'order_number'      => self::str($post, 'order_number'),
            'bill'              => self::str($post, 'bill'),
            'delivery_number'   => self::str($post, 'delivery_number'),
            'immo_number'       => self::str($post, 'immo_number'),
            'value'             => self::parseMoney((string) ($post['value'] ?? '')),
            'warranty_value'    => self::parseMoney((string) ($post['warranty_value'] ?? '')),
            'warranty_duration' => max(0, min(240, (int) ($post['warranty_duration'] ?? 0))),
            'warranty_info'     => self::str($post, 'warranty_info'),
            'comment'           => trim((string) ($post['comment'] ?? '')),
        ];
        foreach (self::DATES as $d) {
            $v = (string) ($post[$d] ?? '');
            $input[$d] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : 'NULL';
        }
        $info = new Infocom();
        if ($info->getFromDBforDevice('Phone', (int) $phone->getID())) {
            $info->update(['id' => (int) $info->getID()] + $input);
        } else {
            $info->add($input + ['itemtype' => 'Phone', 'items_id' => (int) $phone->getID(), 'entities_id' => (int) $phone->fields['entities_id'], 'is_recursive' => (int) $phone->fields['is_recursive']]);
        }
        return 'Compra e garantia salvas.';
    }

    // ------------------------------------------------------------------
    // Contratos
    // ------------------------------------------------------------------

    private static function contractLink(int $phoneId, int $contractId): string
    {
        $contract = new Contract();
        if ($contractId <= 0 || !$contract->getFromDB($contractId)) {
            throw new \InvalidArgumentException('Escolha o contrato.');
        }
        if (countElementsInTable('glpi_contracts_items', ['contracts_id' => $contractId, 'itemtype' => 'Phone', 'items_id' => $phoneId])) {
            return 'Contrato já estava ligado.';
        }
        if (!(new Contract_Item())->add(['contracts_id' => $contractId, 'itemtype' => 'Phone', 'items_id' => $phoneId])) {
            throw new \InvalidArgumentException('Não foi possível ligar o contrato (verifique o máximo de itens do contrato).');
        }
        return 'Contrato ligado ao celular.';
    }

    private static function contractUnlink(int $phoneId, int $linkId): string
    {
        $link = new Contract_Item();
        if ($linkId <= 0 || !$link->getFromDB($linkId) || (string) $link->fields['itemtype'] !== 'Phone' || (int) $link->fields['items_id'] !== $phoneId) {
            throw new \InvalidArgumentException('Ligação não encontrada.');
        }
        $link->delete(['id' => $linkId]);
        return 'Contrato desligado do celular.';
    }
}
