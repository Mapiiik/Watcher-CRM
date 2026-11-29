<?php
/**
 * Copyright 2010 - 2019, Cake Development Corporation (https://www.cakedc.com)
 *
 * Licensed under The MIT License
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright Copyright 2010 - 2018, Cake Development Corporation (https://www.cakedc.com)
 * @license MIT License (http://www.opensource.org/licenses/mit-license.php)
 */

use App\Model\Entity\User;
use App\Model\Enum\DocumentVariant;
use Cake\Http\ServerRequest;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validation;
use Files\Service\Documentations;

/*
 * This is a quick roles-permissions implementation
 * Rules are evaluated top-down, first matching rule will apply
 * Each line define
 *      [
 *          'role' => 'role' | ['roles'] | '*'
 *          'prefix' => 'Prefix' | , (default = null)
 *          'plugin' => 'Plugin' | , (default = null)
 *          'controller' => 'Controller' | ['Controllers'] | '*',
 *          'action' => 'action' | ['actions'] | '*',
 *          'allowed' => true | false | callback (default = true)
 *      ]
 * You could use '*' to match anything
 * 'allowed' will be considered true if not defined. It allows a callable to manage complex
 * permissions, like this
 * 'allowed' => function (array $user, $role, Request $request) {}
 *
 * Example, using allowed callable to define permissions only for the owner of the Posts to edit/delete
 *
 * (remember to add the 'uses' at the top of the permissions.php file for Hash, TableRegistry and Request
   [
        'role' => ['user'],
        'controller' => ['Posts'],
        'action' => ['edit', 'delete'],
        'allowed' => function(array $user, $role, Request $request) {
            $postId = Hash::get($request->params, 'pass.0');
            $post = TableRegistry::getTableLocator()->get('Posts')->get($postId);
            $userId = Hash::get($user, 'id');
            if (!empty($post->user_id) && !empty($userId)) {
                return $post->user_id === $userId;
            }
            return false;
        }
    ],
 */

/*
 * The people working in the application. The machine roles talk to it through the Api prefix and
 * are let in by rules of their own, so the ordinary pages are not theirs - not even the ones open
 * to everybody else.
 */
$staff = User::OFFICE_ROLES;

/*
 * Default permissions
 */
