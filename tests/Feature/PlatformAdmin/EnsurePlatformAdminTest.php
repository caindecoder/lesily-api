<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Slice-plans-billing T6 — the /api/v1/admin/* family's no-info-leak gate.
 * EnsurePlatformAdmin (alias platform.admin) over the config/platform.php env
 * allowlist (B2 — INTERIM binding, replaced by the platform-admin slice;
 * cd-foundation-http §3). Driven end-to-end through the routes/testing.php
 * probe (§2.11): auth:sanctum then platform.admin, deliberately NO auth.company.
 */
class EnsurePlatformAdminTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();

        // Error-path tests must exercise the production render path (the
        // bootstrap catch-all behaves differently under debug — amendment M).
        config(['app.debug' => false]);
    }

    // Sad
    // A platform_super_admin role does not pass; the gate checks allowlisted ids, not roles
    #[Test]
    #[DataProvider('provideNonAllowlistedRoles')]
    public function when_tenant_member_probes_admin_surface_then_resource_not_found(string $roleCode): void
    {
        // Given Contoso's member under a seeded role, while the allowlist names only a platform admin
        $member = $this->memberWithRole($roleCode);
        $this->aPlatformAdmin();

        // When they probe the platform-admin surface
        $response = $this->probeAdminSurfaceAs($member);

        // Then the response is the generic resource-not-found envelope (no leak)
        $this->assertResourceNotFoundNoLeak($response);
    }

    // With no token, auth:sanctum refuses the request upstream, before the gate runs
    #[Test]
    public function when_no_token_is_presented_then_unauthenticated(): void
    {
        // Given no authenticated session
        // When a guest probes the platform-admin surface
        $response = $this->probeAdminSurfaceAs(null);

        // Then the request is rejected as unauthenticated
        $this->assertUnauthenticated($response);
    }

    // A missing or blank allowlist denies everyone; nobody is an admin until the env names them
    #[Test]
    #[DataProvider('provideEmptyAllowlists')]
    public function when_allowlist_is_empty_then_authenticated_user_is_denied(array $allowlist): void
    {
        // Given an authenticated user and an empty allowlist
        $user = User::factory()->create();
        $this->allowlist($allowlist);

        // When they probe the platform-admin surface
        $response = $this->probeAdminSurfaceAs($user);

        // Then the response is the generic resource-not-found envelope (fail closed)
        $this->assertResourceNotFoundNoLeak($response);
    }

    // The blank-entry filter must stop a guest's blank key matching a blank allowlist entry
    #[Test]
    public function when_guest_reaches_the_gate_without_upstream_auth_then_denied(): void
    {
        // Given the blank default-env allowlist and no authenticated session
        $this->allowlist(['']);

        // When a guest probes the bare-mounted gate
        $response = $this->getJson('/api/_test/platform-admin-bare-probe');

        // Then the gate itself denies with the generic no-leak envelope
        $this->assertResourceNotFoundNoLeak($response);
    }

    // Edge
    // Hand-edited env values arrive padded, comma-mangled or in capitals; the gate trims and lower-cases them at use
    #[Test]
    #[DataProvider('provideMalformedAllowlists')]
    public function when_allowlist_entries_are_padded_comma_mangled_or_in_capitals_then_member_still_passes(callable $shape): void
    {
        // Given an allowlisted user whose env entry is padded, comma-mangled or in capitals
        $platformAdmin = User::factory()->create();
        $this->allowlist($shape($platformAdmin->getKey()));

        // When they probe the platform-admin surface
        $response = $this->probeAdminSurfaceAs($platformAdmin);

        // Then the gate passes them through
        $this->assertProbePassed($response);
    }

    // Happy
    // The gate checks every allowlist entry, not only the first
    #[Test]
    #[DataProvider('provideAllowlistShapes')]
    public function when_allowlisted_user_probes_admin_surface_then_request_passes(callable $shape): void
    {
        // Given a user whose id is on the allowlist
        $platformAdmin = User::factory()->create();
        $this->allowlist($shape($platformAdmin->getKey()));

        // When they probe the platform-admin surface
        $response = $this->probeAdminSurfaceAs($platformAdmin);

        // Then the gate passes them through
        $this->assertProbePassed($response);
    }

    /**
     * Every seeded role the gate must turn away — the 7 tenant roles plus the
     * platform_super_admin role-without-allowlist row (allowlist membership,
     * not role, is the B2 source of truth this slice).
     *
     * @return array<string, array{string}>
     */
    public static function provideNonAllowlistedRoles(): array
    {
        return [
            'owner' => ['owner'],
            'admin' => ['admin'],
            'manager' => ['manager'],
            'hr officer' => ['hr_officer'],
            'payroll officer' => ['payroll_officer'],
            'employee' => ['employee'],
            'auditor' => ['auditor'],
            'platform_super_admin role without allowlist entry' => ['platform_super_admin'],
        ];
    }

    /**
     * The two empty shapes the middleware can meet: the REAL absent-env shape
     * (explode(',', '') === ['']) and an explicitly empty array.
     *
     * @return array<string, array{array<int, string>}>
     */
    public static function provideEmptyAllowlists(): array
    {
        return [
            'absent env (explode yields [""])' => [['']],
            'explicit empty list' => [[]],
        ];
    }

    /**
     * Raw post-explode shapes a hand-edited PLATFORM_ADMIN_IDS produces —
     * each shaper receives the member id at runtime (DP rows are static).
     *
     * @return array<string, array{callable(string): array<int, string>}>
     */
    public static function provideMalformedAllowlists(): array
    {
        return [
            'padded entry' => [fn (string $id): array => [" {$id} "]],
            'trailing comma yields a blank segment' => [fn (string $id): array => [$id, '']],
            'mid-list padding among other entries' => [fn (string $id): array => ['other-uuid', " {$id} ", '']],
            'entry in capitals' => [fn (string $id): array => [strtoupper($id)]],
        ];
    }

    /**
     * Clean allowlist shapes — the caller as sole entry, and mid-list among
     * other platform admins.
     *
     * @return array<string, array{callable(string): array<int, string>}>
     */
    public static function provideAllowlistShapes(): array
    {
        return [
            'sole entry' => [fn (string $id): array => [$id]],
            'mid-list among other entries' => [fn (string $id): array => ['first-admin-uuid', $id, 'third-admin-uuid']],
        ];
    }
}
