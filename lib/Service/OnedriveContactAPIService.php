<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Service;

use DateTime;
use Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\Onedrive\AppInfo\Application;
use OCA\Onedrive\AuditLog\AuditLogger;
use OCA\Onedrive\AuditLog\Operation;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Exception\BadRequest;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\InvalidDataException;
use Throwable;

function startsWith(string $haystack, string $needle): bool {
	$length = strlen($needle);
	return (substr($haystack, 0, $length) === $needle);
}

class OnedriveContactAPIService {
	private LoggerInterface $logger;

	private CardDavBackend $cdBackend;

	private OnedriveAPIService $onedriveApiService;

	private const ADDRESS_TYPES = [
		'homeAddress' => 'HOME',
		'businessAddress' => 'WORK',
		'otherAddress' => 'OTHER',
	];
	private const PHONE_TYPES = [
		'homePhones' => 'HOME',
		'businessPhones' => 'WORK',
	];
	private const IMPORT_RESULT = [
		'CREATED' => 0,
		'UPDATED' => 1,
		'SKIPPED' => 2,
		'FAILED' => 3,
	];

	/**
	 * Service to make requests to Onedrive v3 (JSON) API
	 */
	public function __construct(
		string $appName,
		LoggerInterface $logger,
		CardDavBackend $cdBackend,
		OnedriveAPIService $onedriveApiService,
		private AuditLogger $auditLogger,
		private ILockingProvider $lockingProvider,
		private IDBConnection $db,
	) {
		$this->logger = $logger;
		$this->cdBackend = $cdBackend;
		$this->onedriveApiService = $onedriveApiService;
	}

	/**
	 * @param string $userId
	 * @return array
	 */
	public function getContactNumber(string $userId): array {
		$select = ['$select' => 'displayName'];
		$contacts = $this->getAllPages($userId, 'me/contacts', $select);
		if (isset($contacts['error'])) {
			return $contacts;
		}
		$nbContacts = count($contacts);

		// one request for all the folders, it gives the first 1000 contacts of each, or 10 if Graph ignores the nested $top
		$folders = $this->getAllPages($userId, 'me/contactFolders', ['$expand' => 'contacts($select=displayName;$top=1000)']);
		if (isset($folders['error'])) {
			// Microsoft does not document this request, it may not work with every account
			$folders = $this->getAllPages($userId, 'me/contactFolders', $select);
		}
		if (isset($folders['error'])) {
			return $folders;
		}
		foreach ($folders as $folder) {
			$contacts = $folder['contacts'] ?? null;
			if ($contacts === null || in_array(count($contacts), [10, 1000], true)) {
				// there can be more
				$contacts = $this->getFolderContacts($userId, $folder['id'], $select);
				if (isset($contacts['error'])) {
					return $contacts;
				}
			}
			$nbContacts += count($contacts);
		}

		return ['nbContacts' => $nbContacts];
	}

	/**
	 * All the contacts of a folder. Microsoft Graph gives only some of them together with the folder, without a link to
	 * the others.
	 *
	 * @param string $userId
	 * @param string $folderId
	 * @param array $params
	 * @return array
	 */
	private function getFolderContacts(string $userId, string $folderId, array $params = []): array {
		return $this->getAllPages($userId, 'me/contactFolders/' . rawurlencode($folderId) . '/contacts', $params);
	}

	/**
	 * @param string $userId
	 * @param string $endPoint a list of contacts or of contact folders
	 * @param array $params
	 * @return array the entries of all the pages, or the error if one of them cannot be read
	 */
	private function getAllPages(string $userId, string $endPoint, array $params = []): array {
		$entries = [];
		$params['$top'] = 1000;
		do {
			$result = $this->onedriveApiService->request($userId, $endPoint, $params);
			if (isset($result['error'])) {
				return $result;
			}
			$entries = array_merge($entries, $result['value'] ?? []);
			$params = OnedriveAPIService::getNextPageParams($result);
		} while ($params !== null);
		return $entries;
	}

