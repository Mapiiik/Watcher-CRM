<?php
declare(strict_types=1);

namespace App\Controller;

use App\Contracts\Proposal\ContractProposalViewData;
use App\Model\Entity\CustomerProposal;
use App\Model\Enum\CustomerProposalPurpose;
use App\Model\Enum\DocumentsDeliveryType;
use App\Model\Enum\ProposalStep;
use App\Model\Table\BillingsTable;
use App\Proposals\TakingBackTheSending;
use App\Proposals\WholeProposal;
use App\Service\CustomerPrint\CustomerDocuments;
use Cake\Http\Response;
use Cake\I18n\Date;
use Exception;

/**
 * CustomerProposals Controller
 *
 * The one proposal put to a customer, and the envelope the papers of their contracts go out in.
 * It is drawn up, sent and signed here, and applying what its parts ask for happens here too.
 *
 * @property \App\Model\Table\CustomerProposalsTable $CustomerProposals
 */
class CustomerProposalsController extends AppController
{
    /**
     * The box an administrator ticks to have a line whose billing has gone passed over.
     */
    public const LEAVE_OUT_WHAT_IS_GONE = 'leave_out_what_is_gone';

    /**
     * The box an administrator ticks to write down an exchange that has already taken place.
     */
    public const CATCHING_UP = 'catching_up';

    /**
     * Every page here is about one proposal, and the bar over it is what says whose papers
     * these are - so a page asked for without the nesting is sent to where it belongs.
     *
     * @var list<string>
     */
    protected array $nestingAutoFix = [
        'view',
        'edit',
        'conclude',
        'send',
        'takeBackSending',
        'applyChanges',
    ];

    /**
     * @var list<string>
     */
    protected array $nestingAutoAdd = [
        'view',
        'edit',
        'conclude',
        'send',
        'takeBackSending',
        'applyChanges',
    ];

    /**
     * View method
     *
     * @param string|null $id Customer proposal id.
     * @return void Renders view
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function view(?string $id = null): void
    {
        $customerProposal = $this->CustomerProposals->get($id, contain: [
            'Customers',
            'ContractProposals',
            'Creators',
            'Modifiers',
            'Revokers',
        ]);

        $this->set(compact('customerProposal'));
        // What the proposal does for each contract, read - and changed - where the rest of it is.
        $this->set('parts', $this->whatEachPartSays($customerProposal));
        $this->set('mayBeEdited', $this->CustomerProposals->mayBeEdited($customerProposal));
        $this->set('mayBeDeleted', $this->CustomerProposals->mayBeDeleted($customerProposal));
        $this->set('mayBeRevoked', $this->mayBeRevoked($customerProposal));
        $this->set('mayBeRestored', $this->mayBeRestored($customerProposal));
        $this->set('takingBackIsOnOffer', (new TakingBackTheSending())->isOnOffer($customerProposal));
        // Only the count: the tables themselves are drawn by a cell, which asks for what it draws.
        $this->set('filed', (new CustomerDocuments())->filedAgainst([$customerProposal])[$customerProposal->id] ?? []);
    }

    /**
     * Add method
     *
     * @return \Cake\Http\Response|null Redirects on successful add, renders view otherwise.
     */
    public function add(): ?Response
    {
        $proposal = $this->CustomerProposals->newEmptyEntity();
        $proposal->set('contract_proposals', []);

        if ($this->customer_id !== null) {
            $proposal->set('customer_id', $this->customer_id);
        }

        // A paper asked for out of the blue speaks about today. Where it goes out with something
        // else - a contract starting, say - whoever draws it up says which day that is.
        $proposal->set('effective_from', Date::now());

        if ($this->request->is('post')) {
            $proposal = $this->CustomerProposals->patchEntity($proposal, $this->request->getData());

            if ($this->CustomerProposals->save($proposal)) {
                $this->Flash->success(__('The proposal has been saved.'));

                // A proposal is read after it is written, not the record it hangs on: what was
                // just said about it is the thing worth seeing, and the way back to the card is
                // on the page.
                return $this->redirect(['action' => 'view', $proposal->id]);
            }

            $this->flashValidationErrors($proposal->getErrors());
            $this->Flash->error(__('The proposal could not be saved. Please, try again.'));
        }

        $this->set('customerProposal', $proposal);
        $this->setFormViewVars();

        return null;
    }

