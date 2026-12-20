<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Tests;

use OCA\Onedrive\AuditLog\AuditLogger;
use OCA\Onedrive\AuditLog\Operation;
use OCA\Onedrive\BackgroundJob\ImportOnedriveJob;
use OCA\Onedrive\Service\BatchProcessService;
use OCA\Onedrive\Service\OnedriveAPIService;
use OCA\Onedrive\Service\OnedriveStorageAPIService;
use OCA\Onedrive\Service\UserScopeService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\ForbiddenException;
use OCP\Files\IRootFolder;
use OCP\Files\InvalidPathException;
use OCP\Files\IUserFolder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

class OnedriveStorageAPIServiceTest extends TestCase {

	private OnedriveAPIService|MockObject $apiService;
	private LoggerInterface|MockObject $logger;
	private IRootFolder|MockObject $rootFolder;
	private IConfig|MockObject $config;
	private IAppConfig|MockObject $appConfig;
	private IJobList|MockObject $jobList;
	private AuditLogger|MockObject $auditLogger;
	private BatchProcessService|MockObject $batchProcess;
	private Folder|MockObject $folder;
	private File|MockObject $file;

	private OnedriveStorageAPIService $service;

	/** @var array<string, string> */
	private array $configStore = [];

	/** @var string[] names of the files the target folder holds */
	private array $existingFiles = [];

	/** @var string[] the downloads the app asked for, in order */
	private array $downloadedFiles = [];

	/** @var string[] the files the app deleted, by their path in the target folder */
	private array $deletedFiles = [];

	/** @var string|string[]|null the files whose downloads kill the batch, see killTheBatchWhileDownloading() */
	private string|array|null $killWhileDownloading = null;

	/** @var string[] the files a killed batch held the lock of, see runTheImportJob() */
	private array $lockedFiles = [];

	/** Whether the locks a killed batch held outlive it, see runTheImportJob(). */
	private bool $deadLocksStay = false;

	/** @var array<int, string> the files the import created, by file id */
	private array $fileIds = [];

	/** @var array<string, string> the etag of each file, by its path in the target folder */
	private array $etags = [];

	/** The listing that kills the batch, see killTheBatchWhileListing(). */
	private ?string $killWhileListing = null;

	/** @var string[] the errors the app logged */
	private array $errors = [];

	/** Called with the key before a user value is deleted. */
	private ?\Closure $beforeConfigDelete = null;

	/** Called with the key and the value before a user value is set. */
	private ?\Closure $beforeConfigSet = null;

	/** @var string[] the files on the second page of the root, see statefulDriveWithTwoRootPages() */
	private array $secondPageFiles = ['second-page-1.jpg', 'second-page-2.jpg'];

	/** @var array<string, int> the size the drive lists for a file, by its name */
	private array $listedSizes = [];

	/** @var array<string, int> the size of each file, by its path in the target folder, 0 if not given */
	private array $sizes = [];

	/** @var string[] the batch is killed when it looks up the first of these files, then the next one, ... */
	private array $killWhenLookingUp = [];

	/** @var string[] the file names the server refuses to create */
	private array $refusedNames = [];

	/** Whether another process holds the batch claim of the locking provider. */
	private bool $claimBusy = false;

	/** Whether the batch claim of the locking provider is held right now. */
	private bool $claimHeld = false;

	/** @var bool[] whether the claim was held at each file deletion */
	private array $claimHeldAtDelete = [];

	private const STALE_URL = 'https://stale.example.org/download?tempauth=old';
	private const FRESH_URL = 'https://fresh.example.org/download?tempauth=new';

