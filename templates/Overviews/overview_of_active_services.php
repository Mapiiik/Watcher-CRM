<?php
/**
 * @var \App\View\AppView $this
 * @var \Cake\Datasource\Paging\PaginatedResultSet<int, mixed> $services
 * @var \App\Model\Entity\Service|null $withoutService The billings without a service, if there are any.
 * @var list<\App\Service\ActiveServices\AccountingProfileSum> $accountingProfileSums
 * @var \Cake\I18n\Date $month_to_display
 * @var bool $settled Whether the month has been invoiced already.
 * @var bool $show_billings
 */

use App\Service\ActiveServices\AccountingProfileSum;
use Cake\Collection\Collection;
use PhpCollective\DecimalObject\Decimal;

$rows = [...$services, ...($withoutService !== null ? [$withoutService] : [])];
$invoicedHeading = $settled ? __('Invoiced') : __('To Be Invoiced');

$money = fn(Decimal $amount): string => $this->Number->currency($amount->toString());
$totalOf = fn(string $field): Decimal => array_reduce(
    $accountingProfileSums,
    fn(Decimal $total, AccountingProfileSum $sum): Decimal => $total->add($sum->{$field}),
    Decimal::create(0, 2),
);

// for information only where the month has been invoiced, taken away where it has not
$notBilledNow = fn(Decimal $amount): string => $settled
    ? '<span style="color: darkgray;">(' . $money($amount) . ')</span>'
    : $money(Decimal::create(0, 2)->subtract($amount));
?>
<?= $this->Form->create(null, ['type' => 'get', 'valueSources' => ['query', 'context']]) ?>
<div class="row">
    <div class="column">
        <?= $this->Form->control('month_to_display', [
            'label' => __('Month To Display'),
            'placeholder' => __('YYYY-MM'),
            'type' => 'month',
            'onchange' => $this::SUBMIT_ON_CHANGE,
        ]) ?>
    </div>
    <div class="column">
        <?= $this->Form->control('service_type_id', [
            'empty' => true,
            'onchange' => $this::SUBMIT_ON_CHANGE,
        ]) ?>
    </div>
    <div class="column">
        <?= $this->Form->control('access_technology', [
            'empty' => true,
            'onchange' => $this::SUBMIT_ON_CHANGE,
        ]) ?>
    </div>
    <div class="column">
        <?= $this->Form->control('access_point_id', [
            'empty' => true,
            'onchange' => $this::SUBMIT_ON_CHANGE,
        ]) ?>
    </div>
</div>
<div class="row">
    <div class="column">
        <?= $this->Form->control('show_billings', [
            'label' => __('Show Billings'),
            'type' => 'checkbox',
            'onchange' => $this::SUBMIT_ON_CHANGE,
        ]) ?>
    </div>
</div>
<?= $this->Form->end() ?>

