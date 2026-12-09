<?php
declare(strict_types=1);

namespace App\Controller;

use App\Addresses\Check\AddressCheckRegistry;
use App\Contracts\Check\ContractCheckRegistry;
use App\Controller\Traits\CommonViewVarListsTrait;
use App\Maps\ContractMap;
use App\Model\Entity\Contract;
use App\Model\Entity\Customer;
use App\Model\Enum\CustomerDealer;
use App\Model\Table\ContractsTable;
use App\SledovaniTV\ApiClient as SledovaniTvApiClient;
use App\SledovaniTV\TelevisionServiceTypes;
use App\View\PdfView;
use Cake\Collection\Collection;
use Cake\Http\Response;
use Cake\I18n\Date;
use Cake\I18n\Number;
use Cake\Utility\Hash;
use Cake\Validation\Validation;
use Cake\View\Helper\HtmlHelper;
use Cake\View\View;
use CakeDC\Auth\Traits\IsAuthorizedTrait;
use Override;

/**
 * Contracts Controller
 *
 * @property \App\Model\Table\ContractsTable $Contracts
 */
class ContractsController extends AppController
{
    use CommonViewVarListsTrait;
    use IsAuthorizedTrait;

    /**
     * Returns supported output types
     */
    #[Override]
    public function viewClasses(): array
    {
        return [
            PdfView::class,
        ];
    }

    /**
     * Index method
     *
     * @return void Renders view
     */
    public function index(): void
    {
        // filter
        $conditions = [];
        if ($this->customer_id !== null) {
            $conditions = ['Contracts.customer_id' => $this->customer_id];
        }

        // search
        $search = $this->getRequest()->getQuery('search');
        if (!empty($search)) {
            $conditions[] = [
                'OR' => [
                    'Contracts.number ILIKE' => '%' . trim((string)$search) . '%',
                    'Contracts.subscriber_verification_code' => trim((string)$search),
                ],
            ];
        }

        // filter by contract state
        $contract_state_id = $this->getRequest()->getQuery('contract_state_id');
        if (is_string($contract_state_id) && Validation::uuid($contract_state_id)) {
            $conditions[] = [
                'Contracts.contract_state_id' => $contract_state_id,
            ];
        }

        // filter by service type
        $service_type_id = $this->getRequest()->getQuery('service_type_id');
        if (is_string($service_type_id) && Validation::uuid($service_type_id)) {
            $conditions[] = [
                'Contracts.service_type_id' => $service_type_id,
            ];
        }

        // pagination settings
        $this->paginate = [
            'order' => [
                'nid' => 'DESC',
            ],
            'sortableFields' => $this->sortableWithCustomerNumber($this->Contracts),
        ];

        // paginate results
        $contracts = $this->paginate($this->Contracts->find(
            'all',
            contain: [
                'Commissions',
                'ContractStates',
                'Customers',
                'InstallationAddresses',
                'InstallationTechnicians',
                'ServiceTypes',
                'UninstallationTechnicians',
            ],
            conditions: $conditions,
        ));

        $contractStates = $this->Contracts->ContractStates->find('list', order: [
            'name',
        ]);
        $serviceTypes = $this->Contracts->ServiceTypes->find('list', order: [
            'name',
        ]);

        $this->set(compact('contracts', 'contractStates', 'serviceTypes'));
    }

