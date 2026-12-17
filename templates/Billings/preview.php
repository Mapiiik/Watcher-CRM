<?php
/**
 * What the customer, or one contract of theirs, will be invoiced: the services down the side, the
 * months in which something changes across, and what each service comes to in each of them.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\Customer $customer
 * @var \App\Model\Entity\Contract|null $contract
 * @var list<\App\Service\BillingPreview\PreviewPeriod> $periods
 */

use App\Model\Entity\Billing;
use App\Service\BillingPreview\PreviewPeriod;
use App\Service\CustomerPrint\MonthlyInvoice;
use Cake\I18n\Date;
use PhpCollective\DecimalObject\Decimal;

$contracts = array_values(array_filter(
    $customer->contracts ?? [],
    fn($one): bool => !empty($one->billings),
));

// what a contract page lists is only its part of the common invoice, so the invoices are left out
$withInvoices = $contract === null;

$month = fn(Date $day): string => (string)$day->i18nFormat('LLLL yyyy');

$heading = function (PreviewPeriod $period) use ($month): string {
    if ($period->until === null) {
        // the month as it reads inside a sentence, which some languages decline
        return __('From {0}', (string)$period->from->i18nFormat('MMMM yyyy'));
    }

    if ($period->until->equals($period->from->lastOfMonth())) {
        return $month($period->from);
    }

    return $month($period->from) . ' - ' . $month($period->until);
};

$money = fn(Decimal $amount): string => $this->Number->currency($amount->toString());

$invoiceKey = fn(MonthlyInvoice $invoice): string => match (true) {
    $invoice->billing !== null => 'billing:' . $invoice->billing->id,
    $invoice->contract !== null => 'contract:' . $invoice->contract->id,
    default => 'common',
};

$invoiceName = fn(MonthlyInvoice $invoice): string => match (true) {
    $invoice->billing !== null => __('Separate Invoice') . ': ' . $invoice->billing->name,
    $invoice->contract !== null => __('Separate Invoice') . ': ' . $invoice->contract->number,
    default => __('Common Invoice'),
};

// one row for each invoice that is sent in any of the periods, in the order they first turn up
$invoiceRows = [];
foreach ($periods as $index => $period) {
    foreach ($period->invoices as $invoice) {
        $key = $invoiceKey($invoice);
        $invoiceRows[$key]['name'] ??= $invoiceName($invoice);
        $invoiceRows[$key]['totals'][$index] = $invoice->total;
    }
}
$separateInvoices = array_diff(array_keys($invoiceRows), ['common']) !== [];

$unbilled = array_filter($contracts, fn($one): bool => !$one->billed) !== [];

$reverseCharge = $customer->accounting_profile !== null && $customer->accounting_profile->reverse_charge;

