<?php
declare(strict_types=1);

namespace Bookkeeping\Provider\Eurofaktura;

use App\Http\Answer;
use App\Model\Entity\AccountingProfile;
use App\Model\Table\CustomersTable;
use Bookkeeping\Model\Entity\Invoice;
use Bookkeeping\Model\Enum\InvoiceExportFormat;
use Bookkeeping\Model\Enum\InvoiceImportFormat;
use Bookkeeping\Model\Enum\InvoiceSyncMode;
use Bookkeeping\Provider\AccountingProviderInterface;
use Bookkeeping\Provider\PartnerCardsTrait;
use Bookkeeping\Service\InvoiceImportProgress;
use Cake\Core\Configure;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use RuntimeException;
use Settings\Utility\Settings;

/**
 * Class EurofakturaProvider
 *
 * Main orchestration layer for the Eurofaktura / E-racuni accounting system.
 *
 * This provider acts as a thin coordination layer between the domain
 * (BookkeepingService) and the external accounting API.
 *
 * Responsibilities:
 * - Orchestrates invoice synchronization and submission
 * - Delegates transport to HttpClient
 * - Delegates payload construction to request builders
 * - Does NOT contain business logic
 * - Does NOT perform low-level API parsing
 *
 * The provider exposes a stable interface used by BookkeepingService,
 * regardless of the underlying accounting system.
 */
class EurofakturaProvider implements AccountingProviderInterface
{
    use LocatorAwareTrait;
    use PartnerCardsTrait;

    public const SETTINGS_ROOT = 'bookkeeping.accounting.providers.eurofaktura';

    /**
     * The most invoices one listing answers with. It does not say that there are more.
     */
    private const MOST_LISTED = 500;

    /**
     * Seconds to wait after a listing, as the API allows one request per second.
     */
    private const LISTING_PAUSE = 1;

    private EurofakturaCredentialsProvider $credentialsProvider;

    private HttpClient $httpClient;

    private JsonParser $jsonParser;

    private JsonRequestBuilder $jsonRequestBuilder;

    /**
     * Constructor.
     *
     * @param int $mostListed The most invoices one listing answers with.
     * @param int $listingPause Seconds to wait after a listing.
     */
    public function __construct(
        private readonly int $mostListed = self::MOST_LISTED,
        private readonly int $listingPause = self::LISTING_PAUSE,
    ) {
        $this->credentialsProvider = new EurofakturaCredentialsProvider();
        $this->httpClient = new HttpClient();
        $this->jsonParser = new JsonParser();
        $this->jsonRequestBuilder = new JsonRequestBuilder();
    }

    /**
     * Whatever the accounting system said, once it is known that it said something.
     *
     * Only the asking itself can fail here. A refusal is left to be read further on, because a
     * listing that matched nothing is refused in exactly the same words as one that went wrong,
     * and telling those two apart is the parser's job.
     *
     * @param \App\Http\Answer<array<mixed>> $answer What came of the asking.
     * @return array<string, mixed> What it answered.
     * @throws \RuntimeException When the asking failed.
     */
    private function body(Answer $answer): array
    {
        /** @var array<string, mixed> $data */
        $data = $answer->orFail(__d('bookkeeping', 'Eurofaktura / E-racuni is not configured.'));

        return $data;
    }

    /**
     * The body of an answer that also has to have gone the way it was asked to.
     *
     * For everything that is not a listing: nothing further reads these answers closely enough to
     * notice a refusal, so it is noticed here. A run that carried on past one would look like the
     * accounting system having lost what it was sent.
     *
     * @param \App\Http\Answer<array<mixed>> $answer What came of the asking.
     * @return array<string, mixed> The body, once it is one worth reading.
     * @throws \RuntimeException When the asking failed or the accounting system refused.
     */
    private function validBody(Answer $answer): array
    {
        $data = $this->body($answer);
        $response = $data['response'] ?? null;

        if (is_array($response) && ($response['status'] ?? null) !== 'ok') {
            $description = (string)($response['description'] ?? __d('bookkeeping', 'Unknown error'));

            throw new RuntimeException(
                __d(
                    'bookkeeping',
                    'Eurofaktura API error: {0}',
                    [str_replace(["\r", "\n"], ' ', $description)],
                ),
            );
        }

        // API-level error handling
        if (!empty($data['error'])) {
            throw new RuntimeException(
                __d(
                    'bookkeeping',
                    'Eurofaktura API error: {0}',
                    [$data['error']['message'] ?? __d('bookkeeping', 'Unknown error')],
                ),
            );
        }

        return $data;
    }