    /**
     * View method
     *
     * @param string|null $id Contract id.
     * @return void Renders view
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function view(?string $id = null): void
    {
        // determine whether to show historical records based on the user settings and query parameter
        $show_historical_records = $this->request->getQuery('show_historical_records');
        $show_historical_records ??= Hash::get($this->user_settings, 'customers.show_historical_records', false);
        $show_historical_records = (bool)$show_historical_records;
        // pass the value to the view
        $this->set('show_historical_records', $show_historical_records);

        $contain = [
            'Billings' => [
                'Contracts' => [
                    'ContractStates',
                ],
                'Services',
                'finder' => $show_historical_records ? 'all' : 'activeOrFuture',
            ],
            'BorrowedEquipments' => [
                'EquipmentTypes',
                'conditions' => $show_historical_records ?
                    [] : [
                        'OR' => [
                            'BorrowedEquipments.borrowed_until >=' => Date::now()->firstOfMonth(),
                            'BorrowedEquipments.borrowed_until IS' => null,
                        ],
                    ],
            ],
            'Commissions',
            'ContractStates',
            'ContractVersions' => [
                // What a version shows as "sent" is the latest of the proposals drawn up on it,
                // and each of those reads it off the proposal it went out in.
                'ContractProposals' => ['CustomerProposals'],
                'conditions' => $show_historical_records ?
                    [] : [
                        'OR' => [
                            'ContractVersions.valid_until >=' => Date::now()->firstOfMonth(),
                            'ContractVersions.valid_until IS' => null,
                        ],
                    ],
            ],
            'Customers' => [
                'CustomerLabels' => [
                    'Labels',
                    'sort' => [
                        'Labels.name',
                    ],
                    'conditions' => [
                        'OR' => [
                            'CustomerLabels.contract_id' => $id,
                            'CustomerLabels.contract_id IS' => null,
                        ],
                    ],
                ],
                'Tasks' => [
                    'Contracts',
                    'TaskStates',
                    'TaskTypes',
                    'Users',
                    'Collaborators',
                    'conditions' => [
                        'OR' => [
                            'Tasks.contract_id !=' => $id,
                            'Tasks.contract_id IS' => null,
                        ],
                    ],
                ],
            ],
            'InstallationAddresses',
            'InstallationTechnicians',
            'IpAddresses',
            'IpNetworks',
            'ServiceTypes',
            'Tasks' => [
                'TaskTypes',
                'TaskStates',
                'Users',
                'Collaborators',
            ],
            'SoldEquipments' => [
                'EquipmentTypes',
            ],
            'UninstallationTechnicians',
            'Creators',
            'Modifiers',
        ];

        if ($show_historical_records) {
            $contain = array_merge($contain, [
                'RemovedIpAddresses',
                'RemovedIpNetworks',
            ]);
        }

        $contract = $this->Contracts->get($id, contain: $contain);

        $this->set(compact('contract'));
    }

    /**
     * What does not add up on one contract, fetched on its own
     *
     * The checks come to about as much work as the rest of the page put together, and none of
     * it is what somebody opened the contract to read - so the page draws without them and
     * asks for them afterwards.
     *
     * Whoever opened this contract wants to see everything that does not add up on it, so the
     * filter that keeps the checks to what is running is lifted, and the ones that are
     * informational rather than faults are asked too. What would bury a listing of the whole
     * file is a line or two on one record.
     *
     * Most of the address checks are about a customer's address book rather than about one
     * contract and leave themselves out when asked; the one whose subject is the contracts
     * answers, which is why they are asked at all.
     *
     * @param string|null $id Contract id.
     * @return void Renders view
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function problems(?string $id = null): void
    {
        $contract = $this->Contracts->get($id);

        $problems = array_merge(
            (new ContractCheckRegistry(false, $contract->id))->findings(),
            (new AddressCheckRegistry(false, $contract->id))->findings(),
        );

        $this->viewBuilder()->setLayout('ajax');
        $this->set(compact('problems'));
    }

    /**
     * Map method
     *
     * Where the customer is and where the access point serving them stands, and how far that is.
     *
     * @param string|null $id Contract id.
     * @return void Renders view
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function map(?string $id = null): void
    {
        $contract = $this->Contracts->get($id, contain: [
            'Customers',
            'InstallationAddresses',
        ]);

        $connection = (new ContractMap(new HtmlHelper(new View())))->draw($contract);

        $this->set('mapMarkers', $connection->map->markers);
        $this->set('mapPolylines', $connection->map->polylines);
        $this->set('mapDistance', $connection->distance);
        $this->set(compact('contract'));
    }

    /**
     * Add method
     *
     * @return \Cake\Http\Response|null Redirects on successful add, renders view otherwise.
     */
    public function add(): ?Response
    {
        $contract = $this->Contracts->newEmptyEntity();
        $installationDateOffered = null;

        if ($this->customer_id !== null) {
            $contract->customer_id = $this->customer_id;
        }

        if ($this->getRequest()->is('post')) {
            $refresh = $this->getRequest()->getData('refresh');
            $contract = $this->Contracts->patchEntity(
                $contract,
                $this->dataWithNesting($this->Contracts, $this->getRequest()->getData()),
                // a form drawn again is not being saved, so what is not filled in yet is no error
                $refresh ? ['validate' => false] : [],
            );
            if ($refresh === 'sledovani_tv') {
                $installationDateOffered = $this->installationDateFromSledovaniTv($contract);
            } elseif ($refresh) {
                // only refresh
            } elseif ($this->Contracts->save($contract)) {
                $this->Flash->success(__('The contract has been saved.'));

                if (empty($contract->number)) {
                    $this->updateNumber($contract->id);
                }
                if (empty($contract->subscriber_verification_code)) {
                    $this->updateSubscriberVerificationCode($contract->id);
                }

                return $this->afterAddRedirect(['action' => 'view', $contract->id]);
            } else {
                // a state may ask for dates the form does not have, so its error would show nowhere
                $notOnTheForm = array_intersect_key(
                    $contract->getErrors(),
                    array_flip(['uninstallation_date', 'termination_date']),
                );
                if ($notOnTheForm !== []) {
                    $this->flashValidationErrors($notOnTheForm);
                }
                $this->Flash->error(__('The contract could not be saved. Please, try again.'));
            }
        }
        $customers = $this->customersList();
        $contractStates = $this->Contracts->ContractStates
            ->find('list', order: [
                'name',
            ])
            ->where([
                'ContractStates.usable_for_new_contract' => true,
            ]);
        $installationAddresses = $this->Contracts->InstallationAddresses->find(
            'list',
            order: [
                'company',
                'last_name',
                'first_name',
            ],
        );
        $serviceTypes = $this->Contracts->ServiceTypes->find('list', order: [
            'name',
        ]);
        // former technicians too, for a service put in some time before it is written down
        $installationTechnicians = $this->techniciansOffered(null);
        $commissions = $this->Contracts->Commissions->find('list', order: [
            'name',
        ]);

        if ($this->customer_id !== null) {
            $customers->where(['Customers.id' => $this->customer_id]);
            $installationAddresses->where([['InstallationAddresses.customer_id' => $this->customer_id]]);
        }

        $this->set(compact('contract', 'customers'));
        $this->set(compact(
            'contractStates',
            'installationAddresses',
            'serviceTypes',
            'installationTechnicians',
            'commissions',
        ));
        // the date can be loaded once a service type for television is chosen, so choosing one
        // draws the form again where any service type is for television
        $this->set('televisionServiceTypesSet', TelevisionServiceTypes::ids() !== []);
        $this->set('loadsFromSledovaniTv', TelevisionServiceTypes::includes($contract->service_type_id));
        $this->set(compact('installationDateOffered'));

        // load access points with ranges from NMS if possible (only active)
        $this->setAccessPointsViewVarListWithRanges(onlyActive: true);

        return null;
    }