$columns = 4 + count($periods);
?>
<div class="row">
    <aside class="column">
        <div class="side-nav">
            <h4 class="heading"><?= __('Actions') ?></h4>
            <?= $this->AuthLink->link(
                __('View Customer'),
                ['controller' => 'Customers', 'action' => 'view', $customer->id],
                ['class' => 'side-nav-item'],
            ) ?>
            <?php if ($contract !== null) : ?>
                <?= $this->AuthLink->link(
                    __('View Contract'),
                    ['controller' => 'Contracts', 'action' => 'view', $contract->id],
                    ['class' => 'side-nav-item'],
                ) ?>
            <?php endif; ?>
        </div>
    </aside>
    <div class="column column-90">
        <div class="billings preview content">
            <?= $contract === null
                ? $this->element('Customers/heading', ['doing' => __('Billing Preview')])
                : $this->element('Contracts/heading', ['doing' => __('Billing Preview')]) ?>

            <?php if ($contracts === []) : ?>
                <p><?= __('Nothing will be invoiced.') ?></p>
            <?php else : ?>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th><?= __('Service') ?></th>
                            <th><?= __('Billing From') ?></th>
                            <th><?= __('Billing Until') ?></th>
                            <th><?= __('Total Price') ?></th>
                            <?php foreach ($periods as $period) : ?>
                                <th><?= h($heading($period)) ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($contracts as $one) : ?>
                            <?php if ($contract === null) : ?>
                                <?php
                                $about = $this->Html->link((string)$one->number, [
                                    'controller' => 'Contracts',
                                    'action' => 'view',
                                    $one->id,
                                    'customer_id' => $one->customer_id,
                                ])
                                    . ($one->service_type !== null ? ' - ' . h($one->service_type->name) : '')
                                    . (!$one->billed ? ' - ' . h($one->contract_state->name) : '');
                                ?>
                            <tr style="<?= $one->style ?>">
                                <th colspan="<?= $columns ?>"><?= $about ?></th>
                            </tr>
                            <?php endif; ?>
                            <?php foreach ($one->billings as $billing) : ?>
                                <?php
                                $name = $this->Html->link(
                                    $billing->name,
                                    ['controller' => 'Billings', 'action' => 'view', $billing->id],
                                );
                                ?>
                            <tr style="<?= $billing->style ?><?= $one->billed ? '' : ' color: darkgray;' ?>">
                                <td><?= $name ?></td>
                                <td><?= h($billing->billing_from) ?></td>
                                <td><?= h($billing->billing_until) ?></td>
                                <td><?= $money($billing->total_price) ?></td>
                                <?php foreach ($periods as $index => $period) : ?>
                                    <?php
                                    $amount = $period->amountOf($billing);
                                    $before = $index > 0 ? $periods[$index - 1]->amountOf($billing) : null;
                                    $changed = $index > 0 && $amount !== null
                                        && ($before === null || !$amount->equals($before));

                                    $shown = $amount === null ? '' : $money($amount);
                                    // in a month already invoiced the state of now has no say
                                    if ($amount !== null && !$one->billed && !$period->settled) {
                                        $shown = '(' . $shown . ')';
                                    }
                                    if ($changed) {
                                        $shown = '<strong>' . $shown . '</strong>';
                                    }

                                    // where only some days of the period are billed, the cell says which
                                    $days = $period->billedDays($billing);
                                    $title = '';
                                    if ($days !== null) {
                                        $title = $days[1] === null
                                            ? __('From {0}', (string)$days[0])
                                            : $days[0] . ' - ' . $days[1];
                                    }
                                    ?>
                                <td<?= $title !== '' ? ' title="' . h($title) . '"' : '' ?>><?= $shown ?></td>
                                <?php endforeach; ?>
                            </tr>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <?php if ($withInvoices && $separateInvoices) : ?>
                            <?php foreach ($invoiceRows as $row) : ?>
                            <tr>
                                <td colspan="4"><?= h($row['name']) ?></td>
                                <?php foreach (array_keys($periods) as $index) : ?>
                                    <td><?= isset($row['totals'][$index]) ? $money($row['totals'][$index]) : '' ?></td>
                                <?php endforeach; ?>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <tr>
                            <th colspan="4"><?= __('Total Sum') ?></th>
                            <?php foreach ($periods as $period) : ?>
                                <th><?= $money($period->total) ?></th>
                            <?php endforeach; ?>
                        </tr>
                        <?php if ($reverseCharge) : ?>
                        <tr>
                            <td colspan="4"><?= __('VAT Base') ?> (<?= __('Reverse Charge') ?>)</td>
                            <?php foreach ($periods as $period) : ?>
                                <td><?= $money(Billing::calcVatBaseFromTotal(
                                    $period->total,
                                    $customer->accounting_profile->vat_rate,
                                )) ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <?php endif; ?>
                        <?php if ($unbilled) : ?>
                        <tr style="color: darkgray;">
                            <td colspan="4"><?= __('Contracts Not Billed Now') ?></td>
                            <?php foreach ($periods as $period) : ?>
                                <td><?= $period->settled ? '' : '(' . $money($period->unbilledTotal) . ')' ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <?php endif; ?>
                    </tfoot>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
