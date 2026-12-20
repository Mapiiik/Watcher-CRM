<?php
declare(strict_types=1);

namespace App\Test\TestCase\Pdf;

use App\Contracts\Proposal\ProjectedEquipment;
use App\Model\Entity\Billing;
use App\Model\Entity\BorrowedEquipment;
use App\Model\Entity\ConnectionProfile;
use App\Model\Entity\Contract;
use App\Model\Entity\ContractProposal;
use App\Model\Entity\ContractVersion;
use App\Model\Entity\EquipmentType;
use App\Model\Entity\Service;
use App\Model\Entity\SoldEquipment;
use App\Model\Enum\ContractDocumentType;
use App\Model\Enum\CustomerLegalStatus;
use App\Model\Enum\ProposalPurpose;
use App\Pdf\ContractPDF;
use App\Pdf\ContractSummaryPDF;
use App\Pdf\SignatureAnchors;
use App\Service\ContractPrint\ContractPrintData;
use App\Service\ContractPrint\ContractPrintDataEnricher;
use App\Service\ContractPrint\ContractPrintPdfOutput;
use App\Test\Traits\ContractPapersTrait;
use Cake\Cache\Cache;
use Cake\I18n\Date;
use Cake\I18n\Number;
use Cake\TestSuite\TestCase;
use PhpCollective\DecimalObject\Decimal;
use PHPUnit\Framework\Attributes\UsesClass;
use Settings\Service\SettingsService;
use Settings\Utility\Settings;

/**
 * What the papers say depending on what their proposal asks for.
 *
 * Compared as whole documents rather than read for words: the text goes into the PDF through a
 * subset font, so what comes out is glyph numbers.
 */
#[UsesClass(ContractPDF::class)]
#[UsesClass(ContractSummaryPDF::class)]
class ProposalPapersTest extends TestCase
{
    use ContractPapersTrait;

    private const CONTRACT_ID = '7f76dc3f-a11b-4109-958b-4b0382545a66';

    private const CUSTOMER_ID = '403bab0e-52cd-4a8e-83f8-43c2457d0481';

    private const VERSION_ID = '74824fba-20b2-46fc-806c-df795aa9e429';

    /**
     * The texts a legal entity has a wording of its own for.
     *
     * @var list<string>
     */
    private const CLAUSES_BY_LEGAL_STATUS = [
        'core.documents.contracts.contract.texts.activation_fee_clause',
        'core.documents.contracts.handover.texts.early_termination_clause',
        'core.documents.contracts.summary.texts.renewal_indefinite_committed',
        'core.documents.contracts.summary.texts.renewal_definite',
    ];

    /**
     * Fixtures
     *
     * @var array<string>
     */
    protected array $fixtures = [
        'app.Users',
        'app.AccountingProfiles',
        'app.Customers',
        'app.Countries',
        'app.Addresses',
        'app.Emails',
        'app.Phones',
        'app.Commissions',
        'app.ContractStates',
        'app.ServiceTypes',
        'app.Contracts',
        'app.ContractVersions',
        'app.ConnectionProfiles',
        'app.Services',
        'app.Billings',
        'app.EquipmentTypes',
        'app.BorrowedEquipments',
        'app.SoldEquipments',
        'app.IpAddresses',
        'app.IpNetworks',
        'plugin.Settings.Settings',
    ];

    /**
     * Forgets the texts a test set: the database is rolled back, but the settings' caches are not.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Settings::setInstance(new SettingsService());
        Cache::clear('default');

        parent::tearDown();
    }

    /**
     * A contract replacing an earlier one takes the connection over as it is, so its papers print
     * as if there were no fee at all - unless the operator said the connection is set up again,
     * and then they charge it the way a new contract does.
     *
     * @return void
     */
    public function testAReplacingContractChargesTheActivationOnlyWhenAsked(): void
    {
        $this->furnishTheContract();

        $papers = [
            ContractDocumentType::ContractNewX,
            ContractDocumentType::ContractSummary,
        ];

        foreach ([false, true] as $committed) {
            foreach ($papers as $type) {
                $taken = $this->printed($type, reactivates: false, committed: $committed);
                $withoutAFee = $this->printed($type, reactivates: false, committed: $committed, fee: '0');
                $charged = $this->printed($type, reactivates: true, committed: $committed);

                $this->assertSame($withoutAFee, $taken, $type->value . ' charged a fee nobody asked for.');
                $this->assertNotSame($taken, $charged, $type->value . ' did not charge the fee it was asked to.');
            }
        }

        // the protocol leaves the fee out rather than writing it down as nothing
        $this->assertNotSame(
            $this->printed(ContractDocumentType::HandoverInstallation, reactivates: false, fee: '0'),
            $this->printed(ContractDocumentType::HandoverInstallation, reactivates: true, fee: '0'),
        );
    }