    /**
     * Edit method
     *
     * @param string|null $id Customer proposal id.
     * @return \Cake\Http\Response|null Redirects on successful edit, renders view otherwise.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function edit(?string $id = null): ?Response
    {
        $proposal = $this->CustomerProposals->get($id, contain: ['Customers', 'ContractProposals']);

        if (!$this->CustomerProposals->mayBeEdited($proposal)) {
            $this->Flash->warning(__('This proposal can no longer be changed.'));

            return $this->redirect(['action' => 'view', $id]);
        }

        if ($this->request->is(['patch', 'post', 'put'])) {
            $proposal = $this->CustomerProposals->patchEntity($proposal, $this->request->getData());

            if ($this->CustomerProposals->save($proposal)) {
                $this->Flash->success(__('The proposal has been saved.'));

                return $this->redirect(['action' => 'view', $proposal->id]);
            }

            $this->flashValidationErrors($proposal->getErrors());
            $this->Flash->error(__('The proposal could not be saved. Please, try again.'));
        }

        $this->set('customerProposal', $proposal);
        $this->setFormViewVars();

        return null;
    }

    /**
     * Records that the papers went out, and how.
     *
     * @param string|null $id Customer proposal id.
     * @return \Cake\Http\Response|null Redirects when recorded, renders the form otherwise.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function send(?string $id = null): ?Response
    {
        $proposal = $this->CustomerProposals->get($id, contain: ['Customers', 'ContractProposals']);

        if (!$proposal->isOpen()) {
            $this->Flash->warning(__('This proposal has already been settled.'));

            return $this->onFromTheStep((string)$id);
        }

        if ($proposal->holdsNothing()) {
            return $this->refuseAnEmptyProposal((string)$id);
        }

        if ($this->request->is(['patch', 'post', 'put'])) {
            $said = [
                'sent_date' => $this->request->getData('sent_date'),
                'delivery_type' => $this->request->getData('delivery_type'),
            ];
            // A paper that is only handed over is done with once it has been, so the day it went out
            // is the day it stopped being work - which is what everything that asks reads.
            if (!$proposal->expects(ProposalStep::Signed)) {
                $said['conclusion_date'] = $said['sent_date'];
            }

            $proposal = $this->CustomerProposals->patchEntity($proposal, $said, ['validate' => 'sent']);

            if ((new WholeProposal())->recordStep($proposal, ProposalStep::Delivered) !== false) {
                $this->Flash->success(__('The proposal has been recorded as sent.'));

                return $this->onFromTheStep((string)$proposal->id);
            }

            $this->flashValidationErrors($proposal->getErrors());
            $this->Flash->error(__('The sending could not be recorded. Please, try again.'));
        }

        $this->set('customerProposal', $proposal);
        $this->set('deliveryTypes', DocumentsDeliveryType::options());
        $this->set('alsoInTheProposal', (new WholeProposal())->whateverTheStepReaches(
            $proposal->id,
            ProposalStep::Delivered,
        ));

        return null;
    }

    /**
     * Takes back a sending recorded before the papers reached the customer.
     *
     * The page lists what is on file for each contract, and the operator ticks whose generated
     * documents go with it.
     *
     * @param string|null $id Customer proposal id.
     * @return \Cake\Http\Response|null Redirects when done or refused, renders the page otherwise.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function takeBackSending(?string $id = null): ?Response
    {
        $proposal = $this->CustomerProposals->get($id, contain: ['Customers', 'ContractProposals']);
        $takingBack = new TakingBackTheSending();

        if (!$takingBack->isOnOffer($proposal)) {
            $this->Flash->warning(__('This proposal has no sending to take back.'));

            return $this->onFromTheStep((string)$id);
        }

        $papers = $takingBack->papers($proposal);
        $stopping = $takingBack->whatStopsIt($proposal, $papers);

        if ($this->request->is(['patch', 'post', 'put'])) {
            if ($stopping !== null) {
                $this->Flash->error($stopping);

                return $this->onFromTheStep((string)$id);
            }

            if ($takingBack->takeBack($proposal)) {
                $this->Flash->success(__('The sending has been taken back. The proposal can be changed again.'));
                $this->sayWhatWasDiscarded($takingBack->discard($papers, (array)$this->request->getData('discard')));

                return $this->onFromTheStep((string)$proposal->id);
            }

            $this->flashValidationErrors($proposal->getErrors());
            $this->Flash->error(__('The sending could not be taken back. Please, try again.'));
        }

        $this->set('customerProposal', $proposal);
        $this->set(compact('papers', 'stopping'));

        return null;
    }

    /**
     * Says what became of the generated documents.
     *
     * @param array<string, int> $outcome How many were discarded, and how many failed.
     * @return void
     * @phpstan-param array{discarded: int, failed: int} $outcome
     */
    private function sayWhatWasDiscarded(array $outcome): void
    {
        if ($outcome['discarded'] > 0) {
            $this->Flash->success(__n(
                'One generated document has been deleted.',
                '{0} generated documents have been deleted.',
                $outcome['discarded'],
                $outcome['discarded'],
            ));
        }

        if ($outcome['failed'] > 0) {
            $this->Flash->warning(__('A generated document could not be deleted. Please delete it manually.'));
        }
    }