    /**
     * The technicians a contract is offered, with the one it has now among them.
     *
     * The associations keep to those who are or have been dealers. A technician the form does not
     * offer would be taken off the contract by the next save, whoever it was.
     *
     * @param string|null $current The technician the contract has now.
     * @return list<array<string, mixed>>
     */
    private function techniciansOffered(?string $current): array
    {
        /** @var list<\App\Model\Entity\Customer> $technicians */
        $technicians = $this->Contracts->InstallationTechnicians->getTarget()
            ->find()
            ->where([
                'OR' => [
                    'dealer IN' => [CustomerDealer::Current, CustomerDealer::Former],
                    'id IS' => $current,
                ],
            ])
            ->orderBy([
                'dealer',
                'company',
                'last_name',
                'first_name',
            ])
            ->all()
            ->toList();

        return array_map(fn(Customer $dealer): array => [
            'value' => $dealer->id,
            'text' => $dealer->name_for_lists,
            'style' => $dealer->dealer == CustomerDealer::Current ? null : 'color: darkgray;',
        ], $technicians);
    }

    /**
     * Edit method
     *
     * @param string|null $id Contract id.
     * @return \Cake\Http\Response|null Redirects on successful edit, renders view otherwise.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function edit(?string $id = null): ?Response
    {
        $contract = $this->Contracts->get($id);
        $installationDateOffered = null;

        // asked of the record as it stands, before the form has had its say
        $minimum_connection_price_locked = !$this->mayChangeMinimumConnectionPrice($contract);

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $refresh = $this->getRequest()->getData('refresh');
            $contract = $this->Contracts->patchEntity(
                $contract,
                $this->getRequest()->getData(),
                $refresh ? ['validate' => false] : [],
            );
            if ($refresh === 'sledovani_tv') {
                $installationDateOffered = $this->installationDateFromSledovaniTv($contract);
            } elseif ($refresh) {
                // only refresh
            } elseif (
                $this->Contracts->save($contract, [
                    ContractsTable::CHANGE_MINIMUM_CONNECTION_PRICE => !$minimum_connection_price_locked,
                ])
            ) {
                $this->Flash->success(__('The contract has been saved.'));

                if (empty($contract->number)) {
                    $this->updateNumber($contract->id);
                }
                if (empty($contract->subscriber_verification_code)) {
                    $this->updateSubscriberVerificationCode($contract->id);
                }

                return $this->afterEditRedirect(['action' => 'view', $contract->id]);
            } else {
                $this->Flash->error(__('The contract could not be saved. Please, try again.'));
            }
        }
        $customers = $this->customersList();
        $contractStates = $this->Contracts->ContractStates->find('list', order: [
            'name',
        ]);
        $installationAddresses = $this->Contracts->InstallationAddresses->find(
            'list',
            order: [
                'company',
                'last_name',
                'first_name',
            ],
        );
        $serviceTypes = $this->Contracts->ServiceTypes->find(
            'list',
            order: [
                'name',
            ],
        );
        $installationTechnicians = $this->techniciansOffered($contract->getOriginal('installation_technician_id'));
        $uninstallationTechnicians = $this->techniciansOffered(
            $contract->getOriginal('uninstallation_technician_id'),
        );
        $commissions = $this->Contracts->Commissions->find('list', order: [
            'name',
        ]);

        if ($this->customer_id !== null) {
            $customers->where(['Customers.id' => $this->customer_id]);
            $installationAddresses->where([['InstallationAddresses.customer_id' => $this->customer_id]]);
        }

        $this->set(compact('contract', 'customers'));
        $this->set(compact(
            'contractStates',
            'installationAddresses',
            'serviceTypes',
            'installationTechnicians',
            'uninstallationTechnicians',
            'commissions',
            'minimum_connection_price_locked',
        ));
        $this->set('loadsFromSledovaniTv', TelevisionServiceTypes::includes($contract->service_type_id));
        $this->set(compact('installationDateOffered'));

        // load access points with ranges from NMS if possible
        $this->setAccessPointsViewVarListWithRanges(onlyActive: false, keep: $contract->access_point_id);

        return null;
    }

    /**
     * Whether the contract's minimum connection price is this request's to set.
     *
     * Anybody sets it while there is none. Once set, it is changed by whom the permissions let,
     * asked as an action of its own so that a role is given it in the permissions alone.
     *
     * @param \App\Model\Entity\Contract $contract The contract as it stands.
     * @return bool
     */
    private function mayChangeMinimumConnectionPrice(Contract $contract): bool
    {
        return $contract->minimum_connection_price === null
            || $this->isAuthorized(['controller' => 'Contracts', 'action' => 'changeMinimumConnectionPrice']);
    }

