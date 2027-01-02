<?php

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Onedrive\Tests;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\Onedrive\AuditLog\AuditLogger;
use OCA\Onedrive\Service\DavName;
use OCA\Onedrive\Service\OnedriveAPIService;
use OCA\Onedrive\Service\OnedriveCalendarAPIService;
use OCA\Onedrive\Service\OnedriveColorService;
use OCA\Onedrive\Service\OnedriveContactAPIService;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The names of calendars and contact folders as addresses in Nextcloud.
 */
class ImportNamesTest extends TestCase {
	private const CALENDAR = ' (Microsoft Calendar import)';
	private const ADDRESS_BOOK = ' (Microsoft calendar)';

	/** @var array<string, array{id: int, name: string}> what there is in Nextcloud, by its URI */
	private array $collections = [];

	/** @var list<int> the calendars that were in the trash bin and are restored */
	private array $restored = [];

	/** @var array<int, list<string>> the events and contacts saved in each of them */
	private array $saved = [];

	private array $deleted = [];

	private function find(string $principal, string $uri): ?array {
		$this->assertSame('principals/users/alice', $principal);
		$id = $this->collections[$uri]['id'] ?? null;
		return $id === null ? null : ['id' => $id, 'uri' => $uri] + (in_array($id, $this->deleted, true) ? ['{http://nextcloud.com/ns}deleted-at' => 1] : []);
	}

	private function create(string $principal, string $uri, array $properties): int {
		$this->assertSame('principals/users/alice', $principal);
		$this->assertLessThanOrEqual(255, strlen($uri), 'the server refuses it');
		$this->assertStringNotContainsString('/', $uri, 'nobody can open it');
		$this->assertArrayNotHasKey($uri, $this->collections);
		$name = $properties['{DAV:}displayname'];
		$this->assertLessThanOrEqual(255, mb_strlen($name), 'it does not fit into the database');
		$id = count($this->collections) + 1;
		$this->collections[$uri] = ['id' => $id, 'name' => $name];
		return $id;
	}

	private function rename(string $oldUri, string $newUri): void {
		$this->assertArrayHasKey($oldUri, $this->collections);
		$this->assertArrayNotHasKey($newUri, $this->collections);
		$this->collections[$newUri] = $this->collections[$oldUri];
		unset($this->collections[$oldUri]);
	}

	private function apiService(string $folderName = '', string $eventId = 'event'): OnedriveAPIService {
		$apiService = $this->createMock(OnedriveAPIService::class);
		$apiService->method('request')->willReturnCallback(static fn (string $userId, string $endPoint) => ['value' => match ($endPoint) {
			'me/contactFolders' => [['id' => 'folder', 'displayName' => $folderName]],
			'me/contactFolders/folder/contacts' => [['id' => 'contact', 'displayName' => 'contact', 'homeAddress' => [], 'businessAddress' => [], 'otherAddress' => []]],
			'me/calendars/calendar/events' => [[
				'iCalUId' => $eventId, 'isAllDay' => false,
				'start' => ['dateTime' => '2027-03-01T09:00:00', 'timeZone' => 'UTC'], 'end' => ['dateTime' => '2027-03-01T09:30:00', 'timeZone' => 'UTC'],
			]],
			default => [],
		}]);
		return $apiService;
	}

	private function importCalendar(string $name, string $eventId = 'event'): array {
		$backend = $this->createMock(CalDavBackend::class);
		$backend->method('getCalendarByUri')->willReturnCallback($this->find(...));
		$backend->method('createCalendar')->willReturnCallback($this->create(...));
		$backend->method('restoreCalendar')->willReturnCallback(function (int $id): void {
			$this->restored[] = $id;
		});
		$backend->method('moveCalendar')->willReturnCallback(function (string $uri, string $origin, string $destination, string $newUri): void {
			$this->assertSame(['principals/users/alice', 'principals/users/alice'], [$origin, $destination]);
			$this->rename($uri, $newUri);
		});
		$backend->method('createCalendarObject')->willReturnCallback(function (int $id, string $uri): string {
			$this->saved[$id][] = $uri;
			return '"etag"';
		});
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$service = new OnedriveCalendarAPIService(
			$this->createMock(LoggerInterface::class),
			$l10n,
			$backend,
			$this->createMock(OnedriveColorService::class),
			$this->apiService('', $eventId),
			$this->createMock(AuditLogger::class),
		);
		return $service->importCalendar('alice', 'calendar', $name);
	}

	private function importContacts(string $folderName): array {
		$backend = $this->createMock(CardDavBackend::class);
		$backend->method('getAddressBooksByUri')->willReturnCallback($this->find(...));
		$backend->method('createAddressBook')->willReturnCallback($this->create(...));
		$backend->method('getCard')->willReturn(false);
		$backend->method('createCard')->willReturnCallback(function (int $id, string $uri): string {
			$this->saved[$id][] = $uri;
			return '"etag"';
		});
		$service = new OnedriveContactAPIService(
			'integration_onedrive',
			$this->createMock(LoggerInterface::class),
			$backend,
			$this->apiService($folderName),
			$this->createMock(AuditLogger::class),
			$this->createMock(ILockingProvider::class),
			$this->database(),
		);
		return $service->importContacts('alice');
	}