	/**
	 * @param string $userId
	 * @return array
	 */
	public function importContacts(string $userId): array {
		$nbAdded = 0;
		$nbUpdated = 0;
		$nbSkipped = 0;
		$nbFailed = 0;

		// top folder
		$topFolderContacts = $this->getAllPages($userId, 'me/contacts');
		if (isset($topFolderContacts['error'])) {
			return $topFolderContacts;
		}
		$topFolderName = 'Outlook contacts';
		$importResult = $this->importFolder($userId, $topFolderName, $topFolderContacts);
		$addressBooks = [$this->addressBookName($topFolderName)];
		$nbAdded += $importResult['nbAdded'] ?? 0;
		$nbUpdated += $importResult['nbUpdated'] ?? 0;
		$nbSkipped += $importResult['nbSkipped'] ?? 0;
		$nbFailed += $importResult['nbFailed'] ?? 0;

		$folders = $this->getAllPages($userId, 'me/contactFolders');
		if (isset($folders['error'])) {
			return $folders;
		}
		foreach ($folders as $folder) {
			$folderContacts = $this->getFolderContacts($userId, $folder['id']);
			if (isset($folderContacts['error'])) {
				return $folderContacts;
			}
			$importResult = $this->importFolder($userId, $folder['displayName'], $folderContacts);
			$addressBooks[] = $this->addressBookName($folder['displayName']);
			$nbAdded += $importResult['nbAdded'] ?? 0;
			$nbUpdated += $importResult['nbUpdated'] ?? 0;
			$nbSkipped += $importResult['nbSkipped'] ?? 0;
			$nbFailed += $importResult['nbFailed'] ?? 0;
		}
		$this->auditLogger->log(Operation::ContactsImported, 'OneDrive contacts of user %s were imported into %s', [
			'user_id' => $userId,
			'address_books' => implode(', ', array_unique($addressBooks)),
		]);
		return [
			'nbAdded' => $nbAdded,
			'nbUpdated' => $nbUpdated,
			'nbSkipped' => $nbSkipped,
			'nbFailed' => $nbFailed,
		];
	}

	/**
	 * @param string $userId
	 * @param string $folderName
	 * @param array $folderContacts
	 * @return int[]
	 * @throws InvalidDataException
	 * @throws BadRequest
	 */
	private function importFolder(string $userId, string $folderName, array $folderContacts): array {
		$nbAdded = 0;
		$nbUpdated = 0;
		$nbSkipped = 0;
		$nbFailed = 0;
		$principal = 'principals/users/' . $userId;
		$addressBookName = $this->addressBookName($folderName);
		$addressBookUri = DavName::uri($addressBookName);
		// the user can rename an address book, its URI stays the same
		$key = $this->cdBackend->getAddressBooksByUri($principal, $addressBookUri)['id'] ?? null;
		if ($key === null && str_contains($addressBookName, '/')) {
			$key = $this->repairAddressBook($principal, $addressBookName, $addressBookUri);
		}
		if ($key === null) {
			try {
				$key = $this->cdBackend->createAddressBook($principal, $addressBookUri, ['{DAV:}displayname' => DavName::displayName($addressBookName)]);
			} catch (Exception $e) {
				// another import of the user created it at the same moment
				$key = $this->cdBackend->getAddressBooksByUri($principal, $addressBookUri)['id'] ?? throw $e;
			}
		}

		foreach ($folderContacts as $c) {
			try {
				$res = $this->importContact($userId, $c, $key);
			} catch (ConnectException|RequestException $e) {
				// the photo did not arrive: saved without it, the contact would not get it with the next import
				$this->logger->warning('OneDrive API connection error : ' . $e->getMessage(), ['app' => Application::APP_ID]);
				$res = self::IMPORT_RESULT['FAILED'];
			}
			if ($res === self::IMPORT_RESULT['CREATED']) {
				$nbAdded++;
			} elseif ($res === self::IMPORT_RESULT['UPDATED']) {
				$nbUpdated++;
			} elseif ($res === self::IMPORT_RESULT['SKIPPED']) {
				$nbSkipped++;
			} elseif ($res === self::IMPORT_RESULT['FAILED']) {
				$nbFailed++;
			}
		}
		return [
			'nbAdded' => $nbAdded,
			'nbUpdated' => $nbUpdated,
			'nbSkipped' => $nbSkipped,
			'nbFailed' => $nbFailed,
		];
	}

	/**
	 * @return string the name of the address book the contacts of an Outlook folder are imported into, see DavName for its URI
	 */
	private function addressBookName(string $folderName): string {
		return $folderName . ' (Microsoft calendar)';
	}