    /**
     * The day the first basic service SledovaniTV holds for the customer began, to be offered as
     * the installation date; where there is none to offer, a message says why.
     *
     * That service is the one the partner assigns, so its first day is the day the television was
     * set up; the viewer's registration is often a trial of their own before it. The day is only
     * offered beside the field, the way the usual term is: the field holds what the office put there.
     *
     * @param \App\Model\Entity\Contract $contract The contract as the form has it.
     * @return \Cake\I18n\Date|null
     */
    private function installationDateFromSledovaniTv(Contract $contract): ?Date
    {
        if (!TelevisionServiceTypes::includes($contract->service_type_id)) {
            $this->Flash->warning(__('The contract is not for SledovaniTV television.'));

            return null;
        }

        /** @var \App\Model\Entity\Customer|null $customer */
        $customer = $contract->customer_id === null ? null : $this->Contracts->Customers->find()
            ->where(['Customers.id' => $contract->customer_id])
            ->first();
        if ($customer === null) {
            $this->Flash->warning(__('Choose the customer first.'));

            return null;
        }

        $answer = SledovaniTvApiClient::getUsersOf($customer->number);
        if (!$answer->ok()) {
            $this->Flash->error($answer->unanswered()
                ? __('SledovaniTV did not answer. Please, try again later.')
                : __('SledovaniTV is not set up in this installation.'));

            return null;
        }

        $viewers = $answer->orFail();
        if ($viewers === []) {
            $this->Flash->warning(__('SledovaniTV has no viewer under the customer number {0}.', $customer->number));

            return null;
        }
        if (count($viewers) > 1) {
            $this->Flash->warning(__(
                'SledovaniTV has {0} viewers under the customer number {1}, so the date has to be entered by hand.',
                count($viewers),
                $customer->number,
            ));

            return null;
        }

        $since = $viewers[0]->basicServiceSince;
        if ($since === null) {
            $this->Flash->warning(__(
                'The viewer under the customer number {0} has no basic service from the partner yet.',
                $customer->number,
            ));

            return null;
        }

        return $since;
    }