<div class="overviews index content">
    <?= $this->AuthLink->link(__('List Overviews'), ['action' => 'index'], ['class' => 'button float-right']) ?>
    <?= $this->heading(__('Overview of Active Services')
        . ' - '
        . $month_to_display->i18nFormat('LLLL yyyy')) ?>

    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th><?= $this->Paginator->sort('name') ?></th>
                    <th><?= $this->Paginator->sort('price') ?></th>
                    <th><?= $this->Paginator->sort('ServiceTypes.name', __('Service Type')) ?></th>
                    <th><?= $this->Paginator->sort('ConnectionProfiles.radius_group', __('Connection Profile')) ?></th>
                    <?php if ($show_billings) : ?>
                    <th><?= __('Billings') ?></th>
                    <?php endif; ?>
                    <th><?= __('Number of Uses') ?></th>
                    <th><?= __('Number of Uses (nonbusiness)') ?></th>
                    <th><?= __('Sum') ?></th>
                    <th><?= __('Fixed Discount Sum') ?></th>
                    <th><?= __('Percentage Discount Sum') ?></th>
                    <th><?= __('Total Sum') ?></th>
                    <th><?= __('Total Sum (nonbusiness)') ?></th>
                    <th><?= h($invoicedHeading) ?></th>
                    <th class="actions"><?= __('Actions') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $service) : ?>
                <tr>
                    <td><?= h($service->name) ?></td>
                    <td><?= $service->price === null ?
                        '' : $this->Number->currency($service->price) ?></td>
                    <td><?= $service->service_type !== null ?
                        $this->Html->link(
                            $service->service_type->name ?? '(' . $service->service_type->id . ')',
                            [
                                'controller' => 'ServiceTypes',
                                'action' => 'view',
                                $service->service_type->id,
                            ],
                        ) : '' ?></td>
                    <td><?= $service->connection_profile !== null ?
                        $this->Html->link(
                            $service->connection_profile->radius_group,
                            [
                                'controller' => 'ConnectionProfiles',
                                'action' => 'view',
                                $service->connection_profile->id,
                            ],
                        ) : '' ?></td>
                    <?php if ($show_billings) : ?>
                    <td><?= $this->element('Contracts/Billings', [
                        'billings' => $service['billings'],
                        'customer_column' => true,
                        'contract_column' => true,
                        'disable_actions' => true,
                    ]) ?></td>
                    <?php endif; ?>
                    <td><?= $service->number_of_uses === null ?
                        '' : $this->Number->format($service->number_of_uses) ?></td>
                    <td><?= $service->number_of_uses_nonbusiness === null ?
                        '' : $this->Number->format($service->number_of_uses_nonbusiness) ?></td>
                    <td><?= $service->sum === null ?
                        '' : $this->Number->currency($service->sum) ?></td>
                    <td><?= $service->fixed_discount_sum === null ?
                        '' : $this->Number->currency($service->fixed_discount_sum) ?></td>
                    <td><?= $service->percentage_discount_sum === null ?
                        '' : $this->Number->currency($service->percentage_discount_sum) ?></td>
                    <td><?= $service->total_sum === null ?
                        '' : $this->Number->currency($service->total_sum) ?></td>
                    <td><?= $service->total_sum_nonbusiness === null ?
                        '' : $this->Number->currency($service->total_sum_nonbusiness) ?></td>
                    <td><?= $service->invoiced_sum === null ?
                        '' : $this->Number->currency($service->invoiced_sum) ?></td>
                    <td class="actions">
                        <?php if ($service !== $withoutService) : ?>
                            <?= $this->AuthLink->link(__('View'), [
                                'controller' => 'Services',
                                'action' => 'view',
                                $service->id,
                            ]) ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div>
        <?php $rowItems = new Collection($rows) ?>
        <?= __('Total Number of Uses') . ': '
            . $this->Number->format($rowItems->sumOf('number_of_uses')) ?><br>
        <?= __('Total Sum') . ': '
            . $this->Number->currency($rowItems->sumOf('total_sum')) ?><br>
    </div>
    <?php if ($accountingProfileSums !== []) : ?>
    <h4><?= __('Invoicing by Accounting Profile') ?></h4>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th><?= __('Accounting Profile') ?></th>
                    <th><?= __('Full Monthly Prices') ?></th>
                    <th><?= __('Contracts Not Billed Now') ?></th>
                    <th><?= __('Part of the Month and Rounding') ?></th>
                    <th><?= __('VAT Under Reverse Charge') ?></th>
                    <th><?= h($invoicedHeading) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($accountingProfileSums as $sum) : ?>
                <tr>
                    <td><?= h($sum->accountingProfile->name) ?></td>
                    <td><?= $money($sum->full) ?></td>
                    <td><?= $notBilledNow($sum->notBilledNow) ?></td>
                    <td><?= $money($sum->partOfMonth) ?></td>
                    <td><?= $money($sum->reverseChargeVat) ?></td>
                    <td><?= $money($sum->invoiced) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th><?= __('Total') ?></th>
                    <th><?= $money($totalOf('full')) ?></th>
                    <th><?= $notBilledNow($totalOf('notBilledNow')) ?></th>
                    <th><?= $money($totalOf('partOfMonth')) ?></th>
                    <th><?= $money($totalOf('reverseChargeVat')) ?></th>
                    <th><?= $money($totalOf('invoiced')) ?></th>
                </tr>
            </tfoot>
        </table>
    </div>
    <p>
        <?= __('Worked out from the billings as they are now.') ?>
        <?php if ($settled) : ?>
            <?= __('What changed after invoicing is settled by a credit note or an additional invoice.') ?>
            <?= __('The amount in brackets is for information only, it is included in what was invoiced.') ?>
        <?php endif; ?>
    </p>
    <?php endif; ?>
</div>
