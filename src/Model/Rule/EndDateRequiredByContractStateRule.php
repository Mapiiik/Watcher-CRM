<?php
declare(strict_types=1);

namespace App\Model\Rule;

use App\Model\Table\ContractsTable;
use Cake\Datasource\EntityInterface;
use Cake\I18n\Date;
use Cake\ORM\Locator\LocatorAwareTrait;
use Closure;

/**
 * A record hung on a contract that has ended may not run on with no end of its own.
 *
 * The contract's state says whether its records are to end with it - billings and contract
 * versions with the termination of services, borrowed equipment with the uninstallation - and an
 * edit of the contract refuses one reaching on with no end. Left to that edit, the record would be
 * found only when somebody next corrects the contract's date, so it is refused where it is written.
 *
 * Only a record being written, or one whose end or contract is being changed, is asked: one kept
 * from before does not stand in the way of an unrelated edit of it. A record ending after the
 * contract is let through, because moving the contract's end later is done by moving its records
 * first.
 */
final class EndDateRequiredByContractStateRule
{
    use LocatorAwareTrait;

    /**
     * @param string $stateFlag Flag of the contract state asking the records to end with the contract.
     * @param string $contractDate Field of the contract holding the day it ended.
     * @param string $endField Field of the record holding its end.
     * @param \Closure(\Cake\I18n\Date): string $message Message for the day the contract ended.
     */
    public function __construct(
        private string $stateFlag,
        private string $contractDate,
        private string $endField,
        private Closure $message,
    ) {
    }

    /**
     * @param \Cake\Datasource\EntityInterface $entity The record being saved.
     * @param array<string, mixed> $options Options the rules checker was given.
     * @return string|bool
     */
    public function __invoke(EntityInterface $entity, array $options): string|bool
    {
        if ($entity->get($this->endField) !== null) {
            return true;
        }

        if (!$entity->isNew() && !$entity->isDirty($this->endField) && !$entity->isDirty('contract_id')) {
            return true;
        }

        $contractId = $entity->get('contract_id');
        if (!is_string($contractId) || $contractId === '') {
            return true;
        }

        /** @var \App\Model\Entity\Contract|null $contract */
        $contract = $this->fetchTable(ContractsTable::class)->find()
            ->contain(['ContractStates'])
            ->where(['Contracts.id' => $contractId])
            ->first();

        // a contract that is not there is for existsIn to report
        if ($contract === null) {
            return true;
        }

        $ended = $contract->get($this->contractDate);
        if (!$ended instanceof Date || !$contract->contract_state->get($this->stateFlag)) {
            return true;
        }

        return ($this->message)($ended);
    }
}
