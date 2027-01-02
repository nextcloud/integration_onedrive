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
use OCA\Onedrive\Service\OnedriveAPIService;
use OCA\Onedrive\Service\OnedriveCalendarAPIService;
use OCA\Onedrive\Service\OnedriveColorService;
use OCA\Onedrive\Service\OnedriveContactAPIService;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;

/**
 * Checks that calendars, events and contacts are read from all the pages Microsoft Graph splits its lists into
 */
class ImportPagesTest extends TestCase {
	private const ERROR = ['error' => 'Bad credentials'];

	/** @var array<string, list<array>> the lists of the Microsoft account, by end point */
	private array $lists = [];

	/** @var array<string, int> the entry a list cannot be read from, by end point */
	private array $brokenFrom = [];

	/** @var list<string> the end points of the requests, without the photos */
	private array $requests = [];

	/** @var list<string> */
	private array $stored = [];

	/** Microsoft Graph refuses to give the contacts together with their folders */
	private bool $expandRefused = false;

	/** Microsoft Graph ignores the number of contacts to give together with a folder */
	private bool $expandTopIgnored = false;

	/** @var array<string, int> the ids of the address books in the database, by URI */
	private array $addressBooks = [];

	/** the other import creates this address book right before this one does */
	private string $addressBookOfOtherImport = '';

	/** the other import saves this contact at the moment */
	private string $lockedContact = '';

	/** this contact cannot be saved */
	private string $refusedContact = '';

	/** the calendar of an earlier import */
	private ?array $calendar = null;

	/** @var array<string, \Exception> the events the server refuses to save */
	private array $refusedEvents = [];

	/** @var list<string> */
	private array $logged = [];

	/** @var list<string> what the import does with each contact or event */
	private array $steps = [];

	/** @var array<string, int> the address book each contact was saved in */
	private array $addressBookOf = [];

	/** @var array<string, int> the contacts of other imports: how often the app has to look for one until it is there */
	private array $existingContacts = [];

	private int $auditEntries = 0;

	/**
	 * Answers like Microsoft Graph did for a personal account in December 2026: 10 entries for a request without $top,
	 * 1000 at most, and a link with an encoded $skip when the page is full, even when nothing comes after it. The contacts
	 * given together with their folders have the same limits, but no link.
	 */
	private function answer(string $endPoint, array $params): array {
		if (str_ends_with($endPoint, '/photo/$value')) {
			$this->steps[] = 'photo of ' . explode('/', $endPoint)[2];
			return self::ERROR;
		}
		$this->requests[] = $endPoint;
		$this->assertLessThan(20, count($this->requests), 'the same page is requested again and again');
		$top = min((int)($params['$top'] ?? 10), 1000);
		$skip = (int)($params['$skip'] ?? 0);
		if ($skip + $top > ($this->brokenFrom[$endPoint] ?? PHP_INT_MAX)) {
			return self::ERROR;
		}
		$page = array_slice($this->lists[$endPoint] ?? [], $skip, $top);
		if (isset($params['$expand'])) {
			$this->assertSame('me/contactFolders', $endPoint);
			$this->assertSame(1, preg_match('/^contacts\(\$select=displayName;\$top=(\d+)\)$/', $params['$expand'], $matches));
			if ($this->expandRefused) {
				return self::ERROR;
			}
			$page = array_map(fn (array $folder): array => $folder + [
				'contacts' => array_slice($this->lists[$endPoint . '/' . rawurlencode($folder['id']) . '/contacts'] ?? [], 0, $this->expandTopIgnored ? 10 : min((int)$matches[1], 1000)),
			], $page);
		}
		$answer = ['value' => $page];
		if (count($page) === $top) {
			$answer['@odata.nextLink'] = 'https://graph.microsoft.com/v1.0/' . $endPoint . '?' . http_build_query(['$skip' => $skip + $top] + $params + ['$top' => $top]);
		}
		return $answer;
	}

	private function apiService(): OnedriveAPIService {
		$apiService = $this->createMock(OnedriveAPIService::class);
		$apiService->method('request')->willReturnCallback(
			fn (string $userId, string $endPoint, array $params = []): array => $this->answer($endPoint, $params)
		);
		return $apiService;
	}

	private function auditLogger(): AuditLogger {
		$auditLogger = $this->createMock(AuditLogger::class);
		$auditLogger->method('log')->willReturnCallback(function (): void {
			$this->auditEntries++;
		});
		return $auditLogger;
	}

