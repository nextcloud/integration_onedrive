<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Tests;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\Onedrive\AuditLog\AuditLogger;
use OCA\Onedrive\AuditLog\Operation;
use OCA\Onedrive\Service\OnedriveAPIService;
use OCA\Onedrive\Service\OnedriveCalendarAPIService;
use OCA\Onedrive\Service\OnedriveColorService;
use OCA\Onedrive\Service\OnedriveContactAPIService;
use OCP\Contacts\IManager as IContactManager;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Checks the audit log entries of the calendar and contacts imports
 */
class ImportAuditLogTest extends TestCase {
	/** @var array<string, array> Microsoft Graph's answers by endpoint */
	private array $responses = [];
	/** @var list<array{Operation, array<string, mixed>}> */
	private array $entries = [];

	private function apiService(): OnedriveAPIService {
		$apiService = $this->createMock(OnedriveAPIService::class);
		$apiService->method('request')->willReturnCallback(fn ($userId, string $endPoint) => $this->responses[$endPoint] ?? ['value' => []]);
		return $apiService;
	}

	private function auditLogger(): AuditLogger {
		$auditLogger = $this->createMock(AuditLogger::class);
		$auditLogger->method('log')->willReturnCallback(function (Operation $operation, string $message, array $parameters = []): void {
			$this->entries[] = [$operation, $parameters];
		});
		return $auditLogger;
	}

	private function importCalendar(): array {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$caldavBackend = $this->createMock(CalDavBackend::class);
		$caldavBackend->method('createCalendar')->willReturn(1);
		$service = new OnedriveCalendarAPIService(
			$this->createMock(LoggerInterface::class),
			$l10n,
			$caldavBackend,
			$this->createMock(OnedriveColorService::class),
			$this->apiService(),
			$this->auditLogger(),
		);
		return $service->importCalendar('alice', 'cal-1', ' Work ');
	}

	private function importContacts(): array {
		$cardDavBackend = $this->createMock(CardDavBackend::class);
		$cardDavBackend->method('createAddressBook')->willReturn(1);
		$contactsManager = $this->createMock(IContactManager::class);
		$contactsManager->method('getUserAddressBooks')->willReturn([]);
		$service = new OnedriveContactAPIService(
			'integration_onedrive',
			$this->createMock(LoggerInterface::class),
			$contactsManager,
			$cardDavBackend,
			$this->apiService(),
			$this->auditLogger(),
		);
		return $service->importContacts('alice');
	}

	public function testCalendarImportWritesOneEntry(): void {
		$result = $this->importCalendar();

		$this->assertSame('Work (Microsoft Calendar import)', $result['calName'] ?? null);
		$this->assertSame([[Operation::CalendarImported, ['user_id' => 'alice', 'calendar_name' => 'Work (Microsoft Calendar import)']]], $this->entries);
	}

	public function testFailedCalendarImportWritesNoEntry(): void {
		$this->responses['me/calendars/cal-1/events'] = ['error' => 'Bad credentials'];

		$this->assertSame(['error' => 'Bad credentials'], $this->importCalendar());
		$this->assertSame([], $this->entries);
	}

	public function testContactsImportWritesOneEntryWithEveryAddressBook(): void {
		$this->responses['me/contactFolders'] = ['value' => [
			['id' => 'folder-1', 'displayName' => 'Friends'],
			['id' => 'folder-2', 'displayName' => 'Outlook contacts'],
		]];

		$this->importContacts();

		$this->assertSame([[Operation::ContactsImported, [
			'user_id' => 'alice',
			'address_books' => 'Outlook contacts (Microsoft calendar), Friends (Microsoft calendar)',
		]]], $this->entries);
	}

	public function testFailedContactsImportWritesNoEntry(): void {
		$this->responses['me/contactFolders'] = ['error' => 'Bad credentials'];

		$this->assertSame(['error' => 'Bad credentials'], $this->importContacts());
		$this->assertSame([], $this->entries);
	}
}
