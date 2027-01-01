<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Tests;

use OCA\DAV\CardDAV\CardDavBackend;
use OCA\Onedrive\AuditLog\AuditLogger;
use OCA\Onedrive\Service\OnedriveAPIService;
use OCA\Onedrive\Service\OnedriveContactAPIService;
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
		);

		$service->importContacts('alice');

		$this->assertSame(false, $requestedEndPoints['me/contacts/contact/1/photo/$value'] ?? null, 'the photo is requested as raw data');
		$this->assertArrayHasKey('contact_1', $storedCards);
		$card = Reader::read($storedCards['contact_1']);
		$this->assertSame('data:image/png;base64,' . base64_encode('png-bytes'), (string)$card->PHOTO);
		$this->assertSame('PNG', (string)$card->PHOTO['TYPE']);
	}
}