    /**
     * A new contract charges the activation whatever the box says, because there is nothing to
     * take over.
     *
     * @return void
     */
    public function testANewContractAlwaysChargesTheActivation(): void
    {
        $this->furnishTheContract();

        $data = $this->printData(ContractDocumentType::ContractNew, $this->liveContract(), $this->liveVersion());
        $data->proposal = new ContractProposal(['purpose' => ProposalPurpose::NewContract]);

        $this->assertTrue($data->activatesTheService());
    }

    /**
     * A contract with the activation fee waived charges none on any of its papers, whatever
     * discounted fee its service type has for a commitment.
     *
     * @return void
     */
    public function testAWaivedActivationFeeIsChargedOnNoPaper(): void
    {
        $this->furnishTheContract();

        $papers = [
            ContractDocumentType::ContractNew,
            ContractDocumentType::ContractSummary,
            ContractDocumentType::HandoverInstallation,
        ];

        $printed = function (ContractDocumentType $type, string $fee, ?string $discounted): string {
            $data = $this->forACustomer($type, CustomerLegalStatus::NaturalPerson);
            $data->contract->set('activation_fee', Decimal::create($fee, 2));
            $data->contract->set(
                'activation_fee_with_obligation',
                $discounted === null ? null : Decimal::create($discounted, 2),
            );
            $data->contract->service_type->activation_fee_with_obligation = Decimal::create('1', 2);

            return $this->print($data);
        };

        foreach ($papers as $type) {
            $this->assertSame(
                $printed($type, '0', '0'),
                $printed($type, '0', null),
                $type->value . ' charged a fee that was waived.',
            );
            $this->assertNotSame(
                $printed($type, '2000', '0'),
                $printed($type, '2000', null),
                $type->value . ' did not charge the discounted fee.',
            );
        }
    }

    /**
     * The clause on giving the discount on the activation back is printed only where the
     * commitment makes the fee lower.
     *
     * @return void
     */
    public function testAFeeThatIsNotDiscountedIsNotAskedBack(): void
    {
        $this->furnishTheContract();

        $path = 'core.documents.contracts.contract.texts.activation_fee_clause';
        $asWritten = Settings::getString($path);

        $printed = function (ContractDocumentType $type, string $discounted, string $clause) use ($path): string {
            Settings::set($path, $clause);
            $data = $this->forACustomer($type, CustomerLegalStatus::NaturalPerson);
            $data->contract->set('activation_fee_with_obligation', Decimal::create($discounted, 2));

            return $this->print($data);
        };

        foreach ([ContractDocumentType::ContractNew, ContractDocumentType::ContractSummary] as $type) {
            $this->assertSame(
                $printed($type, '2000', $asWritten),
                $printed($type, '2000', 'Lorem ipsum.'),
                $type->value . ' asked back a discount nobody got.',
            );
            $this->assertNotSame(
                $printed($type, '1', $asWritten),
                $printed($type, '1', 'Lorem ipsum.'),
                $type->value . ' did not ask the discount back.',
            );
        }
    }

    /**
     * The summary names only what leaving early really costs: a share of the discount where
     * equipment was sold at one, the costs of the activation where that was discounted, and
     * otherwise what the Act lets be asked for. Without a commitment it names nothing.
     *
     * @return void
     */
    public function testTheSummarySaysWhatLeavingEarlyReallyCosts(): void
    {
        $this->furnishTheContract();

        $new = fn(bool $definite = false): ContractPrintData => $this->forACustomer(
            ContractDocumentType::ContractSummary,
            CustomerLegalStatus::NaturalPerson,
            $definite,
        );
        $without = function (string $what) use ($new): ContractPrintData {
            $data = $new();
            if ($what === 'equipment') {
                $data->contract->set('sold_equipments', []);
            } else {
                $data->contract->set('activation_fee', Decimal::create('0', 2));
            }

            return $data;
        };
        $amending = function () use ($new): ContractPrintData {
            $data = $new();
            $data->proposal = new ContractProposal(['purpose' => ProposalPurpose::ServiceChange]);

            return $data;
        };
        $uncommitted = function () use ($new): ContractPrintData {
            $data = $new();
            $data->contractVersionToBeExecuted?->set('obligation_until', null);

            return $data;
        };

        $cases = [
            'a minimum term' => [fn() => $new(), ['equipment', 'activation']],
            'a fixed term' => [fn() => $new(true), ['equipment', 'activation']],
            'no equipment sold' => [fn() => $without('equipment'), ['activation']],
            'no activation fee' => [fn() => $without('activation'), ['equipment', 'monthly']],
            'an amendment' => [$amending, ['equipment', 'monthly']],
            'no commitment' => [$uncommitted, []],
        ];

        foreach ($cases as $case => [$data, $said]) {
            $asWritten = $this->print($data());

            foreach (['equipment', 'activation', 'monthly'] as $text) {
                $path = 'core.documents.contracts.summary.texts.early_ending_' . $text;
                $shipped = Settings::getString($path);
                Settings::set($path, 'Lorem ipsum.');

                $this->assertSame(
                    in_array($text, $said, true),
                    $asWritten !== $this->print($data()),
                    $case . ' got ' . $text . ' wrong.',
                );

                Settings::set($path, $shipped);
            }
        }
    }

