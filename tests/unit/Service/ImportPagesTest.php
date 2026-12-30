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
use OCP\Contacts\IManager as IContactManager;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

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

	private int $auditEntries = 0;

	/**
	 * Answers like Microsoft Graph did for a personal account in December 2026: 10 entries for a request without $top,
	 * 1000 at most, and a link with an encoded $skip when the page is full, even when nothing comes after it.
	 */
	private function answer(string $endPoint, array $params): array {
		if (str_ends_with($endPoint, '/photo/$value')) {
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
		$calDavBackend->method('createCalendar')->willReturn(1);
		$calDavBackend->method('createCalendarObject')->willReturnCallback(function ($calendarId, string $uri): string {
			$this->stored[] = $uri;
			return '"etag"';
		});
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		return new OnedriveCalendarAPIService(
			$this->createMock(LoggerInterface::class),
			$l10n,
			$calDavBackend,
			$this->createMock(OnedriveColorService::class),
			$this->apiService(),
			$this->auditLogger(),
		);
	}

	private function contactService(): OnedriveContactAPIService {
		$cardDavBackend = $this->createMock(CardDavBackend::class);
		$cardDavBackend->method('createAddressBook')->willReturnCallback(static fn (string $principal, string $uri): int => crc32($uri));
		$cardDavBackend->method('createCard')->willReturnCallback(function (int $addressBookId, string $uri): string {
			$this->stored[] = $uri;
			return '"etag"';
		});
		$contactsManager = $this->createMock(IContactManager::class);
		$contactsManager->method('getUserAddressBooks')->willReturn([]);
		return new OnedriveContactAPIService(
			'integration_onedrive',
			$this->createMock(LoggerInterface::class),
			$contactsManager,
			$cardDavBackend,
			$this->apiService(),
			$this->auditLogger(),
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

	public static function provideNumbersOfContacts(): array {
		return [
			'none' => [0, 0],
			'a few' => [3, 3],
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
			'contacts of a folder' => ['me/contactFolders/id-1/contacts', 0, 1001],
		];
	}

	/**
	 * @dataProvider provideBrokenContactLists
	 */
	public function testAnErrorOfAListOfContactsIsReturned(string $endPoint, int $brokenFrom, int $stored): void {
		$this->lists = [
			'me/contacts' => self::entries('top', 1001),
			'me/contactFolders' => [['id' => 'id-1', 'displayName' => 'Friends']],
			'me/contactFolders/id-1/contacts' => self::entries('friend', 2),
		];
		$this->brokenFrom[$endPoint] = $brokenFrom;
		$service = $this->contactService();

		$this->assertSame(self::ERROR, $service->getContactNumber('alice'));
		$this->assertSame(self::ERROR, $service->importContacts('alice'));
		$this->assertCount($stored, $this->stored);
		$this->assertSame(0, $this->auditEntries);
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