    /**
     * Delete method
     *
     * @param string|null $id Contract id.
     * @return \Cake\Http\Response|null Redirects to index.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function delete(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);
        $contract = $this->Contracts->get($id);
        if ($this->Contracts->delete($contract)) {
            $this->Flash->success(__('The contract has been deleted.'));
        } else {
            $this->flashValidationErrors($contract->getErrors());
            $this->Flash->error(__('The contract could not be deleted. Please, try again.'));
        }

        return $this->afterDeleteRedirect(['action' => 'index']);
    }

    /**
     * Update contract number according to the format defined in the service type
     *
     * @param string|int|null $id Contract id.
     * @param bool $flash Enable flash messages
     * @return bool Return true on success false on failure
     */
    private function updateNumber(string|int|null $id = null, bool $flash = true): bool
    {
        $contract = $this->Contracts->get($id);
        $service_type = $this->Contracts->ServiceTypes->get($contract->service_type_id);

        // skip service types without defined number format
        if (empty($service_type->contract_number_format)) {
            return true;
        }

        // generate number
        /** @var \Cake\Datasource\ResultSetInterface<array-key, \App\Model\Entity\Contract> $result */
        $result = $this->Contracts->selectQuery()
            ->select([
                'number' => '(' . $service_type->contract_number_format . ')',
            ])
            ->contain([
                'Customers',
            ])
            ->where([
                'Contracts.id' => $contract->id,
            ])
            ->all();

        if ($result->count() == 1) {
            $firstResult = $result->first();
            if ($firstResult === null || $firstResult->number === null) {
                if ($flash) {
                    $this->Flash->error(__(
                        'The contract number could not be generated.'
                        . ' Please, check the format defined for the service type and try again.',
                    ));
                }

                return false;
            }

            // assign a number for the contract
            $contract->number = $firstResult->number;

            if (
                $this->Contracts->save($contract, [
                    'skipContractStateValidation' => true,
                ])
            ) {
                if ($flash) {
                    $this->Flash->success(__('The contract number has been updated.'));
                }

                return true;
            }
        }

        if ($flash) {
            $this->Flash->error(__('The contract number could not be updated. Please, try again.'));
        }

        return false;
    }