    /**
     * Where nothing moves, the projection says what the snapshot says, so a paper printed with one
     * is the paper printed without. That is what keeps every paper without equipment lines as it
     * was.
     *
     * @return void
     */
    public function testEquipmentThatStaysPrintsAsItDid(): void
    {
        $this->furnishTheContract();

        $newContract = [
            ContractDocumentType::ContractNew,
            ContractDocumentType::ContractSummary,
            ContractDocumentType::HandoverInstallation,
            ContractDocumentType::HandoverUninstallation,
        ];

        foreach ($newContract as $type) {
            $this->assertSame(
                $this->printedForANewContract($type, projected: false),
                $this->printedForANewContract($type, projected: true),
                $type->value . ' printed differently once the equipment was projected.',
            );
        }

        foreach ([ContractDocumentType::ContractNewX, ContractDocumentType::ContractSummary] as $type) {
            $contract = $this->liveContract();
            $version = $this->liveVersion();
            $version->set('valid_until', null);

            $without = $this->replacing($type, $contract, $version, reactivates: false);
            $with = $this->replacing($type, $contract, $version, reactivates: false);
            $with->projectedEquipment = new ProjectedEquipment($contract->borrowed_equipments, [], []);

            $this->assertSame($this->print($without), $this->print($with), $type->value . ' moved.');
        }
    }

    /**
     * A box swapped by a replacing contract shows on the contract, which lists what is added, and
     * on the exchange protocol, which lists what goes back and what comes in its place.
     *
     * @return void
     */
    public function testASwappedBoxIsOnTheContractAndTheExchangeProtocol(): void
    {
        $this->furnishTheContract();

        foreach ([ContractDocumentType::ContractNewX, ContractDocumentType::HandoverExchange] as $type) {
            $contract = $this->liveContract();
            $version = $this->liveVersion();
            $version->set('valid_until', null);

            $asItWas = $this->replacing($type, $contract, $version, reactivates: false);
            $swapped = $this->replacing($type, $contract, $version, reactivates: false);
            $swapped->projectedEquipment = new ProjectedEquipment([], [$this->anotherBox()], $contract->borrowed_equipments);

            $this->assertNotSame($this->print($asItWas), $this->print($swapped), $type->value . ' did not change.');
        }
    }

    /**
     * Every handover protocol has lines for the day the work was done and for whoever took part
     * in it for the customer. The papers are printed ahead and not always signed on the day, so
     * neither date says when the equipment changed hands, and the signature need not be theirs.
     *
     * Told apart by changing what each protocol's own line says: the protocol has to change with it.
     *
     * @return void
     */
    public function testEveryHandoverProtocolHasLinesForTheWorkOnTheSpot(): void
    {
        $this->furnishTheContract();

        $lines = [
            'installation_date_line' => ContractDocumentType::HandoverInstallation,
            'installation_received_on_site' => ContractDocumentType::HandoverInstallation,
            'uninstallation_date_line' => ContractDocumentType::HandoverUninstallation,
            'uninstallation_handed_over_on_site' => ContractDocumentType::HandoverUninstallation,
            'exchange_date_line' => ContractDocumentType::HandoverExchange,
            'exchange_received_on_site' => ContractDocumentType::HandoverExchange,
        ];

        foreach ($lines as $line => $type) {
            $asWritten = $this->handoverProtocol($type);
            Settings::set('core.documents.contracts.handover.texts.' . $line, 'Lorem ipsum: ____');

            $this->assertNotSame($asWritten, $this->handoverProtocol($type), $type->value . ' has no ' . $line . '.');
        }
    }

    /**
     * The equipment taken back and the checks on it stay together on the first page, and the rest
     * of the uninstallation protocol follows on the second rather than spilling onto a third.
     *
     * @return void
     */
    public function testTheUninstallationProtocolTakesTwoPages(): void
    {
        $this->furnishTheContract();

        $this->assertSame(2, (int)preg_match_all(
            '#/Type\s*/Page\b(?!s)#',
            $this->handoverProtocol(ContractDocumentType::HandoverUninstallation),
        ));
    }

    /**
     * One handover protocol of the kind given, the exchange one for a box swapped for another.
     *
     * @param \App\Model\Enum\ContractDocumentType $type Which protocol.
     * @return string
     */
    private function handoverProtocol(ContractDocumentType $type): string
    {
        if ($type !== ContractDocumentType::HandoverExchange) {
            return $this->printedForANewContract($type, projected: false);
        }

        $contract = $this->liveContract();
        $version = $this->liveVersion();
        $version->set('valid_until', null);

        $data = $this->replacing($type, $contract, $version, reactivates: false);
        $data->projectedEquipment = new ProjectedEquipment([], [$this->anotherBox()], $contract->borrowed_equipments);

        return $this->print($data);
    }

