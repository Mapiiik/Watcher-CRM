<?php
/**
 * The installation date of a television contract, offered in the label of the field the way the
 * usual term is (`Contracts/usual_term_offer`), rather than filled into it.
 *
 * Before SledovaniTV is asked, the offer is to ask it: the form is drawn again with the day the
 * first basic service the partner assigned began. Then that day is offered, and one click puts it
 * into the field. The field only ever holds what the office put there.
 *
 * @var \App\View\AppView $this
 * @var bool $loadsFromSledovaniTv Whether the contract is for SledovaniTV television.
 * @var \Cake\I18n\Date|null $offered The day SledovaniTV gave, once asked.
 * @var string $day The id of the field the day goes into.
 */

// the field the lookup adds is not known to the form security check
$this->Form->unlockField('refresh');

if (!$loadsFromSledovaniTv) {
    return;
}

$link = $offered === null
    ? $this->Html->link(__('Load from SledovaniTV'), '#', [
        'onclick' => $this::refreshFor('sledovani_tv'),
    ])
    : $this->Html->link(__('Set the installation date to {0}', $offered), '#', [
        'onclick' => sprintf(
            'document.getElementById(%s).value = %s; return false;',
            json_encode($day, JSON_THROW_ON_ERROR),
            json_encode($offered->toDateString(), JSON_THROW_ON_ERROR),
        ),
    ]);

// Weighed like the text around it rather than like the label it sits in.
echo $this->Html->tag('span', '&nbsp;(' . $link . ')', ['class' => 'offered', 'style' => 'font-weight: normal;']);