    /**
     * Records the day the customer signed.
     *
     * What the parts ask for is applied afterwards, which is a step of its own.
     *
     * @param string|null $id Customer proposal id.
     * @return \Cake\Http\Response|null Redirects when recorded, renders the form otherwise.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function conclude(?string $id = null): ?Response
    {
        $proposal = $this->CustomerProposals->get($id, contain: ['Customers', 'ContractProposals']);

        if ($proposal->hasBeenRevoked()) {
            $this->Flash->warning(__('This customer proposal has been revoked.'));

            return $this->onFromTheStep((string)$id);
        }

        if ($proposal->holdsNothing()) {
            return $this->refuseAnEmptyProposal((string)$id);
        }

        if ($this->request->is(['patch', 'post', 'put'])) {
            $said = ['conclusion_date' => $this->request->getData('conclusion_date')];
            $proposal = $this->CustomerProposals->patchEntity($proposal, $said, ['validate' => 'signed']);

            $corrected = (new WholeProposal())->recordStep($proposal, ProposalStep::Signed);

            if ($corrected !== false) {
                $this->Flash->success(__('The signature has been recorded.'));

                if ($corrected > 0) {
                    $this->Flash->success(__n(
                        'The contract version signed on the old day has been corrected as well.',
                        '{0} contract versions signed on the old day have been corrected as well.',
                        $corrected,
                        $corrected,
                    ));
                }

                return $this->onFromTheStep((string)$proposal->id);
            }

            $this->flashValidationErrors($proposal->getErrors());
            $this->Flash->error(__('The signature could not be recorded. Please, try again.'));
        }

        $this->set('customerProposal', $proposal);
        $this->set('alsoInTheProposal', (new WholeProposal())->whateverTheStepReaches(
            $proposal->id,
            ProposalStep::Signed,
        ));

        return null;
    }

    /**
     * Says that a proposal with nothing in it has nothing to send or sign, and goes on.
     *
     * An empty envelope went on being sent and signed as though it carried the papers it once
     * did, and nothing afterwards said that their changes were never applied.
     *
     * @param string $id Which proposal.
     * @return \Cake\Http\Response|null
     */
    private function refuseAnEmptyProposal(string $id): ?Response
    {
        $this->Flash->error(__(
            'The proposal holds no contract that still counts, so there is nothing to send or sign.',
        ));

        return $this->onFromTheStep($id);
    }