    /**
     * A contract replacing an earlier one hands over only what it adds - the rest is with the
     * customer already - so its installation protocol is the one a new contract lending only
     * that would print.
     *
     * @return void
     */
    public function testAReplacingContractHandsOverOnlyWhatItAdds(): void
    {
        $this->furnishTheContract();

        $contract = $this->liveContract();
        $version = $this->liveVersion();
        $version->set('valid_until', null);
        $added = $this->anotherBox();

        $replacing = $this->replacing(ContractDocumentType::HandoverInstallation, $contract, $version, reactivates: true);
        $replacing->projectedEquipment = new ProjectedEquipment($contract->borrowed_equipments, [$added], []);

        $lendingOnlyThat = $this->liveContract();
        $lendingOnlyThat->set('borrowed_equipments', [$added]);
        $new = $this->printData(ContractDocumentType::HandoverInstallation, $lendingOnlyThat, $version);
        $new->proposal = new ContractProposal(['purpose' => ProposalPurpose::NewContract]);

        $this->assertSame($this->print($new), $this->print($replacing));
    }

    /**
     * A legal entity is held to what was agreed, so its papers print the clauses written for it -
     * on the contract, the summary of both shapes of term, and the installation protocol.
     *
     * Told apart by making the clauses for a legal entity say what everybody else's say: the
     * papers have to change, or they never printed them.
     *
     * @return void
     */
    public function testALegalEntityGetsTheClausesWrittenForIt(): void
    {
        $this->furnishTheContract();

        $asWritten = $this->everyClausedPaper(CustomerLegalStatus::LegalEntity);

        foreach (self::CLAUSES_BY_LEGAL_STATUS as $path) {
            Settings::set($path . '_legal_entity', Settings::getString($path));
        }

        foreach ($this->everyClausedPaper(CustomerLegalStatus::LegalEntity) as $paper => $printed) {
            $this->assertNotSame($asWritten[$paper], $printed, $paper . ' did not print the clause for a legal entity.');
        }
    }

    /**
     * Everybody else - a natural person, a sole trader, and a customer nobody has said anything
     * about - gets the clauses the law allows to be asked of a natural person, whatever the ones
     * for a legal entity say.
     *
     * @return void
     */
    public function testEverybodyElseGetsTheClausesForANaturalPerson(): void
    {
        $this->furnishTheContract();

        $legalStatuses = [CustomerLegalStatus::NaturalPerson, CustomerLegalStatus::SoleTrader, null];

        $asWritten = [];
        foreach ($legalStatuses as $legalStatus) {
            $asWritten[] = $this->everyClausedPaper($legalStatus);
        }

        foreach (self::CLAUSES_BY_LEGAL_STATUS as $path) {
            Settings::set($path . '_legal_entity', 'Lorem ipsum dolor sit amet.');
        }

        foreach ($legalStatuses as $index => $legalStatus) {
            $this->assertSame(
                $asWritten[$index],
                $this->everyClausedPaper($legalStatus),
                ($legalStatus->value ?? 'nobody') . ' printed a clause for a legal entity.',
            );
        }
    }

    /**
     * The summary carries a line for the customer to sign only where the deployment asks for one,
     * and never one for the provider.
     *
     * @return void
     */
    public function testTheSummaryHasALineForTheCustomerOnlyWhereAsked(): void
    {
        $this->furnishTheContract();

        $anchors = fn(): SignatureAnchors => SignatureAnchors::fromPdf($this->printedForACustomer(
            ContractDocumentType::ContractSummary,
            CustomerLegalStatus::NaturalPerson,
        ));

        $this->assertNull($anchors()->find(SignatureAnchors::CUSTOMER_SIGNATURE));

        Settings::set('core.documents.contracts.summary.customer_signature', true);

        $signed = $anchors();
        $this->assertNotNull($signed->find(SignatureAnchors::CUSTOMER_SIGNATURE));
        $this->assertNull($signed->find(SignatureAnchors::PROVIDER_SIGNATURE));
    }

    /**
     * The texts on withdrawing are printed for each kind of customer only once it is switched on,
     * on the papers that make or change a contract and on the summary, and never on an ending. A
     * customer nobody has said anything about counts as a natural person.
     *
     * @return void
     */
    public function testWithdrawalIsPrintedOnlyForThoseSwitchedOn(): void
    {
        $this->furnishTheContract();

        $switches = 'core.documents.contracts.contract.withdrawal_for.';
        $customers = [
            'natural person' => CustomerLegalStatus::NaturalPerson,
            'nobody' => null,
            'sole trader' => CustomerLegalStatus::SoleTrader,
            'legal entity' => CustomerLegalStatus::LegalEntity,
        ];
        $papers = function () use ($customers): array {
            $papers = [];
            foreach ($customers as $who => $legalStatus) {
                foreach ([ContractDocumentType::ContractNew, ContractDocumentType::ContractSummary] as $type) {
                    $papers[$who . ' on the ' . $type->value] = $this->printedForACustomer($type, $legalStatus);
                }
            }

            return $papers;
        };

        $off = $papers();

        foreach (
            [
                'natural_persons' => ['natural person', 'nobody'],
                'sole_traders' => ['sole trader'],
                'legal_entities' => ['legal entity'],
            ] as $switch => $told
        ) {
            Settings::set($switches . $switch, true);

            foreach ($papers() as $who => $paper) {
                if (in_array(strstr($who, ' on the ', true), $told, true)) {
                    $this->assertNotSame($off[$who], $paper, $who . ' was not told with ' . $switch . ' on.');
                } else {
                    $this->assertSame($off[$who], $paper, $who . ' was told with ' . $switch . ' on.');
                }
            }

            Settings::set($switches . $switch, false);
        }

        $amendment = fn(): string => $this->printedForACustomer(
            ContractDocumentType::ContractAmendment,
            CustomerLegalStatus::NaturalPerson,
        );
        $termination = fn(): string => $this->printedForACustomer(
            ContractDocumentType::ContractTermination,
            CustomerLegalStatus::NaturalPerson,
        );
        $amendmentOff = $amendment();
        $terminationOff = $termination();

        Settings::set($switches . 'natural_persons', true);

        $this->assertNotSame($amendmentOff, $amendment(), 'An amendment did not tell about withdrawal.');
        $this->assertSame($terminationOff, $termination(), 'An ending told about withdrawal.');
    }