    /**
     * Whether the installation says where the API is and who signs in to it.
     *
     * @return bool
     */
    public function isConfigured(): bool
    {
        $credentials = $this->credentialsProvider->getDefault();

        return Settings::getString(self::SETTINGS_ROOT . '.api.url', '') !== ''
            && !in_array('', [$credentials->username, $credentials->secretKey, $credentials->token], true);
    }

    /**
     * Synchronize invoices from Eurofaktura / E-racuni.
     *
     * Fetches invoices changed since the given timestamp and maps them
     * into internal InvoiceDraft value objects.
     *
     * @param \Bookkeeping\Model\Enum\InvoiceSyncMode $mode Synchronization mode
     * @param \Cake\I18n\DateTime $lastChanges Timestamp of last successful sync.
     * @param \Bookkeeping\Service\InvoiceImportProgress|null $progress Where to say how far it has got.
     * @return list<\Bookkeeping\Model\ValueObject\InvoiceDraft>
     */
    public function syncInvoices(
        InvoiceSyncMode $mode,
        DateTime $lastChanges,
        ?InvoiceImportProgress $progress = null,
    ): array {
        return match ($mode) {
            InvoiceSyncMode::DELTA => $this->syncInvoicesDelta($lastChanges),
            InvoiceSyncMode::FULL => $this->syncInvoicesFull($progress),
        };
    }

    /**
     * DELTA sync – invoices issued or paid since last synchronization.
     *
     * @return list<\Bookkeeping\Model\ValueObject\InvoiceDraft>
     */
    private function syncInvoicesDelta(DateTime $lastChanges): array
    {
        return array_merge(
            $this->listInvoicesSince('issuedTimestamp', $lastChanges->subSeconds(1)),
            $this->listInvoicesSince('dateOfFullPayment', $lastChanges->startOfDay(), byDays: true),
        );
    }

    /**
     * List the invoices of a period, by halves when there are more of them than one listing gives.
     *
     * @param string $date The date to go by, as the API calls it.
     * @param \Cake\I18n\DateTime $from Beginning of the period.
     * @param \Cake\I18n\DateTime|null $to End of the period, null for no end.
     * @param bool $byDays Whether the date has no time.
     * @return list<\Bookkeeping\Model\ValueObject\InvoiceDraft>
     */
    private function listInvoicesSince(
        string $date,
        DateTime $from,
        ?DateTime $to = null,
        bool $byDays = false,
    ): array {
        $format = $byDays ? 'Y-m-d' : 'Y-m-d\TH:i:s';
        $criteria = [$date . 'From' => $from->format($format)];
        if ($to !== null) {
            $criteria[$date . 'To'] = $to->format($format);
        }

        $answer = $this->httpClient->send(
            $this->credentialsProvider->getDefault(),
            'SalesInvoiceList',
            $criteria,
        );
        $drafts = $this->jsonParser->parseSalesInvoiceList($this->body($answer));

        // Eurofaktura rate limit
        sleep($this->listingPause);

        if (count($drafts) < $this->mostListed) {
            return $drafts;
        }

        $end = $to ?? DateTime::now();
        $length = $byDays ? $from->diffInDays($end, false) : $from->diffInSeconds($end, false);

        if ($length < 1) {
            Log::warning(sprintf(
                'Eurofaktura may have more invoices with %s %s than it lists, a full synchronization brings them.',
                $date,
                $from->format($format),
            ));

            return $drafts;
        }

        $half = intdiv($length, 2);

        return array_merge(
            $this->listInvoicesSince(
                $date,
                $from,
                $byDays ? $from->addDays($half) : $from->addSeconds($half),
                $byDays,
            ),
            $this->listInvoicesSince(
                $date,
                $byDays ? $from->addDays($half + 1) : $from->addSeconds($half + 1),
                $to,
                $byDays,
            ),
        );
    }