	/** A database that only knows: UPDATE addressbooks SET uri = ? WHERE id = ? */
	private function database(): IDBConnection {
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnCallback(function (): IQueryBuilder {
			$given = [];
			$expression = $this->createMock(IExpressionBuilder::class);
			$expression->method('eq')->willReturnCallback(static function (string $column, string $value) use (&$given): string {
				$given["where $column"] = $value;
				return 'the condition';
			});
			$query = $this->createMock(IQueryBuilder::class);
			$query->method('expr')->willReturn($expression);
			$query->method('createNamedParameter')->willReturnCallback(static fn ($value): string => (string)$value);
			$query->method('update')->with('addressbooks')->willReturnSelf();
			$query->method('set')->willReturnCallback(static function (string $column, string $value) use (&$given, $query): IQueryBuilder {
				$given["set $column"] = $value;
				return $query;
			});
			$query->method('where')->with('the condition')->willReturnSelf();
			$query->method('executeStatement')->willReturnCallback(function () use (&$given): int {
				$this->assertSame(['set uri', 'where id'], array_keys($given));
				$old = array_search((int)$given['where id'], array_map(static fn (array $c): int => $c['id'], $this->collections), true);
				$this->rename((string)$old, $given['set uri']);
				return 1;
			});
			return $query;
		});
		return $db;
	}

	private function import(string $suffix, string $name): array {
		return $suffix === self::CALENDAR ? $this->importCalendar($name) : $this->importContacts($name);
	}

	public static function provideKinds(): array {
		return ['calendar' => [self::CALENDAR], 'contact folder' => [self::ADDRESS_BOOK]];
	}

	#[DataProvider('provideKinds')]
	public function testASlashIsNotInTheAddressButInTheName(string $suffix): void {
		$this->import($suffix, 'Work/Private');
		$this->import($suffix, 'Work/Private');

		$this->assertSame('Work/Private' . $suffix, $this->collections['Work%2FPrivate' . $suffix]['name'] ?? null, json_encode($this->collections));
		$this->assertCount($suffix === self::CALENDAR ? 1 : 2, $this->collections, 'the second import uses the same one; there are also the "Outlook contacts"');
	}

	#[DataProvider('provideKinds')]
	public function testWhatAnEarlierVersionImportedGetsAnAddressThatWorks(string $suffix): void {
		$this->collections = ['Work/Private' . $suffix => ['id' => 7, 'name' => 'Work/Private' . $suffix]];

		$result = $this->import($suffix, 'Work/Private');

		$this->assertSame(['id' => 7, 'name' => 'Work/Private' . $suffix], $this->collections['Work%2FPrivate' . $suffix] ?? null);
		$this->assertArrayNotHasKey('Work/Private' . $suffix, $this->collections);
		$this->assertCount(1, $this->saved[7] ?? [], 'the import goes into it');
		$this->assertSame(1, $result['nbAdded'] ?? null);
	}

	public function testADeletedCalendarOfAnEarlierVersionIsRestored(): void {
		$this->collections = ['Work/Private' . self::CALENDAR => ['id' => 7, 'name' => 'Work/Private' . self::CALENDAR]];
		$this->deleted = [7];

		$this->importCalendar('Work/Private');

		$this->assertSame([7], $this->restored);
		$this->assertArrayHasKey('Work%2FPrivate' . self::CALENDAR, $this->collections);
	}

	#[DataProvider('provideKinds')]
	public function testLongNamesAreImportedAndKeptApart(string $suffix): void {
		// the longest names Outlook takes, in an alphabet with three bytes for each character
		$first = str_repeat('予', 254) . '一';
		$second = str_repeat('予', 254) . '二';

		foreach ([$first, $second, $first, $second] as $name) {
			$this->import($suffix, $name);
		}

		$ids = array_values(array_filter(array_keys($this->collections), static fn (string $uri): bool => str_starts_with($uri, '予')));
		$this->assertCount(2, $ids);
		$this->assertSame(str_repeat('予', 254) . '…', $this->collections[$ids[0]]['name']);
	}

	public function testAnEventWithALongIdIsImported(): void {
		$this->importCalendar('Work', str_repeat('0', 254) . '1');
		$this->importCalendar('Work', str_repeat('0', 255) . '1');
		$this->importCalendar('Work', str_repeat('0', 255) . '2');

		$uris = $this->saved[1];
		$this->assertSame(str_repeat('0', 254) . '1', $uris[0], 'an ID that fits stays as it is');
		$this->assertCount(3, array_unique($uris));
		$this->assertSame([255, 255, 255], array_map(strlen(...), $uris));
	}

	public static function provideNames(): array {
		return [
			'plain' => ['Work', 'Work'],
			'other special characters' => ['\\ % # ? : * " < > | & _ ü 予', '\\ % # ? : * " < > | & _ ü 予'],
			'the longest that fits' => [str_repeat('a', 255), str_repeat('a', 255)],
			'the longest that fits in Cyrillic' => [str_repeat('я', 127) . 'a', str_repeat('я', 127) . 'a'],
			'slashes' => ['/a//b/', '%2Fa%2F%2Fb%2F'],
			'one byte too long' => [str_repeat('a', 256), str_repeat('a', 222) . '-' . md5(str_repeat('a', 256))],
			'too long because of the slash' => ['/' . str_repeat('a', 254), '%2F' . str_repeat('a', 219) . '-' . md5('/' . str_repeat('a', 254))],
			'not cut inside a character' => [str_repeat('я', 128), str_repeat('я', 111) . '-' . md5(str_repeat('я', 128))],
			'not cut inside a character, one byte later' => ['a' . str_repeat('я', 128), 'a' . str_repeat('я', 110) . '-' . md5('a' . str_repeat('я', 128))],
		];
	}

	#[DataProvider('provideNames')]
	public function testUri(string $name, string $uri): void {
		$this->assertSame($uri, DavName::uri($name));
		$this->assertLessThanOrEqual(255, strlen($uri));
	}

	public function testDisplayName(): void {
		$this->assertSame('a/b', DavName::displayName('a/b'));
		$this->assertSame(str_repeat('я', 255), DavName::displayName(str_repeat('я', 255)));
		$this->assertSame(str_repeat('я', 254) . '…', DavName::displayName(str_repeat('я', 256)));
	}
}