    /**
     * The consent to record a disability or old age is asked of a natural person, whoever is told
     * about withdrawing.
     *
     * @return void
     */
    public function testTheConsentIsAskedOfANaturalPerson(): void
    {
        $this->furnishTheContract();

        $papers = fn(): array => [
            'natural person' => $this->printedForACustomer(
                ContractDocumentType::ContractNew,
                CustomerLegalStatus::NaturalPerson,
            ),
            'nobody' => $this->printedForACustomer(ContractDocumentType::ContractNew, null),
            'sole trader' => $this->printedForACustomer(
                ContractDocumentType::ContractNew,
                CustomerLegalStatus::SoleTrader,
            ),
            'legal entity' => $this->printedForACustomer(
                ContractDocumentType::ContractNew,
                CustomerLegalStatus::LegalEntity,
            ),
        ];

        $without = $papers();

        Settings::set(
            'core.documents.contracts.contract.texts.special_status_consent_text',
            '▢ yes / ▢ no - sed do eiusmod tempor.',
        );

        $with = $papers();

        foreach (['natural person', 'nobody'] as $who) {
            $this->assertNotSame($without[$who], $with[$who], $who . ' was not asked.');
        }

        foreach (['sole trader', 'legal entity'] as $who) {
            $this->assertSame($without[$who], $with[$who], $who . ' was asked.');
        }
    }

    /**
     * The withdrawal notice and form come filled in with what is known already: the provider and
     * where to send it, the customer as the contract names them, their billing address and the
     * services it provides.
     *
     * Told apart by writing the same details in by hand: the papers have to come out the same.
     *
     * @return void
     */
    public function testTheWithdrawalFormIsFilledInFromTheContract(): void
    {
        $this->furnishTheContract();
        Settings::set('core.documents.contracts.contract.withdrawal_for.natural_persons', true);

        $path = 'core.documents.contracts.contract.texts.withdrawal_attachment_html';
        $form = fn(string $html): string => $this->summaryPrintedWith($path, $html);

        $data = $this->forACustomer(ContractDocumentType::ContractSummary, CustomerLegalStatus::NaturalPerson);
        (new ContractPrintDataEnricher())->enrich($data);
        $address = $data->contract->billing_address;
        $services = array_values(array_unique(array_filter($data->activeBillings->extract('name')->toList())));

        $this->assertNotSame('', $address->full_name);
        $this->assertNotSame([], $services);

        $this->assertSame(
            $form('<p>' . implode(' | ', [
                h(Settings::getString('core.company.name')),
                h(Settings::getString('core.company.address')),
                h(Settings::getString('core.company.contracts.phone')),
                h(Settings::getString('core.company.contracts.email')),
                h($address->full_name),
                h($address->street_and_number_extra . ', ' . $address->zip_and_city),
                h(implode(', ', $services)),
                h((string)$data->contract->number),
            ]) . '</p>'),
            $form('<p>{company_name} | {company_address} | {contracts_phone} | {contracts_email} | '
                . '{customer_name} | {customer_address} | {services} | {contract_number}</p>'),
        );
    }

    /**
     * The summary of a new contract for a natural person, printed with one of the texts set as given.
     *
     * @param string $path Path of the text.
     * @param string $text What it says.
     * @return string
     */
    private function summaryPrintedWith(string $path, string $text): string
    {
        Settings::set($path, $text);

        return $this->printedForACustomer(ContractDocumentType::ContractSummary, CustomerLegalStatus::NaturalPerson);
    }

