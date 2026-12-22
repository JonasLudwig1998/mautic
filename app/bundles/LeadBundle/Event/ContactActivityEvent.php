<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched by LeadRepository::updateLastActive() after an activity changed the contact's last active date.
 * Imports, API requests and merges change the date through LeadRepository::overwriteLastActive() and do not dispatch it.
 */
final class ContactActivityEvent extends Event
{
    public function __construct(
        private readonly int $contactId,
        private readonly \DateTimeImmutable $lastActive,
        private readonly ?\DateTimeImmutable $previousLastActive,
    ) {
    }

    public function getContactId(): int
    {
        return $this->contactId;
    }

    /**
     * The stored last active date in UTC.
     */
    public function getLastActive(): \DateTimeImmutable
    {
        return $this->lastActive;
    }

    /**
     * The last active date in UTC that the update replaced, null if the contact had none.
     * It can come from an import, an API request or a merge, and it can be later than getLastActive().
     */
    public function getPreviousLastActive(): ?\DateTimeImmutable
    {
        return $this->previousLastActive;
    }
}
