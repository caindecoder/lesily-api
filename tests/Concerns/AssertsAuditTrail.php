<?php

namespace Tests\Concerns;

use App\Models\User;
use RuntimeException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\Crypt;
use App\Foundation\AuditTrail\Entities\AuditEntry;

trait AssertsAuditTrail
{
    protected const DEVICE = 'Lesily-Test/1.0 (Windows NT 10.0; Win64; x64)';

    protected const DEVICE_IP = '203.0.113.7';

    protected function failTheAuditTrail(): void
    {
        AuditEntry::creating(fn () => throw new RuntimeException('induced audit failure'));
    }

    protected function failTheNextAuditEntry(): void
    {
        $failed = false;
        AuditEntry::creating(function () use (&$failed): void {
            if (! $failed) {
                $failed = true;

                throw new RuntimeException('induced audit failure');
            }
        });
    }

    protected function failTheAuditTrailAfter(int $rows): void
    {
        $written = 0;
        AuditEntry::creating(function () use (&$written, $rows): void {
            if (++$written > $rows) {
                throw new RuntimeException('induced audit failure');
            }
        });
    }

    protected function assertNothingAudited(): void
    {
        $this->assertDatabaseCount('audit_trail', 0);
    }

    /** @return array<string, mixed> */
    protected function changesOf(AuditEntry $auditEntry): array
    {
        $changes = $auditEntry->metadata['changes'] ?? [];
        $this->assertIsArray($changes);
        array_walk($changes, fn (mixed &$change): bool => is_array($change) && ksort($change));
        ksort($changes);

        return $changes;
    }

    /** @param array<string, array{from: ?string, to: ?string}> $plain */
    protected function assertEncryptedChanges(AuditEntry $auditEntry, array $plain): void
    {
        $metadata = DB::table('audit_trail')->where('id', $auditEntry->getKey())->value('metadata');
        $this->assertIsString($metadata);
        /** @var array{changes: array<string, array<string, mixed>>} $stored */
        $stored = json_decode($metadata, true);
        $expectedFields = array_keys($plain);
        $storedFields = array_keys($stored['changes']);
        sort($expectedFields);
        sort($storedFields);
        $this->assertNotEmpty($expectedFields);
        $this->assertSame($expectedFields, $storedFields);

        foreach ($plain as $field => $sides) {
            $this->assertTrue($stored['changes'][$field]['encrypted'] ?? false, "{$field} is not marked encrypted");
            foreach (['from', 'to'] as $side) {
                $this->assertStoredSideEncrypted($stored['changes'][$field][$side] ?? null, $sides[$side]);
            }
        }
    }

    protected function assertStoredSideEncrypted(mixed $stored, ?string $plain): void
    {
        if ($plain === null) {
            $this->assertNull($stored);

            return;
        }

        $this->assertIsString($stored);
        $this->assertNotSame($plain, $stored);
        $this->assertSame($plain, Crypt::decryptString($stored));
    }

    protected function assertEveryRowCameFrom(TestResponse $response, User $actor, string $roleCode): void
    {
        $requestId = $response->headers->get('Correlation-Id');
        $this->assertIsString($requestId);
        $auditEntries = AuditEntry::query()->where('request_id', $requestId)->get();
        $this->assertNotEmpty($auditEntries);

        foreach ($auditEntries as $auditEntry) {
            $this->assertSame(
                [$actor->getKey(), $roleCode, $actor->name, self::DEVICE_IP, self::DEVICE, $requestId],
                [$auditEntry->actor_user_id, $auditEntry->actor_role_code, $auditEntry->actor_label, $auditEntry->ip_address, $auditEntry->user_agent, $auditEntry->request_id],
            );
        }
    }

    protected function fromADevice(): void
    {
        $this->withHeader('User-Agent', self::DEVICE)
            ->withServerVariables(['REMOTE_ADDR' => self::DEVICE_IP]);
    }
}