    /**
     * The notice with its form takes a page of its own after the summary, so that the form can be
     * sent back, and nothing else makes the paper longer.
     *
     * @return void
     */
    public function testTheWithdrawalFormIsAPageOfItsOwn(): void
    {
        $this->furnishTheContract();
        Settings::set('core.documents.contracts.contract.withdrawal_for.natural_persons', true);

        $path = 'core.documents.contracts.contract.texts.withdrawal_attachment_html';
        $pages = fn(string $html): int => (int)preg_match_all(
            '#/Type\s*/Page\b(?!s)#',
            $this->summaryPrintedWith($path, $html),
        );

        // an emptied text falls back to the shipped one, so a blank is what leaves the page out
        $this->assertSame($pages(' ') + 1, $pages('<p>Lorem ipsum.</p>'));
    }

    /**
     * The notice and its form go with the summary, printed once for the customer, and not with
     * the contract, printed in two copies.
     *
     * @return void
     */
    public function testTheNoticeGoesWithTheSummaryRatherThanTheContract(): void
    {
        $this->furnishTheContract();
        Settings::set('core.documents.contracts.contract.withdrawal_for.natural_persons', true);

        $printed = function (ContractDocumentType $type, string $html): string {
            Settings::set('core.documents.contracts.contract.texts.withdrawal_attachment_html', $html);

            return $this->printedForACustomer($type, CustomerLegalStatus::NaturalPerson);
        };

        $this->assertSame(
            $printed(ContractDocumentType::ContractNew, ' '),
            $printed(ContractDocumentType::ContractNew, '<p>Lorem ipsum.</p>'),
            'The contract carries the notice.',
        );
        $this->assertNotSame(
            $printed(ContractDocumentType::ContractSummary, ' '),
            $printed(ContractDocumentType::ContractSummary, '<p>Lorem ipsum.</p>'),
            'The summary does not carry the notice.',
        );
    }

    /**
     * The summary of a change of services says what the customer is changing to: its name, speeds
     * and price, and the services in the withdrawal form behind it.
     *
     * @return void
     */
    public function testTheSummaryOfAChangeSaysWhatTheServicesChangeTo(): void
    {
        $this->furnishTheContract();
        Settings::set('core.documents.contracts.contract.withdrawal_for.natural_persons', true);

        $day = new Date('2023-02-01');
        [$before, $after] = $this->aChangeOfServices($day);

        $summary = fn(array $billings): string => $this->print($this->summaryOf(
            ProposalPurpose::ServiceChange,
            $day,
            $billings,
        ));

        $this->assertSame($summary([$after]), $summary([$before, $after]));
        $this->assertNotSame($summary([$before]), $summary([$before, $after]));
    }

    /**
     * The summary of a new contract says what is provided from the day its version starts, and
     * what is agreed to come later only in the line written for it.
     *
     * @return void
     */
    public function testTheSummaryOfANewContractSaysWhatItStartsWith(): void
    {
        $this->furnishTheContract();

        $day = new Date('2023-02-01');
        [$before, $after] = $this->aChangeOfServices($day);

        $summary = function (string $line, array $billings) use ($day): string {
            Settings::set('core.documents.contracts.summary.texts.later_services', $line);

            return $this->print($this->summaryOf(ProposalPurpose::NewContract, $day, $billings));
        };

        $later = $summary('{date} | {services} | {price}', [$before, $after]);

        $this->assertSame(
            $summary($day . ' | Incididunt | ' . Number::currency(450), [$before, $after]),
            $later,
        );
        $this->assertNotSame($summary('{date} | {services} | {price}', [$before]), $later);
    }

    /**
     * A discount running out needs no line of its own: the price without it is printed already,
     * with the day it ends.
     *
     * @return void
     */
    public function testTheSummaryDoesNotRepeatThePriceAfterADiscount(): void
    {
        $this->furnishTheContract();

        $day = new Date('2023-02-01');
        [$discounted] = $this->aChangeOfServices($day);
        $full = clone $discounted;
        $full->set('billing_from', $day);
        $full->set('billing_until', null);
        $discounted->set('fixed_discount', Decimal::create('100', 2));

        $summary = fn(array $billings): string => $this->print($this->summaryOf(
            ProposalPurpose::NewContract,
            $day,
            $billings,
        ));

        $this->assertSame($summary([$discounted]), $summary([$discounted, $full]));

        $full->set('quantity', 2);

        $this->assertNotSame($summary([$discounted]), $summary([$discounted, $full]));
    }

    /**
     * The summary of a change is dated, and its file named, by the day the change takes effect,
     * the summary of a new contract by the day the contract starts.
     *
     * @return void
     */
    public function testTheSummaryIsDatedByTheDayItsPapersTakeEffect(): void
    {
        $this->furnishTheContract();

        $day = new Date('2023-02-01');
        $dates = [
            'amendment_effective' => [ProposalPurpose::ServiceChange, '2023-02-01'],
            'start_date' => [ProposalPurpose::NewContract, '2022-11-30'],
        ];

        foreach ($dates as $label => [$purpose, $dated]) {
            $data = fn(): ContractPrintData => $this->summaryOf($purpose, $day, $this->aChangeOfServices($day));
            $path = 'core.documents.common.labels.' . $label;
            $asWritten = $this->print($data());
            $said = Settings::getString($path);

            Settings::set($path, 'Lorem ipsum:');
            $this->assertNotSame($asWritten, $this->print($data()), $purpose->value . ' has no ' . $label . '.');
            Settings::set($path, $said);

            $this->assertSame(
                'Lorem ipsum dolor sit amet_contract-summary_' . $dated . '.pdf',
                (new ContractPrintPdfOutput())->filename($data(), false),
            );
        }
    }