    /**
     * Update all contract numbers according to the format defined in the service type
     *
     * @param bool $force Update even where already set
     * @return \Cake\Http\Response|null Redirects to index.
     * @throws \Cake\Http\Exception\MethodNotAllowedException When badly called.
     */
    public function updateAllNumbers(bool $force = false): ?Response
    {
        $this->getRequest()->allowMethod(['post']);

        /** @var \Cake\Datasource\ResultSetInterface<array-key, \App\Model\Entity\Contract> $contracts */
        $contracts = $this->Contracts->find()->all();

        $count = 0;

        foreach ($contracts as $contract) {
            if ($force || empty($contract->number)) {
                if ($this->updateNumber($contract->id, false)) {
                    $count++;
                } else {
                    $this->Flash->error(
                        __('The contract numbers could not be updated. Please, try again.')
                        . ' (ID: ' . $contract->id . ')',
                    );
                }
            }
        }

        $this->Flash->success(
            __('The contract numbers have been updated.') . ' (' . Number::format($count) . ')',
        );

        return $this->redirect(['action' => 'index']);
    }

    /**
     * Update the subscriber verification code for the contract according to the format defined in the service type
     *
     * @param string|int|null $id Contract id.
     * @param bool $flash Enable flash messages
     * @return bool Return true on success false on failure
     */
    private function updateSubscriberVerificationCode(string|int|null $id = null, bool $flash = true): bool
    {
        $contract = $this->Contracts->get($id);
        $service_type = $this->Contracts->ServiceTypes->get($contract->service_type_id);

        // skip service types without defined subscriber verification code format
        if (empty($service_type->subscriber_verification_code_format)) {
            return true;
        }

        // generate subscriber verification code
        /** @var \Cake\Datasource\ResultSetInterface<array-key, \App\Model\Entity\Contract> $result */
        $result = $this->Contracts->selectQuery()
            ->select([
                'subscriber_verification_code' => '(' . $service_type->subscriber_verification_code_format . ')',
            ])
            ->where(['id' => $contract->id])
            ->all();

        if ($result->count() == 1) {
            $firstResult = $result->first();
            // check if subscriber verification code could be generated
            if ($firstResult === null || $firstResult->subscriber_verification_code === null) {
                if ($flash) {
                    $this->Flash->error(__(
                        'The subscriber verification code could not be generated.'
                        . ' Please, check the format defined for the service type and try again.',
                    ));
                }

                return false;
            }
            // assign subscriber verification code for the contract
            $contract->subscriber_verification_code = $firstResult->subscriber_verification_code;

            if (
                $this->Contracts->save($contract, [
                    'skipContractStateValidation' => true,
                ])
            ) {
                if ($flash) {
                    $this->Flash->success(__('The subscriber verification code has been updated.'));
                }

                return true;
            }
        }

        if ($flash) {
            $this->Flash->error(__('The subscriber verification code could not be updated. Please, try again.'));
        }

        return false;
    }

    /**
     * Update all subscriber verification codes for the contracts according to the format defined in the service type
     *
     * @param bool $force Update even where already set
     * @return \Cake\Http\Response|null Redirects to index.
     * @throws \Cake\Http\Exception\MethodNotAllowedException When badly called.
     */
    public function updateAllSubscriberVerificationCodes(bool $force = false): ?Response
    {
        $this->getRequest()->allowMethod(['post']);

        /** @var \Cake\Datasource\ResultSetInterface<array-key, \App\Model\Entity\Contract> $contracts */
        $contracts = $this->Contracts->find()->all();

        $count = 0;

        foreach ($contracts as $contract) {
            if ($force || empty($contract->subscriber_verification_code)) {
                if ($this->updateSubscriberVerificationCode($contract->id, false)) {
                    $count++;
                } else {
                    $this->Flash->error(
                        __('The subscriber verification codes could not be updated. Please, try again.')
                        . ' (ID: ' . $contract->id . ')',
                    );
                }
            }
        }

        $this->Flash->success(
            __('The subscriber verification codes have been updated.') . ' (' . Number::format($count) . ')',
        );

        return $this->redirect(['action' => 'index']);
    }