	public function setUp(): void {
		parent::setUp();

		$this->apiService = $this->createMock(OnedriveAPIService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->config = $this->createMock(IConfig::class);
		// what the server answers for a lazy value
		$this->config->method('getAppValue')->willReturnArgument(2);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->auditLogger = $this->createMock(AuditLogger::class);
		$this->batchProcess = $this->createMock(BatchProcessService::class);
		$lockingProvider = $this->createMock(ILockingProvider::class);
		$lockingProvider->method('acquireLock')->willReturnCallback(function (string $path): void {
			if ($this->claimBusy) {
				throw new LockedException($path);
			}
			$this->claimHeld = true;
		});
		$lockingProvider->method('releaseLock')->willReturnCallback(function (): void {
			$this->claimHeld = false;
		});
		$this->service = new OnedriveStorageAPIService(
			'integration_onedrive',
			$this->logger,
			$this->rootFolder,
			$this->config,
			$this->appConfig,
			$this->jobList,
			$this->createMock(UserScopeService::class),
			$this->apiService,
			$this->auditLogger,
			$this->createMock(IUserConfig::class),
			$lockingProvider,
			$this->batchProcess,
		);

		$this->file = $this->createMock(File::class);
		$this->file->method('fopen')->willReturnCallback(static fn () => fopen('php://temp', 'w+'));
		$this->folder = $this->createMock(Folder::class);
		$this->folder->method('nodeExists')->willReturn(false);
		$this->folder->method('newFile')->willReturn($this->file);
	}

	/**
	 * Back the IConfig mock with an array, so code doing read-increment-write
	 * on user settings behaves like it does against the real config.
	 */
	private function useStatefulConfig(array $initial): void {
		$this->configStore = $initial;
		$this->config->method('getUserValue')->willReturnCallback(
			fn (string $userId, string $appName, string $key, $default = '') => $this->configStore[$key] ?? $default
		);
		$this->config->method('setUserValue')->willReturnCallback(
			function (string $userId, string $appName, string $key, $value): void {
				if ($this->beforeConfigSet !== null) {
					($this->beforeConfigSet)($key, (string)$value);
				}
				$this->configStore[$key] = (string)$value;
			}
		);
		$this->config->method('deleteUserValue')->willReturnCallback(
			function (string $userId, string $appName, string $key): void {
				if ($this->beforeConfigDelete !== null) {
					($this->beforeConfigDelete)($key);
				}
				unset($this->configStore[$key]);
			}
		);
	}

	/**
	 * IRootFolder::getUserFolder() declares an IUserFolder return type since
	 * Nextcloud 36, older versions have no IUserFolder to mock.
	 */
	private function createUserFolderMock(): Folder|MockObject {
		return $this->createMock(interface_exists(IUserFolder::class) ? IUserFolder::class : Folder::class);
	}

	private function getFile(array $fileItem): array {
		$method = new ReflectionMethod(OnedriveStorageAPIService::class, 'getFile');
		return $method->invoke($this->service, 'user1', $this->folder, $fileItem);
	}

	public function testDownloadSucceedsOnTheFirstAttempt(): void {
		$this->file->method('stat')->willReturn(['size' => 123]);
		$this->file->expects($this->never())->method('delete');
		$this->apiService->expects($this->once())
			->method('fileRequest')
			->with(self::STALE_URL)
			->willReturn(['success' => true]);
		$this->apiService->expects($this->never())->method('getDownloadUrl');

		$result = $this->getFile([
			'name' => 'photo.jpg',
			'id' => 'item1',
			'file' => [],
			'@microsoft.graph.downloadUrl' => self::STALE_URL,
		]);

		$this->assertSame(['status' => 'downloaded', 'size' => 123.0], $result);
	}

	public function testFailedDownloadIsRetriedWithAFreshUrl(): void {
		$this->file->method('stat')->willReturn(['size' => 123]);
		$this->file->expects($this->never())->method('delete');

		$requestedUrls = [];
		$this->apiService->method('fileRequest')
			->willReturnCallback(static function (string $url) use (&$requestedUrls) {
				$requestedUrls[] = $url;
				return $url === self::FRESH_URL ? ['success' => true] : ['error' => 'expired'];
			});
		$this->apiService->expects($this->once())
			->method('getDownloadUrl')
			->with('user1', 'item1')
			->willReturn(self::FRESH_URL);

		$result = $this->getFile([
			'name' => 'photo.jpg',
			'id' => 'item1',
			'file' => [],
			'@microsoft.graph.downloadUrl' => self::STALE_URL,
		]);

		$this->assertSame(['status' => 'downloaded', 'size' => 123.0], $result);
		$this->assertSame([self::STALE_URL, self::FRESH_URL], $requestedUrls);
	}

	public function testFileIsDroppedWhenTheRetryFailsToo(): void {
		$this->apiService->method('fileRequest')->willReturn(['error' => 'expired']);
		$this->apiService->expects($this->once())
			->method('getDownloadUrl')
			->willReturn(self::FRESH_URL);
		$this->file->method('isDeletable')->willReturn(true);
		$this->file->expects($this->once())->method('delete');

		$this->assertSame(['status' => 'failed', 'size' => 0.0], $this->getFile([
			'name' => 'photo.jpg',
			'id' => 'item1',
			'file' => [],
			'@microsoft.graph.downloadUrl' => self::STALE_URL,
		]));
	}

	public function testFileIsDroppedWhenNoFreshUrlCanBeFetched(): void {
		$this->apiService->method('fileRequest')->willReturn(['error' => 'expired']);
		$this->apiService->method('getDownloadUrl')->willReturn(null);
		$this->file->method('isDeletable')->willReturn(true);
		$this->file->expects($this->once())->method('delete');

		$this->assertSame(['status' => 'failed', 'size' => 0.0], $this->getFile([
			'name' => 'photo.jpg',
			'id' => 'item1',
			'file' => [],
			'@microsoft.graph.downloadUrl' => self::STALE_URL,
		]));
	}

	public function testListingItemWithoutUrlIsDownloadedViaAFreshUrl(): void {
		$this->file->method('stat')->willReturn(['size' => 42]);
		$this->apiService->expects($this->once())
			->method('fileRequest')
			->with(self::FRESH_URL)
			->willReturn(['success' => true]);
		$this->apiService->expects($this->once())
			->method('getDownloadUrl')
			->with('user1', 'item1')
			->willReturn(self::FRESH_URL);

		$result = $this->getFile([
			'name' => 'note.one',
			'id' => 'item1',
			'file' => [],
		]);

		$this->assertSame(['status' => 'downloaded', 'size' => 42.0], $result);
	}

	public function testDownloadedEmptyFileCountsAsDownloaded(): void {
		$this->file->method('stat')->willReturn(['size' => 0]);
		$this->apiService->method('fileRequest')->willReturn(['success' => true]);

		$result = $this->getFile([
			'name' => 'empty.txt',
			'id' => 'item1',
			'file' => [],
			'@microsoft.graph.downloadUrl' => self::STALE_URL,
		]);

		$this->assertSame(['status' => 'downloaded', 'size' => 0.0], $result);
	}

	public function testExistingFileIsNotDownloadedAgain(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('nodeExists')->willReturn(true);
		$folder->expects($this->never())->method('newFile');
		$this->apiService->expects($this->never())->method('fileRequest');

		$method = new ReflectionMethod(OnedriveStorageAPIService::class, 'getFile');
		$result = $method->invoke($this->service, 'user1', $folder, ['name' => 'photo.jpg']);

		$this->assertSame(['status' => 'already there', 'size' => 0.0], $result);
	}

	public function testImportCountsFailedSkippedAndEmptyDownloads(): void {
		$this->useStatefulConfig([]);

		// remote drive root holds four files: a succeeds, b fails on the listing URL
		// and on a fresh one, c is an empty file, d already exists locally
		$this->apiService->method('request')->willReturnCallback(
			static function (string $userId, string $endPoint) {
				if ($endPoint === 'me/drive') {
					return ['quota' => ['used' => 1000]];
				}
				if ($endPoint === 'me/drive/root/children') {
					return ['value' => array_map(static fn (string $name) => [
						'name' => $name . '.jpg',
						'id' => 'id-' . $name,
						'file' => [],
						'@microsoft.graph.downloadUrl' => 'https://listing.example.org/' . $name,
					], ['a', 'b', 'c', 'd'])];
				}
				return [];
			}
		);
		$requestedUrls = [];
		$this->apiService->method('fileRequest')->willReturnCallback(
			static function (string $url) use (&$requestedUrls) {
				$requestedUrls[] = $url;
				return str_ends_with($url, '/b') ? ['error' => 'download error'] : ['success' => true];
			}
		);
		$this->apiService->expects($this->once())
			->method('getDownloadUrl')
			->with('user1', 'id-b')
			->willReturn('https://fresh.example.org/b');

		$dirFolder = $this->createMock(Folder::class);
		$dirFolder->method('nodeExists')->willReturnCallback(
			static fn (string $name) => $name === 'd.jpg'
		);
		$dirFolder->method('newFile')->willReturnCallback(function (string $name) {
			$file = $this->createMock(File::class);
			$file->method('fopen')->willReturnCallback(static fn () => fopen('php://temp', 'w+'));
			$file->method('stat')->willReturn(['size' => $name === 'c.jpg' ? 0 : 10]);
			$file->method('isDeletable')->willReturn(true);
			return $file;
		});
		$topFolder = $this->createMock(Folder::class);
		$topFolder->method('nodeExists')->willReturn(true);
		$topFolder->method('get')->willReturn($dirFolder);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('get')->willReturn($topFolder);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$result = $this->service->importFiles('user1', '/Import');

		$this->assertTrue($result['finished']);
		$this->assertSame('1', $this->configStore['nb_failed_files'] ?? null);
		$this->assertSame('["b.jpg"]', $this->configStore['failed_files'] ?? null);
		$this->assertSame('1', $this->configStore['nb_skipped_files'] ?? null);
		// a and the empty file c are both imported
		$this->assertSame('2', $this->configStore['nb_imported_files'] ?? null);
		$this->assertSame('10', $this->configStore['imported_size'] ?? null);
		$this->assertSame([
			'https://listing.example.org/a',
			'https://listing.example.org/b',
			'https://fresh.example.org/b',
			'https://listing.example.org/c',
		], $requestedUrls);
	}

	public function testFinishedNotificationReportsImportedAndFailedCounts(): void {
		$this->useStatefulConfig([
			'importing_onedrive' => '1',
			'onedrive_import_running' => '0',
			'nb_imported_files' => '7',
			'nb_failed_files' => '3',
			'nb_skipped_files' => '5',
			'failed_files' => '["x.jpg","y.jpg","z.jpg"]',
		]);

		// nothing left to download, the job finishes right away
		$this->apiService->method('request')->willReturnCallback(
			static function (string $userId, string $endPoint) {
				if ($endPoint === 'me/drive') {
					return ['quota' => ['used' => 1000]];
				}
				if ($endPoint === 'me/drive/root/children') {
					return ['value' => []];
				}
				return [];
			}
		);
		$folder = $this->createUserFolderMock();
		$folder->method('isShared')->willReturn(false);
		$folder->method('nodeExists')->willReturn(true);
		$folder->method('get')->willReturnSelf();
		$this->rootFolder->method('getUserFolder')->willReturn($folder);

		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', [
				'nbImported' => 7,
				'nbFailed' => 3,
				'nbSkipped' => 5,
				'failedFiles' => ['x.jpg', 'y.jpg', 'z.jpg'],
				'targetPath' => '/OneDrive import',
			]);
		$this->jobList->expects($this->never())->method('add');

