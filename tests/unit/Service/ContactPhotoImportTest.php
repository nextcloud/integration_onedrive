<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\Onedrive\AuditLog\AuditLogger;
use OCA\Onedrive\Service\OnedriveAPIService;
use OCA\Onedrive\Service\OnedriveContactAPIService;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Reader;

/**
 * Checks that the contacts import fetches the photo of each contact and stores it in the card
 */
class ContactPhotoImportTest extends TestCase {
	public static function provideHeaderNames(): array {
		return ['HTTP/1.1' => ['Content-Type'], 'HTTP/2' => ['content-type']];
	}

	/**
	 * @dataProvider provideHeaderNames
	 */
	public function testTheImportedCardGetsThePhotoOfItsContact(string $contentTypeHeader): void {
		// a Graph id can contain '/', which the card URI replaces, so the two must not be mixed up
		$requestedEndPoints = [];
		$apiService = $this->createMock(OnedriveAPIService::class);
		$apiService->method('request')->willReturnCallback(
			function (string $userId, string $endPoint, array $params = [], string $method = 'GET', bool $jsonResponse = true) use (&$requestedEndPoints, $contentTypeHeader): array {
				$requestedEndPoints[$endPoint] = $jsonResponse;
				return match ($endPoint) {
					'me/contactFolders' => ['value' => [['id' => 'folder-1', 'displayName' => 'Friends']]],
					'me/contactFolders/folder-1/contacts' => ['value' => [
						['id' => 'contact/1', 'displayName' => 'Jane', 'homeAddress' => [], 'businessAddress' => [], 'otherAddress' => []],
					]],
					'me/contacts/contact/1/photo/$value' => ['body' => 'png-bytes', 'headers' => [$contentTypeHeader => ['image/png']]],
					default => ['value' => []],
				};
			}
		);
		$storedCards = [];
		$cardDavBackend = $this->createMock(CardDavBackend::class);
		$cardDavBackend->method('createAddressBook')->willReturn(1);
		$cardDavBackend->method('createCard')->willReturnCallback(
			function (int $addressBookId, string $cardUri, string $cardData) use (&$storedCards): string {
				$storedCards[$cardUri] = $cardData;
				return '"etag"';
			}
		);
		$service = new OnedriveContactAPIService(
			'integration_onedrive',
			$this->createMock(LoggerInterface::class),
			$cardDavBackend,
			$apiService,
			$this->createMock(AuditLogger::class),
			$this->createMock(ILockingProvider::class),
			$this->createMock(IDBConnection::class),
		);

		$service->importContacts('alice');

		$this->assertSame(false, $requestedEndPoints['me/contacts/contact/1/photo/$value'] ?? null, 'the photo is requested as raw data');
		$this->assertArrayHasKey('contact_1', $storedCards);
		$card = Reader::read($storedCards['contact_1']);
		$this->assertSame('data:image/png;base64,' . base64_encode('png-bytes'), (string)$card->PHOTO);
		$this->assertSame('PNG', (string)$card->PHOTO['TYPE']);
	}

	/**
	 * The connection breaks at the photo of the second of three contacts
	 *
	 * @dataProvider provideConnectionErrors
	 */
	public function testTheImportGoesOnWhenTheConnectionBreaksAtAPhoto(bool $exists, array $expected, \Exception $error): void {
		$contact = static fn (string $id): array => ['id' => $id, 'displayName' => $id, 'lastModifiedDateTime' => '2026-01-02T00:00:00Z', 'homeAddress' => [], 'businessAddress' => [], 'otherAddress' => []];
		$apiService = $this->createMock(OnedriveAPIService::class);
		$apiService->method('request')->willReturnCallback(static fn (string $userId, string $endPoint): array => match ($endPoint) {
			'me/contacts' => ['value' => [$contact('first'), $contact('second'), $contact('third')]],
			'me/contacts/second/photo/$value' => throw $error,
			'me/contactFolders' => ['value' => []],
			default => ['body' => 'png-bytes', 'headers' => ['content-type' => ['image/png']]],
		});
		$saved = [];
		$cardDavBackend = $this->createMock(CardDavBackend::class);
		$cardDavBackend->method('createAddressBook')->willReturn(1);
		// an older version of each contact
		$cardDavBackend->method('getCard')->willReturn($exists ? ['lastmodified' => 1] : false);
		foreach (['createCard', 'updateCard'] as $method) {
			$cardDavBackend->method($method)->willReturnCallback(function (int $addressBookId, string $cardUri) use (&$saved, $method): string {
				$saved[] = $method . ' ' . $cardUri;
				return '"etag"';
			});
		}
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains($error->getMessage()));
		$service = new OnedriveContactAPIService(
			'integration_onedrive',
			$logger,
			$cardDavBackend,
			$apiService,
			$this->createMock(AuditLogger::class),
			$this->createMock(ILockingProvider::class),
			$this->createMock(IDBConnection::class),
		);

		$this->assertSame($expected + ['nbSkipped' => 0, 'nbFailed' => 1], $service->importContacts('alice'));
		$method = $exists ? 'updateCard' : 'createCard';
		$this->assertSame(["$method first", "$method third"], $saved);
	}

	public static function provideConnectionErrors(): array {
		$request = new Request('GET', 'me/contacts/second/photo/$value');
		$reset = new RequestException('cURL error 56: Connection reset by peer', $request);
		$timeout = new ConnectException('cURL error 28: Operation timed out', $request);
		return [
			'new contacts, the connection breaks' => [false, ['nbAdded' => 2, 'nbUpdated' => 0], $reset],
			'changed contacts, the connection breaks' => [true, ['nbAdded' => 0, 'nbUpdated' => 2], $reset],
			'new contacts, no answer in time' => [false, ['nbAdded' => 2, 'nbUpdated' => 0], $timeout],
			'changed contacts, no answer in time' => [true, ['nbAdded' => 0, 'nbUpdated' => 2], $timeout],
		];
	}

	public function testAnErrorOfNextcloudStillEndsTheImport(): void {
		$apiService = $this->createMock(OnedriveAPIService::class);
		$apiService->method('request')->willReturn(['value' => [['id' => 'first', 'displayName' => 'first']]]);
		$cardDavBackend = $this->createMock(CardDavBackend::class);
		$cardDavBackend->method('createAddressBook')->willReturn(1);
		$cardDavBackend->method('getCard')->willThrowException(new \RuntimeException('The database is gone'));
		$service = new OnedriveContactAPIService(
			'integration_onedrive',
			$this->createMock(LoggerInterface::class),
			$cardDavBackend,
			$apiService,
			$this->createMock(AuditLogger::class),
			$this->createMock(ILockingProvider::class),
			$this->createMock(IDBConnection::class),
		);

		$this->expectExceptionMessage('The database is gone');
		$service->importContacts('alice');
	}
}