    /**
     * The summary of a change leaves out the equipment the customer bought with other papers,
     * the summary of a new contract charges for it.
     *
     * @return void
     */
    public function testTheSummaryOfAChangeSellsNoEquipment(): void
    {
        $this->furnishTheContract();

        $day = new Date('2023-02-01');
        $router = new SoldEquipment([
            'serial_number' => 'SN-SOLD-1',
            'equipment_type' => new EquipmentType(['name' => 'Router', 'price' => Decimal::create('1500', 2)]),
        ]);

        // With nothing lent, the services section says whose the equipment is as well.
        $summary = function (ProposalPurpose $purpose, array $sold) use ($day): string {
            $data = $this->summaryOf($purpose, $day, $this->aChangeOfServices($day));
            $data->contract->set('borrowed_equipments', []);
            $data->contract->set('sold_equipments', $sold);

            return $this->print($data);
        };

        $this->assertSame(
            $summary(ProposalPurpose::ServiceChange, []),
            $summary(ProposalPurpose::ServiceChange, [$router]),
        );
        $this->assertNotSame(
            $summary(ProposalPurpose::NewContract, []),
            $summary(ProposalPurpose::NewContract, [$router]),
        );
    }

    /**
     * A tariff billed until the day given and another one from then on.
     *
     * @param \Cake\I18n\Date $day The day the services change.
     * @return array<\App\Model\Entity\Billing> The one before and the one after.
     * @phpstan-return array{0: \App\Model\Entity\Billing, 1: \App\Model\Entity\Billing}
     */
    private function aChangeOfServices(Date $day): array
    {
        $billing = fn(string $name, string $price, int $speed, Date $from, ?Date $until): Billing => new Billing([
            'billing_from' => $from,
            'billing_until' => $until,
            'quantity' => 1,
            'service' => new Service([
                'name' => $name,
                'price' => Decimal::create($price, 2),
                'connection_profile' => new ConnectionProfile([
                    'name' => $name,
                    'speed_down' => $speed,
                    'speed_up' => $speed,
                ]),
            ]),
        ]);

        return [
            $billing('Tempor', '650', 50000, new Date('2022-01-01'), $day->subDays(1)),
            $billing('Incididunt', '450', 30000, $day, null),
        ];
    }

    /**
     * The summary going with the papers of a proposal that bills for the services given.
     *
     * @param \App\Model\Enum\ProposalPurpose $purpose What the proposal is for.
     * @param \Cake\I18n\Date $day The day the proposal takes effect.
     * @param array<\App\Model\Entity\Billing> $billings The billings as it leaves them.
     * @return \App\Service\ContractPrint\ContractPrintData
     */
    private function summaryOf(ProposalPurpose $purpose, Date $day, array $billings): ContractPrintData
    {
        $version = $this->liveVersion();
        $version->set('valid_until', null);

        $data = $this->printData(ContractDocumentType::ContractSummary, $this->liveContract(), $version);
        $data->proposal = new ContractProposal(['purpose' => $purpose]);
        $data->effectiveDateOfAmendment = $day;
        $data->projectedBillings = $billings;

        return $data;
    }

    /**
     * Every paper that prints a clause on what leaving early costs, for a new contract committing
     * the customer and selling them a router at a discount, made out to a customer of the legal
     * status given.
     *
     * @param \App\Model\Enum\CustomerLegalStatus|null $legalStatus Who the customer is in law.
     * @return array<string, string> The papers, by what they are.
     */
    private function everyClausedPaper(?CustomerLegalStatus $legalStatus): array
    {
        $papers = [];

        foreach (['indefinite' => false, 'definite' => true] as $term => $definite) {
            foreach ([ContractDocumentType::ContractNew, ContractDocumentType::ContractSummary] as $type) {
                $papers[$type->value . ', ' . $term] = $this->printedForACustomer($type, $legalStatus, $definite);
            }
        }

        $papers[ContractDocumentType::HandoverInstallation->value] = $this->printedForACustomer(
            ContractDocumentType::HandoverInstallation,
            $legalStatus,
        );

        return $papers;
    }

    /**
     * One paper of a new contract committing the customer, with a router sold at a discount.
     *
     * @param \App\Model\Enum\ContractDocumentType $type Which paper.
     * @param \App\Model\Enum\CustomerLegalStatus|null $legalStatus Who the customer is in law.
     * @param bool $definite Whether the term is a fixed one rather than a minimum one.
     * @return string
     */
    private function printedForACustomer(
        ContractDocumentType $type,
        ?CustomerLegalStatus $legalStatus,
        bool $definite = false,
    ): string {
        return $this->print($this->forACustomer($type, $legalStatus, $definite));
    }

