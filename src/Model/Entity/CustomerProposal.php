<?php
declare(strict_types=1);

namespace App\Model\Entity;

use App\Model\Entity\Trait\SendingTrait;
use App\Model\Enum\ProposalStep;
use App\Proposals\ProposalLifecycleTrait;
use App\Proposals\Settlement;
use RuntimeException;

/**
 * CustomerProposal Entity
 *
 * A paper put to the customer themselves rather than to any one of their contracts.
 *
 * It holds the proposal and nothing else: what it was for, the day it speaks about, and the days it
 * went out and came back. What the paper said is the paper, frozen in the store the moment it was
 * drawn - there is no snapshot beside it, because a second copy of the same truth is only somewhere
 * else for it to be wrong.
 *
 * @property string $id
 * @property string $customer_id
 * @property int $number
 * @property \App\Model\Enum\CustomerProposalPurpose|null $purpose
 * @property \Cake\I18n\Date $effective_from
 * @property \Cake\I18n\Date|null $sent_date
 * @property \App\Model\Enum\DocumentsDeliveryType|null $delivery_type
 * @property \Cake\I18n\Date|null $conclusion_date
 * @property \Cake\I18n\DateTime|null $revoked
 * @property string|null $revoked_by
 * @property string|null $note
 *
 * @property \App\Model\Entity\Customer $customer
 * @property array<\App\Model\Entity\ContractProposal> $contract_proposals
 */
class CustomerProposal extends AppEntity
{
    use ProposalLifecycleTrait;
    use SendingTrait;

    /**
     * Fields that can be mass assigned using newEntity() or patchEntity().
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'customer_id' => true,
        'purpose' => true,
        'effective_from' => true,
        'sent_date' => true,
        'delivery_type' => true,
        'conclusion_date' => true,
        'revoked' => true,
        'revoked_by' => true,
        'note' => true,
        'created' => true,
        'created_by' => true,
        'modified' => true,
        'modified_by' => true,
        'customer' => true,
    ];

    /**
     * Which of the customer's proposals this is, as it is said in front of an operator.
     *
     * Two proposals for the same day read the same in every other way, and the number is what
     * tells the newer one from the older.
     *
     * @return string
     */
    public function getNumberLabel(): string
    {
        return __('# {0}', $this->number);
    }

    /**
     * What the proposal is called: its number, what it is for, and the day it speaks about.
     *
     * @return string
     * @throws \RuntimeException When what the proposal holds was not loaded.
     */
    public function getName(): string
    {
        return __('# {0}: {1} from {2}', $this->number, $this->whatItIsFor(), $this->effective_from);
    }

    /**
     * What the proposal is for, in words: what it asks of the customer, and whether it carries the
     * papers of any of their contracts.
     *
     * Both halves, because either may stand alone - a consent asked on its own, a proposal opened
     * only to hold a contract's papers, or the two together. One that asks for nothing and holds
     * nothing says so, which is what a proposal just opened is.
     *
     * The papers of the contracts have to be loaded: a proposal asked without them would say it
     * carries none, which is a different thing from not knowing.
     *
     * @return string
     * @throws \RuntimeException When what the proposal holds was not loaded.
     */
    public function whatItIsFor(): string
    {
        $parts = $this->contractProposals();

        $said = array_filter([
            $this->purpose?->label(),
            $parts === [] ? null : __('Contract proposals'),
        ]);

        return $said === [] ? __('Empty') : implode(' + ', $said);
    }

    /**
     * Where the proposal stands, in one word for a listing to print.
     *
     * Its own road ends at the signature - nothing of the customer's own is written anywhere
     * afterwards. What it holds goes further, though: the papers of a contract are written into
     * the live records one contract at a time, and until that is done the proposal is not finished
     * even though it is settled. So after the signature the proposal says what is left to do.
     *
     * Settled and finished part company here on purpose. What is settled decides whether more
     * papers may join the proposal and whether it may still be changed, and the signature is the
     * right line for both.
     *
     * @return string
     * @throws \RuntimeException When what the proposal holds was not loaded.
     */
    public function getState(): string
    {
        $said = $this->settlement()->state();

        if (!$this->hasBeenConcluded() || $this->hasBeenRevoked()) {
            return $said;
        }

        $carried = false;

        foreach ($this->contractProposals() as $part) {
            if ($part->isStillToBeApplied()) {
                return __('Waiting for the changes to be applied');
            }

            $carried = $carried || $part->hasBeenApplied();
        }

        return $carried ? __('Changes applied') : $said;
    }

    /**
     * Whether anything in the proposal may still be applied to the live records.
     *
     * Asked before the signature too, since what applying the changes would do may be looked at early.
     * A proposal given up on has nothing to apply, whatever its papers still say.
     *
     * @return bool
     * @throws \RuntimeException When what the proposal holds was not loaded.
     */
    public function hasChangesToApply(): bool
    {
        if ($this->hasBeenRevoked()) {
            return false;
        }

        foreach ($this->contractProposals() as $part) {
            if ($part->isStillToBeApplied()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the proposal has nothing in it to send or sign.
     *
     * That is one with nothing of the customer's own whose contracts' papers have all been given up
     * on - an envelope with nothing inside. One that asks something of the customer, a consent,
     * always has that much in it.
     *
     * @return bool
     * @throws \RuntimeException When what the proposal holds was not loaded.
     */
    public function holdsNothing(): bool
    {
        if ($this->purpose !== null) {
            return false;
        }

        foreach ($this->contractProposals() as $part) {
            if (!$part->hasBeenRevoked()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether there is nothing left to do about the proposal at all.
     *
     * Not the same as settled, which is the signature: the papers of a contract are written into
     * the live records afterwards, one contract at a time, and a proposal is not done with while any
     * of that is still owed. This is what a listing greys a row out on.
     *
     * @return bool
     * @throws \RuntimeException When what the proposal holds was not loaded.
     */
    public function hasBeenDealtWith(): bool
    {
        if (!$this->hasBeenSettled()) {
            return false;
        }

        foreach ($this->contractProposals() as $part) {
            if ($part->isStillToBeApplied()) {
                return false;
            }
        }

        return true;
    }

    /**
     * What the proposal holds, asked rather than assumed.
     *
     * @return array<\App\Model\Entity\ContractProposal>
     * @throws \RuntimeException When they were not loaded.
     */
    private function contractProposals(): array
    {
        if (!isset($this->contract_proposals)) {
            throw new RuntimeException(__('Contract proposal data not available.'));
        }

        return $this->contract_proposals;
    }

    /**
     * The fields the proposal keeps.
     *
     * Nothing stands behind a paper put to a customer waiting to be written, so it never carries
     * anything over. A proposal that asks for nothing of the customer's own - one that is there to
     * hold the papers of their contracts together - travels the same road all the same.
     *
     * @return \App\Proposals\Settlement
     */
    protected function settlement(): Settlement
    {
        return new Settlement(
            $this->purpose?->lastStep() ?? ProposalStep::Signed,
            $this->sent_date,
            $this->conclusion_date,
            null,
            $this->revoked,
        );
    }
}