$permissions = [
    'CakeDC/Auth.permissions' => [
        //all bypass
        [
            'prefix' => false,
            'plugin' => null,
            'controller' => 'Users',
            'action' => [
                // signing in and out
                'login',
                'socialLogin',
                'verify',
                'logout',
                // a new password for somebody who has forgotten theirs
                'requestResetPassword',
                'resetPassword',
            ],
            'bypassAuth' => true,
        ],
        //admin role allowed to all the things
        // (Contracts::changeMinimumConnectionPrice is not a page: it says who may change a minimum
        // connection price already set, so another role is given it with a row of its own)
        [
            'role' => 'admin',
            'prefix' => '*',
            'extension' => '*',
            'plugin' => '*',
            'controller' => '*',
            'action' => '*',
        ],
        //specific actions allowed for all the staff in Users plugin
        [
            'role' => $staff,
            'plugin' => null,
            'controller' => 'Users',
            'action' => [
                'profile',
                'changePassword',
                'logout',
                'linkSocial',
                'callbackLinkSocial',
                'unlinkSocial',
                'userSettings',
                // everybody looks after their own one-time codes; taking them away from an account
                // (resetOneTimePasswordAuthenticator) is left to the admins
                'oneTimePassword',
                'disableOneTimePassword',
                'newRecoveryCodes',
                'recoveryCodes',
            ],
        ],
        //the root is where everybody arrives and is only ever a redirect, so no role may be
        //stopped at it - the page it then sends them to is what gets checked, there
        [
            'role' => '*',
            'prefix' => false,
            'plugin' => null,
            'controller' => 'Home',
            'action' => 'index',
        ],
        //the dashboard is the landing page, so every role has to get through it -
        //which cards it then draws is decided per role by the card registry
        [
            'role' => '*',
            'prefix' => false,
            'plugin' => null,
            'controller' => 'Dashboard',
            'action' => [
                'cards',
                'card',
            ],
        ],
        //always allow access to DebugKit
        [
            'role' => '*',
            'plugin' => 'DebugKit',
            'controller' => '*',
            'action' => '*',
            'bypassAuth' => true,
        ],
        //API access
        [
            'role' => [
                'api',
            ],
            'prefix' => 'Api',
            'plugin' => null,
            'controller' => [
                'Customers',
            ],
            'action' => [
                'index',
                'view',
                'customerPoints',
            ],
        ],
        //what the network management system asks before it lets a place of the network go
        [
            'role' => [
                'api',
            ],
            'prefix' => 'Api',
            'plugin' => null,
            'controller' => [
                'AccessPoints',
            ],
            'action' => [
                'references',
            ],
        ],
        //the tasks of the company are kept here, so this is where another application asks about
        //them - reading only, the same as above: the write actions exist on the controller but
        //are deliberately not granted, and would want Bearer authentication first
        [
            'role' => [
                'api',
            ],
            'prefix' => 'Api',
            'plugin' => null,
            'controller' => [
                'Tasks',
            ],
            'action' => [
                'index',
                'view',
                'search',
            ],
        ],
        //the network management system, with a role of its own: what it keeps up to date from
        //here and nothing else. `api` above stays for whoever signs in with it
        [
            'role' => [
                'watcher-nms',
            ],
            'prefix' => 'Api',
            'plugin' => null,
            'controller' => [
                'AccessPoints',
            ],
            'action' => [
                'references',
            ],
        ],
        [
            'role' => [
                'watcher-nms',
            ],
            'prefix' => 'Api',
            'plugin' => null,
            'controller' => [
                'Customers',
            ],
            'action' => [
                'customerPoints',
            ],
        ],
        [
            'role' => [
                'watcher-nms',
            ],
            'prefix' => 'Api',
            'plugin' => null,
            'controller' => [
                'Tasks',
            ],
            'action' => [
                'search',
            ],
        ],
        //the customer portal, which may ask only about the customers signed in to it
        [
            'role' => [
                'customer-portal',
            ],
            'prefix' => 'Api',
            'plugin' => null,
            'controller' => [
                'CustomerPortal',
            ],
            'action' => [
                'login',
                'customer',
                'consents',
                'password',
                'invoices',
                'invoiceDownload',
                'accessRequest',
                'access',
                'setAccess',
            ],
        ],
        //services that recognise a customer by the address they come from, such as a TV gateway
        [
            'role' => [
                'customer-identification',
            ],
            'prefix' => 'Api',
            'plugin' => null,
            'controller' => [
                'CustomerPortal',
            ],
            'action' => [
                'identify',
            ],
        ],
        //allow invoice download for API
        [
            'role' => [
                'api',
            ],
            'plugin' => 'Bookkeeping',
            'controller' => [
                'Invoices',
            ],
            'action' => [
                'download',
            ],
        ],
        //what all the staff may look at
        [
            'role' => $staff,
            'plugin' => null,
            'controller' => [
                'Settings',
            ],
            'action' => [
                'index',
            ],
        ],
        [
            'role' => $staff,
            'plugin' => null,
            'controller' => [
                'Customers',
            ],
            'action' => [
                'index',
                'view',
            ],
        ],
        //the findings on a record are fetched on their own so they do not hold its page up,
        //which makes them an action of their own - open to whoever may look at the record
        [
            'role' => $staff,
            'plugin' => null,
            'controller' => [
                'Customers',
                'Contracts',
            ],
            'action' => [
                'problems',
                'registerNote',
            ],
        ],
        [
            'role' => $staff,
            'plugin' => null,
            'controller' => [
                'Contracts',
                'ContractVersions',
                'Emails',
                'Phones',
                'Logins',
                'Addresses',
                'Billings',
                'ServiceOverrides',
                'ContractProposals',
                'CustomerProposals',
                'BorrowedEquipments',
                'SoldEquipments',
                'IpAddresses',
                'IpNetworks',
                'RemovedIpAddresses',
                'RemovedIpNetworks',
                'CustomerLabels',
            ],
            'action' => [
                'view',
            ],
        ],
        //what a customer will be invoiced is read by whoever may look at the billings
        [
            'role' => $staff,
            'plugin' => null,
            'controller' => 'Billings',
            'action' => [
                'preview',
            ],
        ],
        [
            'role' => $staff,
            'prefix' => 'Api',
            'plugin' => null,
            'controller' => [
                'AddressesBridge',
                'BusinessRegisterBridge',
                'GeocoderBridge',
            ],
            'action' => [
                'search',
            ],
        ],
        [
            'role' => $staff,
            'prefix' => 'Api',
            'plugin' => null,
            'controller' => [
                'AgentBridge',
            ],
            'action' => [
                'ping',
            ],
        ],
        [
            'role' => $staff,
            'prefix' => 'Api',
            'plugin' => null,
            'controller' => [
                'NetworkManagementSystemBridge',
            ],
            'action' => [
                'accessPoints',
                'routerosDevices',
                'ipAddressRanges',
            ],
        ],
        //allow tasks for technicians, sales and bookkeepers
        [
            'role' => [
                'customer-service-technician',
                'network-technician',
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Tasks',
            ],
            'action' => [
                'index',
                'view',
                'add',
                'edit',
            ],
        ],
        //allow index when customer_id is set for sales and bookkeepers
        [
            'role' => [
                'sales-representative',
                'bookkeeper',
            ],
            'plugin' => null,
            'controller' => [
                'Contracts',
                'ContractVersions',
                'Emails',
                'Phones',
                'Logins',
                'Addresses',
                'Billings',
                'ServiceOverrides',
                'BorrowedEquipments',
                'SoldEquipments',
                'IpAddresses',
                'IpNetworks',
                'RemovedIpAddresses',
                'RemovedIpNetworks',
                'CustomerLabels',
            ],
            'action' => [
                'index',
            ],
            'allowed' => function ($user, $role, ServerRequest $request) {
                return !empty($request->getParam('customer_id'));
            },
        ],
        //the maps are another way of looking, so whoever may look at a contract or a task may map it
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Contracts',
                'Tasks',
            ],
            'action' => [
                'map',
            ],
        ],
        //allow all indexes and views for sales-managers and network-managers
        [
            'role' => [
                'network-manager',
                'sales-manager',
                'manager',
            ],
            'plugin' => null,
            'controller' => '*',
            'action' => [
                'index',
                'view',
            ],
        ],
        //what was removed may be looked at and put back. Throwing it away for good stays with the
        //administrator, like the rest of what is on the shelf
        [
            'role' => [
                'manager',
            ],
            'plugin' => 'Files',
            'controller' => [
                'Trash',
            ],
            'action' => [
                'index',
                'download',
                'open',
                'thumbnail',
                'preview',
                'restore',
            ],
        ],
        //whoever may draw a paper up may see what has been filed and fetch it back
        //
        //Not narrowed to the record the file hangs on: printing is not either, so this is the
        //same door that has always been open rather than a wider one. What is on the shelf,
        //and unfiling anything, stays with the administrator.
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => 'Files',
            'controller' => [
                'FileLinks',
            ],
            'action' => [
                'index',
                'download',
                'open',
                'thumbnail',
                'preview',
            ],
        ],
        //the connections there to be had are the network's to keep
        [
            'role' => [
                'network-manager',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'AvailableConnections',
            ],
            'action' => [
                'add',
                'edit',
                'retire',
                'delete',
            ],
        ],
        //allow add/edit for sales and bookkeepers and network-managers
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Customers',
                'Contracts',
                'ContractVersions',
                'Emails',
                'Phones',
                'Logins',
                'Addresses',
                'Billings',
                'ServiceOverrides',
                'ContractProposals',
                'CustomerProposals',
                'BorrowedEquipments',
                'SoldEquipments',
                'IpAddresses',
                'IpNetworks',
                'CustomerLabels',
            ],
            'action' => [
                'add',
                'addFromRange',
                'edit',
                'conclude',
                'revoke',
                'restore',
                'send',
                'takeBackSending',
                'applyChanges',
                'serviceChange',
                'setDatesForRelatedBorrowedEquipments',
                'terminateRelatedBillings',
            ],
        ],
        //the papers: anybody who may look at the record may see what it has on file, and the
        //workbench is where they are looked at
        [
            'role' => $staff,
            'plugin' => null,
            'controller' => [
                'Documents',
            ],
            'action' => [
                'index',
                'manage',
            ],
        ],
        //drawing one up is the same act printing used to be, so it keeps the same company
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Documents',
            ],
            'action' => [
                'generate',
            ],
        ],
        //documentation: the staff who may look at a record may look at what is kept about it
        [
            'role' => [
                'customer-service-technician',
                'network-technician',
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Documentations',
            ],
            'action' => [
                'index',
                'view',
            ],
        ],
        //and fetch back the files kept in it - those only, what else is filed is for whoever draws
        //the papers up, the rule for them coming earlier
        [
            'role' => [
                'customer-service-technician',
                'network-technician',
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => 'Files',
            'controller' => [
                'FileLinks',
            ],
            'action' => [
                'download',
                'open',
                'thumbnail',
                'preview',
            ],
            //Keep it last: the rule is read key by key and this one ends the reading.
            'allowed' => function ($_user, $_role, ServerRequest $request): bool {
                $id = $request->getParam('pass.0');

                if (!is_string($id) || !Validation::uuid($id)) {
                    return false;
                }

                return TableRegistry::getTableLocator()->get('Files.FileLinks')->exists([
                    'FileLinks.id' => $id,
                    'FileLinks.model' => Documentations::MODEL,
                ]);
            },
        ],
        //and keeping it up to date goes with doing the work it records. Letting a folder go is
        //here too, unlike a paper we drew up: nothing in one was generated, so nothing is
        //unfrozen by removing it
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Documentations',
            ],
            'action' => [
                'add',
                'edit',
                'delete',
                'addFiles',
                'dropFile',
                'moveFile',
            ],
        ],
        //filing scans and putting them in order goes with drawing the papers up in the first place
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Documents',
            ],
            'action' => [
                'addPages',
                'movePage',
            ],
        ],
        //a scan that came back is the operator's own to correct, and so is a paper we drew that has
        //not gone anywhere - what is frozen is what somebody was handed, and nobody was handed
        //this one yet
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Documents',
            ],
            'action' => [
                'dropPage',
            ],
            //The page says whether it may go. The condition reads the record, so it also settles
            //whether AuthLink draws the button - the link and the request that follows it are asked
            //the very same question.
            'allowed' => function ($_user, $_role, ServerRequest $request): bool {
                $id = $request->getParam('pass.0');

                if (!is_string($id) || !Validation::uuid($id)) {
                    return false;
                }

                /** @var \Files\Model\Table\FileLinksTable $links */
                $links = TableRegistry::getTableLocator()->get('Files.FileLinks');
                /** @var \Files\Model\Entity\FileLink|null $link */
                $link = $links->find()
                    ->select(['FileLinks.model', 'FileLinks.foreign_key', 'FileLinks.variant'])
                    ->where(['FileLinks.id' => $id])
                    ->first();

                if ($link === null) {
                    return false;
                }

                //a scan that came back is the operator's own to correct
                if (DocumentVariant::tryFrom((string)$link->variant)?->isReceived() ?? false) {
                    return true;
                }

                //letting go of a paper we drew up is unfreezing it - the document may then be
                //drawn afresh - so it goes while what stands behind it may still be changed, and
                //that is the very question the papers are already asked
                $agenda = (string)$link->model;

                if (!in_array($agenda, ['ContractProposals', 'CustomerProposals'], true)) {
                    return false;
                }

                /** @var \App\Model\Table\ContractProposalsTable|\App\Model\Table\CustomerProposalsTable $proposals */
                $proposals = TableRegistry::getTableLocator()->get($agenda);
                /** @var \App\Model\Entity\ContractProposal|\App\Model\Entity\CustomerProposal|null $proposal */
                $proposal = $proposals->find()->where([$agenda . '.id' => $link->foreign_key])->first();

                return $proposal !== null && $proposals->mayBeEdited($proposal);
            },
        ],
        //allow delete of some items for sales and bookkeepers and network-managers
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Emails',
                'Phones',
                'Logins',
                'BorrowedEquipments',
                'SoldEquipments',
                'IpAddresses',
                'IpNetworks',
                'CustomerLabels',
            ],
            'action' => [
                'delete',
            ],
        ],
        //allow delete of a billing nobody has been invoiced for yet
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
            ],
            'plugin' => null,
            'controller' => [
                'Billings',
            ],
            'action' => [
                'delete',
            ],
            //The table says what may be taken back. The condition reads the record, so it also
            //settles whether AuthLink draws the button - the link and the request that follows
            //it are asked the very same question. Keep it last: the rule is read key by key and
            //this one ends the reading, so the role has to be matched before it.
            'allowed' => function ($_user, $_role, ServerRequest $request): bool {
                $id = $request->getParam('pass.0');

                if (!is_string($id) || !Validation::uuid($id)) {
                    return false;
                }

                /** @var \App\Model\Table\BillingsTable $billings */
                $billings = TableRegistry::getTableLocator()->get('Billings');
                /** @var \App\Model\Entity\Billing|null $billing */
                $billing = $billings->find()
                    ->select(['Billings.billing_from'])
                    ->where(['Billings.id' => $id])
                    ->first();

                return $billing !== null && $billings->mayBeDeleted($billing);
            },
        ],
        //allow delete of a contract version that is not signed and is not history yet
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'ContractVersions',
            ],
            'action' => [
                'delete',
            ],
            //The table says what may be taken back. The condition reads the record, so it also
            //settles whether AuthLink draws the button - the link and the request that follows
            //it are asked the very same question. Keep it last: the rule is read key by key and
            //this one ends the reading, so the role has to be matched before it.
            'allowed' => function ($_user, $_role, ServerRequest $request): bool {
                $id = $request->getParam('pass.0');

                if (!is_string($id) || !Validation::uuid($id)) {
                    return false;
                }

                /** @var \App\Model\Table\ContractVersionsTable $versions */
                $versions = TableRegistry::getTableLocator()->get('ContractVersions');
                /** @var \App\Model\Entity\ContractVersion|null $version */
                $version = $versions->find()
                    ->select(['ContractVersions.conclusion_date', 'ContractVersions.valid_from'])
                    ->where(['ContractVersions.id' => $id])
                    ->first();

                return $version !== null && $versions->mayBeDeleted($version);
            },
        ],
        //a proposal is settled by sending it: what stood behind a paper that has left the
        //building is neither changed nor removed afterwards
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'ContractProposals',
            ],
            'action' => [
                'recreate',
                'billingLine',
                'endBilling',
                'dropBillingLine',
                'equipmentLine',
                'returnEquipment',
                'dropEquipmentLine',
                'discardDocuments',
                'delete',
            ],
            //The table says what may still be touched. The condition reads the record, so it also
            //settles whether AuthLink draws the button - the link and the request that follows it
            //are asked the very same question. Keep it last: the rule is read key by key and this
            //one ends the reading, so the role has to be matched before it.
            'allowed' => function ($_user, $_role, ServerRequest $request): bool {
                $id = $request->getParam('pass.0');

                if (!is_string($id) || !Validation::uuid($id)) {
                    return false;
                }

                /** @var \App\Model\Table\ContractProposalsTable $proposals */
                $proposals = TableRegistry::getTableLocator()->get('ContractProposals');
                /** @var \App\Model\Entity\ContractProposal|null $proposal */
                // Whether the papers may still be touched is partly the envelope's to say, so it
                // comes along - the gate would otherwise have to fetch it a second time.
                $proposal = $proposals->find()
                    ->select([
                        'ContractProposals.id',
                        'ContractProposals.customer_proposal_id',
                        'ContractProposals.applied',
                        'ContractProposals.revoked',
                        'CustomerProposals.sent_date',
                        'CustomerProposals.conclusion_date',
                        'CustomerProposals.revoked',
                    ])
                    ->contain(['CustomerProposals'])
                    ->where(['ContractProposals.id' => $id])
                    ->first();

                if ($proposal === null) {
                    return false;
                }

                // The lines wait while a paper drawn from them is kept; the rest of the papers only
                // ask whether they may be touched at all.
                return match ($request->getParam('action')) {
                    'delete' => $proposals->mayBeDeleted($proposal),
                    'recreate' => $proposals->mayBeRecreated($proposal),
                    'billingLine',
                    'endBilling',
                    'dropBillingLine',
                    'equipmentLine',
                    'returnEquipment',
                    'dropEquipmentLine' => $proposals->mayChangeLines($proposal),
                    default => $proposals->mayBeEdited($proposal),
                };
            },
        ],
        //a proposal put to the customer is settled by sending it, the same as a contract's proposal: what has
        //left the building is not removed afterwards
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'CustomerProposals',
            ],
            'action' => [
                'delete',
            ],
            //The table says what may still go. The condition reads the record, so it also settles
            //whether AuthLink draws the button.
            'allowed' => function ($_user, $_role, ServerRequest $request): bool {
                $id = $request->getParam('pass.0');

                if (!is_string($id) || !Validation::uuid($id)) {
                    return false;
                }

                /** @var \App\Model\Table\CustomerProposalsTable $proposals */
                $proposals = TableRegistry::getTableLocator()->get('CustomerProposals');
                /** @var \App\Model\Entity\CustomerProposal|null $proposal */
                $proposal = $proposals->find()
                    ->select([
                        //asked for by name: what may still go is partly whether anything hangs on
                        //the proposal, and that is looked up by the proposal's own id
                        'CustomerProposals.id',
                        'CustomerProposals.sent_date',
                        'CustomerProposals.conclusion_date',
                    ])
                    ->where(['CustomerProposals.id' => $id])
                    ->first();

                return $proposal !== null && $proposals->mayBeDeleted($proposal);
            },
        ],
        //allow add/edit/delete of access credentials for network-managers
        [
            'role' => [
                'network-manager',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'AccessCredentials',
            ],
            'action' => [
                'add',
                'edit',
                'delete',
            ],
        ],
        //allow some overviews for network-managers, the checks among them: they are let into
        //the rack of overviews and work the whole file rather than one customer at a time, so
        //what does not add up in it is theirs to look up as much as anybody's
        [
            'role' => [
                'network-manager',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Overviews',
            ],
            'action' => [
                'index',
                'overviewOfActiveServices',
                'overviewOfCzechCustomerConnectionPoints',
                'overviewOfCzechCustomerConnectionSpeeds',
                'overviewOfCroatianQuarterlyReport',
                'overviewOfCroatianConnectionPoints',
                'overviewOfAddressProblems',
                'overviewOfContractProblems',
                'overviewOfCustomerProblems',
            ],
        ],
        //historical connections - only index and view
        //it is recorded by the historical connections update from the sources
        [
            'role' => [
                'network-technician',
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'HistoricalConnections',
            ],
            'action' => [
                'index',
                'view',
            ],
        ],
        //allow all in overviews for sales-managers
        [
            'role' => [
                'sales-manager',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Overviews',
            ],
            'action' => '*',
        ],
        //the office roles reach the checks from the dashboard and from the rack of overviews
        //alike; the rack itself only lists what whoever opened it may follow, so admitting
        //them to it shows them a shorter one rather than everything in it
        [
            'role' => [
                'bookkeeper',
                'sales-representative',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Overviews',
            ],
            'action' => [
                'index',
                'overviewOfAddressProblems',
                'overviewOfContractProblems',
                'overviewOfCustomerProblems',
                //what came in and what went out over a month is when invoicing starts and
                //stops, which is the bookkeeper's business as much as the sales manager's
                'overviewOfNewAndEndingContracts',
                'overviewOfNewAndEndingBillings',
            ],
        ],
        //enable customer message sending for network managers and sales managers
        [
            'role' => [
                'network-manager',
                'sales-manager',
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'CustomerMessages',
            ],
            'action' => [
                'add',
                'addBulk',
            ],
        ],
        //allow invoice view/download for sales
        [
            'role' => [
                'sales-representative',
                'manager',
            ],
            'plugin' => 'Bookkeeping',
            'controller' => [
                'Invoices',
            ],
            'action' => [
                'view',
                'download',
            ],
        ],
        //enable debtor blocking/unblocking for network managers and sales
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'manager',
            ],
            'plugin' => 'Bookkeeping',
            'controller' => [
                'Debtors',
            ],
            'action' => [
                'block',
                'unblock',
            ],
        ],
        //the customer's card in the accounting system may be written at once by whoever may edit the customer
        [
            'role' => [
                'network-manager',
                'sales-representative',
                'manager',
            ],
            'plugin' => 'Bookkeeping',
            'controller' => [
                'Partners',
            ],
            'action' => [
                'send',
            ],
        ],
        //allow all in bookkeeping plugin for sales-managers and bookkeepers
        [
            'role' => [
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => 'Bookkeeping',
            'controller' => '*',
            'action' => '*',
        ],
        //allow view/disconnect operations in RADIUS plugin for customer service technicians
        [
            'role' => [
                'customer-service-technician',
                'manager',
            ],
            'plugin' => 'Radius',
            'controller' => [
                'Accounts',
            ],
            'action' => [
                'view',
                'monitoring',
                'disconnectRequest',
            ],
        ],
        //allow all standard operations in RADIUS plugin for sales, bookkeepers and networks
        [
            'role' => [
                'network-technician',
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => 'Radius',
            'controller' => [
                'Accounts',
            ],
            'action' => [
                'view',
                'add',
                'edit',
                'monitoring',
                'disconnectRequest',
                'updateRelatedRecords',
                'removeMacAddress',
            ],
        ],
        //allow everybody reporting work to keep their work reports; whose reports they see is decided by the plugin
        [
            'role' => [
                'user',
                'customer-service-technician',
                'network-technician',
                'network-manager',
                'sales-representative',
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => 'WorkReports',
            'controller' => [
                'WorkReports',
                'WorkReportItems',
                'WorkReportOnCalls',
            ],
            'action' => [
                'index',
                'sheet',
                'submit',
                'reopen',
                'close',
                'note',
                'toggle',
                'finish',
                'add',
                'edit',
                'delete',
            ],
        ],
        //allow the work at the access points to those who look after the network or sell it
        [
            'role' => [
                'network-technician',
                'network-manager',
                'sales-manager',
                'manager',
            ],
            'plugin' => 'WorkReports',
            'controller' => [
                'WorkOverviews',
            ],
            'action' => [
                'byAccessPoint',
            ],
        ],
        //allow the work to invoice to those who invoice it
        [
            'role' => [
                'sales-manager',
                'bookkeeper',
                'manager',
            ],
            'plugin' => 'WorkReports',
            'controller' => [
                'WorkOverviews',
            ],
            'action' => [
                'toInvoice',
                'markInvoiced',
            ],
        ],
        //what a manager may do beyond the other roles, each thing given to it on its own
        [
            'role' => [
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'ContractProposals',
            ],
            'action' => [
                'settleWhatWasLeftOut',
            ],
        ],
        [
            'role' => [
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'DocumentationTypes',
                'EquipmentTypes',
                'TaskStates',
                'TaskTypes',
            ],
            'action' => [
                'add',
                'edit',
                'delete',
            ],
        ],
        //working out again who carries a label, but not writing the query behind one
        [
            'role' => [
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Labels',
            ],
            'action' => [
                'updateRelatedCustomerLabels',
            ],
        ],
        //deleting a billing whatever its dates, which moving them into an invoiced period would get to anyway
        [
            'role' => [
                'manager',
            ],
            'plugin' => null,
            'controller' => [
                'Billings',
            ],
            'action' => [
                'delete',
            ],
        ],
        [
            'role' => [
                'manager',
            ],
            'plugin' => 'WorkReports',
            'controller' => [
                'WorkCars',
                'WorkLabels',
                'WorkRates',
                'WorkReportItemTypes',
                'WorkReportWorkers',
                'WorkReportWorkerRecipients',
            ],
            'action' => [
                'index',
                'view',
                'add',
                'edit',
                'delete',
            ],
        ],
    ],
];

/*
 * Load local permissions if exists
 */
$localPermissionsFile = CONFIG . 'permissions_local.php';
if (file_exists($localPermissionsFile)) {
    $localPermissions = include $localPermissionsFile;
    /** @psalm-suppress RedundantCondition */
    if (is_array($localPermissions)) {
        // merge permissions - local first in order
        $permissions = array_merge_recursive($localPermissions, $permissions);
    }
}

/*
 * A rule that names no prefix is about the ordinary pages. Rbac would read it as any prefix and
 * open the controller of the same name under Api, past what guards a form. The key goes first
 * because a rule is read in order and ends at `allowed`.
 */
$permissions['CakeDC/Auth.permissions'] = array_map(
    fn(array $rule): array => array_merge(['prefix' => false], $rule),
    $permissions['CakeDC/Auth.permissions'],
);

return $permissions;