    /**
     * The way on once there is nothing more to do here, closing the window if this is one.
     *
     * A step is one errand run from the middle of a table, so the table stays where it was and the
     * errand opens a window of its own. Afterwards that window has nothing left to show, and one
     * left standing is one the reader has to close by hand. The proposal is shown first all the same:
     * what they have just said, or why there was nothing to say, before the window goes.
     *
     * Taken by every way out of a step, not only the ones that wrote something - papers already
     * settled and a proposal with nothing left to apply end the errand just as surely, and are the
     * likeliest thing to be clicked from a table that has been open for a while.
     *
     * The window says of itself that it is one, and the URL filter carries that along, so nothing
     * has to be threaded through the form: it is enough to ask the request.
     *
     * @param string $id Which proposal.
     * @return \Cake\Http\Response|null
     */
    private function onFromTheStep(string $id): ?Response
    {
        $url = ['action' => 'view', $id];

        if ($this->getRequest()->getQuery('win-link') === 'true') {
            $url['?'] = ['auto-close' => 'true'];
        }

        return $this->redirect($url);
    }

    /**
     * Applies what the whole proposal asks for to the live records.
     *
     * Spelled out a contract at a time, because that is what each part asks about and what each
     * one would write - one merged list would say what is happening to nothing in particular.
     *
     * All or none. A package half written into the records is the worst of both: nothing says
     * which half, and the papers it came from read as settled either way.
     *
     * @param string|null $id Customer proposal id.
     * @return \Cake\Http\Response|null Redirects when applied, renders the preview otherwise.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function applyChanges(?string $id = null): ?Response
    {
        $proposal = $this->CustomerProposals->get($id, contain: ['Customers', 'ContractProposals']);

        if ($proposal->hasBeenRevoked()) {
            $this->Flash->warning(__('This customer proposal has been revoked.'));

            return $this->onFromTheStep((string)$id);
        }

        $whole = new WholeProposal();
        $parts = $whole->dueToBeApplied(
            (string)$proposal->id,
            (array)($this->request->getData('handed_over_on') ?? []),
        );

        if ($parts === []) {
            $this->Flash->warning(__('There are no changes left to apply in this proposal.'));

            return $this->onFromTheStep((string)$id);
        }

        // Two questions, not one. Whether the page still has a form to show asks what this reader
        // could allow; whether the button may write asks what they actually did allow. Rolled into
        // one, the form would be hidden from the only person who can unhide it.
        $leaveOut = $whole->anythingIsGone($parts) && $this->mayLeaveLinesOut();
        $leavingOut = $leaveOut && $this->request->getData(self::LEAVE_OUT_WHAT_IS_GONE) == '1';
        $stopped = $whole->anythingStops($parts, $leaveOut);

        if ($this->request->is(['patch', 'post', 'put'])) {
            if ($whole->anythingStops($parts, $leavingOut)) {
                $this->Flash->error(__('The changes of this proposal cannot be applied in its'
                    . ' current state.'));
            } elseif ($whole->anyHandoverIsStillToCome($parts)) {
                $this->Flash->error(__('Borrowed equipments cannot be recorded as handed over on a'
                    . ' day still to come.'));
            } elseif ($this->applyTheWholePackage($parts, $leavingOut)) {
                return $this->onFromTheStep((string)$id);
            }
        }

        $this->set('customerProposal', $proposal);
        $this->set('parts', $parts);
        $this->set('stopped', $stopped);
        $this->set('closed_period_override', $this->mayReachIntoClosedPeriods());
        $this->set('below_minimum_override', $this->mayGoBelowMinimum());
        // Offered only where it is needed, and only to somebody who may answer for it.
        $this->set('leave_out_override', $leaveOut);
        $this->set('catching_up_override', $this->mayOverride() && array_filter(
            $parts,
            fn(array $part): bool => !$part['papers']->purpose->needsAVersion(),
        ) !== []);

        return null;
    }

    /**
     * Writes every part of the package, or none of it.
     *
     * @param array<array<string, mixed>> $parts What is to be applied.
     * @param bool $leavingOut Whether a line whose billing has gone is passed over and written
     *   down rather than stopping the whole package.
     * @return bool
     */
    private function applyTheWholePackage(array $parts, bool $leavingOut = false): bool
    {
        try {
            (new WholeProposal())->apply(
                parts: $parts,
                by: $this->getRequest()->getAttribute('identity')['id'] ?? null,
                reach_into_closed_periods: $this->mayReachIntoClosedPeriods()
                    && $this->request->getData(BillingsTable::ALLOW_CLOSED_PERIODS) == '1',
                go_below_minimum: $this->mayGoBelowMinimum()
                    && $this->request->getData(BillingsTable::ALLOW_BELOW_MINIMUM) == '1',
                leave_out_what_is_gone: $leavingOut,
                catching_up: $this->mayOverride() && $this->request->getData(self::CATCHING_UP) == '1',
            );
        } catch (Exception $failure) {
            $this->Flash->error(__(
                'The changes of the proposal could not be applied: {0}',
                $failure->getMessage(),
            ));

            return false;
        }

        $this->Flash->success(__n(
            'The changes of the proposal have been applied to the live records.',
            'The changes of the proposal and everything in it have been applied to the live'
            . ' records.',
            count($parts),
        ));

        foreach ($parts as $part) {
            if ($part['papers']->proposedChanges()->contract->endsTheContract()) {
                $this->Flash->warning(__(
                    'Contract {0} now has an end date. Its state was not changed, because a'
                    . ' change of state has requirements of its own.',
                    $part['papers']->contract->number ?? '',
                ));
            }
        }

        return true;
    }