    /**
     * FULL sync – iterate over all CRM customers and fetch invoices per buyer.
     *
     * @param \Bookkeeping\Service\InvoiceImportProgress|null $progress Where to say how far it has got.
     * @return list<\Bookkeeping\Model\ValueObject\InvoiceDraft>
     */
    private function syncInvoicesFull(?InvoiceImportProgress $progress): array
    {
        $customersTable = $this->fetchTable(CustomersTable::class);
        // a list, as counting a result set inside its own loop would end the loop
        /** @var list<\App\Model\Entity\Customer> $customers */
        $customers = $customersTable
            ->find()
            ->select(['nid'])
            ->orderBy([
                'Customers.nid' => 'ASC',
            ])
            ->all()
            ->toList();

        $buyerCodePrefix = Settings::getString(
            self::SETTINGS_ROOT . '.customers.code_prefix',
            '',
        );

        $drafts = [];

        foreach ($customers as $index => $customer) {
            $progress?->loadedCustomers($index, count($customers));

            $buyerCode = $buyerCodePrefix . $customer->number;

            $answer = $this->httpClient->send(
                $this->credentialsProvider->getDefault(),
                'SalesInvoiceList',
                [
                    'buyer' => $buyerCode,
                ],
            );

            $drafts = array_merge(
                $drafts,
                $this->jsonParser->parseSalesInvoiceList($this->body($answer)),
            );

            // Eurofaktura rate limit
            sleep($this->listingPause);
        }

        return $drafts;
    }

    /**
     * Send invoices to Eurofaktura / E-racuni via API.
     *
     * This method:
     * - Builds API payloads for invoice creation
     * - Sends them using HttpClient
     * - Performs only basic transport-level validation
     *
     * It does NOT:
     * - Generate invoice numbers
     * - Perform domain validation
     * - Interpret accounting rules
     *
     * @param list<\Bookkeeping\Model\ValueObject\InvoiceDraft> $invoices Invoice drafts to send.
     * @param \Cake\I18n\Date $invoicedMonth Invoiced month context.
     * @param \App\Model\Entity\AccountingProfile $accountingProfile Accounting profile and accounting context.
     * @return void
     */
    public function sendInvoices(
        array $invoices,
        Date $invoicedMonth,
        AccountingProfile $accountingProfile,
    ): void {
        foreach ($invoices as $invoice) {
            try {
                $useBuyerCode = (bool)Settings::get(
                    EurofakturaProvider::SETTINGS_ROOT . '.customers.use_buyer_code',
                    false,
                );
                $sendIssuedInvoiceByEmail = (bool)Settings::get(
                    EurofakturaProvider::SETTINGS_ROOT . '.invoice.send_issued_invoice_by_email',
                    false,
                );

                // 1) Send partner to API (if use_buyer_code is set)
                if ($useBuyerCode && $invoice->customer !== null) {
                    $this->sendPartners([$invoice->customer]);
                }

                // 2) Build SalesInvoice payload
                $salesInvoice = $this->jsonRequestBuilder->buildSalesInvoice(
                    $invoice,
                    $invoicedMonth,
                    $accountingProfile,
                );

                // 3) Send to API
                $answer = $this->httpClient->send(
                    $this->credentialsProvider->getForInvoiceIssuing(),
                    'SalesInvoiceCreate',
                    [
                        'SalesInvoice' => $salesInvoice,
                        'sendIssuedInvoiceByEmail' => $sendIssuedInvoiceByEmail,
                    ],
                );

                // 4) Validate response
                $this->validBody($answer);
            } catch (RuntimeException $e) {
                throw new RuntimeException(__d(
                    'bookkeeping',
                    'Failed to send invoice for customer {0}: {1}',
                    [
                        $invoice->customer->number ?? __d('bookkeeping', 'Unknown'),
                        $e->getMessage(),
                    ],
                ), $e->getCode(), previous: $e);
            }

            // 5) (Optional) store documentId / external reference
            // $data = $this->validBody($answer);
            // $documentId = $data['result']['id'] ?? null;

            // sleep two seconds because of rate limit
            sleep(2);
        }
    }

    /**
     * Send partners (customers) to Eurofaktura / E-racuni via API.
     *
     * This method:
     * - Builds API payloads for partner creation/update
     * - Sends them using HttpClient
     * - Performs only basic transport-level validation
     *
     * It does NOT:
     * - Interpret customer data
     * - Perform domain validation
     * - Resolve duplicates or conflicts
     *
     * @param list<\App\Model\Entity\Customer> $customers Customers to send.
     * @param int|null $timeout How long to wait for each answer at most, in seconds.
     * @return void
     */
    public function sendPartners(array $customers, ?int $timeout = null): void
    {
        foreach (self::partnersToWrite($customers) as $customer) {
            try {
                // 1) Build Partner payload
                $partner = $this->jsonRequestBuilder->buildPartner($customer);

                // 2) Send to API
                $answer = $this->httpClient->send(
                    $this->credentialsProvider->getForInvoiceIssuing(),
                    'PartnerImport',
                    [
                        'partner' => $partner,
                    ],
                    $timeout,
                );

                // 3) Validate response
                $this->validBody($answer);

                // 4) (Optional) store documentId / external reference
                // $data = $this->validBody($answer);
                // $partnerId = $data['result']['id'] ?? null;
            } catch (RuntimeException $e) {
                throw new RuntimeException(__d(
                    'bookkeeping',
                    'Failed to send partner for customer {0}: {1}',
                    [
                        $customer->number ?? __d('bookkeeping', 'Unknown'),
                        $e->getMessage(),
                    ],
                ), $e->getCode(), previous: $e);
            }

            // sleep one second because of rate limit
            sleep(1);
        }
    }

