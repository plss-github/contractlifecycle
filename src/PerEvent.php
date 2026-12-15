<?php

namespace GlpiPlugin\Contractlifecycle;

use Contract;
use Entity;
use Session;
use Ticket;

/**
 * Per-Event: chamado sem contrato numa categoria elegível (raiz IT Support) não pede aprovação.
 * Quando o chamado é solucionado, o plugin cria o contrato Per-Event da entidade (vigência base global,
 * tabela vigente) — ou reaproveita o que já cobre a categoria — e vincula o chamado, o que debita as horas.
 */
class PerEvent
{
    /** Chamado passou a Solucionado (ou foi direto a Fechado) sem contrato: gera o contrato Per-Event. */
    public static function ticketSolved(Ticket $ticket): void
    {
        $id = (int) $ticket->getID();
        $state = TicketState::get($id);
        if ($state['status'] === TicketState::STATUS_LINKED
            || !Matcher::needsPerEvent((int) $ticket->fields['itilcategories_id'])) {
            return;
        }
        $contracts_id = Matcher::find((int) $ticket->fields['entities_id'], (int) $ticket->fields['itilcategories_id']);
        if ($contracts_id <= 0) {
            $contracts_id = self::createContract($ticket);
        }
        if ($contracts_id <= 0) {
            return;
        }
        TicketState::link($id, $contracts_id, TicketState::MODE_PEREVENT);
        Ledger::resyncTicket($id);
        if (Session::getLoginUserID()) {
            Session::addMessageAfterRedirect(
                __('Chamado solucionado sem contrato: contrato Per-Event gerado e vinculado.', 'contractlifecycle'),
                false,
                INFO
            );
        }
    }

    public static function createContract(Ticket $ticket): int
    {
        $global = Settings::global();
        $entities_id = (int) $ticket->fields['entities_id'];
        $today = Helpers::today();
        $end = (new \DateTime($today))->modify('+' . max(1, (int) $global['perevent_duration_days']) . ' days')->format('Y-m-d');

        $contract = new Contract();
        $contracts_id = (int) $contract->add([
            'name'             => sprintf('PER-EVENT - %s - %s', Entity::getById($entities_id)?->getName() ?? $entities_id, \Html::convDate($today)),
            'entities_id'      => $entities_id,
            'is_recursive'     => 0,
            'contracttypes_id' => (int) $global['perevent_contracttypes_id'],
            'begin_date'       => $today,
            'duration'         => 0,
            'comment'          => sprintf(__('Criado pela solução Per-Event do chamado #%d.', 'contractlifecycle'), $ticket->getID()),
        ]);
        ContractData::upsert($contracts_id, [
            'end_date'                          => $end,
            'plugin_contractlifecycle_rates_id' => Rate::currentId(),
            'tickets_id_origin'                 => (int) $ticket->getID(),
        ]);
        return $contracts_id;
    }
}
