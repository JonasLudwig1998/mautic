<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\Event;

use Mautic\CoreBundle\Test\Attribute\ResetDatabase;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Deduplicate\ContactMerger;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Event\ContactActivityEvent;
use Mautic\LeadBundle\Model\LeadModel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ContactActivityEventFunctionalTest extends MauticMysqlTestCase
{
    /**
     * @var ContactActivityEvent[]
     */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();

        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            ContactActivityEvent::class,
            function (ContactActivityEvent $event): void {
                $this->events[] = $event;
            }
        );
    }

    public function testActivityDispatchesEventAndUpdatesLoadedContact(): void
    {
        $contact = $this->createContact('2026-01-01 10:00:00');

        $this->getRepository()->updateLastActive($contact->getId(), $this->utc('2026-02-01 12:00:00'));

        $this->assertCount(1, $this->events);
        $this->assertSame($contact->getId(), $this->events[0]->getContactId());
        $this->assertSame('2026-02-01 12:00:00', $this->events[0]->getLastActive()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-01-01 10:00:00', $this->events[0]->getPreviousLastActive()?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-01 12:00:00', $this->fetchStoredLastActive($contact));
        $this->assertSame('2026-02-01 12:00:00', $contact->getLastActive()?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
    }

    public function testFirstActivityHasNoPreviousDate(): void
    {
        $contact = $this->createContact(null);

        $this->getRepository()->updateLastActive($contact->getId(), $this->utc('2026-02-01 12:00:00'));

        $this->assertCount(1, $this->events);
        $this->assertNull($this->events[0]->getPreviousLastActive());
    }

    public function testActivityWithUnchangedDateDispatchesNoEvent(): void
    {
        $contact = $this->createContact('2026-01-01 10:00:00');

        $this->getRepository()->updateLastActive($contact->getId(), $this->utc('2026-01-01 10:00:00'));

        $this->assertCount(0, $this->events);
    }

    public function testActivityOfDeletedContactDispatchesNoEvent(): void
    {
        $contact   = $this->createContact(null);
        $contactId = $contact->getId();
        $this->em->remove($contact);
        $this->em->flush();

        $this->getRepository()->updateLastActive($contactId, $this->utc('2026-02-01 12:00:00'));

        $this->assertCount(0, $this->events);
    }

    public function testOverwriteUpdatesLoadedContactWithoutEvent(): void
    {
        $contact = $this->createContact('2026-01-01 10:00:00');

        $this->getRepository()->overwriteLastActive($contact->getId(), $this->utc('2025-06-01 08:00:00'));

        $this->assertCount(0, $this->events);
        $this->assertSame('2025-06-01 08:00:00', $this->fetchStoredLastActive($contact));
        $this->assertSame('2025-06-01 08:00:00', $contact->getLastActive()?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
    }

    public function testSavingStaleContactKeepsNewerStoredDate(): void
    {
        $contact = $this->createContact('2026-01-01 10:00:00');
        $this->getRepository()->updateLastActive($contact->getId(), $this->utc('2026-02-01 12:00:00'));

        // Another request records a later activity after this contact was loaded.
        $this->em->getConnection()->executeStatement(
            'UPDATE '.$this->getTableName()." SET last_active = '2026-02-01 12:05:00' WHERE id = ?",
            [$contact->getId()]
        );
        $contact->setFirstname('Changed');
        self::getContainer()->get(LeadModel::class)->saveEntity($contact);

        $this->assertSame('2026-02-01 12:05:00', $this->fetchStoredLastActive($contact));
    }

    public function testMergeKeepsLatestDateWithoutEvent(): void
    {
        $winner = $this->createContact('2026-01-01 10:00:00', 'winner@example.com');
        $loser  = $this->createContact('2026-02-01 12:00:00', 'loser@example.com');

        self::getContainer()->get(ContactMerger::class)->merge($winner, $loser);

        $this->assertCount(0, $this->events);
        $this->assertSame('2026-02-01 12:00:00', $this->fetchStoredLastActive($winner));
    }

    public function testApiRequestOverwritesDateWithoutEvent(): void
    {
        $contact = $this->createContact('2026-01-01 10:00:00');

        $this->client->request(Request::METHOD_PATCH, "/api/contacts/{$contact->getId()}/edit", ['lastActive' => '2026-02-01 12:00:00']);
        $response = $this->client->getResponse();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->assertCount(0, $this->events);
        $this->assertSame('2026-02-01 12:00:00', $this->fetchStoredLastActive($contact));
    }

    // Saving a form creates its results table, which ends the transaction of the test.
    #[ResetDatabase]
    public function testFormSubmissionDispatchesOneEvent(): void
    {
        $this->client->request(Request::METHOD_POST, '/api/forms/new', [
            'name'               => 'Activity form',
            'formType'           => 'standalone',
            'isPublished'        => true,
            'postAction'         => 'message',
            'postActionProperty' => 'Thanks',
            'fields'             => [
                ['label' => 'Email', 'type' => 'email', 'alias' => 'email', 'mappedObject' => 'contact', 'mappedField' => 'email'],
                ['label' => 'Submit', 'type' => 'button'],
            ],
        ]);
        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());
        $formId = json_decode((string) $response->getContent(), true)['form']['id'];

        $crawler = $this->client->request(Request::METHOD_GET, "/form/{$formId}");
        $form    = $crawler->filter('form[id=mauticform_activityform]')->form();
        $form->setValues(['mauticform[email]' => 'activity@example.com']);
        $this->client->submit($form);

        $contact = $this->getRepository()->findOneBy(['email' => 'activity@example.com']);
        $this->assertInstanceOf(Lead::class, $contact);
        $this->assertCount(1, $this->events);
        $this->assertSame($contact->getId(), $this->events[0]->getContactId());
        $this->assertNull($this->events[0]->getPreviousLastActive());
        $this->assertNotNull($this->fetchStoredLastActive($contact));
    }

    private function createContact(?string $lastActive, string $email = 'activity@example.com'): Lead
    {
        $contact = new Lead();
        $contact->setEmail($email);
        $this->em->persist($contact);
        $this->em->flush();

        if (null !== $lastActive) {
            $this->getRepository()->overwriteLastActive($contact->getId(), $this->utc($lastActive));
        }

        return $contact;
    }

    private function getRepository(): LeadRepository
    {
        return $this->getService(LeadRepository::class);
    }

    private function utc(string $date): \DateTime
    {
        return new \DateTime($date, new \DateTimeZone('UTC'));
    }

    private function getTableName(): string
    {
        return $this->em->getClassMetadata(Lead::class)->getTableName();
    }

    private function fetchStoredLastActive(Lead $contact): ?string
    {
        $lastActive = $this->em->getConnection()->fetchOne('SELECT last_active FROM '.$this->getTableName().' WHERE id = ?', [$contact->getId()]);

        return false === $lastActive ? null : $lastActive;
    }
}
