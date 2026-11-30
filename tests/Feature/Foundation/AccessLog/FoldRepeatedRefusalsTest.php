<?php

namespace Tests\Feature\Foundation\AccessLog;

use App\Models\User;
use Illuminate\Support\Arr;
use Laravel\Sanctum\Sanctum;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Billing\Enums\BillingPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Foundation\FoundationTestCase;
use App\Foundation\RolesPermissions\Entities\Role;
use App\Foundation\AccessLog\Entities\AccessLogEntry;

class FoldRepeatedRefusalsTest extends FoundationTestCase
{
    use FreeTierCompany;

    /** @var array<string, User> */
    protected array $people;

    /** @var array<string, Company> */
    protected array $companies;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        $this->people = ['alice' => $this->member, 'bob' => $this->admin];
        $this->companies = [
            'contoso' => $this->company,
            'globex' => Company::factory()->onPlan(BillingPlan::Free)->create(),
            'initech' => Company::factory()->onPlan(BillingPlan::Free)->create(),
            'umbrella' => Company::factory()->onPlan(BillingPlan::Free)->create(),
        ];
        $this->attachMember($this->companies['globex'], $this->people['alice'], Role::factory()->create());

        $this->companies['dissolved'] = Company::factory()->create();
        $this->companies['dissolved']->delete();
    }

    // Sad
    #[Test]
    public function when_the_fold_cannot_be_written_then_the_refusal_still_answers_and_the_failure_is_reported(): void
    {
        // Given one refusal on record, and an access log that refuses updates
        $this->refuseAnonymously();
        $this->failAccessLogUpdates();
        $loggedArrayObject = $this->collectLogRecords();

        // When the same refusal arrives again
        $response = $this->refuseAnonymously();

        // Then the refusal still answers, the row still counts one, and the lost count is reported
        $response->assertUnauthorized();
        $this->assertCountedRows([1]);
        $this->assertWriteFailureReported($loggedArrayObject, ['event' => 'unauthenticated', 'user_id' => null]);
    }

    #[Test]
    public function when_an_authentication_outcome_repeats_then_each_is_its_own_row(): void
    {
        // Given a failed sign-in on record
        User::factory()->withEmail('carol@contoso.lk')->withPassword('Str0ng-Pass!')->create();
        $this->signInWrongly('carol@contoso.lk');

        // When the same sign-in fails again
        $this->signInWrongly('carol@contoso.lk');

        // Then each failure keeps a row of its own
        $this->assertCountedRows([1, 1]);
    }

    /**
     * @param  array<string, string>  $first
     * @param  array<string, string>  $second
     */
    #[Test]
    #[DataProvider('provideRefusalsThatDifferInOneKey')]
    public function when_a_different_refusal_arrives_inside_the_window_then_it_gets_its_own_row(array $first, array $second): void
    {
        // Given Contoso on the Free plan and one refusal on record
        $this->putOnPlan($this->company, BillingPlan::Free);
        $this->refuse($first);

        // When a refusal that differs in one key arrives straight after
        $this->refuse($second);

        // Then each keeps a row of its own
        $this->assertCountedRows([1, 1]);
    }

    #[Test]
    public function when_the_same_refusal_comes_for_another_reason_then_it_gets_its_own_row(): void
    {
        // Given Contoso's employee refused a secured action for Contoso's Free plan, and Contoso then upgraded to Pro
        $this->putOnPlan($this->company, BillingPlan::Free);
        $request = ['method' => 'GET', 'uri' => '/api/_test/two-gate/secured', 'from' => '203.0.113.7', 'as' => 'alice', 'in' => 'contoso'];
        $this->refuse($request);
        $this->putOnPlan($this->company, BillingPlan::Pro);

        // When the member is refused the same action for their role
        $this->refuse($request);

        // Then each reason keeps a row of its own
        $this->assertCountedRows([1, 1]);
    }

    #[Test]
    public function when_five_minutes_have_passed_since_the_first_refusal_then_a_new_row_is_opened(): void
    {
        // Given one refusal on record, five minutes ago to the second
        $this->freezeTime();
        $this->refuseAnonymously();
        $this->travel(5)->minutes();

        // When the same refusal arrives again
        $response = $this->refuseAnonymously();

        // Then it opens a row of its own
        $response->assertUnauthorized();
        $this->assertCountedRows([1, 1]);
    }

    #[Test]
    public function when_repeats_keep_arriving_then_the_window_still_closes_five_minutes_after_the_first(): void
    {
        // Given refusals at minute zero and minute three
        $this->freezeTime();
        $this->refuseAnonymously();
        $this->travel(3)->minutes();
        $this->refuseAnonymously();
        $this->travel(3)->minutes();

        // When the same refusal arrives at minute six
        $response = $this->refuseAnonymously();

        // Then the first row closed at minute five and the third refusal opens a new one
        $response->assertUnauthorized();
        $this->assertCountedRows([2, 1]);
    }

    /**
     * @param  array<string, string>  $first
     * @param  array<string, string>  $second
     */
    #[Test]
    #[DataProvider('provideRefusalsThatRepeat')]
    public function when_a_refusal_repeats_with_the_same_key_then_one_row_counts_both(array $first, array $second): void
    {
        // Given Contoso on the Free plan and one refusal on record
        $this->putOnPlan($this->company, BillingPlan::Free);
        $this->refuse($first);

        // When the same refusal arrives straight after
        $this->refuse($second);

        // Then one row counts both
        $this->assertCountedRows([2]);
    }

    #[Test]
    public function when_the_same_refusal_repeats_inside_the_window_then_one_row_counts_them(): void
    {
        // Given one refusal on record, a second short of five minutes ago
        $this->freezeTime();
        $this->refuseAnonymously();
        $accessLogEntry = AccessLogEntry::query()->sole();
        $this->travel(299)->seconds();

        // When the same refusal arrives again
        $response = $this->refuseAnonymously();

        // Then the one row counts both, and only its count and last sighting moved
        $response->assertUnauthorized();
        $this->assertCountedAgain($accessLogEntry);
    }

    protected function refuseAnonymously(): TestResponse
    {
        return $this->getJson('/api/_test/authenticated-probe');
    }

    protected function failAccessLogUpdates(): void
    {
        AccessLogEntry::updating(fn () => throw $this->syntheticQueryException([
            'sqlstate' => 'HY000',
            'code' => 2006,
            'message' => 'MySQL server has gone away',
        ]));
    }

    /** @param  list<int>  $occurrences  each row's count, oldest first */
    protected function assertCountedRows(array $occurrences): void
    {
        $this->assertSame($occurrences, AccessLogEntry::query()->orderBy('first_seen_at')->pluck('occurrences')->all());
    }

    protected function signInWrongly(string $email): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'not-my-password']);
    }

    /** @return array<string, array{array<string, string>, array<string, string>}> */
    public static function provideRefusalsThatDifferInOneKey(): array
    {
        $anonymous = ['method' => 'GET', 'uri' => '/api/_test/authenticated-probe', 'from' => '203.0.113.7'];
        $stranger = ['method' => 'GET', 'uri' => '/api/v1/companies/{in}', 'from' => '203.0.113.7', 'as' => 'alice', 'in' => 'initech'];
        $member = ['method' => 'GET', 'uri' => '/api/_test/two-gate/pro-feature', 'from' => '203.0.113.7', 'as' => 'alice', 'in' => 'contoso'];
        $outsider = ['method' => 'GET', 'uri' => '/api/_test/company-context-probe', 'from' => '203.0.113.7', 'as' => 'alice', 'in' => 'initech'];

        return [
            'another source address' => [$anonymous, [...$anonymous, 'from' => '203.0.113.8']],
            'another route' => [$anonymous, [...$anonymous, 'uri' => '/api/_test/company-context-probe']],
            'another method' => [$stranger, [...$stranger, 'method' => 'PUT']],
            'another actor' => [$member, [...$member, 'as' => 'bob']],
            'another company' => [$member, [...$member, 'in' => 'globex']],
            'another outcome' => [$outsider, [...$outsider, 'in' => 'dissolved']],
        ];
    }

    /**
     * @param  array<string, string>  $request  method, uri and the client address it comes from;
     *                                          optionally the person it is sent `as` and the company it is `in`
     */
    protected function refuse(array $request): TestResponse
    {
        if (isset($request['as'])) {
            Sanctum::actingAs($this->people[$request['as']]);
        }

        $companyId = isset($request['in']) ? $this->companies[$request['in']]->getKey() : '';

        return $this->withServerVariables(['REMOTE_ADDR' => $request['from']])->json(
            $request['method'],
            str_replace('{in}', $companyId, $request['uri']),
            headers: ['X-Company-Context' => $companyId],
        );
    }

    /** @return array<string, array{array<string, string>, array<string, string>}> */
    public static function provideRefusalsThatRepeat(): array
    {
        $member = ['method' => 'GET', 'uri' => '/api/_test/two-gate/pro-feature', 'from' => '203.0.113.7', 'as' => 'alice', 'in' => 'contoso'];
        $stranger = ['method' => 'GET', 'uri' => '/api/v1/companies/{in}', 'from' => '203.0.113.7', 'as' => 'alice', 'in' => 'initech'];

        return [
            'a member refused inside their company' => [$member, $member],
            'the same route asked for another record' => [$stranger, [...$stranger, 'in' => 'umbrella']],
        ];
    }

    protected function assertCountedAgain(AccessLogEntry $beforeAccessLogEntry): void
    {
        $afterAccessLogEntry = AccessLogEntry::query()->sole();
        $unchanged = fn (AccessLogEntry $accessLogEntry): array => Arr::except($accessLogEntry->getAttributes(), ['occurrences', 'last_seen_at']);

        $this->assertSame(2, $afterAccessLogEntry->occurrences);
        $this->assertSame(now()->toDateTimeString(), $afterAccessLogEntry->last_seen_at->toDateTimeString());
        $this->assertSame($unchanged($beforeAccessLogEntry), $unchanged($afterAccessLogEntry));
    }
}
