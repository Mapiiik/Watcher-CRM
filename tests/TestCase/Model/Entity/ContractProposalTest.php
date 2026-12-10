<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Entity;

use App\Model\Entity\Contract;
use App\Model\Entity\ContractProposal;
use App\Model\Enum\ProposalPurpose;
use Cake\I18n\Date;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * App\Model\Entity\ContractProposal Test Case
 */
#[CoversClass(ContractProposal::class)]
class ContractProposalTest extends TestCase
{
    /**
     * Named beside something else, the papers say which contract they are about and the same
     * thing their own page is headed with. Asked without the contract, the number is left out
     * rather than guessed at.
     *
     * @return void
     * @link \App\Model\Entity\ContractProposal::getName()
     */
    public function testThePapersNameThemselvesInOneLine(): void
    {
        $papers = new ContractProposal([
            'purpose' => ProposalPurpose::NewContract,
            'effective_from' => new Date('2028-12-01'),
            'contract' => new Contract(['number' => '110946-4212']),
        ]);

        // The day is written the way the application writes days, whatever that is set to.
        $day = (string)$papers->effective_from;

        $this->assertSame(
            '110946-4212 - ' . ProposalPurpose::NewContract->label() . ' from ' . $day,
            $papers->getName(),
        );

        $papers->unset('contract');

        $this->assertSame(
            ProposalPurpose::NewContract->label() . ' from ' . $day,
            $papers->getName(),
        );
    }

    /**
     * An ending is named by the last day of the service, the day its form asks for, and not by
     * the day after it, when the change takes effect. A new contract replacing an earlier
     * version is still named by the day it starts.
     *
     * @return void
     * @link \App\Model\Entity\ContractProposal::getTitle()
     * @link \App\Model\Entity\ContractProposal::getTitleDay()
     */
    public function testAnEndingIsNamedByItsLastDay(): void
    {
        $ending = new ContractProposal([
            'purpose' => ProposalPurpose::Termination,
            'effective_from' => new Date('2027-04-01'),
            'contract' => new Contract(['number' => '110946-4212']),
        ]);

        $lastDay = new Date('2027-03-31');

        $this->assertEquals($lastDay, $ending->getTitleDay());
        $this->assertSame(
            ProposalPurpose::Termination->label() . ' on ' . $lastDay,
            $ending->getTitle(),
        );
        $this->assertSame('110946-4212 - ' . $ending->getTitle(), $ending->getName());

        $replacing = new ContractProposal([
            'purpose' => ProposalPurpose::NewContract,
            'terminates_contract_version_id' => '74824fba-20b2-46fc-806c-df795aa9e429',
            'effective_from' => new Date('2027-04-01'),
        ]);

        $this->assertEquals(new Date('2027-04-01'), $replacing->getTitleDay());
        $this->assertSame(
            ProposalPurpose::NewContract->label() . ' from ' . $replacing->effective_from,
            $replacing->getTitle(),
        );
    }

    /**
     * A new contract charges for setting the connection up. One replacing an earlier version only
     * where the connection is set up again, and nothing else sets anything up.
     *
     * @return void
     * @link \App\Model\Entity\ContractProposal::activatesTheService()
     */
    public function testOnlyWhatSetsTheConnectionUpChargesForIt(): void
    {
        $replacing = ['terminates_contract_version_id' => '74824fba-20b2-46fc-806c-df795aa9e429'];

        $this->assertTrue((new ContractProposal(['purpose' => ProposalPurpose::NewContract]))
            ->activatesTheService());
        $this->assertFalse((new ContractProposal(['purpose' => ProposalPurpose::NewContract] + $replacing))
            ->activatesTheService());
        $this->assertTrue((new ContractProposal(
            ['purpose' => ProposalPurpose::NewContract, 'reactivates' => true] + $replacing,
        ))->activatesTheService());

        foreach ([ProposalPurpose::ServiceChange, ProposalPurpose::Termination] as $purpose) {
            $this->assertFalse((new ContractProposal(['purpose' => $purpose, 'reactivates' => true]))
                ->activatesTheService());
        }
    }
}
