<?php

namespace Tests\Feature\Companies\Memberships;

use App\Models\User;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use App\Consent\Events\ConsentRecorded;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

/**
 * UC-1-069 — a member accepts the live Terms of Service and Privacy Policy
 * versions for a company, recorded with the IP they accepted from.
 */
class AcceptConsentTest extends MembershipsTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
    }

    // Sad
    #[Test]
    public function when_a_non_member_accepts_then_access_is_denied_and_nothing_is_recorded(): void
    {
        // Given someone who is not a member of the company
        $actor = User::factory()->create();

        // When they accept the policies for it
        $response = $this->acceptConsent($actor, $this->company);

        // Then access is denied and no consent is kept for them
        $this->assertCompanyAccessDenied($response);
        $this->assertDatabaseMissing('consent_records', ['user_id' => $actor->getKey()]);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_the_request_carries_no_ip_then_the_accept_is_refused_and_nothing_is_recorded(): void
    {
        // Given a member facing a new privacy policy version, from an undeterminable address
        config(['lesily.policies.privacy' => 'v1.1']);
        $this->withServerVariables(['REMOTE_ADDR' => '']);

        // When they accept the policies
        $response = $this->acceptConsent($this->member, $this->company);

        // Then the accept is refused as invalid and the new version is not kept
        $this->assertValidationRejected($response, 'ip', 'The ip field is required.');
        $this->assertDatabaseMissing('consent_records', ['user_id' => $this->member->getKey(), 'version' => 'v1.1']);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_the_consent_cannot_be_audited_then_no_consent_is_recorded(): void
    {
        // Given a member facing a new privacy policy version, and an audit trail that cannot be written
        config(['lesily.policies.privacy' => 'v1.1', 'app.debug' => false]);
        $this->failTheAuditTrail();

        // When they accept the policies
        $response = $this->acceptConsent($this->member, $this->company);

        // Then the request fails and the new version is neither kept nor stored
        $response->assertInternalServerError();
        $this->assertDatabaseMissing('consent_records', ['user_id' => $this->member->getKey(), 'version' => 'v1.1']);
        $this->assertSame(0, LesilyStoredEvent::query()->where('event_class', ConsentRecorded::class)->where('event_properties->version', 'v1.1')->count());
    }

    // Edge
    #[Test]
    public function when_a_member_accepts_in_one_company_then_only_that_company_holds_the_new_version(): void
    {
        // Given a member of two companies facing a new privacy policy version
        $otherCompany = Company::factory()->create();
        $this->attachMember($otherCompany, $this->member, $this->seededRole('employee'));
        config(['lesily.policies.privacy' => 'v1.1']);

        // When they accept the policies for the first company
        $this->acceptConsent($this->member, $this->company);

        // Then the new version is kept for the first company only
        $this->assertDatabaseHas('consent_records', ['user_id' => $this->member->getKey(), 'company_id' => $this->company->getKey(), 'version' => 'v1.1']);
        $this->assertDatabaseMissing('consent_records', ['user_id' => $this->member->getKey(), 'company_id' => $otherCompany->getKey(), 'version' => 'v1.1']);
        $this->assertDatabaseMissing('audit_trail', ['company_id' => $otherCompany->getKey()]);
    }

    // Happy
    #[Test]
    public function when_an_invited_member_accepts_then_the_company_opens_to_them(): void
    {
        // Given someone who joined by invitation and then accepted the policies
        [$invitee] = $this->anAcceptedMembership($this->company, $this->admin, 'nimal@contoso.lk');
        $this->acceptConsent($invitee, $this->company);

        // When they request the company
        $response = $this->viewCompany($invitee, $this->company);

        // Then the request proceeds
        $response->assertOk();
    }

    #[Test]
    public function when_a_member_accepts_then_both_live_versions_are_recorded_with_the_ip(): void
    {
        // Given a member facing new versions of both policies, from a known address
        config(['lesily.policies.tos' => 'v1.1', 'lesily.policies.privacy' => 'v1.1']);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);

        // When they accept the policies
        $response = $this->acceptConsent($this->member, $this->company);

        // Then both live versions are recorded for them in this company, with that address
        $response->assertNoContent();
        $this->assertLiveConsentsRecorded($this->member, $this->company, '203.0.113.9');
    }

    #[Test]
    public function when_a_member_accepts_then_each_policy_is_audited_with_its_origin(): void
    {
        // Given a member on a known device, facing new terms at v1.1 and a new privacy policy at v2.3
        config(['lesily.policies' => ['tos' => 'v1.1', 'privacy' => 'v2.3']]);
        $this->fromADevice();

        // When they accept the policies
        $response = $this->acceptConsent($this->member, $this->company);

        // Then each policy they accepted is audited on its own row, as theirs
        $response->assertNoContent();
        $this->assertConsentsAudited($response, $this->company, $this->member);
        $this->assertEveryRowCameFrom($response, $this->member, 'employee');
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 2);
    }
}