    /**
     * What the proposal says about each contract, in the shape the page that draws it wants.
     *
     * The same answers the papers of one contract give on their own page, because it is the same
     * question - and there is one proposal, so it is asked in one place.
     *
     * @param \App\Model\Entity\CustomerProposal $proposal The proposal.
     * @return array<array<string, mixed>>
     */
    private function whatEachPartSays(CustomerProposal $proposal): array
    {
        $viewData = new ContractProposalViewData();
        $said = [];

        foreach ((new WholeProposal())->partsOf((string)$proposal->id) as $part) {
            $said[] = ['papers' => $part] + $viewData->of($part);
        }

        return $said;
    }

    /**
     * Whether this request is one that may be offered the way into an invoiced period at all.
     *
     * Offered to an administrator and a manager and to nobody else, and even there it is a box that
     * has to be ticked - the same gate carrying one contract's papers over has always had.
     *
     * @return bool
     */
    private function mayReachIntoClosedPeriods(): bool
    {
        return $this->mayOverride();
    }

    /**
     * Whether this request may pass over a line whose billing is no longer on the contract.
     *
     * An administrator or a manager and nobody else, ticking a box for it. What is passed over is
     * somebody's to see to afterwards, and a signed proposal is not something to be settled by
     * halves without deciding to.
     *
     * @return bool
     */
    private function mayLeaveLinesOut(): bool
    {
        return $this->mayOverride();
    }

    /**
     * Gives up on the papers, and on the papers of the contracts they hold.
     *
     * @param string|null $id Customer proposal id.
     * @return \Cake\Http\Response|null Redirects back to the proposal.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function revoke(?string $id = null): ?Response
    {
        $this->request->allowMethod(['post']);

        $proposal = $this->CustomerProposals->get($id, contain: ['ContractProposals']);

        if (!$this->mayBeRevoked($proposal)) {
            $this->Flash->warning(__('This proposal has already been settled.'));

            return $this->redirect(['action' => 'view', $id]);
        }

        $by = $this->getRequest()->getAttribute('identity')['id'] ?? null;

        if ($this->CustomerProposals->giveUpOnTheProposal($proposal, is_string($by) ? $by : null)) {
            $this->Flash->success(__('The proposal has been revoked.'));
            $this->sayWhatOutlivesTheRevocation($proposal);
        } else {
            $this->flashValidationErrors($proposal->getErrors());
            $this->Flash->error(__('The proposal could not be revoked. Please, try again.'));
        }

        return $this->redirect(['action' => 'view', $id]);
    }

    /**
     * Takes a revocation back. Nothing was lost by it, so the proposal goes back to where it stood.
     *
     * @param string|null $id Customer proposal id.
     * @return \Cake\Http\Response|null Redirects back to the proposal.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function restore(?string $id = null): ?Response
    {
        $this->request->allowMethod(['post']);

        $proposal = $this->CustomerProposals->get($id);

        if (!$this->mayBeRestored($proposal)) {
            $this->Flash->warning(__('This proposal cannot be restored.'));

            return $this->redirect(['action' => 'view', $id]);
        }

        if ($this->CustomerProposals->restoreTheProposal($proposal)) {
            $this->Flash->success(__('The proposal has been restored.'));

            foreach ($this->CustomerProposals->contractsWaitingOnAnotherProposal($proposal) as $number) {
                $this->Flash->warning(__(
                    'Contract {0} has another proposal waiting. Check which of them is to count.',
                    $number,
                ));
            }
        } else {
            $this->flashValidationErrors($proposal->getErrors());
            $this->Flash->error(__('The proposal could not be restored. Please, try again.'));
        }

        return $this->redirect(['action' => 'view', $id]);
    }

    /**
     * Whether whoever is asking may revoke the proposal.
     *
     * What is settled stays, except for those who may override: papers signed with a mistake are
     * torn up and signed anew, and the old ones have to say that they no longer count.
     *
     * @param \App\Model\Entity\CustomerProposal $proposal The proposal.
     * @return bool
     */
    private function mayBeRevoked(CustomerProposal $proposal): bool
    {
        return !$proposal->hasBeenRevoked() && ($proposal->isOpen() || $this->mayOverride());
    }

