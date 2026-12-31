<?php
/**
 * @var \App\View\AppView $this
 * @var bool $isConfigured
 * @var \Cake\I18n\DateTime|null $lastSync
 * @var \Queue\Model\Entity\QueuedJob|null $job
 */

use Bookkeeping\Model\Enum\InvoiceImportFormat;
use Bookkeeping\Model\Enum\InvoiceSyncMode;
use Bookkeeping\Service\InvoiceImportQueue;

$isPending = $job !== null && InvoiceImportQueue::isPending($job);

if ($isPending) {
    // only until the import is through
    $this->Html->meta(['http-equiv' => 'refresh', 'content' => '10'], null, ['block' => true]);
}
?>
<div class="row">
    <aside class="column">
        <div class="side-nav">
            <h4 class="heading"><?= __d('bookkeeping', 'Actions') ?></h4>
            <?= $this->AuthLink->link(
                __d('bookkeeping', 'List Invoices'),
                ['action' => 'index'],
                ['class' => 'side-nav-item'],
            ) ?>
        </div>
    </aside>
    <div class="column column-90">
        <div class="invoices content">
            <?= $this->heading(__d('bookkeeping', 'Import Invoices')) ?>
            <?php if ($job !== null) : ?>
            <p>
                <?= match (true) {
                    !$isPending && $job->completed === null =>
                        '<span class="warning-text">⚠ '
                        . __d('bookkeeping', 'The import started at {0} has failed.', h($job->fetched))
                        . '</span>',
                    !$isPending =>
                        __d('bookkeeping', 'The import finished at {0}.', h($job->completed)),
                    $job->fetched !== null =>
                        __d('bookkeeping', 'An import has been running since {0}.', h($job->fetched)),
                    default =>
                        __d('bookkeeping', 'An import has been waiting to start since {0}.', h($job->created)),
                } ?>
            </p>
                <?php if ($isPending && $job->fetched !== null && (string)$job->status !== '') : ?>
            <p><?= h($job->status) ?></p>
            <progress max="1" value="<?= h($job->progress) ?>" style="width: 100%;"></progress>
                <?php endif; ?>
                <?php if (!$isPending && (string)$job->output !== '') : ?>
            <pre style="white-space: pre-wrap;"><?= h($job->output) ?></pre>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php if ($isConfigured) : ?>
        <br>
        <div class="invoices form content">
            <?= $this->Form->create(null, ['url' => ['action' => 'import']]) ?>
            <fieldset>
                <?= $this->legend(__d('bookkeeping', 'Import from Accounting System')) ?>
                <p>
                    <?= $lastSync !== null
                        ? __d('bookkeeping', 'Last successful import: {0}', h($lastSync))
                        : __d('bookkeeping', 'No import has finished yet.') ?>
                </p>
            </fieldset>
            <?= $this->Form->button(__d('bookkeeping', 'Import Changes'), [
                'name' => 'mode',
                'value' => InvoiceSyncMode::DELTA->value,
                'title' => __d('bookkeeping', 'Invoices new, changed or paid since the last import'),
                'disabled' => $isPending,
            ]) ?>
            <?= $this->Form->button(__d('bookkeeping', 'Import All'), [
                'name' => 'mode',
                'value' => InvoiceSyncMode::FULL->value,
                'title' => __d('bookkeeping', 'All invoices the accounting system has'),
                'confirm' => __d(
                    'bookkeeping',
                    'Importing all invoices may take long. E-mails and other jobs wait until it is done. Continue?',
                ),
                'disabled' => $isPending,
            ]) ?>
            <?= $this->Form->end() ?>
        </div>
        <?php endif; ?>
        <br>
        <div class="invoices form content">
            <?= $this->Form->create(null, [
                'type' => 'file',
                'valueSources' => ['data', 'query'],
                'url' => ['action' => 'import'],
            ]) ?>
            <fieldset>
                <?= $this->legend(__d('bookkeeping', 'Import from File')) ?>
                <div class="row">
                    <div class="column">
                    <?php
                        echo $this->Form->control('file', [
                            'label' => __d('bookkeeping', 'File for Import'),
                            'type' => 'file',
                            'required' => true,
                        ]);
                        echo $this->Form->control('format', [
                            'empty' => true,
                            'type' => 'select',
                            'options' => InvoiceImportFormat::options(),
                            'label' => __d('bookkeeping', 'Import Format'),
                            'required' => true,
                        ]);
                        ?>
                    </div>
                    <div class="column">
                    </div>
                </div>
            </fieldset>
            <?= $this->Form->button(__d('bookkeeping', 'Submit'), ['disabled' => $isPending]) ?>
            <?= $this->Form->end() ?>
        </div>
    </div>
</div>