		$this->service->importOnedriveJob('user1');

		$this->assertSame('0', $this->configStore['nb_imported_files']);
		$this->assertSame('0', $this->configStore['nb_failed_files']);
		$this->assertSame('0', $this->configStore['nb_skipped_files']);
		$this->assertArrayNotHasKey('failed_files', $this->configStore);
		$this->assertSame('0', $this->configStore['importing_onedrive']);
	}

	public function testStartingAnImportForgetsTheCountersOfThePreviousOne(): void {
		$this->useStatefulConfig([
			'nb_imported_files' => '41',
			'nb_failed_files' => '2',
			'nb_skipped_files' => '3',
			'failed_files' => '["x.jpg"]',
			'imported_size' => '123456',
			'import_tree' => '{"/sub":"todo"}',
		]);
		$folder = $this->createMock(Folder::class);
		$folder->method('getType')->willReturn(FileInfo::TYPE_FOLDER);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('get')->willReturn($folder);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$this->jobList->expects($this->once())->method('add');

		$this->service->startImportOnedrive('user1');

		$this->assertSame('1', $this->configStore['importing_onedrive']);
		$this->assertSame('0', $this->configStore['nb_imported_files']);
		$this->assertSame('0', $this->configStore['nb_failed_files']);
		$this->assertSame('0', $this->configStore['nb_skipped_files']);
		$this->assertSame('0', $this->configStore['imported_size']);
		$this->assertArrayNotHasKey('failed_files', $this->configStore);
		$this->assertArrayNotHasKey('import_tree', $this->configStore);
	}

	public function testStartingAnImportWritesOneAuditEntry(): void {
		$this->useStatefulConfig(['onedrive_output_dir' => '/Imports/OneDrive']);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(false);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$this->auditLogger->expects($this->once())
			->method('log')
			->with(Operation::FileImportStarted, $this->anything(), ['user_id' => 'user1', 'target_path' => '/Imports/OneDrive']);

		$this->service->startImportOnedrive('user1');
	}

	public function testAnImportThatIsAlreadyRunningOrCannotStartWritesNoAuditEntry(): void {
		$this->useStatefulConfig(['importing_onedrive' => '1']);
		$this->auditLogger->expects($this->never())->method('log');

		$this->service->startImportOnedrive('user1');

		$file = $this->createMock(File::class);
		$file->method('getType')->willReturn(FileInfo::TYPE_FILE);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('get')->willReturn($file);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$this->configStore = [];

		$this->assertSame(['error' => 'Impossible to create Onedrive folder'], $this->service->startImportOnedrive('user1'));
	}

	public function testFileThatCannotBeLookedUpIsLoggedAndCountedAsFailed(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('nodeExists')->willThrowException(new ForbiddenException('no reading here', false));
		$this->apiService->expects($this->never())->method('fileRequest');
		$this->logger->expects($this->once())
			->method('warning')
			->with($this->stringContains('photo.jpg'), ['app' => 'integration_onedrive']);

		$method = new ReflectionMethod(OnedriveStorageAPIService::class, 'getFile');
		$result = $method->invoke($this->service, 'user1', $folder, ['name' => 'photo.jpg']);

		$this->assertSame(['status' => 'failed', 'size' => 0.0], $result);
	}
	/**
	 * A drive whose root listing has two pages: a folder on the first one, two files on
	 * the second. $fileSize decides where the batch download size runs out.
	 */
	private function statefulDriveWithTwoRootPages(int $fileSize, array $alreadyThere = []): void {
		$this->useStatefulConfig([]);
		$this->apiService->method('request')->willReturnCallback(
			function (string $userId, string $endPoint, array $params = []) {
				if ($endPoint === $this->killWhileListing) {
					throw new KilledBatch();
				}
				if ($endPoint === 'me/drive') {
					return ['quota' => ['used' => 1000]];
				}
				$file = fn (string $name) => [
					'name' => $name,
					'id' => 'id-' . $name,
					'file' => [],
					'@microsoft.graph.downloadUrl' => 'https://dl.example.org/' . $name,
				] + (isset($this->listedSizes[$name]) ? ['size' => $this->listedSizes[$name]] : []);
				if ($endPoint === 'me/drive/root/children') {
					if (($params['$skiptoken'] ?? '') === 'page2') {
						return ['value' => array_map($file, $this->secondPageFiles)];
					}
					return [
						'value' => [['name' => 'sub', 'id' => 'id-sub', 'folder' => []]],
						'@odata.nextLink' => 'https://graph.example.org/me/drive/root/children?$skiptoken=page2',
					];
				}
				if ($endPoint === 'me/drive/root:%2Fsub:/children') {
					return ['value' => [$file('nested.jpg')]];
				}
				// the folder itself, asked for to copy its modification time
				return ['lastModifiedDateTime' => '2026-09-01T10:00:00Z'];
			}
		);
		$this->apiService->method('fileRequest')->willReturnCallback(
			function (string $url) {
				$this->downloadedFiles[] = basename($url);
				if (in_array(basename($url), (array)$this->killWhileDownloading, true)) {
					// the cut file stays locked by the dead process
					$this->lockedFiles[] = '/' . basename($url);
					throw new KilledBatch();
				}
				return ['success' => true];
			}
		);

		$this->existingFiles = $alreadyThere;
		$folders = [];
		$folderFor = function (string $path) use (&$folders, $fileSize) {
			if (!isset($folders[$path])) {
				$folder = $this->createMock(Folder::class);
				$folder->method('getPath')->willReturn('/user1/files/OneDrive import' . $path);
				$folder->method('nodeExists')->willReturnCallback(function (string $name) use ($path) {
					if (($this->killWhenLookingUp[0] ?? null) === $name) {
						array_shift($this->killWhenLookingUp);
						throw new KilledBatch();
					}
					return in_array($path . '/' . $name, $this->existingFiles, true);
				});
				$folder->method('newFile')->willReturnCallback(function (string $name) use ($path, $fileSize) {
					if (in_array($name, $this->refusedNames, true)) {
						throw new InvalidPathException('the server refuses ' . $name);
					}
					$inTarget = $path . '/' . $name;
					$this->existingFiles[] = $inTarget;
					$id = count($this->fileIds) + 100;
					$this->fileIds[$id] = $inTarget;
					$this->etags[$inTarget] = 'etag-' . $id;
					$file = $this->fileNode($inTarget, $id);
					$file->method('fopen')->willReturnCallback(static fn () => fopen('php://temp', 'w+'));
					$file->method('stat')->willReturn(['size' => $fileSize]);
					// what the server sees once the download is over
					$file->method('touch')->willReturnCallback(function () use ($inTarget, $id, $fileSize): void {
						$this->etags[$inTarget] = 'etag-' . $id . '-complete';
						$this->sizes[$inTarget] = $fileSize;
					});
					return $file;
				});
				$folders[$path] = $folder;
			}
			return $folders[$path];
		};
		$topFolder = $this->createMock(Folder::class);
		$topFolder->method('getType')->willReturn(FileInfo::TYPE_FOLDER);
		$topFolder->method('nodeExists')->willReturn(true);
		$topFolder->method('get')->willReturnCallback(static fn (string $path) => $folderFor($path));
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('getRelativePath')->willReturnCallback(
			static fn (string $path) => str_starts_with($path, '/user1/files/') ? substr($path, strlen('/user1/files')) : null
		);
		$userFolder->method('getPath')->willReturn('/user1/files');
		// the target folder, or a file in it
		$userFolder->method('get')->willReturnCallback(function (string $path) use ($topFolder) {
			$inTarget = preg_replace('#^/(OneDrive import|Import)#', '', $path);
			if ($inTarget === '') {
				return $topFolder;
			}
			if (!in_array($inTarget, $this->existingFiles, true)) {
				throw new NotFoundException();
			}
			return $this->fileNode($inTarget, (int)array_search($inTarget, $this->fileIds, true));
		});
		$userFolder->method('getFirstNodeById')->willReturnCallback(function (int $id) {
			$inTarget = $this->fileIds[$id] ?? null;
			return ($inTarget !== null && in_array($inTarget, $this->existingFiles, true)) ? $this->fileNode($inTarget, $id) : null;
		});
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
	}

	/**
	 * A file of the target folder, given by its path in there; its delete() fails while a lock is held on it.
	 */
	private function fileNode(string $inTarget, int $id): File|MockObject {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getPath')->willReturn('/user1/files/OneDrive import' . $inTarget);
		$file->method('getEtag')->willReturnCallback(fn () => $this->etags[$inTarget] ?? '');
		$file->method('getSize')->willReturnCallback(fn () => $this->sizes[$inTarget] ?? 0);
		$file->method('isDeletable')->willReturn(true);
		$file->expects($this->never())->method('unlock');
		$file->method('delete')->willReturnCallback(function () use ($inTarget): void {
			$this->claimHeldAtDelete[] = $this->claimHeld;
			if (in_array($inTarget, $this->lockedFiles, true)) {
				throw new LockedException($inTarget);
			}
			$this->deletedFiles[] = $inTarget;
			$this->existingFiles = array_values(array_diff($this->existingFiles, [$inTarget]));
		});
		return $file;
	}

	/**
	 * The process running a batch is killed whenever it downloads this file: nothing of the batch
	 * runs after that point. The job catches what an import throws and logs it, so the kill goes
	 * on from the log call.
	 */
	private function killTheBatchWhileDownloading(string|array|null $name): void {
		$this->killWhileDownloading = $name;
		$this->logKilledBatches();
	}

	/** The same as killTheBatchWhileDownloading(), while the batch waits for this listing. */
	private function killTheBatchWhileListing(?string $endPoint): void {
		$this->killWhileListing = $endPoint;
		$this->logKilledBatches();
	}

	private function logKilledBatches(): void {
		$this->logger->method('error')->willReturnCallback(function (string $message, array $context = []): void {
			if (($context['exception'] ?? null) instanceof KilledBatch) {
				throw $context['exception'];
			}
			$this->errors[] = $message;
		});
	}

	/**
	 * Run the import job until the import is over, as cron would, with each killed batch left as a killed process leaves it.
	 * The next run comes once the killed batch counts as dead, its locks expired unless $deadLocksStay. Returns the kills.
	 */
	private function runTheImportJob(int $maxRuns = 8): int {
		$kills = 0;
		for ($run = 1; $run <= $maxRuns && ($this->configStore['importing_onedrive'] ?? '0') === '1'; $run++) {
			try {
				$this->service->importOnedriveJob('user1');
			} catch (KilledBatch) {
				$kills++;
				$this->configStore['onedrive_import_job_last_start'] = (string)(time() - 7200);
				$this->configStore['onedrive_import_job_heartbeat'] = (string)(time() - 7200);
				if (!$this->deadLocksStay) {
					$this->lockedFiles = [];
				}
			}
		}
		return $kills;
	}

	public function testBatchThatRunsOutInAListingComesBackForTheRestOfIt(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$importTree = [];

		// 200 bytes per file, so the first file of the root's second page ends the batch
		$first = $this->service->importFiles('user1', '/Import', 100, 0, 0, $importTree);

		$this->assertFalse($first['finished']);
		$this->assertSame(['second-page-1.jpg'], $this->downloadedFiles);
		$this->assertSame('todo', $importTree['/sub'] ?? null, 'the folder found on the first page is remembered');
		$this->assertSame('page2', $importTree[''] ?? null, 'the root is remembered at the page it stopped in');

		// the job keeps handing the remembered tree to the next batch until one finishes
		$batches = 1;
		do {
			$result = $this->service->importFiles('user1', '/Import', 100, 0, 0, $importTree);
			$batches++;
		} while (empty($result['finished']) && $batches < 6);

		$this->assertTrue($result['finished']);
		$this->assertSame(
			['second-page-1.jpg', 'second-page-2.jpg', 'nested.jpg'],
			$this->downloadedFiles,
			'every file of the drive was imported'
		);
		$this->assertSame([], $importTree, 'nothing is left unfinished');
	}

	public function testFilesTheImportBroughtItselfAreNotReportedAsAlreadyThere(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$importTree = [];

		// the first batch downloads one file of the second page, the next batch walks that
		// page again and finds it in place
		$this->service->importFiles('user1', '/Import', 100, 0, 0, $importTree);
		$this->assertSame(['second-page-1.jpg'], $this->downloadedFiles);
		$batches = 1;
		do {
			$result = $this->service->importFiles('user1', '/Import', 100, 0, 0, $importTree);
			$batches++;
		} while (empty($result['finished']) && $batches < 6);

		$this->assertSame('0', $this->configStore['nb_skipped_files'] ?? '0', 'nothing was already there');
	}

	public function testFilesThatWereAlreadyThereAreStillCounted(): void {
		// the file of the sub-folder is there before the import starts, and the sub-folder
		// is only reached by a later batch, which is not walking a page again
		$this->statefulDriveWithTwoRootPages(200, ['/sub/nested.jpg']);
		$importTree = [];

		$batches = 0;
		do {
			$result = $this->service->importFiles('user1', '/Import', 100, 0, 0, $importTree);
			$batches++;
		} while (empty($result['finished']) && $batches < 6);

		$this->assertSame('1', $this->configStore['nb_skipped_files'] ?? '0');
	}

	public function testABatchCountsTheFilesOfEveryFolderItContinues(): void {
		$this->statefulDriveWithTwoRootPages(200);
		// two unfinished folders, both continued by this batch
		$importTree = ['' => 'page2', '/sub' => 'todo'];

		$this->service->importFiles('user1', '/Import', null, 0, 1, $importTree);

		$this->assertSame(['second-page-1.jpg', 'second-page-2.jpg', 'nested.jpg'], $this->downloadedFiles);
		$this->assertSame('4', $this->configStore['nb_imported_files'], 'the one file of the batches before and the three of this one');
		$this->assertSame('600', $this->configStore['imported_size']);
	}

	public function testResumingAFolderAsksForThePageItStoppedIn(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$importTree = ['' => 'page2'];

		$this->service->importFiles('user1', '/Import', null, 0, 0, $importTree);

		// the second page holds both files, the first page only the sub-folder: asking for
		// the first page again would have downloaded nothing from the root
		$this->assertSame(
			['second-page-1.jpg', 'second-page-2.jpg'],
			$this->downloadedFiles,
			'the remembered page was asked for, not the first one'
		);
	}

	public function testFolderWhoseListingFailsIsTriedAgainByTheNextBatch(): void {
		$this->useStatefulConfig([]);
		$listings = [];
		$failuresLeft = 1;
		$this->apiService->method('request')->willReturnCallback(
			static function (string $userId, string $endPoint) use (&$listings, &$failuresLeft) {
				if ($endPoint === 'me/drive') {
					return ['quota' => ['used' => 1000]];
				}
				if ($endPoint === 'me/drive/root:%2Fsub:/children') {
					$listings[] = $endPoint;
					if ($failuresLeft > 0) {
						$failuresLeft--;
						return ['error' => 'serviceUnavailable'];
					}
					return ['value' => [[
						'name' => 'nested.jpg',
						'id' => 'id-nested',
						'file' => [],
						'@microsoft.graph.downloadUrl' => 'https://dl.example.org/nested.jpg',
					]]];
				}
				if ($endPoint === 'me/drive/root/children') {
					return ['value' => [['name' => 'sub', 'id' => 'id-sub', 'folder' => []]]];
				}
				return ['lastModifiedDateTime' => '2026-09-01T10:00:00Z'];
			}
		);
		$this->apiService->method('fileRequest')->willReturnCallback(
			function (string $url) {
				$this->downloadedFiles[] = basename($url);
				return ['success' => true];
			}
		);
		$folder = $this->createMock(Folder::class);
		$folder->method('nodeExists')->willReturn(false);
		$folder->method('newFile')->willReturnCallback(function () {
			$file = $this->createMock(File::class);
			$file->method('fopen')->willReturnCallback(static fn () => fopen('php://temp', 'w+'));
			$file->method('stat')->willReturn(['size' => 10]);
			return $file;
		});
		$topFolder = $this->createMock(Folder::class);
		$topFolder->method('nodeExists')->willReturn(true);
		$topFolder->method('get')->willReturn($folder);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('get')->willReturn($topFolder);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$importTree = [];
		$this->service->importFiles('user1', '/Import', null, 0, 0, $importTree);

		$this->assertSame([], $this->downloadedFiles, 'the folder could not be listed');
		$this->assertSame('todo', $importTree['/sub'] ?? null, 'it is still to do');

		$this->service->importFiles('user1', '/Import', null, 0, 0, $importTree);

		$this->assertSame(['nested.jpg'], $this->downloadedFiles, 'the next batch listed it again');
		$this->assertSame([], $importTree);
	}

	public function testFolderIsStartedOverWhenItsRememberedPageIsGone(): void {
		$this->useStatefulConfig([]);
		$listed = [];
		$this->apiService->method('request')->willReturnCallback(
			static function (string $userId, string $endPoint, array $params = []) use (&$listed) {
				if ($endPoint === 'me/drive') {
					return ['quota' => ['used' => 1000]];
				}
				if ($endPoint === 'me/drive/root/children') {
					$listed[] = $params['$skiptoken'] ?? 'first page';
					if (isset($params['$skiptoken'])) {
						return ['error' => 'invalid skiptoken'];
					}
					return ['value' => [[
						'name' => 'photo.jpg',
						'id' => 'id-photo',
						'file' => [],
						'@microsoft.graph.downloadUrl' => 'https://dl.example.org/photo.jpg',
					]]];
				}
				return ['lastModifiedDateTime' => '2026-09-01T10:00:00Z'];
			}
		);
		$this->apiService->method('fileRequest')->willReturnCallback(
			function (string $url) {
				$this->downloadedFiles[] = basename($url);
				return ['success' => true];
			}
		);
		$folder = $this->createMock(Folder::class);
		$folder->method('nodeExists')->willReturn(false);
		$folder->method('newFile')->willReturnCallback(function () {
			$file = $this->createMock(File::class);
			$file->method('fopen')->willReturnCallback(static fn () => fopen('php://temp', 'w+'));
			$file->method('stat')->willReturn(['size' => 10]);
			return $file;
		});
		$topFolder = $this->createMock(Folder::class);
		$topFolder->method('nodeExists')->willReturn(true);
		$topFolder->method('get')->willReturn($folder);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('get')->willReturn($topFolder);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		// the previous batch stopped at a page whose token is not accepted any more
		$importTree = ['' => 'stale-token'];
		$result = $this->service->importFiles('user1', '/Import', null, 0, 0, $importTree);

		$this->assertSame(['stale-token', 'first page'], $listed, 'the folder is listed again from its first page');
		$this->assertSame(['photo.jpg'], $this->downloadedFiles);
		$this->assertTrue($result['finished']);
		$this->assertSame([], $importTree);
	}

	public function testTheBatchSizeCanBeConfigured(): void {
		$this->useStatefulConfig(['importing_onedrive' => '1']);
		$this->appConfig->method('getAppValueString')->willReturnCallback(
			static fn (string $key, string $default = '', bool $lazy = false) => $key === 'import_batch_size' && $lazy ? '100' : $default
		);
		// two files of 200 bytes, so a 100 byte batch stops after the first one
		$this->apiService->method('request')->willReturnCallback(
			static function (string $userId, string $endPoint) {
				if ($endPoint === 'me/drive') {
					return ['quota' => ['used' => 1000]];
				}
				if ($endPoint === 'me/drive/root/children') {
					return ['value' => array_map(static fn (string $name) => [
						'name' => $name,
						'id' => 'id-' . $name,
						'file' => [],
						'@microsoft.graph.downloadUrl' => 'https://dl.example.org/' . $name,
					], ['a.jpg', 'b.jpg'])];
				}
				return ['lastModifiedDateTime' => '2026-09-01T10:00:00Z'];
			}
		);
		$this->apiService->method('fileRequest')->willReturnCallback(
			function (string $url) {
				$this->downloadedFiles[] = basename($url);
				return ['success' => true];
			}
		);
		$dirFolder = $this->createMock(Folder::class);
		$dirFolder->method('nodeExists')->willReturn(false);
		$dirFolder->method('newFile')->willReturnCallback(function () {
			$file = $this->createMock(File::class);
			$file->method('fopen')->willReturnCallback(static fn () => fopen('php://temp', 'w+'));
			$file->method('stat')->willReturn(['size' => 200]);
			return $file;
		});
		$topFolder = $this->createMock(Folder::class);
		$topFolder->method('isShared')->willReturn(false);
		$topFolder->method('nodeExists')->willReturn(true);
		$topFolder->method('get')->willReturn($dirFolder);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('get')->willReturn($topFolder);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		// the job queues itself again to continue with the next batch
		$this->jobList->expects($this->once())->method('add');

		$this->service->importOnedriveJob('user1');

		$this->assertSame(['a.jpg'], $this->downloadedFiles, 'the batch stopped after the first file');
		$this->assertSame('1', $this->configStore['importing_onedrive'], 'the import is not finished');
		$this->assertArrayHasKey('import_tree', $this->configStore);
	}

	public function testTheImportIsResumedFromWhatTheBatchWroteToTheConfig(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->appConfig->method('getAppValueString')->willReturnCallback(
			static fn (string $key, string $default = '', bool $lazy = false) => $key === 'import_batch_size' && $lazy ? '100' : $default
		);

		// the job runs once per cron round and hands its progress over through the config
		for ($round = 1; $round <= 6; $round++) {
			$this->service->importOnedriveJob('user1');
			if (($this->configStore['importing_onedrive'] ?? '0') === '0') {
				break;
			}
		}

		$this->assertSame('0', $this->configStore['importing_onedrive'], 'the import finished');
		$this->assertSame(
			['second-page-1.jpg', 'second-page-2.jpg', 'nested.jpg'],
			$this->downloadedFiles,
			'every file of the drive was imported'
		);
		$this->assertArrayNotHasKey('import_tree', $this->configStore);
	}

	public function testAnImportThatCannotReachTheDriveSaysSo(): void {
		$this->useStatefulConfig([
			'importing_onedrive' => '1',
			'nb_imported_files' => '5',
			'nb_skipped_files' => '2',
		]);
		$this->apiService->method('request')->willReturnCallback(
			static fn (string $userId, string $endPoint) => ['error' => 'Too many requests']
		);
		$folder = $this->createUserFolderMock();
		$folder->method('nodeExists')->willReturn(true);
		$folder->method('get')->willReturnSelf();
		$folder->method('isShared')->willReturn(false);
		$this->rootFolder->method('getUserFolder')->willReturn($folder);
		$this->logger->expects($this->once())
			->method('error')
			->with($this->stringContains('Too many requests'), ['app' => 'integration_onedrive']);
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_stopped', [
				'nbImported' => 5,
				'nbFailed' => 0,
				'nbSkipped' => 2,
				'targetPath' => '/OneDrive import',
			]);
		$this->jobList->expects($this->never())->method('add');

		$this->service->importOnedriveJob('user1');

		$this->assertSame('0', $this->configStore['importing_onedrive'], 'the import is over');
		$this->assertSame('0', $this->configStore['nb_imported_files']);
	}

	public function testAJobThatThrowsIsLoggedWithItsReason(): void {
		$this->useStatefulConfig(['importing_onedrive' => '1']);
		$errors = [];
		$this->logger->method('error')->willReturnCallback(
			static function (string $message) use (&$errors): void {
				$errors[] = $message;
			}
		);
		// the date of the file cannot be parsed, which throws inside the import
		$this->apiService->method('request')->willReturnCallback(
			static function (string $userId, string $endPoint) {
				if ($endPoint === 'me/drive') {
					return ['quota' => ['used' => 1000]];
				}
				if ($endPoint === 'me/drive/root/children') {
					return ['value' => [[
						'name' => 'photo.jpg',
						'id' => 'id-photo',
						'file' => [],
						'lastModifiedDateTime' => 'the day before yesterday',
						'@microsoft.graph.downloadUrl' => 'https://dl.example.org/photo.jpg',
					]]];
				}
				return ['lastModifiedDateTime' => '2026-09-01T10:00:00Z'];
			}
		);
		$this->apiService->method('fileRequest')->willReturn(['success' => true]);
		$file = $this->createMock(File::class);
		$file->method('fopen')->willReturnCallback(static fn () => fopen('php://temp', 'w+'));
		$file->method('stat')->willReturn(['size' => 10]);
		$dirFolder = $this->createMock(Folder::class);
		$dirFolder->method('nodeExists')->willReturn(false);
		$dirFolder->method('newFile')->willReturn($file);
		$topFolder = $this->createMock(Folder::class);
		$topFolder->method('isShared')->willReturn(false);
		$topFolder->method('nodeExists')->willReturn(true);
		$topFolder->method('get')->willReturn($dirFolder);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('get')->willReturn($topFolder);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_stopped', $this->anything());

		$this->service->importOnedriveJob('user1');

		$this->assertNotEmpty(
			array_filter($errors, static fn (string $m) => str_contains($m, 'import job failed')),
			'the exception was logged: ' . implode(' / ', $errors)
		);
		$this->assertSame('0', $this->configStore['importing_onedrive']);
	}

	public function testAnImportCancelledWhileItRunsIsNotReported(): void {
		$this->useStatefulConfig(['importing_onedrive' => '1']);
		// the settings page clears the flag while the batch is walking the drive
		$this->apiService->method('request')->willReturnCallback(
			function (string $userId, string $endPoint) {
				if ($endPoint === 'me/drive') {
					return ['quota' => ['used' => 1000]];
				}
				if ($endPoint === 'me/drive/root/children') {
					$this->configStore['importing_onedrive'] = '0';
					return ['value' => []];
				}
				return ['lastModifiedDateTime' => '2026-09-01T10:00:00Z'];
			}
		);
		$folder = $this->createUserFolderMock();
		$folder->method('nodeExists')->willReturn(true);
		$folder->method('get')->willReturnSelf();
		$folder->method('isShared')->willReturn(false);
		$this->rootFolder->method('getUserFolder')->willReturn($folder);
		$this->apiService->expects($this->never())->method('sendNCNotification');
		$this->jobList->expects($this->never())->method('add');

		$this->service->importOnedriveJob('user1');

		$this->assertSame('0', $this->configStore['importing_onedrive']);
		$this->assertArrayNotHasKey('import_tree', $this->configStore);
	}


	public function testABatchQueuesTheNextOneBeforeItImportsAnything(): void {
		$this->useStatefulConfig(['importing_onedrive' => '1']);
		$calls = [];
		$this->apiService->method('request')->willReturnCallback(
			static function (string $userId, string $endPoint) use (&$calls) {
				$calls[] = 'request ' . $endPoint;
				if ($endPoint === 'me/drive') {
					return ['quota' => ['used' => 1000]];
				}
				return $endPoint === 'me/drive/root/children' ? ['value' => []] : [];
			}
		);
		$folder = $this->createUserFolderMock();
		$folder->method('nodeExists')->willReturn(true);
		$folder->method('get')->willReturnSelf();
		$this->rootFolder->method('getUserFolder')->willReturn($folder);
		$this->jobList->method('scheduleAfter')->willReturnCallback(
			static function (string $job, int $runAfter, array $argument) use (&$calls): void {
				$calls[] = 'queue ' . $job . ' ' . json_encode($argument) . ' in ' . ($runAfter - time()) . 's';
			}
		);
		$this->jobList->method('remove')->willReturnCallback(
			static function (string $job, array $argument) use (&$calls): void {
				$calls[] = 'unqueue ' . $job . ' ' . json_encode($argument);
			}
		);

		$this->service->importOnedriveJob('user1');

		$queued = 'queue ' . ImportOnedriveJob::class . ' {"user_id":"user1"} in ';
		$this->assertContains($calls[0], [$queued . '300s', $queued . '299s'], 'the next batch is queued first, to look in 5 minutes whether this one is alive');
		$this->assertSame('request me/drive', $calls[1]);
		$this->assertSame('unqueue ' . ImportOnedriveJob::class . ' {"user_id":"user1"}', end($calls), 'the finished import has no next batch');
	}

	public function testABatchThatIsStillAliveIsNotRunTwice(): void {
		$this->useStatefulConfig([
			'importing_onedrive' => '1',
			'onedrive_import_running' => '1',
			'onedrive_import_job_last_start' => (string)(time() - 5000),
			'onedrive_import_job_heartbeat' => (string)(time() - 10),
		]);
		$this->apiService->expects($this->never())->method('request');
		$runAfter = null;
		$this->jobList->expects($this->once())
			->method('scheduleAfter')
			->willReturnCallback(static function (string $job, int $at) use (&$runAfter): void {
				$runAfter = $at - time();
			});

		$this->service->importOnedriveJob('user1');

		$this->assertContains($runAfter, [299, 300], 'it looks again in 5 minutes');
		$this->assertSame('1', $this->configStore['onedrive_import_running']);
	}

	public function testABatchWhoseProcessIsGoneIsTakenOverWithoutWaitingForTheTimeout(): void {
		// killed 10 seconds ago with the default timeout of an hour, on this machine
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore = [
			'importing_onedrive' => '1',
			'onedrive_import_running' => '1',
			'onedrive_import_job_last_start' => (string)(time() - 10),
			'onedrive_import_job_heartbeat' => (string)(time() - 10),
			'onedrive_import_job_process' => '{"pid":4242}',
		];
		$this->batchProcess->method('isGone')->with('{"pid":4242}')->willReturn(true);

		$this->runTheImportJob(1);

		$this->assertSame(['second-page-1.jpg', 'second-page-2.jpg', 'nested.jpg'], $this->downloadedFiles);
		$this->assertSame('0', $this->configStore['importing_onedrive']);
	}

	public function testAKilledBatchIsContinuedFromTheLastFileItBrought(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');

		$this->assertSame(1, $this->runTheImportJob(1));

		// what the killed batch leaves: its progress up to the file it brought last, and the file it was writing
		$this->assertSame('1', $this->configStore['onedrive_import_running']);
		$this->assertSame('1', $this->configStore['nb_imported_files']);
		$this->assertSame(['' => 'page2', '/sub' => 'todo'], json_decode($this->configStore['import_tree'], true));
		$unfinished = json_decode($this->configStore['onedrive_import_downloading'], true);
		$this->assertSame('/user1/files/OneDrive import/second-page-2.jpg', $unfinished['path']);
		$this->assertSame(1, $unfinished['nb'], 'the file count it does not cover yet');

		$this->killTheBatchWhileDownloading(null);
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', [
				'nbImported' => 3,
				'nbFailed' => 0,
				'nbSkipped' => 0,
				'failedFiles' => [],
				'targetPath' => '/OneDrive import',
			]);

		$this->assertSame(0, $this->runTheImportJob());

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles, 'the cut file was deleted');
		$this->assertSame(
			['second-page-1.jpg', 'second-page-2.jpg', 'second-page-2.jpg', 'nested.jpg'],
			$this->downloadedFiles,
			'only the file the killed batch was writing was downloaded again'
		);
		$this->assertSame('0', $this->configStore['importing_onedrive']);
		$this->assertArrayNotHasKey('onedrive_import_downloading', $this->configStore);
		$this->assertArrayNotHasKey('onedrive_import_interruptions', $this->configStore);
	}

	public function testACutFileLockedBySomeoneElseIsWaitedFor(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$queued = [];
		$this->jobList->method('scheduleAfter')->willReturnCallback(static function (string $job, int $at) use (&$queued): void {
			$queued[] = $at - time();
		});

		$this->runTheImportJob(1);

		$this->assertSame(['second-page-1.jpg', 'second-page-2.jpg'], $this->downloadedFiles, 'the batch stops at the locked file');
		$this->assertSame([], $this->deletedFiles);
		$this->assertContains(end($queued), [299, 300], 'it looks again in 5 minutes');
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore);
		$this->assertSame('1', $this->configStore['importing_onedrive']);

		$this->lockedFiles = [];
		$this->runTheImportJob();

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
		$this->assertSame('0', $this->configStore['importing_onedrive']);
	}

	public function testCancellingAfterAKillDeletesTheCutFileAndClearsTheMarks(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		// what the settings page sends
		$this->configStore['importing_onedrive'] = '0';
		$this->apiService->expects($this->never())->method('sendNCNotification');

		$this->service->importOnedriveJob('user1');

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
		$this->assertSame('0', $this->configStore['onedrive_import_running']);
		$this->assertArrayNotHasKey('onedrive_import_downloading', $this->configStore);
		$this->assertSame(['second-page-1.jpg', 'second-page-2.jpg'], $this->downloadedFiles, 'nothing else downloaded');
	}

	public function testCancellingAfterAKillWaitsUntilTheCutFileIsUnlocked(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->configStore['importing_onedrive'] = '0';
		$queued = [];
		$this->jobList->method('scheduleAfter')->willReturnCallback(static function (string $job, int $at) use (&$queued): void {
			$queued[] = $at - time();
		});

		$this->service->importOnedriveJob('user1');

		$this->assertSame([], $this->deletedFiles);
		$this->assertContains(end($queued), [299, 300], 'it looks again in 5 minutes');
		$this->assertSame('1', $this->configStore['onedrive_import_running']);
		$this->assertArrayHasKey('onedrive_import_downloading', $this->configStore);

		$this->lockedFiles = [];
		$this->service->importOnedriveJob('user1');

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
		$this->assertSame('0', $this->configStore['onedrive_import_running']);
		$this->assertArrayNotHasKey('onedrive_import_downloading', $this->configStore);
		$this->assertSame([false, false], $this->claimHeldAtDelete, 'the cut file is deleted outside the claim');
	}

	public function testABatchKilledWhileItCleansUpAfterADeadOneIsTakenOver(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		// the next batch dies right after it deleted the cut file
		$killed = false;
		$this->beforeConfigDelete = function (string $key) use (&$killed): void {
			if ($key === 'onedrive_import_downloading' && $this->deletedFiles !== [] && !$killed) {
				$killed = true;
				throw new KilledBatch();
			}
		};
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 3 && $p['nbSkipped'] === 0 && $p['nbFailed'] === 0));

		$this->assertSame(1, $this->runTheImportJob());

		$this->assertSame([false], $this->claimHeldAtDelete, 'the cut file is deleted outside the claim');
		$this->assertSame(['second-page-1.jpg', 'second-page-2.jpg', 'second-page-2.jpg', 'nested.jpg'], $this->downloadedFiles);
		$this->assertSame('0', $this->configStore['importing_onedrive']);
	}

	public function testACutFileThatStaysLockedIsCountedAsFailed(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		// locked for longer than a dead process's lock can last
		$unfinished = json_decode($this->configStore['onedrive_import_downloading'], true);
		$unfinished['since'] = time() - 7200;
		$this->configStore['onedrive_import_downloading'] = json_encode($unfinished);
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', [
				'nbImported' => 2,
				'nbFailed' => 1,
				'nbSkipped' => 0,
				'failedFiles' => ['second-page-2.jpg'],
				'targetPath' => '/OneDrive import',
			]);

		$this->runTheImportJob();

		$this->assertSame(['second-page-1.jpg', 'second-page-2.jpg', 'nested.jpg'], $this->downloadedFiles);
		$this->assertSame([], $this->deletedFiles);
		$this->assertSame('0', $this->configStore['importing_onedrive']);
	}

	public function testAFileTheUserReplacedAfterAKillIsLeftAlone(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->configStore['importing_onedrive'] = '0';
		// the user writes an own file at that path, then starts the import again
		$this->etags['/second-page-2.jpg'] = 'etag-of-the-users-file';

		$this->service->startImportOnedrive('user1');

		$this->assertSame([], $this->deletedFiles);
		$this->assertSame('0', $this->configStore['onedrive_import_running']);
		$this->assertArrayNotHasKey('onedrive_import_downloading', $this->configStore);
	}

	public function testAKillAfterTheCountersDoesNotCountTheFileTwice(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->logKilledBatches();
		// the batch dies between the counters of second-page-1.jpg and clearing its marker
		$killed = false;
		$this->beforeConfigDelete = function (string $key) use (&$killed): void {
			if ($key === 'onedrive_import_downloading' && ($this->configStore['nb_imported_files'] ?? '') === '1' && !$killed) {
				$killed = true;
				throw new KilledBatch();
			}
		};
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 3 && $p['nbSkipped'] === 0));

		$this->assertSame(1, $this->runTheImportJob());

		$this->assertSame([], $this->deletedFiles, 'the counted file is complete and stays');
		$this->assertSame(['second-page-1.jpg', 'second-page-2.jpg', 'nested.jpg'], $this->downloadedFiles);
	}

	public function testAFileWhoseDownloadIsKilledAgainAndAgainIsGivenUp(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', [
				'nbImported' => 2,
				'nbFailed' => 1,
				'nbSkipped' => 0,
				'failedFiles' => ['second-page-2.jpg'],
				'targetPath' => '/OneDrive import',
			]);

		$this->assertSame(3, $this->runTheImportJob());

		$this->assertSame(
			['second-page-1.jpg', 'second-page-2.jpg', 'second-page-2.jpg', 'second-page-2.jpg', 'nested.jpg'],
			$this->downloadedFiles,
			'the rest of the drive was imported without the file'
		);
		$this->assertEqualsCanonicalizing(['/second-page-1.jpg', '/sub/nested.jpg'], $this->existingFiles, 'nothing cut is left behind');
		$this->assertNotEmpty(
			array_filter($this->errors, static fn (string $m) => str_contains($m, 'gives up on /user1/files/OneDrive import/second-page-2.jpg')),
			'the log says which file the import gave up on: ' . implode(' / ', $this->errors)
		);
		$this->assertSame('0', $this->configStore['importing_onedrive']);
		$this->assertArrayNotHasKey('onedrive_import_given_up', $this->configStore);
	}

	public function testTwoFilesKilledOnOnePageAreEachGivenUpOnce(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading(['second-page-1.jpg', 'second-page-2.jpg']);
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', [
				'nbImported' => 1,
				'nbFailed' => 2,
				'nbSkipped' => 0,
				'failedFiles' => ['second-page-1.jpg', 'second-page-2.jpg'],
				'targetPath' => '/OneDrive import',
			]);

		$this->assertSame(6, $this->runTheImportJob(12));

		$this->assertSame(['/sub/nested.jpg'], $this->existingFiles);
	}

	public function testAnImportKilledAgainAndAgainAtTheSamePointStops(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileListing('me/drive/root:%2Fsub:/children');
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_stopped', [
				'nbImported' => 2,
				'nbFailed' => 0,
				'nbSkipped' => 0,
				'targetPath' => '/OneDrive import',
			]);
		$this->jobList->expects($this->atLeastOnce())->method('remove')->with(ImportOnedriveJob::class, ['user_id' => 'user1']);

		$this->assertSame(3, $this->runTheImportJob());

		$this->assertSame('0', $this->configStore['importing_onedrive'], 'the import is over instead of in progress forever');
		$this->assertNotEmpty(
			array_filter($this->errors, static fn (string $m) => str_contains($m, 'interrupted 3 times in a row')),
			'the log says why the import stopped: ' . implode(' / ', $this->errors)
		);
	}

	public function testABatchEndsAsOverBeforeItQueuesTheNextOne(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->appConfig->method('getAppValueString')->willReturnCallback(
			static fn (string $key, string $default = '', bool $lazy = false) => $key === 'import_batch_size' ? '100' : $default
		);
		$runningWhenQueued = null;
		$this->jobList->expects($this->once())->method('add')->willReturnCallback(function () use (&$runningWhenQueued): void {
			$runningWhenQueued = $this->configStore['onedrive_import_running'] ?? null;
		});

		$this->service->importOnedriveJob('user1');

		$this->assertSame('0', $runningWhenQueued);
	}

	public function testFilesThatArriveBetweenKillsOnOnePageAreProgress(): void {
		$this->secondPageFiles = ['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg', 'e.jpg'];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->logKilledBatches();
		// each batch dies between two files, outside a download, one file further than the batch before
		$this->killWhenLookingUp = ['b.jpg', 'c.jpg', 'd.jpg'];
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 6 && $p['nbSkipped'] === 0));

		$this->assertSame(3, $this->runTheImportJob());

		$this->assertSame(['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg', 'e.jpg', 'nested.jpg'], $this->downloadedFiles);
	}

	public function testAnImportThatEndsOnAnErrorLeavesNoMarkOfTheFileItWasAt(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		// a name the server does not allow, the import ends on it
		$this->refusedNames = ['second-page-2.jpg'];

		$this->service->importOnedriveJob('user1');

		$this->assertSame('0', $this->configStore['importing_onedrive']);
		$this->assertArrayNotHasKey('onedrive_import_downloading', $this->configStore, 'the next import must not take it for a file a killed batch cut');
	}

	public function testAKillBetweenADownloadAndItsCountKeepsTheFileAndCountsItOnce(): void {
		$this->listedSizes = ['second-page-1.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->logKilledBatches();
		$killed = false;
		$this->beforeConfigSet = function (string $key) use (&$killed): void {
			if ($key === 'imported_size' && !$killed) {
				$killed = true;
				throw new KilledBatch();
			}
		};
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 3 && $p['nbSkipped'] === 0));

		$this->assertSame(1, $this->runTheImportJob());

		$this->assertSame([], $this->deletedFiles, 'the complete file stays');
		$this->assertSame(['second-page-1.jpg', 'second-page-2.jpg', 'nested.jpg'], $this->downloadedFiles);
	}

	public function testAKillRightAfterTheFileWasCreatedLeavesNoEmptyFile(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->logKilledBatches();
		$killed = false;
		// the batch dies after creating second-page-2.jpg, before it noted the id of the file
		$this->beforeConfigSet = function (string $key, string $value) use (&$killed): void {
			if ($key === 'onedrive_import_downloading' && str_contains($value, 'second-page-2.jpg') && str_contains($value, '"id"') && !$killed) {
				$killed = true;
				throw new KilledBatch();
			}
		};
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 3 && $p['nbSkipped'] === 0));

		$this->assertSame(1, $this->runTheImportJob());

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles, 'the empty file was deleted');
		$this->assertSame(['second-page-1.jpg', 'second-page-2.jpg', 'nested.jpg'], $this->downloadedFiles);
	}

	public static function changedCutFiles(): array {
		return [
			'a scan saw it while it was written' => [100, true],
			'the user wrote a larger file of their own' => [300, false],
		];
	}

	#[DataProvider('changedCutFiles')]
	public function testACutFileWithANewEtagIsDeletedOnlyWhileItIsShorterThanOnTheDrive(int $size, bool $deleted): void {
		$this->listedSizes = ['second-page-2.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->etags['/second-page-2.jpg'] = 'etag-after-a-scan';
		$this->sizes['/second-page-2.jpg'] = $size;
		$this->killTheBatchWhileDownloading(null);

		$this->runTheImportJob();

		$this->assertSame('0', $this->configStore['importing_onedrive']);
		$this->assertSame($deleted ? ['/second-page-2.jpg'] : [], $this->deletedFiles);
		$this->assertCount($deleted ? 2 : 1, array_keys($this->downloadedFiles, 'second-page-2.jpg'));
	}

	public function testStartingWhileAnotherProcessHoldsTheClaimChangesNothing(): void {
		$this->useStatefulConfig(['nb_imported_files' => '7', 'onedrive_import_running' => '1']);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('get')->willReturn($this->folder);
		$this->folder->method('getType')->willReturn(FileInfo::TYPE_FOLDER);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$this->claimBusy = true;
		$this->jobList->expects($this->never())->method('add');

		$this->assertArrayHasKey('error', $this->service->startImportOnedrive('user1'));

		$this->assertArrayNotHasKey('importing_onedrive', $this->configStore);
		$this->assertSame('7', $this->configStore['nb_imported_files'], 'the counters of the dead batch are settled before a new import starts');
	}

	public function testAnImportWithoutAJobOrALiveBatchIsQueuedAgain(): void {
		$this->useStatefulConfig(['importing_onedrive' => '1']);
		$this->jobList->method('has')->willReturn(false);
		$this->jobList->expects($this->once())->method('add')->with(ImportOnedriveJob::class, ['user_id' => 'user1']);

		$this->assertTrue($this->service->queueIfStuck('user1'));
	}

	public function testAnImportWithAQueuedJobOrALiveBatchIsLeftAlone(): void {
		$this->useStatefulConfig([
			'importing_onedrive' => '1',
			'onedrive_import_running' => '1',
			'onedrive_import_job_heartbeat' => (string)(time() - 10),
		]);
		$this->jobList->method('has')->willReturnOnConsecutiveCalls(true, false);
		$this->jobList->expects($this->never())->method('add');

		$this->assertFalse($this->service->queueIfStuck('user1'), 'its job is queued');
		$this->assertFalse($this->service->queueIfStuck('user1'), 'its batch is alive');
	}
}

/** Stands for the process running a batch being killed. */
class KilledBatch extends \RuntimeException {
}