    /**
     * Whether whoever is asking may take the revocation back.
     *
     * The same line as revoking: a proposal nobody has signed is the operator's to give up on, so
     * it is theirs to take back as well, and nothing is lost by it. A signed one stays with those
     * who may override.
     *
     * @param \App\Model\Entity\CustomerProposal $proposal The proposal.
     * @return bool
     */
    private function mayBeRestored(CustomerProposal $proposal): bool
    {
        return $proposal->hasBeenRevoked() && (!$proposal->hasBeenConcluded() || $this->mayOverride());
    }

    /**
     * Says what revoking a signed proposal leaves as it was, because it undoes nothing by itself.
     *
     * @param \App\Model\Entity\CustomerProposal $proposal The proposal that was revoked.
     * @return void
     */
    private function sayWhatOutlivesTheRevocation(CustomerProposal $proposal): void
    {
        if (!$proposal->hasBeenConcluded()) {
            return;
        }

        foreach ($proposal->contract_proposals as $part) {
            if ($part->hasBeenApplied()) {
                $this->Flash->warning(__(
                    'The changes already applied stay on the contract. Put them right with a new proposal.',
                ));

                break;
            }
        }

        if ($proposal->purpose === CustomerProposalPurpose::GdprConsent) {
            $this->Flash->warning(__(
                'The consent recorded by the signature stays on the customer. If it no longer holds,'
                . ' correct it there.',
            ));
        }
    }

    /**
     * Delete method
     *
     * Afterwards the reader is on the customer's workbench, where the rest of their papers are.
     * What could not be deleted leaves them on the proposal.
     *
     * @param string|null $id Customer proposal id.
     * @return \Cake\Http\Response|null Redirects to the workbench, or back to the proposal.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function delete(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);

        $proposal = $this->CustomerProposals->get($id, contain: ['ContractProposals']);

        if (!$this->CustomerProposals->mayBeDeleted($proposal)) {
            $this->Flash->warning(__('This proposal can no longer be deleted.'));

            return $this->redirect(['action' => 'view', $id]);
        }

        if (!$this->CustomerProposals->delete($proposal)) {
            $this->flashValidationErrors($proposal->getErrors());
            $this->Flash->error(__('The proposal could not be deleted. Please, try again.'));

            return $this->redirect(['action' => 'view', $id]);
        }

        $this->Flash->success(__('The proposal has been deleted.'));

        return $this->redirect([
            'controller' => 'Documents',
            'action' => 'manage',
            'customer_id' => $proposal->customer_id,
        ]);
    }

    /**
     * What the form needs to draw itself.
     *
     * @return void
     */
    private function setFormViewVars(): void
    {
        $this->set('purposes', CustomerProposalPurpose::options());
        $this->set('customers', $this->CustomerProposals->Customers->find('list'));
    }
}