	private function calendarService(): OnedriveCalendarAPIService {
		$calDavBackend = $this->createMock(CalDavBackend::class);
		$calDavBackend->method('getCalendarByUri')->willReturnCallback(function (string $principal, string $uri): ?array {
			$this->assertSame('principals/users/alice', $principal);
			$this->assertSame('Work (Microsoft Calendar import)', $uri);
			return $this->calendar;
		});
		$calDavBackend->method('restoreCalendar')->willReturnCallback(function (int $id): void {
			$this->steps[] = "restore calendar $id";
		});
		$calDavBackend->method('createCalendar')->willReturnCallback(function (): int {
			$this->steps[] = 'create calendar';
			return 1;
		});
		$calDavBackend->method('createCalendarObject')->willReturnCallback(function ($calendarId, string $uri): string {
			$this->steps[] = "save $uri in $calendarId";
			if (isset($this->refusedEvents[$uri])) {
				throw $this->refusedEvents[$uri];
			}
			$this->stored[] = $uri;
			return '"etag"';
		});
		$logger = $this->createMock(LoggerInterface::class);
		foreach (['info', 'warning'] as $level) {
			$logger->method($level)->willReturnCallback(function (string $message) use ($level): void {
				$this->logged[] = "$level: $message";
			});
		}
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		return new OnedriveCalendarAPIService(
			$logger,
			$l10n,
			$calDavBackend,
			$this->createMock(OnedriveColorService::class),
			$this->apiService(),
			$this->auditLogger(),
		);
	}