	/**
	 * Give an address book of an earlier version, which used the name as the address, one that can be opened.
	 *
	 * @return ?int its ID, null if there is none
	 */
	private function repairAddressBook(string $principal, string $oldUri, string $newUri): ?int {
		$key = $this->cdBackend->getAddressBooksByUri($principal, $oldUri)['id'] ?? null;
		if ($key === null) {
			return null;
		}
		// the server has no function for this, as it has moveCalendar() for calendars
		$query = $this->db->getQueryBuilder();
		$query->update('addressbooks')
			->set('uri', $query->createNamedParameter($newUri))
			->where($query->expr()->eq('id', $query->createNamedParameter($key, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		return (int)$key;
	}

	/**
	 * @param string $userId
	 * @param string $contactId
	 * @return array{type: string, content: mixed}|null
	 */
	private function getContactPhoto(string $userId, string $contactId): ?array {
		$endPoint = 'me/contacts/' . $contactId . '/photo/$value';
		$result = $this->onedriveApiService->request($userId, $endPoint, [], 'GET', false);

		if (isset($result['error'])) {
			return null;
		}

		// the names are in lower case in an HTTP/2 answer
		$headers = array_change_key_case($result['headers'] ?? []);
		if (!isset($headers['content-type'])) {
			return null;
		}

		/** @var string|string[] $contentType */
		$contentType = $headers['content-type'];

		if (is_array($contentType)) {
			$type = $contentType[0] ?? '';
		} else {
			$type = $contentType;
		}

		if ($type === '') {
			return null;
		}

		return [
			'type' => $type,
			'content' => $result['body'],
		];
	}

	/**
	 * @param string $userId
	 * @param array $c
	 * @param $key
	 * @return int
	 * @throws InvalidDataException
	 */
	private function importContact(string $userId, array $c, $key): int {
		$cardUri = substr($c['id'], 0, 255);
		$cardUri = str_replace('/', '_', $cardUri);

		// check if contact exists and needs to be updated
		$existingContact = $this->cdBackend->getCard($key, $cardUri);
		if ($existingContact) {
			$msoftUpdateTime = $c['lastModifiedDateTime'] ?? null;
			if ($msoftUpdateTime === null) {
				$msoftUpdateTimestamp = 0;
			} else {
				try {
					$msoftUpdateTimestamp = (new DateTime($msoftUpdateTime))->getTimestamp();
				} catch (Exception|Throwable $e) {
					$msoftUpdateTimestamp = 0;
				}
			}

			if ($msoftUpdateTimestamp <= $existingContact['lastmodified']) {
				$this->logger->debug('Skipping existing contact which is up-to-date', ['contact' => $c, 'app' => Application::APP_ID]);
				return self::IMPORT_RESULT['SKIPPED'];
			}
		}

		$vCard = new VCard();

		$displayName = $c['displayName'] ?? '';
		$familyName = $c['surname'] ?? '';
		$firstName = $c['givenName'] ?? '';
		if ($displayName) {
			$prop = $vCard->createProperty('FN', $displayName);
			$vCard->add($prop);
		}
		if ($familyName || $firstName) {
			$prop = $vCard->createProperty('N', [0 => $familyName, 1 => $firstName, 2 => '', 3 => '', 4 => '']);
			$vCard->add($prop);
		}

		// address
		foreach (['homeAddress', 'businessAddress', 'otherAddress'] as $addressKey) {
			if (array_key_exists('street', $c[$addressKey])) {
				$address = $c[$addressKey];
				$streetAddress = $address['street'] ?? '';
				$extendedAddress = '';
				$state = $address['state'] ?? '';
				$postalCode = $address['postalCode'] ?? '';
				$city = $address['city'] ?? '';
				//				$addrType = $address['type'] ?? '';
				$country = $address['countryOrRegion'] ?? '';
				$postOfficeBox = '';

				$type = ['TYPE' => self::ADDRESS_TYPES[$addressKey]];
				$addrProp = $vCard->createProperty('ADR',
					[0 => $postOfficeBox, 1 => $extendedAddress, 2 => $streetAddress, 3 => $city, 4 => $state, 5 => $postalCode, 6 => $country],
					$type
				);
				$vCard->add($addrProp);
			}
		}

		// notes
		if (isset($c['personalNotes']) && is_string($c['personalNotes'])) {
			$prop = $vCard->createProperty('NOTE', $c['personalNotes']);
			$vCard->add($prop);
		}

		// birthday
		if (isset($c['birthday']) && is_string($c['birthday']) && strlen($c['birthday']) > 0) {
			$date = new DateTime($c['birthday']);
			$strDate = $date->format('Ymd');

			$type = ['VALUE' => 'DATE'];
			$prop = $vCard->createProperty('BDAY', $strDate, $type);
			$vCard->add($prop);
		}

		if (isset($c['nickName']) && is_string($c['nickName']) && strlen($c['nickName']) > 0) {
			$prop = $vCard->createProperty('NICKNAME', $c['nickName']);
			$vCard->add($prop);
		}

		if (isset($c['emailAddresses']) && is_array($c['emailAddresses'])) {
			foreach ($c['emailAddresses'] as $email) {
				if (isset($email['address'])) {
					$type = null;
					$prop = $vCard->createProperty('EMAIL', $email['address'], $type);
					$vCard->add($prop);
				}
			}
		}

		foreach (['businessPhones', 'homePhones'] as $phoneKey) {
			if (isset($c[$phoneKey]) && is_array($c[$phoneKey])) {
				foreach ($c[$phoneKey] as $ph) {
					if (is_string($ph) && strlen($ph) > 0) {
						$type = ['TYPE' => self::PHONE_TYPES[$phoneKey]];
						$prop = $vCard->createProperty('TEL', $ph, $type);
						$vCard->add($prop);
					}
				}
			}
		}
		if (isset($c['mobilePhone']) && is_string($c['mobilePhone'])) {
			$type = ['TYPE' => 'CELL'];
			$prop = $vCard->createProperty('TEL', $c['mobilePhone'], $type);
			$vCard->add($prop);
		}

		if (isset($c['companyName']) && is_string($c['companyName'])) {
			$prop = $vCard->createProperty('ORG', $c['companyName']);
			$vCard->add($prop);
		}
		if (isset($c['jobTitle']) && is_string($c['jobTitle'])) {
			$prop = $vCard->createProperty('TITLE', $c['jobTitle']);
			$vCard->add($prop);
		}

		// photo
		$photo = $this->getContactPhoto($userId, $c['id']);
		if ($photo !== null) {
			$type = 'JPEG';
			if ($photo['type'] === 'image/png') {
				$type = 'PNG';
			} elseif ($photo['type'] === 'image/jpeg') {
				$type = 'JPEG';
			}
			$b64Photo = stripslashes('data:image/' . strtolower($type) . ';base64\,') . base64_encode($photo['content']);
			try {
				$prop = $vCard->createProperty(
					'PHOTO',
					$b64Photo,
					[
						'type' => $type,
						// 'encoding' => 'b',
					]
				);
				$vCard->add($prop);
			} catch (Exception|Throwable $ex) {
				$this->logger->warning('Error when setting contact photo: ' . $ex->getMessage(), ['app' => Application::APP_ID]);
			}
		}

		if (!$existingContact) {
			// the user can start another import while this one runs, only one of them may save the contact
			$lock = Application::APP_ID . '/' . md5($key . '/' . $cardUri);
			try {
				$this->lockingProvider->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
			} catch (LockedException $e) {
				return self::IMPORT_RESULT['SKIPPED'];
			}
			try {
				if ($this->cdBackend->getCard($key, $cardUri)) {
					return self::IMPORT_RESULT['SKIPPED'];
				}
				$this->cdBackend->createCard($key, $cardUri, $vCard->serialize());
				return self::IMPORT_RESULT['CREATED'];
			} catch (Throwable|Exception $e) {
				$this->logger->warning('Error when creating contact "' . ($displayName ?? 'no name') . '"', ['contact' => $c, 'app' => Application::APP_ID]);
			} finally {
				$this->lockingProvider->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
			}
		} else {
			try {
				$this->cdBackend->updateCard($key, $cardUri, $vCard->serialize());
				return self::IMPORT_RESULT['UPDATED'];
			} catch (Throwable|Exception $e) {
				$this->logger->warning('Error when updating contact "' . ($displayName ?? 'no name') . '"', ['contact' => $c, 'app' => Application::APP_ID]);
			}
		}
		return self::IMPORT_RESULT['FAILED'];
	}
}