    /**
     * Set dates for related borrowed equipments
     *
     * @param string|null $id Contract id.
     * @return \Cake\Http\Response|null Redirects to view.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function setDatesForRelatedBorrowedEquipments(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post']);

        $contract = $this->Contracts->get($id, contain: [
            'BorrowedEquipments' => [
                'EquipmentTypes',
            ],
        ]);

        $borrowed_equipments = new Collection($contract->borrowed_equipments);

        $borrowed_equipments_to_install = $borrowed_equipments->match(['borrowed_from' => null]);
        $borrowed_equipments_to_uninstall = $borrowed_equipments->match(['borrowed_until' => null]);

        if ($contract->installation_date !== null) {
            if ($borrowed_equipments_to_install->isEmpty()) {
                $this->Flash->warning(__('No related borrowed equipments to install.'));
            } else {
                foreach ($borrowed_equipments_to_install as $borrowed_equipment) {
                    $borrowed_equipment = $this->Contracts->BorrowedEquipments->patchEntity($borrowed_equipment, [
                        'borrowed_from' => $contract->installation_date,
                    ]);

                    if ($this->Contracts->BorrowedEquipments->save($borrowed_equipment)) {
                        $this->Flash->success(
                            __('Installation') . ': '
                            . $borrowed_equipment->equipment_type->name
                            . ' - ' . __('The borrowed equipment has been saved.'),
                        );
                    } else {
                        $this->Flash->error(
                            __('Installation') . ': '
                            . $borrowed_equipment->equipment_type->name
                            . ' - ' . __('The borrowed equipment could not be saved. Please, try again.'),
                        );
                    }
                }
            }
        }

        if ($contract->uninstallation_date !== null) {
            if ($borrowed_equipments_to_uninstall->isEmpty()) {
                $this->Flash->warning(__('No related borrowed equipments to uninstall.'));
            } else {
                foreach ($borrowed_equipments_to_uninstall as $borrowed_equipment) {
                    $borrowed_equipment = $this->Contracts->BorrowedEquipments->patchEntity($borrowed_equipment, [
                        'borrowed_until' => $contract->uninstallation_date,
                    ]);

                    if ($this->Contracts->BorrowedEquipments->save($borrowed_equipment)) {
                        $this->Flash->success(
                            __('Uninstallation') . ': '
                            . $borrowed_equipment->equipment_type->name
                            . ' - ' . __('The borrowed equipment has been saved.'),
                        );
                    } else {
                        $this->Flash->error(
                            __('Uninstallation') . ': '
                            . $borrowed_equipment->equipment_type->name
                            . ' - ' . __('The borrowed equipment could not be saved. Please, try again.'),
                        );
                    }
                }
            }
        }

        return $this->redirect(['action' => 'view', $id]);
    }

    /**
     * Terminate related billings
     *
     * @param string|null $id Contract id.
     * @return \Cake\Http\Response|null Redirects to view.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function terminateRelatedBillings(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post']);

        $contract = $this->Contracts->get($id, contain: [
            'Billings' => [
                'Services',
            ],
        ]);

        $billings = new Collection($contract->billings);

        $billings_to_update = $billings->match(['billing_until' => null]);

        if ($contract->termination_date !== null) {
            if ($billings_to_update->isEmpty()) {
                $this->Flash->warning(__('No related billings to terminate.'));
            } else {
                foreach ($billings_to_update as $billing) {
                    $billing = $this->Contracts->Billings->patchEntity($billing, [
                        'billing_until' => $contract->termination_date,
                    ]);

                    if ($this->Contracts->Billings->save($billing)) {
                        $this->Flash->success(
                            $billing->name . ' - ' . __('The billing has been saved.'),
                        );
                    } else {
                        $this->flashValidationErrors($billing->getErrors());
                        $this->Flash->error(
                            $billing->name . ' - ' . __('The billing could not be saved. Please, try again.'),
                        );
                    }
                }
            }
        } else {
            $this->Flash->error(__('Please set a date until which the contract is valid.'));
        }

        return $this->redirect(['action' => 'view', $id]);
    }
}
