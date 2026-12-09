<?php
declare(strict_types=1);

namespace App\Test\TestCase\SledovaniTV;

use App\SledovaniTV\ApiClient;
use App\SledovaniTV\Provider\TvUserPayloadNormalizer;
use Cake\Core\Configure;
use Cake\Http\Client\Response;
use Cake\Http\TestSuite\HttpClientTrait;
use Cake\TestSuite\LogTestTrait;
use Cake\TestSuite\TestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * App\SledovaniTV\ApiClient Test Case
 *
 * The blocking of debtors runs off these answers, so what matters is that an answer which is not
 * the one expected is read as nothing rather than taken apart. A refused login comes back with a
 * status of 200 and no list in it, and reading that as a list used to end the run.
 */
#[CoversClass(ApiClient::class)]
#[CoversClass(TvUserPayloadNormalizer::class)]
class ApiClientTest extends TestCase
{
    use HttpClientTrait;
    use LogTestTrait;

    /**
     * setUp method
     *
     * @return void
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Configure::write('SledovaniTv.username', 'partner');
        Configure::write('SledovaniTv.password', 'secret');

        $this->setupLog(['error', 'warning']);
    }

    /**
     * The list comes back as it arrived.
     *
     * @return void
     * @link \App\SledovaniTV\ApiClient::getUsers()
     */
    public function testTheListComesBackAsItArrived(): void
    {
        $this->mock('get-users', $this->jsonResponse([
            'users' => [['id' => '1', 'partnerid' => '2024001', 'active' => 1, 'suspended' => 0]],
        ]));

        $viewer = ApiClient::getUsers()->orFail()->first();

        $this->assertSame('2024001', $viewer?->partnerNumber);
        $this->assertTrue($viewer->canBeSuspended());
    }

    /**
     * An answer with no list in it is nobody, not a broken run.
     *
     * @return void
     * @link \App\SledovaniTV\ApiClient::getUsers()
     */
    public function testAnAnswerWithoutAListIsNobody(): void
    {
        $this->mock('get-users', $this->jsonResponse(['error' => 'Invalid partner']));

        $this->assertTrue(ApiClient::getUsers()->orFail()->isEmpty());
        $this->assertLogMessageContains('warning', 'without a list of users in it');
    }

    /**
     * A user was suspended only where the answer says so.
     *
     * @return void
     * @link \App\SledovaniTV\ApiClient::suspendUser()
     */
    public function testSuspendingIsOnlyReportedWhereItIsAnswered(): void
    {
        // The mocks are answered in the order they were added.
        $this->mock('suspend-user', $this->jsonResponse(['suspended' => true]));
        $this->mock('suspend-user', $this->jsonResponse(['error' => 'No such user']));

        $this->assertTrue(ApiClient::suspendUser('1')->data);
        $this->assertFalse(ApiClient::suspendUser('1')->data);
    }

    /**
     * The same for putting a user back.
     *
     * @return void
     * @link \App\SledovaniTV\ApiClient::unsuspendUser()
     */
    public function testUnsuspendingIsOnlyReportedWhereItIsAnswered(): void
    {
        $this->mock('unsuspend-user', $this->jsonResponse(['activated' => true]));
        $this->mock('unsuspend-user', $this->jsonResponse(['error' => 'No such user']));

        $this->assertTrue(ApiClient::unsuspendUser('1')->data);
        $this->assertFalse(ApiClient::unsuspendUser('1')->data);
    }

    /**
     * Something going wrong at the other end is written down and thrown, which is what the caller
     * catches to tell the operator which part of the blocking did not happen.
     *
     * @return void
     * @link \App\SledovaniTV\ApiClient::getUsers()
     */
    public function testSomethingGoingWrongAtTheOtherEndIsThrown(): void
    {
        $this->mock('get-users', $this->newClientResponse(500, [], 'Service unavailable'));

        $this->assertTrue(ApiClient::getUsers()->unanswered());
        $this->assertLogMessageContains('error', 'The SledovaniTV API answered 500');
    }

    /**
     * SledovaniTV not answering at all is thrown as itself rather than as whatever the transport
     * happened to call it.
     *
     * @return void
     * @link \App\SledovaniTV\ApiClient::getUsers()
     */
    public function testAnUnreachableApiIsThrown(): void
    {
        $this->mock('somewhere-else', $this->jsonResponse([]));

        $answer = ApiClient::getUsers();

        $this->assertTrue($answer->unanswered());
        $this->assertStringContainsString('unreachable', (string)$answer->failure);
    }

    /**
     * A customer's viewers are found by their number, each with the day the first basic service the
     * partner ever assigned began: not the package running now, and not the viewer's own trial.
     *
     * @return void
     * @link \App\SledovaniTV\ApiClient::getUsersOf()
     */
    public function testACustomersViewersComeWithTheirFirstBasicService(): void
    {
        $this->mock('get-users', $this->jsonResponse([
            'users' => [
                [
                    'id' => '1',
                    'partnerid' => '2024001',
                    'registered' => '2021-01-07T10:00:00+01:00',
                    'basicServices' => [['from' => '2025-09-01'], ['from' => '2021-01-28'], ['from' => '2022-02-01']],
                ],
                ['id' => '2', 'partnerid' => '2024002', 'basicServices' => [['from' => '2020-05-01']]],
            ],
        ]));

        $viewers = ApiClient::getUsersOf('2024001')->orFail();

        $this->assertCount(1, $viewers);
        $this->assertSame('1', $viewers[0]->id);
        $this->assertSame('2021-01-28', $viewers[0]->basicServiceSince?->toDateString());
    }

    /**
     * A viewer the partner never assigned a basic service to has no day it began.
     *
     * @return void
     * @link \App\SledovaniTV\Provider\TvUserPayloadNormalizer::user()
     */
    public function testAViewerWithoutABasicServiceHasNoDay(): void
    {
        $viewer = TvUserPayloadNormalizer::user(['id' => '1', 'basicServices' => [['from' => null], 'nonsense']]);

        $this->assertNull($viewer?->basicServiceSince);
    }

    /**
     * A moment with its zone is the day it falls on in the time of this installation.
     *
     * @return void
     * @link \App\SledovaniTV\Provider\TvUserPayloadNormalizer::user()
     */
    public function testAMomentIsTheDayItFallsOnHere(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Prague');

        try {
            $viewer = TvUserPayloadNormalizer::user([
                'id' => '1',
                'basicServices' => [['from' => '2021-01-27T23:30:00+00:00']],
            ]);
        } finally {
            date_default_timezone_set($zone);
        }

        $this->assertSame('2021-01-28', $viewer?->basicServiceSince?->toDateString());
    }

    /**
     * @param string $function What is being asked for.
     * @param \Cake\Http\Client\Response $response What SledovaniTV answers.
     * @return void
     */
    private function mock(string $function, Response $response): void
    {
        $this->mockClientPost('https://sledovanitv.cz/partner/api/' . $function, $response);
    }

    /**
     * @param array<string, mixed> $body What SledovaniTV answers with.
     * @return \Cake\Http\Client\Response
     */
    private function jsonResponse(array $body): Response
    {
        return $this->newClientResponse(200, ['Content-Type: application/json'], (string)json_encode($body));
    }
}