    /**
     * Export invoices into a file-based format.
     *
     * This method exists primarily for:
     * - manual accounting workflows
     * - legacy integrations
     * - audit or archival purposes
     *
     * @param list<\Bookkeeping\Model\ValueObject\InvoiceDraft> $invoices Invoice drafts.
     * @param \Cake\I18n\Date $invoicedMonth Invoiced month context.
     * @param \App\Model\Entity\AccountingProfile $accountingProfile Accounting profile and accounting context.
     * @param \Bookkeeping\Model\Enum\InvoiceExportFormat $format Export format.
     * @return string Absolute file path.
     */
    public function exportInvoices(
        array $invoices,
        Date $invoicedMonth,
        AccountingProfile $accountingProfile,
        InvoiceExportFormat $format,
    ): string {
        throw new RuntimeException(
            __d(
                'bookkeeping',
                'Not implemented in Eurofaktura Provider.',
            ),
        );
    }

    /**
     * Import invoices from an external file.
     *
     * Used mainly for:
     * - historical data migration
     * - one-off imports
     * - reconciliation workflows
     *
     * @param string $filePath Path to the import file.
     * @param \Bookkeeping\Model\Enum\InvoiceImportFormat $format Import format.
     * @return list<\Bookkeeping\Model\ValueObject\InvoiceDraft>
     */
    public function importInvoices(string $filePath, InvoiceImportFormat $format): array
    {
        throw new RuntimeException(
            __d(
                'bookkeeping',
                'Not implemented in Eurofaktura Provider.',
            ),
        );
    }

    /**
     * Generate an invoice number according to provider rules.
     *
     * NOTE:
     * In API-driven systems like Eurofaktura, invoice numbers are often
     * generated by the remote system itself. This method may therefore
     * be a no-op or delegate to configuration.
     *
     * @param \Cake\I18n\DateTime $date Invoice date.
     * @param bool $reverseCharge Whether reverse charge applies.
     * @return string Generated invoice number.
     */
    public function generateInvoiceNumber(DateTime $date, bool $reverseCharge): string
    {
        throw new RuntimeException(
            __d(
                'bookkeeping',
                'Not implemented in Eurofaktura Provider.',
            ),
        );
    }

    /**
     * Get the file path to the invoice PDF.
     *
     * Depending on state:
     * - return a locally cached file
     * - trigger a remote PDF download
     *
     * @param \Bookkeeping\Model\Entity\Invoice $invoice Invoice entity.
     * @return string Absolute path to the PDF file.
     */
    public function getInvoicePdfPath(Invoice $invoice): string
    {
        $filepath = Configure::read('Data.root')
            . DS . 'invoices'
            . DS . 'Invoice_' . strtr($invoice->number, '/', '-')
            . '_' . $invoice->creation_date->format('Y-m-d') . '.pdf';

        // 1) Check local cache
        if (file_exists($filepath)) {
            return $filepath;
        }

        // 2) Attempt to download from Eurofaktura API
        if (!empty($invoice->accounting_identifier)) {
            // Sleep one second because of rate limit
            sleep(1);

            // Attempt to download from Eurofaktura API
            $answer = $this->httpClient->send(
                $this->credentialsProvider->getDefault(),
                'SalesInvoiceGetPDF',
                [
                    'documentID' => $invoice->accounting_identifier,
                ],
            );

            // Validate response
            $this->validBody($answer);

            // Check for PDF data
            $data = $this->validBody($answer);

            if (isset($data['response']['result']['pdfFile'])) {
                // Decode base64 PDF content
                $pdfContent = base64_decode((string)$data['response']['result']['pdfFile'], true);

                if ($pdfContent === false) {
                    throw new RuntimeException(
                        __d(
                            'bookkeeping',
                            'Invalid PDF data received from Eurofaktura API.',
                        ),
                    );
                }

                // Save to file
                file_put_contents($filepath, $pdfContent);

                return $filepath;
            }
        }

        throw new RuntimeException(
            __d(
                'bookkeeping',
                'Invoice PDF not found or could not be downloaded: {0}',
                [$filepath],
            ),
        );
    }
}
