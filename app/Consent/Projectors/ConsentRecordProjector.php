<?php

namespace App\Consent\Projectors;

use App\Consent\Entities\ConsentRecord;
use App\Consent\Events\ConsentRecorded;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * Copies each ConsentRecorded into consent_records (ERD-1-11) — the table's sole
 * writer (conv-plan §2.15). The stored event stays the source; an event already
 * copied is skipped, so a replay adds nothing.
 */
class ConsentRecordProjector extends Projector
{
    public function onConsentRecorded(ConsentRecorded $consentRecorded): void
    {
        ConsentRecord::query()->createOrFirst(['stored_event_id' => $consentRecorded->storedEventId()], [
            'user_id' => $consentRecorded->userId,
            'company_id' => $consentRecorded->companyId,
            'policy_type' => $consentRecorded->policyType,
            'version' => $consentRecorded->version,
            'ip_address' => $consentRecorded->ip,
            'consented_at' => $consentRecorded->createdAt(),
        ]);
    }
}
