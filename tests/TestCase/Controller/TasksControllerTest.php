<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\TasksController;
use App\Model\Entity\Task;
use App\Test\Traits\ConfigureTestTrait;
use App\Test\Traits\ControllerTestTrait;
use App\Test\Traits\IdentityColumnTrait;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\TestSuite\EmailTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Maps\Marker;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * App\Controller\TasksController Test Case
 */
#[UsesClass(TasksController::class)]
class TasksControllerTest extends TestCase
{
    // saving a task mails whoever watches it; without this the message is left behind for
    // whichever test asks about mail next
    use ConfigureTestTrait;
    use ControllerTestTrait;
    use EmailTrait;
    use IdentityColumnTrait;
    use IntegrationTestTrait;

    /**
     * Customer owning the task from the Tasks fixture.
     *
     * @var string
     */
    private const CUSTOMER_ID = '403bab0e-52cd-4a8e-83f8-43c2457d0481';

    /**
     * Contract the nested routes hang off.
     *
     * @var string
     */
    private const CONTRACT_ID = '7f76dc3f-a11b-4109-958b-4b0382545a66';

    /**
     * Address the user the fixture task is assigned to can be reached at.
     *
     * @var string
     */
    private const USER_ADDRESS = 'operator@example.com';

    /**
     * The user the fixture task is assigned to.
     *
     * @var string
     */
    private const HOLDER_ID = '11edb519-be76-4d66-aea0-34188d31eae1';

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
        'app.Commissions',
        'app.ContractStates',
        'app.ServiceTypes',
        'app.Contracts',
        'app.Emails',
        'app.TaskStates',
        'app.TaskTypes',
        'app.Tasks',
        'app.TaskCollaborators',
    ];

    /**
     * Test index method
     *
     * The listing is sorted by `TaskStates.priority`, a column of a joined table, while it eager
     * loads the addresses of the customers - the combination the `subquery` strategy of CakePHP 5.4
     * turns into an `ORDER BY` over a column that is neither grouped nor aggregated, see
     * \App\Model\Table\AppTable::hasMany().
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testIndex(): void
    {
        $this->login();
        // the only fixture task is in a completed state
        $this->get('/tasks?show_completed=1');

        $this->assertResponseOk();

        /** @var iterable<\App\Model\Entity\Task> $tasks */
        $tasks = $this->viewVariable('tasks');
        $customers = [];
        foreach ($tasks as $task) {
            $customers[] = $task->customer;
        }

        $this->assertCount(1, $customers);
        $this->assertSame(self::CUSTOMER_ID, $customers[0]->id);
        $this->assertNotNull($customers[0]->installation_address);
    }

    /**
     * Every row offers its own address to be copied, and offers it whole.
     *
     * Planning work means pasting task links elsewhere, and a listing is where that is done from
     * - so what the control carries has to be the address as it would be typed: absolute, and
     * without the mark that says a page belongs inside the popup window. Half an address pasted
     * into a calendar is worse than none, because it looks like one.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testTheListingOffersEachTaskAddressToBeCopied(): void
    {
        $this->login();
        $this->get('/tasks?show_completed=1');

        $this->assertResponseOk();

        $this->assertResponseContains(
            'data-copy-url="http://localhost/tasks/view/' . $this->firstId('Tasks') . '"',
        );
    }

    /**
     * And the same address wherever the reader came to the task from.
     *
     * The listing is reachable under a customer and under a contract, and the router carries
     * that nesting into every link it builds unless it is told not to. Copied like that, the
     * address says as much about the way here as about the task - and the next person to follow
     * it lands beside a customer they were never shown.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testTheCopiedAddressIsTheTasksOwnWhereverItWasTakenFrom(): void
    {
        $this->login();
        $plainly = 'data-copy-url="http://localhost/tasks/view/' . $this->firstId('Tasks') . '"';

        $this->get('/customers/' . self::CUSTOMER_ID . '/tasks?show_completed=1');
        $this->assertResponseOk();
        $this->assertResponseContains($plainly, 'The listing read under a customer.');

        // the panel beside the customer itself, which is a template of its own
        $this->get('/customers/' . self::CUSTOMER_ID);
        $this->assertResponseOk();
        $this->assertResponseContains($plainly, 'The panel beside the customer.');
    }

    /**
     * The listing renders with the search filled in, which builds a different query than the plain
     * listing does and is therefore worth requesting on its own.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testIndexWithSearch(): void
    {
        $this->login();
        $this->get('/tasks?show_completed=1&search=Lorem');

        $this->assertResponseOk();
    }

    /**
     * The detail of a task renders.
     *
     * @return void
     * @link \App\Controller\TasksController::view()
     */
    public function testView(): void
    {
        $this->login();
        $this->get('/tasks/view/' . $this->firstId('Tasks'));

        $this->assertResponseOk();
    }

    /**
     * The form for a new task renders.
     *
     * @return void
     * @link \App\Controller\TasksController::add()
     */
    public function testAdd(): void
    {
        $this->login();
        $this->get('/tasks/add');

        $this->assertResponseOk();
    }

    /**
     * An account that does not take work on is not offered as somebody to hand a task to.
     *
     * Being able to sign in is a different question from being somebody a task can belong to: an
     * integration signs in too, and offering it here is only ever a way to lose a task.
     *
     * @return void
     * @link \App\Controller\TasksController::add()
     */
    public function testAddDoesNotOfferAnAccountThatHoldsNoTasks(): void
    {
        $users = $this->getTableLocator()->get('Users');
        /** @var \App\Model\Entity\User $integration */
        $integration = $users->get($this->firstId('Users'));

        // the switch only goes off once no task names the account, which is the rule the form
        // itself enforces - so the tasks are moved away first, exactly as it asks
        $this->getTableLocator()->get('Tasks')
            ->updateAll(['user_id' => null], ['user_id' => $integration->id]);
        $users->saveOrFail($users->patchEntity($integration, ['holds_tasks' => false], [
            'accessibleFields' => ['holds_tasks' => true],
        ]));

        $this->login();
        $this->get('/tasks/add');

        $this->assertResponseOk();

        /** @var iterable<array<string, mixed>> $offered */
        $offered = $this->viewVariable('users');
        $offeredIds = [];
        foreach ($offered as $option) {
            $offeredIds[] = $option['value'];
        }

        $this->assertNotContains($integration->id, $offeredIds);
    }

    /**
     * The listing opens on the operator's own tasks, unless their account holds none - narrowed
     * to it, the listing would always be empty, and the list of people does not even offer it,
     * so the filter would read as everybody's while showing nothing.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testIndexOpensOnEverybodysForAnAccountHoldingNoTasks(): void
    {
        $this->loginAs(self::HOLDER_ID);
        $this->get('/tasks?show_completed=1');

        $this->assertResponseOk();
        /** @var \Cake\Form\Form $filterForm */
        $filterForm = $this->viewVariable('filterForm');
        $this->assertSame(self::HOLDER_ID, $filterForm->getData('user_id'));

        // moved away first, as the rule switching the account off asks
        $tasks = $this->getTableLocator()->get('Tasks');
        $tasks->updateAll(['user_id' => null], ['user_id' => self::HOLDER_ID]);
        $users = $this->getTableLocator()->get('Users');
        $users->saveOrFail($users->patchEntity($users->get(self::HOLDER_ID), ['holds_tasks' => false], [
            'accessibleFields' => ['holds_tasks' => true],
        ]));

        $this->loginAs(self::HOLDER_ID);
        $this->get('/tasks?show_completed=1');

        $this->assertResponseOk();
        /** @var \Cake\Form\Form $filterForm */
        $filterForm = $this->viewVariable('filterForm');
        $this->assertNull($filterForm->getData('user_id'));
        $this->assertCount($tasks->find()->count(), $this->listedTaskIds());
    }

    /**
     * The form of an existing task renders.
     *
     * @return void
     * @link \App\Controller\TasksController::edit()
     */
    public function testEdit(): void
    {
        $this->login();
        $this->get('/tasks/edit/' . $this->firstId('Tasks'));

        $this->assertResponseOk();
    }

    /**
     * A task filled in on the form is really stored.
     *
     * Rendering the form proves the page is there; this proves the way through it works. The rules
     * of this table ask the task type what it requires, and those rules only ever run on a request
     * that carries data.
     *
     * @return void
     * @link \App\Controller\TasksController::add()
     */
    public function testAddStoresATask(): void
    {
        $this->login();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        // the fixtures write the identity column with the values they carry, which leaves the
        // identity itself where it started
        $this->advanceIdentity('tasks', 'nid');

        /** @var \App\Model\Entity\Task $existing */
        $existing = $this->getTableLocator()->get('Tasks')->get($this->firstId('Tasks'));

        $this->post('/tasks/add', [
            'subject' => 'Fault call-out',
            'task_type_id' => $existing->task_type_id,
            'task_state_id' => $existing->task_state_id,
            // the task type in the fixtures requires both of these, which is what the rules
            // asking it are for
            'customer_id' => $existing->customer_id,
            'contract_id' => $this->firstId('Contracts'),
        ]);

        $this->assertRedirect();
        /** @var \App\Model\Entity\Task $stored */
        $stored = $this->getTableLocator()->get('Tasks')
            ->find()
            ->where(['subject' => 'Fault call-out'])
            ->firstOrFail();
        $this->assertSame($existing->task_type_id, $stored->task_type_id);
    }

    /**
     * A task type that requires a customer refuses a task without one, and the operator is given
     * the form back rather than a redirect suggesting it went through.
     *
     * @return void
     * @link \App\Controller\TasksController::add()
     */
    public function testAddRefusesATaskMissingWhatTheTypeRequires(): void
    {
        $this->login();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->advanceIdentity('tasks', 'nid');

        $tasks = $this->getTableLocator()->get('Tasks');
        /** @var \App\Model\Entity\Task $existing */
        $existing = $tasks->get($this->firstId('Tasks'));
        $before = $tasks->find()->count();

        $this->post('/tasks/add', [
            'subject' => 'Signal check',
            'task_type_id' => $existing->task_type_id,
            'task_state_id' => $existing->task_state_id,
        ]);

        $this->assertResponseOk();
        $this->assertSame($before, $tasks->find()->count());
    }

    /**
     * A change made on the form reaches the record.
     *
     * The contract goes with it because the fixture leaves the task without one while its type
     * requires one - the record as the fixture writes it cannot be saved again at all, whatever is
     * being changed about it.
     *
     * @return void
     * @link \App\Controller\TasksController::edit()
     */
    public function testEditStoresTheChange(): void
    {
        $this->login();
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $taskId = $this->firstId('Tasks');
        $this->post('/tasks/edit/' . $taskId, [
            'subject' => 'Antenna replacement',
            'contract_id' => $this->firstId('Contracts'),
        ]);

        $this->assertRedirect();
        $this->assertSame(
            'Antenna replacement',
            $this->getTableLocator()->get('Tasks')->get($taskId)->subject,
        );
    }

    /**
     * The delete action runs and redirects. Whether the task really goes depends on what else still
     * references it, which is the application rules' business rather than this test's.
     *
     * @return void
     * @link \App\Controller\TasksController::delete()
     */
    public function testDelete(): void
    {
        $this->login();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->post('/tasks/delete/' . $this->firstId('Tasks'));

        $this->assertRedirect();
    }

    /**
     * Added under its customer and the contract, the record is filed under them without the form saying so.
     *
     * The form under a customer and the contract leaves those fields out - the route already says which record it is,
     * and the controller fills them in. Posting them in the body instead, as a test reaching the
     * flat route does, asks a different question and leaves this one unasked.
     *
     * @return void
     * @link \App\Controller\TasksController::add()
     */
    public function testAddUnderTheRouteFilesItUnderTheRoute(): void
    {
        $this->login();
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $before = $this->idsIn('Tasks');
        $this->post('/customers/' . self::CUSTOMER_ID . '/contracts/' . self::CONTRACT_ID . '/tasks/add', [
            'task_state_id' => $this->firstId('TaskStates'),
            'task_type_id' => $this->firstId('TaskTypes'),
            'subject' => 'Nested task',
        ]);

        $this->assertRedirect();
        $added = $this->addedRecord('Tasks', $before);
        $this->assertSame(self::CUSTOMER_ID, $added->get('customer_id'));
        $this->assertSame(self::CONTRACT_ID, $added->get('contract_id'));
    }

    /**
     * A change to somebody else's task tells them about it, and says it is a change rather than a
     * task they have not seen before.
     *
     * The person acting is logged in without an id of their own, so the task counts as being
     * somebody else's - which is what the notification hangs on.
     *
     * @return void
     * @link \App\Controller\TasksController::edit()
     */
    public function testEditNotifiesTheUserTheTaskIsAssignedTo(): void
    {
        $this->login();
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $taskId = $this->firstId('Tasks');
        $this->post('/tasks/edit/' . $taskId, [
            'subject' => 'Antenna replacement',
            'contract_id' => $this->firstId('Contracts'),
        ]);

        $this->assertRedirect();
        $this->assertMailCount(1);
        $this->assertMailSentTo(self::USER_ADDRESS);
        $this->assertMailSubjectContains('You have changes in task');
        $this->assertMailContainsHtml('Antenna replacement');
    }

    /**
     * A task saved by the very person holding it tells them nothing - they are looking at it.
     *
     * The footprint of the save is what says who acted, and where the same person saves a task
     * they already saved last time, the column is written with the value it already held. Asking
     * whether the save touched it cannot tell that apart from a save that never touched it at
     * all, so who acted has to be asked of the request instead.
     *
     * @return void
     * @link \Tasks\Model\Table\TasksTable::concernsSomebodyElse()
     */
    public function testATaskSavedByItsOwnHolderTellsThemNothing(): void
    {
        $this->loginAs(self::HOLDER_ID);
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $this->post('/tasks/edit/' . $this->firstId('Tasks'), [
            'subject' => 'Noted by the person holding it',
            'contract_id' => $this->firstId('Contracts'),
        ]);

        $this->assertRedirect();
        $this->assertNoMailSent();
    }

    /**
     * Closing a task through the form reports it, and the operator who closed it is told that it
     * went out.
     *
     * The report is sent from the model, which has no Flash of its own - so what this really asks
     * is whether the message buffer the model leaves behind reaches the controller that drains it.
     *
     * @return void
     * @link \App\Controller\TasksController::edit()
     */
    public function testClosingATaskReportsItAndSaysSoOnScreen(): void
    {
        $this->withConfigure(['Report.emails' => ['billing@example.com']]);
        $this->login();
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $tasks = $this->getTableLocator()->get('Tasks');
        $task = $tasks->get($this->firstId('Tasks'));

        // the fixture task is finished already, so it is reopened first and then closed for real
        $states = $this->getTableLocator()->get('TaskStates');
        $open = $states->find()->where(['completed' => false])->firstOrFail();
        $closed = $states->find()->where(['completed' => true])->firstOrFail();
        $tasks->saveOrFail($task->patch([
            'task_state_id' => $open->get('id'),
            // the fixture type insists on one and the fixture task names none
            'contract_id' => self::CONTRACT_ID,
        ]));

        $types = $this->getTableLocator()->get('TaskTypes');
        $types->saveOrFail($types->get($task->get('task_type_id'))->set('report_on_completion', true));

        $this->post('/tasks/edit/' . $task->get('id'), [
            'task_state_id' => $closed->get('id'),
            'contract_id' => $this->firstId('Contracts'),
        ]);

        $this->assertRedirect();
        $this->assertMailSentTo('billing@example.com');
        $this->assertMailSubjectContains('Task completed');
        $this->assertFlashMessage('Notification email sent. (billing@example.com)');
    }

    /**
     * The listing can be narrowed to what wants attention: a deadline near or past, or an
     * urgent mark whatever the date says.
     *
     * The fixture task is finished and dated years back, so the tasks this asks about are
     * written here - a deadline counted from today cannot be put in a fixture.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testIndexNarrowedToPressingTasks(): void
    {
        $pressing = $this->openTask(['critical_date' => Date::today()->addDays(2)]);
        $urgent = $this->openTask(['priority' => Task::PRIORITY_URGENT]);
        $quiet = $this->openTask(['critical_date' => Date::today()->addDays(400)]);
        // an estimate is a plan: gone by, it is news; still ahead, it is not
        $slipped = $this->openTask(['estimated_date' => Date::today()->subDays(3)]);
        $planned = $this->openTask(['estimated_date' => Date::today()->addDays(30)]);

        $this->login();
        $this->get('/tasks?pressing=1&stale=0&show_completed=0&user_id=');

        $this->assertResponseOk();

        $numbers = $this->listedTaskIds();
        $this->assertContains($pressing->id, $numbers);
        $this->assertContains($urgent->id, $numbers, 'urgent counts whatever its date says');
        $this->assertNotContains($quiet->id, $numbers);
        $this->assertContains($slipped->id, $numbers, 'the plan has slipped');
        $this->assertNotContains($planned->id, $numbers, 'a plan for later is not news yet');
    }

    /**
     * The listing can be narrowed to what has lain untouched. Nothing brings a forgotten
     * task back on its own, so this is what stands in for that.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testIndexNarrowedToStaleTasks(): void
    {
        $stale = $this->openTask([]);
        $fresh = $this->openTask([]);

        // the timestamp behavior writes `modified` on save, so it is set aside afterwards
        $this->getTableLocator()->get('Tasks')->updateAll(
            ['modified' => DateTime::now()->subDays(90)],
            ['id' => $stale->id],
        );

        $this->login();
        $this->get('/tasks?pressing=0&stale=1&show_completed=0&user_id=');

        $this->assertResponseOk();

        $numbers = $this->listedTaskIds();
        $this->assertContains($stale->id, $numbers);
        $this->assertNotContains($fresh->id, $numbers);
    }

    /**
     * The listing narrows to the types asked for, however many of them there are.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testIndexNarrowsToTheTaskTypesAsked(): void
    {
        $first = $this->openTask([]);
        $other = $this->taskType('Something else');
        $third = $this->taskType('Something else again');

        $second = $this->openTask(['task_type_id' => $other]);
        $fourth = $this->openTask(['task_type_id' => $third]);

        $this->login();
        $this->get('/tasks?user_id=&task_type_ids[]=' . $other . '&task_type_ids[]=' . $third);

        $this->assertResponseOk();

        $listed = $this->listedTaskIds();
        $this->assertNotContains($first->id, $listed);
        $this->assertContains($second->id, $listed);
        $this->assertContains($fourth->id, $listed);
    }

    /**
     * A filter cleared by hand asks for everything, and is remembered as such. An empty selection
     * arrives as the parameter with nothing in it, which is what the hidden field beside the list
     * submits - without it there would be no way back from a filter once set.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testIndexClearedOfItsTaskTypeFilterListsThemAll(): void
    {
        $first = $this->openTask([]);
        $second = $this->openTask(['task_type_id' => $this->taskType('Something else')]);

        // what the operator asked for the last time they were here
        $this->session(['Config.Tasks.filter' => [
            'user_id' => '',
            'task_type_ids' => [$second->get('task_type_id')],
        ]]);

        $this->login();
        $this->get('/tasks');

        $this->assertResponseOk();
        $this->assertNotContains($first->id, $this->listedTaskIds());

        $this->get('/tasks?task_type_ids=');

        $this->assertResponseOk();
        $this->assertContains($first->id, $this->listedTaskIds());
    }

    /**
     * The listing opens on the work the operator usually asks for, the same default the map
     * opens on - it is one answer to one question, asked in two places.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testIndexOpensOnWhatTheOperatorUsuallyAsksFor(): void
    {
        $first = $this->openTask([]);
        $other = $this->taskType('Something else');
        $second = $this->openTask(['task_type_id' => $other]);

        $this->login('admin', ['tasks' => ['task_type_ids' => [$other]]]);
        $this->get('/tasks?user_id=');

        $this->assertResponseOk();

        $listed = $this->listedTaskIds();
        $this->assertNotContains($first->id, $listed);
        $this->assertContains($second->id, $listed);

        $this->get('/tasks?user_id=&task_type_ids=');

        $this->assertResponseOk();
        $this->assertContains($first->id, $this->listedTaskIds(), 'Cleared by hand asks for all.');
    }

    /**
     * The settings are chosen from the lists the filters offer, and a finished state is not
     * among them - a default that hid everything still waiting would be a filter nobody meant
     * to set.
     *
     * @return void
     * @link \App\Controller\Traits\UserSettingsTrait::userSettings()
     */
    public function testTheSettingsOfferTheStatesWorthDefaultingTo(): void
    {
        $states = $this->getTableLocator()->get('TaskStates');
        $waiting = $states->saveOrFail($states->newEntity([
            'name' => 'Waiting for the settings',
            'color' => '#ff8800',
            'completed' => false,
            'priority' => 1,
        ]));
        $finished = $states->saveOrFail($states->newEntity([
            'name' => 'Done for the settings',
            'color' => '#cccccc',
            'completed' => true,
            'priority' => 1,
        ]));

        // the settings belong to a user, so the one signed in has to be one the table holds
        $users = $this->getTableLocator()->get('Users');
        $user = $users->find()->firstOrFail();
        $user->set('role', 'admin');
        $this->session(['Auth' => $user]);

        $this->get('/users/user-settings');

        $this->assertResponseOk();

        $offered = array_keys((array)$this->viewVariable('taskStates')->toArray());
        $this->assertContains($waiting->get('id'), $offered);
        $this->assertNotContains($finished->get('id'), $offered);

        $this->assertNotEmpty((array)$this->viewVariable('taskTypes')->toArray());
    }

    /**
     * What is chosen in the settings really is stored, nested where the filters read it from.
     *
     * @return void
     * @link \App\Controller\Traits\UserSettingsTrait::userSettings()
     */
    public function testTheSettingsRememberTheTaskTypesChosen(): void
    {
        $users = $this->getTableLocator()->get('Users');
        $user = $users->find()->firstOrFail();
        $user->set('role', 'admin');
        $this->session(['Auth' => $user]);
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $chosen = $this->firstId('TaskTypes');

        $this->post('/users/user-settings', [
            'user_settings' => [
                'tasks' => [
                    'task_type_ids' => [$chosen],
                ],
            ],
        ]);

        $this->assertRedirect();

        $stored = $users->get($user->get('id'));
        $this->assertSame([$chosen], $stored->get('user_settings')['tasks']['task_type_ids']);
    }

    /**
     * The two filters reach the form as booleans even where the request named neither.
     * `toBool()` answers `null` to a parameter that is not there, and the checkbox that
     * reads it back is declared as a plain bool.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testTheAttentionFiltersAreAlwaysBooleans(): void
    {
        $this->login();
        $this->get('/tasks');

        $this->assertResponseOk();

        /** @var \Cake\Form\Form $filterForm */
        $filterForm = $this->viewVariable('filterForm');

        $this->assertFalse($filterForm->getData('pressing'));
        $this->assertFalse($filterForm->getData('stale'));
    }

    /**
     * An unfinished task, in a state that counts as unfinished.
     *
     * @param array<string, mixed> $data What this task differs by.
     * @return \App\Model\Entity\Task
     */
    private function openTask(array $data): Task
    {
        $states = $this->getTableLocator()->get('TaskStates');
        $open = $states->find()->where(['completed' => false])->first();
        if ($open === null) {
            $open = $states->saveOrFail($states->newEntity([
                'name' => 'Open',
                'color' => '#ffffff',
                'completed' => false,
                'priority' => 1,
            ]));
        }

        $tasks = $this->getTableLocator()->get('Tasks');

        /** @var \App\Model\Entity\Task $task */
        $task = $tasks->saveOrFail($tasks->newEntity($data + [
            'task_type_id' => $this->firstId('TaskTypes'),
            'task_state_id' => $open->get('id'),
            'subject' => 'Written by the test',
            'priority' => Task::PRIORITY_NORMAL,
            // the fixture task type asks for both
            'customer_id' => self::CUSTOMER_ID,
            'contract_id' => self::CONTRACT_ID,
        ]));

        return $task;
    }

    /**
     * Another type of task, one the fixtures do not carry.
     *
     * @param string $name What it is called.
     * @return string The identifier it was written under.
     */
    private function taskType(string $name): string
    {
        $types = $this->getTableLocator()->get('TaskTypes');

        return $types->saveOrFail($types->newEntity([
            'name' => $name,
            // the tasks written by these tests name both
            'customer_required' => true,
            'contract_required' => true,
        ]))->get('id');
    }

    /**
     * The ids of the tasks the listing came back with.
     *
     * @return list<string>
     */
    private function listedTaskIds(): array
    {
        $ids = [];
        /** @var iterable<\App\Model\Entity\Task> $tasks */
        $tasks = $this->viewVariable('tasks');
        foreach ($tasks as $task) {
            $ids[] = $task->id;
        }

        return $ids;
    }

    /**
     * A task hangs on the map where its contract is installed, in its state's colour.
     *
     * @return void
     * @link \App\Controller\TasksController::map()
     */
    public function testMapDrawsAnOpenTaskWhereItsContractIs(): void
    {
        // The helper makes the open state, and gives it this colour, because the fixtures carry
        // only a finished one.
        $this->openTask([]);

        $this->login();
        $this->get('/tasks/map');

        $this->assertResponseOk();

        /** @var array<string, \Maps\Marker> $markers */
        $markers = $this->viewVariable('mapMarkers');
        $this->assertCount(1, $markers);

        $marker = reset($markers);
        $this->assertInstanceOf(Marker::class, $marker);
        // The installation address the fixtures place at 1, 1.
        $this->assertSame(1.0, $marker->position->lat);
        $this->assertSame(1.0, $marker->position->lng);
        $this->assertSame('#ffffff', $marker->color);
        $this->assertStringContainsString('Written by the test', $marker->content);
    }

    /**
     * The map is another way of looking at the tasks, so whoever is let to the listing is shown the
     * way to it and let in, and nobody else.
     *
     * @param string $role Role to sign in as.
     * @param bool $allowed Whether that role has the tasks.
     * @return void
     * @link \App\Controller\TasksController::map()
     */
    #[TestWith(['customer-service-technician', true])]
    #[TestWith(['network-technician', true])]
    #[TestWith(['network-manager', true])]
    #[TestWith(['sales-representative', true])]
    #[TestWith(['sales-manager', true])]
    #[TestWith(['bookkeeper', true])]
    #[TestWith(['manager', true])]
    #[TestWith(['user', false])]
    public function testWhoeverMayListTheTasksMayMapThem(string $role, bool $allowed): void
    {
        $this->login($role);
        $this->get('/tasks');
        if ($allowed) {
            $this->assertResponseOk();
            $this->assertResponseContains('href="/tasks/map"');
        } else {
            $this->assertRedirect('/');
        }

        $this->login($role);
        $this->get('/tasks/map');
        if ($allowed) {
            $this->assertResponseOk();
        } else {
            $this->assertRedirect('/');
        }
    }

    /**
     * A task whose address was never located is left off rather than drawn at nought.
     *
     * @return void
     * @link \App\Controller\TasksController::map()
     */
    public function testMapLeavesOffATaskWithNoPlace(): void
    {
        $addresses = $this->getTableLocator()->get('Addresses');
        $address = $addresses->get('ab4bab00-9fe8-48b1-beef-3832a4f933a8');
        $address->set('gps_y', null);
        $address->set('gps_x', null);
        $addresses->saveOrFail($address);

        $this->openTask([]);

        $this->login();
        $this->get('/tasks/map');

        $this->assertResponseOk();
        $this->assertSame([], $this->viewVariable('mapMarkers'));
    }

    /**
     * The finished ones are not what a round is planned around.
     *
     * @return void
     * @link \App\Controller\TasksController::map()
     */
    public function testMapLeavesOffACompletedTask(): void
    {
        $this->login();
        $this->get('/tasks/map');

        $this->assertResponseOk();
        $this->assertSame([], $this->viewVariable('mapMarkers'));
    }

    /**
     * The map can be narrowed the way the listing can, and to more than one kind of task at
     * once - a round is planned around the work that goes together, which is seldom all of one
     * type and nothing else.
     *
     * @return void
     * @link \App\Controller\TasksController::map()
     */
    public function testMapNarrowsToTheTaskTypesAsked(): void
    {
        // The one the fixtures carry is written first, because the helper takes whichever type it
        // finds and there must still be only one to find.
        $first = $this->openTask([]);
        $other = $this->taskType('Something else');
        $third = $this->taskType('Something else again');

        $this->openTask(['task_type_id' => $other]);
        $this->openTask(['task_type_id' => $third]);

        $this->assertNotSame($first->get('task_type_id'), $other);

        $this->login();
        $this->get('/tasks/map');

        $this->assertResponseOk();
        $this->assertCount(3, (array)$this->viewVariable('mapMarkers'), 'All are drawn unasked.');

        $this->get('/tasks/map?task_type_ids[]=' . $other);

        $this->assertResponseOk();
        $this->assertCount(1, (array)$this->viewVariable('mapMarkers'));

        $this->get('/tasks/map?task_type_ids[]=' . $other . '&task_type_ids[]=' . $third);

        $this->assertResponseOk();
        $this->assertCount(2, (array)$this->viewVariable('mapMarkers'));
    }

    /**
     * A filter cleared by hand asks for everything. An empty selection reaches the map as the
     * parameter with nothing in it, which is what the hidden field beside the list submits.
     *
     * @return void
     * @link \App\Controller\TasksController::map()
     */
    public function testMapClearedOfItsFilterDrawsEverything(): void
    {
        $this->openTask([]);
        $this->openTask(['task_type_id' => $this->taskType('Something else')]);

        $this->login();
        $this->get('/tasks/map?task_type_ids=&task_state_ids=');

        $this->assertResponseOk();
        $this->assertCount(2, (array)$this->viewVariable('mapMarkers'));
    }

    /**
     * The map opens on the work the operator usually asks for. What they settled on stands until
     * they say otherwise on the page itself - clearing the filter by hand asks for everything,
     * default or no default.
     *
     * @return void
     * @link \App\Controller\TasksController::map()
     */
    public function testMapOpensOnWhatTheOperatorUsuallyAsksFor(): void
    {
        $this->openTask([]);
        $other = $this->taskType('Something else');
        $this->openTask(['task_type_id' => $other]);

        $this->login('admin', ['tasks' => ['task_type_ids' => [$other]]]);
        $this->get('/tasks/map');

        $this->assertResponseOk();
        $this->assertCount(1, (array)$this->viewVariable('mapMarkers'));

        $this->get('/tasks/map?task_type_ids=');

        $this->assertResponseOk();
        $this->assertCount(2, (array)$this->viewVariable('mapMarkers'), 'Cleared by hand asks for all.');
    }

    /**
     * A finished state is not offered on the map, because the map draws what is still waiting and
     * picking one could only ever answer with an empty map.
     *
     * @return void
     * @link \App\Controller\TasksController::map()
     */
    public function testMapOffersOnlyTheStatesItCanDraw(): void
    {
        $states = $this->getTableLocator()->get('TaskStates');
        $waiting = $states->saveOrFail($states->newEntity([
            'name' => 'Waiting',
            'color' => '#ff8800',
            'completed' => false,
            'priority' => 1,
        ]));
        $finished = $states->saveOrFail($states->newEntity([
            'name' => 'Done',
            'color' => '#cccccc',
            'completed' => true,
            'priority' => 1,
        ]));

        $this->login();
        $this->get('/tasks/map');

        $this->assertResponseOk();

        $offered = array_keys((array)$this->viewVariable('taskStates')->toArray());
        $this->assertContains($waiting->get('id'), $offered);
        $this->assertNotContains($finished->get('id'), $offered);
    }

    /**
     * Signed in as somebody the fixtures actually carry, so that the identity has an id.
     *
     * `login()` makes one up on the spot, which is what most of these tests want - but a task
     * being somebody's own is a question about who is signed in, and an identity with no id can
     * never be anybody's.
     *
     * @param string $userId The user to sign in as.
     * @return void
     */
    private function loginAs(string $userId): void
    {
        $this->session(['Auth' => $this->getTableLocator()->get('Users')->get($userId)]);
    }

    /**
     * The form saves whoever else was picked out as being on the task.
     *
     * @return void
     * @link \App\Controller\TasksController::edit()
     */
    public function testEditStoresWhoElseIsOnTheTask(): void
    {
        $helper = $this->somebodyElse('helper');

        $this->login();
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $taskId = $this->firstId('Tasks');
        $this->post('/tasks/edit/' . $taskId, [
            'subject' => 'Two of us are going',
            'contract_id' => $this->firstId('Contracts'),
            'collaborators' => ['_ids' => [$helper]],
        ]);

        $this->assertRedirect();

        $task = $this->getTableLocator()->get('Tasks')->get($taskId, contain: ['Collaborators']);
        $this->assertSame([$helper], array_column($task->get('collaborators'), 'id'));
    }

    /**
     * Narrowed to one person, the listing holds the work they were put on as well as the work
     * they hold - which is what the dashboard card pointing at it holds.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testTheListingNarrowedToSomebodyHoldsWhatTheyWerePutOnToo(): void
    {
        $helper = $this->somebodyElse('helper');

        $tasks = $this->getTableLocator()->get('Tasks');
        $links = $this->getTableLocator()->get('TaskCollaborators');
        $links->saveOrFail($links->newEntity([
            'task_id' => $this->firstId('Tasks'),
            'user_id' => $helper,
        ]));

        // the fixture task is held by somebody else entirely, so the only way it can turn up is
        // through the list
        $tasks->updateAll(['user_id' => null], []);

        $this->login();
        $this->get('/tasks?show_completed=1&user_id=' . $helper);

        $this->assertResponseOk();
        $this->assertCount(1, (array)$this->viewVariable('tasks')->toArray());
    }

    /**
     * Asked to leave the collaborators out, the listing goes by who holds the task alone - the
     * work somebody was only put on drops out, and nobody's means nobody holds it.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testTheListingMayLeaveTheCollaboratorsOut(): void
    {
        $helper = $this->somebodyElse('helper');

        $tasks = $this->getTableLocator()->get('Tasks');
        $links = $this->getTableLocator()->get('TaskCollaborators');
        $links->saveOrFail($links->newEntity([
            'task_id' => $this->firstId('Tasks'),
            'user_id' => $helper,
        ]));
        $tasks->updateAll(['user_id' => null], []);
        $count = $tasks->find()->count();

        $this->login();
        $this->get('/tasks?show_completed=1&ignore_collaborators=1&user_id=' . $helper);

        $this->assertResponseOk();
        $this->assertCount(0, (array)$this->viewVariable('tasks')->toArray());

        // nobody's is every task nobody holds, helpers or not
        $this->get('/tasks?show_completed=1&ignore_collaborators=1&user_id=none');
        $this->assertResponseOk();
        $this->assertCount($count, (array)$this->viewVariable('tasks')->toArray());

        $this->get('/tasks?show_completed=1&ignore_collaborators=0&user_id=none');
        $this->assertCount($count - 1, (array)$this->viewVariable('tasks')->toArray());
    }

    /**
     * Somebody else with an account, so that a task can name two people.
     *
     * The password goes in past its setter, which reaches for a hasher the test environment does
     * not configure.
     *
     * @param string $username What to call them.
     * @return string Their identifier.
     */
    private function somebodyElse(string $username): string
    {
        $this->advanceIdentity('users', 'nid');

        $users = $this->getTableLocator()->get('Users');
        $person = $users->newEmptyEntity();
        $person->patch([
            'username' => $username,
            'email' => $username . '@example.com',
            'role' => 'user',
            'active' => true,
            'holds_tasks' => true,
        ], ['guard' => false]);
        $person->set('password', 'irrelevant-for-this-test', ['setter' => false]);

        return (string)$users->saveOrFail($person)->get('id');
    }

    /**
     * The form asks for a contract only of a customer, so taking the customer away takes the
     * contract with it.
     *
     * @return void
     * @link \App\Controller\TasksController::edit()
     */
    public function testATaskLosingItsCustomerLosesTheContract(): void
    {
        $this->login();
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $taskId = $this->firstId('Tasks');
        $tasks = $this->getTableLocator()->get('Tasks');
        $tasks->updateAll(
            ['customer_id' => $this->firstId('Customers'), 'contract_id' => $this->firstId('Contracts')],
            ['id' => $taskId],
        );

        $this->getTableLocator()->get('TaskTypes')->updateAll(
            ['customer_required' => false, 'contract_required' => false],
            ['1 = 1'],
        );

        $this->post('/tasks/edit/' . $taskId, ['customer_id' => '']);

        $this->assertRedirect();
        $task = $tasks->get($taskId);
        $this->assertNull($task->customer_id);
        $this->assertNull($task->contract_id);
    }

    /**
     * A number too long for the number of a task is searched for as text. It reached the database
     * as a number, and the search kept in the session then took the whole listing down.
     *
     * @return void
     * @link \App\Controller\TasksController::index()
     */
    public function testALongNumberIsSearchedForAsText(): void
    {
        $this->login();

        $this->get('/tasks?search=9999999999');

        $this->assertResponseOk();
    }
}
