<?php

namespace Tests\Feature\Companies\Memberships;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Database\Migrations\Migration;

/**
 * Contacts stored as plain text before the columns were encrypted are encrypted
 * in place by the data migration (UC-1-029; questionnaire §20).
 */
class EncryptStoredEmergencyContactsTest extends MembershipsTestCase
{
    protected const DATA_MIGRATION = '2026_10_26_094231_encrypt_existing_emergency_contacts_on_company_user_table.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRbacCatalog();
    }

    // Edge
    #[Test]
    public function when_a_membership_has_no_contact_then_the_migration_leaves_it_empty(): void
    {
        // Given a member who keeps no emergency contact
        $company = Company::factory()->create();
        $member = $this->aCompanyMember($company);

        // When the data migration runs
        $this->runDataMigration();

        // Then the four contact columns are still empty
        $this->assertSame([null, null, null, null], $this->rawContact($company, $member));
    }

    #[Test]
    public function when_the_migration_runs_again_then_each_contact_stays_encrypted_once(): void
    {
        // Given an owner whose plain-text contact the data migration has already encrypted
        $company = Company::factory()->create();
        $owner = $this->aCompanyMember($company, 'owner');
        $this->storePlainContact($company, $owner);
        $this->runDataMigration();

        // When the data migration runs again
        $this->runDataMigration();

        // Then the model still reads the contact back, not a second layer of ciphertext
        $this->assertSame(self::CONTACT, $this->storedContact($company, $owner));
        $this->assertStoredEncrypted($company, $owner, self::CONTACT);
    }

    // Happy
    #[Test]
    public function when_contacts_were_stored_in_plain_text_then_the_migration_encrypts_them(): void
    {
        // Given an owner whose contact was stored as plain text, past the casts
        $company = Company::factory()->create();
        $owner = $this->aCompanyMember($company, 'owner');
        $this->storePlainContact($company, $owner);

        // When the data migration runs
        $this->runDataMigration();

        // Then each column holds ciphertext of its old value, which the model reads back
        $this->assertStoredEncrypted($company, $owner, self::CONTACT);
        $this->assertSame(self::CONTACT, $this->storedContact($company, $owner));
    }

    protected function runDataMigration(): void
    {
        $migration = require database_path('migrations/'.self::DATA_MIGRATION);

        if (! $migration instanceof Migration || ! method_exists($migration, 'up')) {
            $this->fail('The data migration must return a migration with up().');
        }

        $migration->up();
    }

    /**
     * @return array<int, mixed>
     */
    protected function rawContact(Company $company, User $member): array
    {
        $stdClass = DB::table('company_user')
            ->where('company_id', $company->getKey())
            ->where('user_id', $member->getKey())
            ->sole();

        return [$stdClass->emergency_contact_name, $stdClass->emergency_contact_email, $stdClass->emergency_contact_phone, $stdClass->emergency_contact_relationship];
    }

    protected function storePlainContact(Company $company, User $owner): void
    {
        DB::table('company_user')
            ->where('company_id', $company->getKey())
            ->where('user_id', $owner->getKey())
            ->update([
                'emergency_contact_name' => self::CONTACT['name'],
                'emergency_contact_email' => self::CONTACT['email'],
                'emergency_contact_phone' => self::CONTACT['phone'],
                'emergency_contact_relationship' => self::CONTACT['relationship'],
            ]);
    }
}