    /**
     * What printedForACustomer() prints, before it is printed.
     *
     * @param \App\Model\Enum\ContractDocumentType $type Which paper.
     * @param \App\Model\Enum\CustomerLegalStatus|null $legalStatus Who the customer is in law.
     * @param bool $definite Whether the term is a fixed one rather than a minimum one.
     * @return \App\Service\ContractPrint\ContractPrintData
     */
    private function forACustomer(
        ContractDocumentType $type,
        ?CustomerLegalStatus $legalStatus,
        bool $definite = false,
    ): ContractPrintData {
        $contract = $this->liveContract();
        $contract->customer->legal_status = $legalStatus;
        $contract->set('sold_equipments', [
            new SoldEquipment([
                'serial_number' => 'SN-SOLD-1',
                'equipment_type' => new EquipmentType([
                    'name' => 'Router',
                    'price' => Decimal::create('1500', 2),
                    'price_with_obligation' => Decimal::create('1', 2),
                ]),
            ]),
        ]);
        $this->withAFee($contract, '2000');

        $version = $this->liveVersion();
        $this->bound($version, committed: true);
        if ($definite) {
            $version->set('valid_until', $version->obligation_until);
        }

        $data = $this->printData($type, $contract, $version);
        $data->proposal = new ContractProposal(['purpose' => ProposalPurpose::NewContract]);

        return $data;
    }

    /**
     * One paper of a new contract, with its equipment projected as staying or not projected at all.
     *
     * @param \App\Model\Enum\ContractDocumentType $type Which paper.
     * @param bool $projected Whether the equipment is projected.
     * @return string
     */
    private function printedForANewContract(ContractDocumentType $type, bool $projected): string
    {
        $contract = $this->liveContract();
        $version = $this->liveVersion();
        $version->set('valid_until', null);

        $data = $this->printData($type, $contract, $version);
        $data->proposal = new ContractProposal(['purpose' => ProposalPurpose::NewContract]);

        if ($projected) {
            $data->projectedEquipment = new ProjectedEquipment($contract->borrowed_equipments, [], []);
        }

        return $this->print($data);
    }

    /**
     * A box of another kind, as a line adding it brings it.
     *
     * @return \App\Model\Entity\BorrowedEquipment
     */
    private function anotherBox(): BorrowedEquipment
    {
        return new BorrowedEquipment([
            'serial_number' => 'SN-NEW-1',
            'equipment_type' => new EquipmentType(['name' => 'Another box', 'price' => Decimal::create('2500', 2)]),
        ]);
    }

    /**
     * One paper of a contract replacing an earlier version.
     *
     * @param \App\Model\Enum\ContractDocumentType $type Which paper.
     * @param bool $reactivates Whether the connection is set up again.
     * @param bool $committed Whether the version carries a minimum term.
     * @param string|null $fee The activation fee to charge, where it is not the contract's own.
     * @return string
     */
    private function printed(
        ContractDocumentType $type,
        bool $reactivates,
        bool $committed = false,
        ?string $fee = null,
    ): string {
        $contract = $this->liveContract();
        $version = $this->liveVersion();

        $this->withAFee($contract, $fee ?? '2000');
        $this->bound($version, $committed);

        return $this->print($this->replacing($type, $contract, $version, $reactivates));
    }

    /**
     * What to print for a contract replacing an earlier version.
     *
     * @param \App\Model\Enum\ContractDocumentType $type Which paper.
     * @param \App\Model\Entity\Contract $contract The contract.
     * @param \App\Model\Entity\ContractVersion $version The version.
     * @param bool $reactivates Whether the connection is set up again.
     * @return \App\Service\ContractPrint\ContractPrintData
     */
    private function replacing(
        ContractDocumentType $type,
        Contract $contract,
        ContractVersion $version,
        bool $reactivates,
    ): ContractPrintData {
        $data = $this->printData($type, $contract, $version);
        $data->proposal = new ContractProposal([
            'purpose' => ProposalPurpose::NewContract,
            'terminates_contract_version_id' => self::VERSION_ID,
            'reactivates' => $reactivates,
        ]);

        return $data;
    }

    /**
     * Puts an activation fee on the contract, discounted to almost nothing for a commitment.
     *
     * @param \App\Model\Entity\Contract $contract The contract.
     * @param string $fee The full fee.
     * @return void
     */
    private function withAFee(Contract $contract, string $fee): void
    {
        $contract->set('activation_fee', Decimal::create($fee, 2));
        $contract->set('activation_fee_with_obligation', Decimal::create($fee === '0' ? '0' : '1', 2));
    }

    /**
     * Makes the version an indefinite one with a minimum term of two years, or with none.
     *
     * @param \App\Model\Entity\ContractVersion $version The version.
     * @param bool $committed Whether it carries one.
     * @return void
     */
    private function bound(ContractVersion $version, bool $committed): void
    {
        $version->set('valid_until', null);
        $version->set('obligation_until', $committed ? $version->valid_from->addMonths(24)->subDays(1) : null);
    }
}