	private function contactService(): OnedriveContactAPIService {
		$cardDavBackend = $this->createMock(CardDavBackend::class);
		$cardDavBackend->method('getAddressBooksByUri')->willReturnCallback(function (string $principal, string $uri): ?array {
			$this->assertSame('principals/users/alice', $principal);
			return isset($this->addressBooks[$uri]) ? ['id' => $this->addressBooks[$uri], 'uri' => $uri] : null;
		});
		$cardDavBackend->method('createAddressBook')->willReturnCallback(function (string $principal, string $uri): int {
			$this->assertSame('principals/users/alice', $principal);
			if ($uri === $this->addressBookOfOtherImport) {
				$this->addressBooks[$uri] = 50;
			}
			if (isset($this->addressBooks[$uri]) || $uri === 'Refused (Microsoft calendar)') {
				throw new \RuntimeException('Duplicate entry');
			}
			return $this->addressBooks[$uri] = max([0, ...array_values($this->addressBooks)]) + 1;
		});
		$cardDavBackend->method('createCard')->willReturnCallback(function (int $addressBookId, string $uri): string {
			$this->steps[] = "save $uri in $addressBookId";
			if ($uri === $this->refusedContact) {
				throw new \RuntimeException('The contact is refused');
			}
			$this->stored[] = $uri;
			$this->addressBookOf[$uri] = $addressBookId;
			return '"etag"';
		});
		$cardDavBackend->method('getCard')->willReturnCallback(function (int $addressBookId, string $uri): array|false {
			$this->steps[] = "look for $uri in $addressBookId";
			return isset($this->existingContacts[$uri]) && --$this->existingContacts[$uri] <= 0 ? ['lastmodified' => time()] : false;
		});
		$lockingProvider = $this->createMock(ILockingProvider::class);
		$lockingProvider->method('acquireLock')->willReturnCallback(function (string $path, int $type): void {
			$this->assertLessThanOrEqual(64, strlen($path), 'the column of the database is not longer');
			$this->assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);
			if ($this->lockedContact !== '' && $path === 'integration_onedrive/' . md5('1/' . $this->lockedContact)) {
				throw new LockedException($path);
			}
			$this->steps[] = 'lock';
		});
		$lockingProvider->method('releaseLock')->willReturnCallback(function (string $path, int $type): void {
			$this->assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);
			$this->steps[] = 'unlock';
		});
		return new OnedriveContactAPIService(
			'integration_onedrive',
			$this->createMock(LoggerInterface::class),
			$cardDavBackend,
			$this->apiService(),
			$this->auditLogger(),
			$lockingProvider,
			$this->createMock(IDBConnection::class),
		);
	}

	/**
	 * @return list<array>
	 */
	private static function entries(string $name, int $number): array {
		return array_map(static fn (int $i): array => [
			'id' => $name . $i,
			'iCalUId' => $name . $i,
			'displayName' => $name . $i,
			'isAllDay' => false,
			'start' => ['dateTime' => '2027-03-01T09:00:00.0000000', 'timeZone' => 'UTC'],
			'end' => ['dateTime' => '2027-03-01T09:30:00.0000000', 'timeZone' => 'UTC'],
			'homeAddress' => [],
			'businessAddress' => [],
			'otherAddress' => [],
		], $number === 0 ? [] : range(1, $number));
	}

	/**
	 * @return list<string>
	 */
	private static function ids(string $name, int $number): array {
		return array_column(self::entries($name, $number), 'id');
	}

	public static function provideNumbersOfCalendars(): array {
		return [[0], [3], [10], [12], [100], [101]];
	}

	/**
	 * @dataProvider provideNumbersOfCalendars
	 */
	public function testAllTheCalendarsAreListed(int $number): void {
		$this->lists['me/calendars'] = self::entries('calendar', $number);

		$this->assertSame(self::ids('calendar', $number), array_column($this->calendarService()->getCalendarList('alice'), 'id'));
	}

	public function testAnErrorOfTheSecondPageOfCalendarsIsReturned(): void {
		$this->lists['me/calendars'] = self::entries('calendar', 101);
		$this->brokenFrom['me/calendars'] = 100;

		$this->assertSame(self::ERROR, $this->calendarService()->getCalendarList('alice'));
	}

	public static function provideNumbersOfEvents(): array {
		return [[0], [9], [10], [11], [99], [100], [101], [350]];
	}

	/**
	 * @dataProvider provideNumbersOfEvents
	 */
	public function testAllTheEventsAreImportedOnce(int $number): void {
		$this->lists['me/calendars/cal-1/events'] = self::entries('event', $number);

		$result = $this->calendarService()->importCalendar('alice', 'cal-1', 'Work');

		$this->assertSame($number, $result['nbAdded'] ?? null);
		$this->assertSame(self::ids('event', $number), $this->stored);
		$this->assertSame(1, $this->auditEntries);
	}

	public function testAnErrorOfTheSecondPageOfEventsIsReturned(): void {
		$this->lists['me/calendars/cal-1/events'] = self::entries('event', 101);
		$this->brokenFrom['me/calendars/cal-1/events'] = 100;

		$this->assertSame(self::ERROR, $this->calendarService()->importCalendar('alice', 'cal-1', 'Work'));
		$this->assertSame(self::ids('event', 100), $this->stored);
		$this->assertSame(0, $this->auditEntries);
	}

	public static function provideCalendarsOfAnEarlierImport(): array {
		return [
			'no calendar' => [null, ['create calendar', 'save event1 in 1']],
			'a calendar' => [['id' => 7, '{http://nextcloud.com/ns}deleted-at' => null], ['save event1 in 7']],
			'a calendar in the trash bin' => [['id' => 7, '{http://nextcloud.com/ns}deleted-at' => 1798800000], ['restore calendar 7', 'save event1 in 7']],
		];
	}

	/**
	 * @dataProvider provideCalendarsOfAnEarlierImport
	 */
	public function testEventsAreSavedInACalendarThatTheUserCanSee(?array $calendar, array $steps): void {
		$this->lists['me/calendars/cal-1/events'] = self::entries('event', 1);
		$this->calendar = $calendar;

		$this->assertSame(1, $this->calendarService()->importCalendar('alice', 'cal-1', 'Work')['nbAdded'] ?? null);
		$this->assertSame($steps, $this->steps);
	}

	public function testAnEventThatExistsIsNoWarning(): void {
		$this->lists['me/calendars/cal-1/events'] = self::entries('event', 6);
		$this->refusedEvents = [
			'event1' => new BadRequest('Calendar object with uid already exists in this calendar collection.'),
			'event2' => new Conflict('Calendar object with uid already exists in this calendar collection.'),
			'event3' => new BadRequest('The event is broken'),
			'event4' => new Conflict('Another conflict'),
			'event5' => new \RuntimeException('The database is gone'),
		];

		$this->assertSame(1, $this->calendarService()->importCalendar('alice', 'cal-1', 'Work')['nbAdded'] ?? null);
		$this->assertSame(['event6'], $this->stored);
		$this->assertSame([
			'info: Skip existing event "no title"',
			'info: Skip existing event "no title"',
			'warning: Error when creating calendar event "no title" The event is broken',
			'warning: Error when creating calendar event "no title" Another conflict',
			'warning: Error when creating calendar event "no title" The database is gone',
		], $this->logged);
	}

	public static function provideNumbersOfContacts(): array {
		return [
			'none' => [0, 0],
			'a few' => [3, 3],
			'as many as Graph gives together with a folder' => [10, 10],
			'more than Graph gives together with a folder' => [11, 25],
			'a full page' => [1000, 1000],
			'more than a page' => [1001, 2005],
		];
	}

	/**
	 * @dataProvider provideNumbersOfContacts
	 */
	public function testAllTheContactsAreCountedAndImportedOnce(int $topFolder, int $folder): void {
		$this->lists = [
			'me/contacts' => self::entries('top', $topFolder),
			'me/contactFolders' => [['id' => 'id/1=', 'displayName' => 'Friends'], ['id' => 'id-2', 'displayName' => 'Family']],
			'me/contactFolders/id%2F1%3D/contacts' => self::entries('friend', $folder),
			'me/contactFolders/id-2/contacts' => self::entries('family', 2),
		];
		$service = $this->contactService();

		$this->assertSame(['nbContacts' => $topFolder + $folder + 2], $service->getContactNumber('alice'));
		if ($folder !== 10 && $folder < 1000) {
			$this->assertSame([], preg_grep('/contactFolders\//', $this->requests), 'the folders are counted one by one');
		}

		$this->requests = [];
		$this->expandTopIgnored = true;
		$this->assertSame(['nbContacts' => $topFolder + $folder + 2], $service->getContactNumber('alice'));

		$this->requests = [];
		$this->expandRefused = true;
		$this->assertSame(['nbContacts' => $topFolder + $folder + 2], $service->getContactNumber('alice'));

		$this->requests = [];
		$this->assertSame(
			['nbAdded' => $topFolder + $folder + 2, 'nbUpdated' => 0, 'nbSkipped' => 0, 'nbFailed' => 0],
			$service->importContacts('alice'),
		);
		$this->assertSame([...self::ids('top', $topFolder), ...self::ids('friend', $folder), ...self::ids('family', 2)], $this->stored);
		$this->assertSame(1, $this->auditEntries);
	}

	public static function provideBrokenContactLists(): array {
		return [
			'contacts' => ['me/contacts', 0, 0],
			'second page of the contacts' => ['me/contacts', 1000, 0],
			'folders' => ['me/contactFolders', 0, 1001],
			'contacts of a folder' => ['me/contactFolders/id-1/contacts', 1000, 1001],
		];
	}

	/**
	 * @dataProvider provideBrokenContactLists
	 */
	public function testAnErrorOfAListOfContactsIsReturned(string $endPoint, int $brokenFrom, int $stored): void {
		$this->lists = [
			'me/contacts' => self::entries('top', 1001),
			'me/contactFolders' => [['id' => 'id-1', 'displayName' => 'Friends']],
			'me/contactFolders/id-1/contacts' => self::entries('friend', 1001),
		];
		$this->brokenFrom[$endPoint] = $brokenFrom;
		$service = $this->contactService();

		$this->assertSame(self::ERROR, $service->getContactNumber('alice'));
		$this->assertSame(self::ERROR, $service->importContacts('alice'));
		$this->assertCount($stored, $this->stored);
		$this->assertSame(0, $this->auditEntries);
	}

	public function testAnAddressBookIsFoundByItsUri(): void {
		$this->lists = [
			'me/contacts' => self::entries('top', 2),
			'me/contactFolders' => [['id' => 'id-1', 'displayName' => 'Outlook contacts'], ['id' => 'id-2', 'displayName' => 'Friends'], ['id' => 'id-3', 'displayName' => 'Family']],
			'me/contactFolders/id-1/contacts' => self::entries('own', 2),
			'me/contactFolders/id-2/contacts' => self::entries('friend', 2),
			'me/contactFolders/id-3/contacts' => self::entries('family', 1),
		];
		$this->addressBooks = ['Friends (Microsoft calendar)' => 20];
		$this->existingContacts = ['friend1' => 1];

		$result = $this->contactService()->importContacts('alice');

		$this->assertSame(['nbAdded' => 6, 'nbUpdated' => 0, 'nbSkipped' => 1, 'nbFailed' => 0], $result);
		$this->assertSame(['top1' => 21, 'top2' => 21, 'own1' => 21, 'own2' => 21, 'friend2' => 20, 'family1' => 22], $this->addressBookOf);
		$this->assertSame(['Friends (Microsoft calendar)' => 20, 'Outlook contacts (Microsoft calendar)' => 21, 'Family (Microsoft calendar)' => 22], $this->addressBooks);
	}

	/**
	 * The button can be used again after the page was loaded again, while the first import goes on.
	 */
	public function testAContactOfAnotherImportIsNotSavedTwice(): void {
		$this->lists = ['me/contacts' => self::entries('top', 3)];
		// top2 is saved by the other import while this one requests its photo
		$this->existingContacts = ['top1' => 1, 'top2' => 2];

		$result = $this->contactService()->importContacts('alice');

		$this->assertSame(['nbAdded' => 1, 'nbUpdated' => 0, 'nbSkipped' => 2, 'nbFailed' => 0], $result);
		$this->assertSame(['top3'], $this->stored);
		$this->assertSame([
			'look for top1 in 1',
			'look for top2 in 1', 'photo of top2', 'lock', 'look for top2 in 1', 'unlock',
			'look for top3 in 1', 'photo of top3', 'lock', 'look for top3 in 1', 'save top3 in 1', 'unlock',
		], $this->steps);
	}

	public function testAContactThatAnotherImportSavesAtTheMomentIsSkipped(): void {
		$this->lists = ['me/contacts' => self::entries('top', 2)];
		$this->lockedContact = 'top1';

		$result = $this->contactService()->importContacts('alice');

		$this->assertSame(['nbAdded' => 1, 'nbUpdated' => 0, 'nbSkipped' => 1, 'nbFailed' => 0], $result);
		$this->assertSame(['look for top1 in 1', 'photo of top1', 'look for top2 in 1', 'photo of top2', 'lock', 'look for top2 in 1', 'save top2 in 1', 'unlock'], $this->steps);
	}

	public function testTheLockIsReleasedWhenAContactCannotBeSaved(): void {
		$this->lists = ['me/contacts' => self::entries('top', 1)];
		$this->refusedContact = 'top1';

		$result = $this->contactService()->importContacts('alice');

		$this->assertSame(['nbAdded' => 0, 'nbUpdated' => 0, 'nbSkipped' => 0, 'nbFailed' => 1], $result);
		$this->assertSame(['look for top1 in 1', 'photo of top1', 'lock', 'look for top1 in 1', 'save top1 in 1', 'unlock'], $this->steps);
	}

	public function testAnAddressBookThatAnotherImportJustCreatedIsUsed(): void {
		$this->lists = ['me/contacts' => self::entries('top', 1)];
		$this->addressBookOfOtherImport = 'Outlook contacts (Microsoft calendar)';

		$this->assertSame(1, $this->contactService()->importContacts('alice')['nbAdded'] ?? null);
		$this->assertSame(['top1' => 50], $this->addressBookOf);
	}

	public function testAnAddressBookThatCannotBeCreatedIsAnError(): void {
		$this->lists = ['me/contactFolders' => [['id' => 'id-1', 'displayName' => 'Refused']]];

		$this->expectExceptionMessage('Duplicate entry');
		$this->contactService()->importContacts('alice');
	}

	public static function provideNextLinks(): array {
		$url = 'https://graph.microsoft.com/v1.0/me/contacts';
		return [
			'number of entries to skip' => [['@odata.nextLink' => $url . '?%24top=10&%24skip=10'], ['$top' => '10', '$skip' => '10']],
			'token' => [['@odata.nextLink' => $url . '?$top=10&$skiptoken=a%2Bb%3D'], ['$top' => '10', '$skiptoken' => 'a+b=']],
			'with the selected fields' => [['@odata.nextLink' => $url . '?%24select=displayName&%24skip=10'], ['$select' => 'displayName', '$skip' => '10']],
			'last page' => [['value' => []], null],
			'empty link' => [['@odata.nextLink' => ''], null],
		];
	}

	/**
	 * @dataProvider provideNextLinks
	 */
	public function testTheNextPageIsRequestedAsMicrosoftGraphSays(array $result, ?array $params): void {
		$this->assertSame($params, OnedriveAPIService::getNextPageParams($result));
	}
}
