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
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\Files\StorageInvalidException;
use OCP\Files\StorageNotAvailableException;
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

	/** @var ?array<string, string> the values this process read, served until the cache is cleared, as the server does */
	private ?array $configCache = null;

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

	/** the files on the first page of the root, next to the folder */
	private array $firstPageFiles = [];

	/** the files on a third page of the root, if it has one */
	private array $thirdPageFiles = [];

	/** folders on the first page of the root that OneDrive answers without a list for */
	private array $foldersWithoutAList = [];

	/** which requests for the list of a folder, or for 'page2' of the root, fail: the first, the second... */
	private array $failingListings = [];

	/** how often each list was asked for */
	private array $listingsAsked = [];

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

	/** @var string[] the files whose downloads fail */
	private array $failingDownloads = [];

	/** @var string[] the file names the server refuses to create */
	private array $refusedNames = [];

	/** Whether looking up a path makes the server rescan an unlocked file there, as with filesystem_check_changes. */
	private bool $lookupsRescan = false;

	/** Whether a lookup of the user folder rescans the files directly in the import folder, as when that is the root. */
	private bool $userFolderLookupsRescan = false;

	/** Another path of the import folder, a share or a second mount, whose node of a file sorts first. */
	private ?string $alsoReachableAt = null;

	/** Whether the user created a second import folder, /Elsewhere; its files are listed above as '/Elsewhere/...'. */
	private bool $elsewhereExists = false;

	/** @var string[] the folders the import set the date of, by their path in the target folder */
	private array $touchedFolders = [];

	/**
	 * How the storage refuses to delete a file: 'exception', or 'silent', without one. Or 'away': the storage of the
	 * import folder failed, and the server mounts it without its files. Or 'login': it refuses the login.
	 */
	private ?string $deleteRefused = null;

	/** How many folders without a file are nested in the folder of the first page, one in the other: d1, d2, ... */
	private int $emptyFolders = 0;

	/** Whether the drive answers an error, which stops the import. */
	private bool $driveAnswersError = false;

	/** Whether another process holds the batch claim of the locking provider. */
	private bool $claimBusy = false;

	/** For how many more tries another process holds the batch claim. */
	private int $claimBusyFor = 0;

	/** How often a process tried to take the batch claim. */
	private int $claimTries = 0;

	/** Whether the batch claim of the locking provider is held right now. */
	private bool $claimHeld = false;

	/** @var bool[] whether the claim was held at each file deletion */
	private array $claimHeldAtDelete = [];

	/** How often the batch claim was taken. */
	private int $claimsTaken = 0;

	/** Called whenever the batch claim is taken, for what other processes did until then. */
	private ?\Closure $onClaim = null;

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
			$this->claimTries++;
			if ($this->claimBusy || $this->claimBusyFor-- > 0) {
				throw new LockedException($path);
			}
			$this->claimHeld = true;
			$this->claimsTaken++;
			if ($this->onClaim !== null) {
				($this->onClaim)();
			}
		});
		$lockingProvider->method('releaseLock')->willReturnCallback(function (): void {
			$this->claimHeld = false;
		});
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('clearCache')->willReturnCallback(function (): void {
			$this->configCache = null;
		});
		$storage = $this->createMock(IStorage::class);
		$storage->method('file_exists')->willReturnCallback(function (string $path): bool {
			if ($path === '') {
				// the root of a storage is there for the server, available or not
				return true;
			}
			$this->throwWhenAway('/' . $path);
			return in_array('/' . $path, $this->existingFiles, true);
		});
		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getStorage')->willReturn($storage);
		$mount->method('getInternalPath')->willReturnCallback(
			static fn (string $path): string => (string)preg_replace('#^/user1/files/(OneDrive import/)?#', '', $path)
		);
		$mountManager = $this->createMock(IMountManager::class);
		$mountManager->method('find')->willReturn($mount);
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
			$userConfig,
			$lockingProvider,
			$this->batchProcess,
			$mountManager,
		);

		$this->file = $this->createMock(File::class);
		$this->file->method('fopen')->willReturnCallback(static fn () => fopen('php://temp', 'w+'));
		$this->folder = $this->createMock(Folder::class);
		$this->folder->method('nodeExists')->willReturn(false);
		$this->folder->method('newFile')->willReturn($this->file);
	}

	/**
	 * Back the IConfig mock with an array, so code doing read-increment-write
	 * on user settings behaves like it does against the real config. As on the
	 * server, the values are read once and served from memory until
	 * IUserConfig::clearCache(): a write to $configStore from the test is one
	 * by another process.
	 */
	private function useStatefulConfig(array $initial): void {
		$this->configStore = $initial;
		$this->configCache = null;
		$this->config->method('getUserValue')->willReturnCallback(
			function (string $userId, string $appName, string $key, $default = '') {
				$this->configCache ??= $this->configStore;
				return $this->configCache[$key] ?? $default;
			}
		);
		$this->config->method('setUserValue')->willReturnCallback(
			function (string $userId, string $appName, string $key, $value): void {
				if ($this->beforeConfigSet !== null) {
					($this->beforeConfigSet)($key, (string)$value);
				}
				$this->configStore[$key] = (string)$value;
				if ($this->configCache !== null) {
					$this->configCache[$key] = (string)$value;
				}
			}
		);
		$this->config->method('deleteUserValue')->willReturnCallback(
			function (string $userId, string $appName, string $key): void {
				if ($this->beforeConfigDelete !== null) {
					($this->beforeConfigDelete)($key);
				}
				unset($this->configStore[$key], $this->configCache[$key]);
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

	public static function sizesAfterADownload(): array {
		return [
			'all of it' => [['size' => 100], true],
			'the end is missing' => [['size' => 60], false],
			'nothing' => [['size' => 0], false],
			'the file is not there' => [[], false],
		];
	}

	#[DataProvider('sizesAfterADownload')]
	public function testAFileThatIsNotWrittenToTheEndIsNotKept(array $stat, bool $kept): void {
		// a full SMB or SFTP storage: the download worked, but closing the file lost its end
		$opened = null;
		$this->file->method('stat')->willReturnCallback(static function () use (&$opened, $stat): array {
			return is_resource($opened) ? ['size' => 1] : $stat;
		});
		$this->file->method('isDeletable')->willReturn(true);
		$this->file->expects($kept ? $this->never() : $this->once())->method('delete');
		$this->apiService->method('fileRequest')->willReturnCallback(static function (string $url, $resource) use (&$opened): array {
			$opened = $resource;
			return ['success' => true, 'size' => 100];
		});

		$result = $this->getFile(['name' => 'photo.jpg', 'file' => [], '@microsoft.graph.downloadUrl' => self::STALE_URL]);

		$this->assertSame($kept ? 'downloaded' : 'failed', $result['status']);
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
			'onedrive_import_interruptions' => '{"position":"abc","count":2}',
			'onedrive_import_counted' => '["/user1/files/OneDrive import/x.jpg"]',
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
		$this->assertArrayNotHasKey('onedrive_import_interruptions', $this->configStore);
		$this->assertArrayNotHasKey('onedrive_import_counted', $this->configStore, 'a file the previous import gave up on is tried again');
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
				$listing = $params['$skiptoken'] ?? $endPoint;
				$this->listingsAsked[$listing] = ($this->listingsAsked[$listing] ?? 0) + 1;
				if (in_array($this->listingsAsked[$listing], $this->failingListings[$listing] ?? [], true)) {
					return ['error' => 'serviceUnavailable'];
				}
				if ($endPoint === 'me/drive') {
					return $this->driveAnswersError ? ['error' => 'the token was revoked'] : ['quota' => ['used' => 1000]];
				}
				$file = fn (string $name) => [
					'name' => $name,
					'id' => 'id-' . $name,
					'file' => [],
					'@microsoft.graph.downloadUrl' => 'https://dl.example.org/' . $name,
				] + (isset($this->listedSizes[$name]) ? ['size' => $this->listedSizes[$name]] : []);
				if ($endPoint === 'me/drive/root/children') {
					if (($params['$skiptoken'] ?? '') === 'page3') {
						return ['value' => array_map($file, $this->thirdPageFiles)];
					}
					if (($params['$skiptoken'] ?? '') === 'page2') {
						return ['value' => array_map($file, $this->secondPageFiles)]
							+ ($this->thirdPageFiles === [] ? [] : ['@odata.nextLink' => 'https://graph.example.org/me/drive/root/children?$skiptoken=page3']);
					}
					return [
						'value' => [
							['name' => 'sub', 'id' => 'id-sub', 'folder' => []],
							...array_map(static fn (string $name) => ['name' => $name, 'id' => 'id-' . $name, 'folder' => []], $this->foldersWithoutAList),
							...array_map($file, $this->firstPageFiles),
						],
						'@odata.nextLink' => 'https://graph.example.org/me/drive/root/children?$skiptoken=page2',
					];
				}
				if (preg_match('#^me/drive/root:%2Fsub((?:%2Fd\d+)*):/children$#', $endPoint, $matches) === 1) {
					$depth = substr_count($matches[1], '%2F');
					return ['value' => array_merge(
						$depth === 0 ? [$file('nested.jpg')] : [],
						$depth < $this->emptyFolders ? [['name' => 'd' . ($depth + 1), 'id' => 'id-d' . ($depth + 1), 'folder' => []]] : [],
					)];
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
				if (in_array(basename($url), $this->failingDownloads, true)) {
					return ['error' => 'the download failed'];
				}
				return ['success' => true];
			}
		);

		$this->existingFiles = $alreadyThere;
		$folders = [];
		// a folder of the import folder, or with $space '/Elsewhere' of the second one
		$folderFor = function (string $path, string $space = '') use (&$folders, $fileSize) {
			if (!isset($folders[$space . $path])) {
				$folder = $this->createMock(Folder::class);
				$folder->method('getPath')->willReturn(($space === '' ? '/user1/files/OneDrive import' : '/user1/files' . $space) . $path);
				$folder->method('nodeExists')->willReturnCallback(function (string $name) use ($path, $space) {
					if (($this->killWhenLookingUp[0] ?? null) === $name) {
						array_shift($this->killWhenLookingUp);
						throw new KilledBatch();
					}
					$inTarget = $space . $path . '/' . $name;
					if ($this->lookupsRescan && in_array($inTarget, $this->existingFiles, true) && !in_array($inTarget, $this->lockedFiles, true)) {
						// the server finds the file changed on disk and updates its cache entry
						$this->etags[$inTarget] = 'etag-rescanned';
						$this->sizes[$inTarget] = 100;
					}
					return in_array($inTarget, $this->existingFiles, true);
				});
				// the server rescans the files of a folder it touches, locked or not: a cut one gets a new etag
				$folder->method('touch')->willReturnCallback(function () use ($path, $space): void {
					$this->touchedFolders[] = $space . $path;
					foreach ($this->existingFiles as $file) {
						if (dirname($file) === ($space . $path === '' ? '/' : $space . $path) && preg_match('/^etag-\d+$/', $this->etags[$file] ?? '') === 1) {
							$this->etags[$file] = 'etag-rescanned';
							$this->sizes[$file] = 100;
						}
					}
				});
				$folder->method('newFile')->willReturnCallback(function (string $name) use ($path, $space, $fileSize) {
					if (in_array($name, $this->refusedNames, true)) {
						throw new InvalidPathException('the server refuses ' . $name);
					}
					$inTarget = $space . $path . '/' . $name;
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
				$folders[$space . $path] = $folder;
			}
			return $folders[$space . $path];
		};
		$topFolder = $this->createMock(Folder::class);
		$topFolder->method('getType')->willReturn(FileInfo::TYPE_FOLDER);
		$topFolder->method('getPath')->willReturn('/user1/files/OneDrive import');
		$topFolder->method('nodeExists')->willReturn(true);
		$topFolder->method('get')->willReturnCallback(static fn (string $path) => $folderFor($path));
		$elsewhere = $this->createMock(Folder::class);
		$elsewhere->method('getType')->willReturn(FileInfo::TYPE_FOLDER);
		$elsewhere->method('getPath')->willReturn('/user1/files/Elsewhere');
		$elsewhere->method('nodeExists')->willReturn(true);
		$elsewhere->method('get')->willReturnCallback(static fn (string $path) => $folderFor($path, '/Elsewhere'));
		$shared = $this->createMock(Folder::class);
		$shared->method('getType')->willReturn(FileInfo::TYPE_FOLDER);
		$shared->method('getPath')->willReturn('/user1/files/Shared');
		$shared->method('isShared')->willReturn(true);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('getType')->willReturn(FileInfo::TYPE_FOLDER);
		$userFolder->method('newFolder')->willReturnCallback(function (string $path) use ($elsewhere) {
			$this->assertSame('/Elsewhere', $path);
			$this->elsewhereExists = true;
			return $elsewhere;
		});
		$userFolder->method('nodeExists')->willReturnCallback(function (string $path): bool {
			if (str_starts_with($path, '/Elsewhere')) {
				return $path === '/Elsewhere' ? $this->elsewhereExists : in_array($path, $this->existingFiles, true);
			}
			$this->throwWhenAway($path);
			if ($this->lookupsRescan && preg_replace('#^/(OneDrive import|Import)#', '', $path) === '') {
				$this->rescanTheImportFolder();
			}
			return true;
		});
		$userFolder->method('getRelativePath')->willReturnCallback(
			static fn (string $path) => str_starts_with($path, '/user1/files/') ? substr($path, strlen('/user1/files')) : null
		);
		$userFolder->method('getPath')->willReturn('/user1/files');
		// the target folder, or a file in it
		$userFolder->method('get')->willReturnCallback(function (string $path) use ($topFolder, $elsewhere, $shared, $userFolder) {
			if ($path === '/Elsewhere' && $this->elsewhereExists) {
				return $elsewhere;
			}
			// a folder shared with the user, which the import replaces with the root
			if ($path === '/Shared') {
				return $shared;
			}
			if ($path === '/') {
				return $userFolder;
			}
			$this->throwWhenAway($path);
			$inTarget = str_starts_with($path, '/Elsewhere') ? $path : preg_replace('#^/(OneDrive import|Import)#', '', $path);
			if ($inTarget === '') {
				if ($this->lookupsRescan) {
					$this->rescanTheImportFolder();
				}
				return $topFolder;
			}
			if (!in_array($inTarget, $this->existingFiles, true)) {
				throw new NotFoundException();
			}
			return $this->fileNode($inTarget, (int)array_search($inTarget, $this->fileIds, true));
		});
		$userFolder->method('getById')->willReturnCallback(function (int $id) {
			$inTarget = $this->fileIds[$id] ?? null;
			if ($inTarget === null || !in_array($inTarget, $this->existingFiles, true)) {
				return [];
			}
			$nodes = [$this->fileNode($inTarget, $id)];
			if ($this->alsoReachableAt !== null) {
				array_unshift($nodes, $this->fileNode($inTarget, $id, $this->alsoReachableAt));
			}
			return $nodes;
		});
		// the server's path-by-id cache answers with a lookup of the path, which rescans the file there
		$userFolder->method('getFirstNodeById')->willReturnCallback(function (int $id) {
			$inTarget = $this->fileIds[$id] ?? null;
			if ($inTarget === null || !in_array($inTarget, $this->existingFiles, true)) {
				return null;
			}
			if ($this->lookupsRescan && !in_array($inTarget, $this->lockedFiles, true)) {
				$this->etags[$inTarget] = 'etag-rescanned';
				$this->sizes[$inTarget] = 100;
			}
			return $this->fileNode($inTarget, $id);
		});
		$this->rootFolder->method('getUserFolder')->willReturnCallback(function () use ($userFolder) {
			if ($this->userFolderLookupsRescan) {
				$this->rescanTheImportFolder();
			}
			return $userFolder;
		});
		$this->rootFolder->method('getByIdInPath')->willReturnCallback(function (int $id) {
			$inTarget = $this->fileIds[$id] ?? null;
			if ($this->deleteRefused === 'away' || $inTarget === null || !in_array($inTarget, $this->existingFiles, true)) {
				return [];
			}
			$nodes = [$this->fileNode($inTarget, $id)];
			if ($this->alsoReachableAt !== null) {
				array_unshift($nodes, $this->fileNode($inTarget, $id, $this->alsoReachableAt));
			}
			return $nodes;
		});
	}

	/** What asking the storage of the import folder does while that is away or refuses the login. */
	private function throwWhenAway(string $path): void {
		if (str_starts_with($path, '/Elsewhere')) {
			return;
		}
		if ($this->deleteRefused === 'away') {
			// as the server throws it, without a message
			throw new StorageNotAvailableException();
		}
		if ($this->deleteRefused === 'login') {
			throw new StorageInvalidException('Unauthorized');
		}
	}

	/** What a lookup of the import folder does on external storage: the server rescans the unlocked files in it. */
	private function rescanTheImportFolder(): void {
		foreach ($this->existingFiles as $file) {
			if (substr_count($file, '/') === 1 && !in_array($file, $this->lockedFiles, true)) {
				$this->etags[$file] = 'etag-rescanned';
				$this->sizes[$file] = 100;
			}
		}
	}

	/**
	 * A file of the target folder, given by its path in there; its delete() fails while a lock is held on it.
	 */
	private function fileNode(string $inTarget, int $id, ?string $folder = null): File|MockObject {
		$folder ??= str_starts_with($inTarget, '/Elsewhere/') ? '/user1/files' : '/user1/files/OneDrive import';
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		// the server keeps paths in NFC
		$file->method('getPath')->willReturn(\Normalizer::normalize($folder . $inTarget, \Normalizer::FORM_C));
		$file->method('getEtag')->willReturnCallback(fn () => $this->etags[$inTarget] ?? '');
		$file->method('getSize')->willReturnCallback(fn () => $this->sizes[$inTarget] ?? 0);
		$file->method('isDeletable')->willReturn(true);
		$file->expects($this->never())->method('unlock');
		$file->method('delete')->willReturnCallback(function () use ($inTarget): void {
			$this->claimHeldAtDelete[] = $this->claimHeld;
			if (in_array($inTarget, $this->lockedFiles, true)) {
				throw new LockedException($inTarget);
			}
			if ($this->deleteRefused === 'exception') {
				throw new NotPermittedException('no delete permission');
			}
			if ($this->deleteRefused === 'silent') {
				return;
			}
			$this->throwWhenAway($inTarget);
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

	public static function provideFailingListings(): array {
		$all = ['second-page-1.jpg', 'second-page-2.jpg', 'nested.jpg'];
		$root = 'me/drive/root/children';
		$sub = 'me/drive/root:%2Fsub:/children';
		$always = range(1, 99);
		return [
			'a folder, once' => [[$sub => [1]], 2, $all, []],
			'a folder, twice' => [[$sub => [1, 2]], 3, $all, []],
			'a folder, always' => [[$sub => $always], 3, ['second-page-1.jpg', 'second-page-2.jpg'], ['/sub']],
			'the whole drive, once' => [[$root => [1]], 2, $all, []],
			'the whole drive, always' => [[$root => $always], 3, [], ['/']],
			// a batch asks for it twice, the second time after it started the folder over
			'the second page, once' => [['page2' => [1, 2]], 2, $all, []],
			// the folder on the first page is imported and not named, although the last batch met it again
			'the second page, always' => [['page2' => $always], 3, ['nested.jpg'], ['/']],
			// the second batch comes to the folder twice, and the second time it works
			'the second page, and a folder once in the same batch' => [['page2' => [1, 2, 3], $sub => [1]], 2, $all, []],
			'the second page and a folder, always' => [['page2' => $always, $sub => $always], 3, [], ['/', '/sub']],
			'the drive at the second try' => [[$sub => [1], 'me/drive' => [2]], 3, $all, []],
		];
	}

	#[DataProvider('provideFailingListings')]
	public function testAnImportTriesAFolderAgainAndThenSaysItIsMissing(array $failing, int $batches, array $files, array $reported): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->failingListings = $failing;
		$wait = null;
		$this->jobList->method('scheduleAfter')->willReturnCallback(static function (string $job, int $at) use (&$wait): void {
			$wait = $at - time();
		});
		// would run at once
		$this->jobList->expects($this->never())->method('add');
		$notified = null;
		$this->captureNotification($notified);

		for ($batch = 1; $batch < $batches; $batch++) {
			$this->service->importOnedriveJob('user1');
			$this->assertSame('1', $this->configStore['importing_onedrive'], 'the import is not over after batch ' . $batch);
			$this->assertNull($notified, 'nothing is said yet');
			$this->assertGreaterThan(60, $wait);
		}
		$this->service->importOnedriveJob('user1');

		$this->assertSame('0', $this->configStore['importing_onedrive']);
		$this->assertEqualsCanonicalizing($files, $this->downloadedFiles);
		$this->assertSame('import_onedrive_finished', $notified['subject'] ?? null);
		$this->assertSame(0, $notified['nbSkipped']);
		$this->assertSame(count($reported), $notified['nbFailedFolders'] ?? 0);
		$this->assertEqualsCanonicalizing($reported, $notified['failedFolders'] ?? []);
		$this->assertArrayNotHasKey('import_tree', $this->configStore);
		$this->assertArrayNotHasKey('onedrive_import_folder_tries', $this->configStore);
	}

	public function testAnImportStopsWhenTheDriveCannotBeReachedAtTheLastTryEither(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->failingListings = ['me/drive/root:%2Fsub:/children' => [1], 'me/drive' => [2, 3]];
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob(2);
		$this->assertNull($notified);
		$this->runTheImportJob(1);

		$this->assertSame('import_onedrive_stopped', $notified['subject'] ?? null);
		$this->assertSame('0', $this->configStore['importing_onedrive']);
	}

	public function testTheWaitForTheNextTryBeginsWhenTheBatchIsDone(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->failingListings = ['me/drive/root:%2Fsub:/children' => [1]];
		$this->beforeConfigSet = static function (string $key): void {
			if ($key === 'nb_imported_files') {
				// two files, so this batch takes two seconds
				sleep(1);
			}
		};
		$wait = null;
		$this->jobList->method('scheduleAfter')->willReturnCallback(static function (string $job, int $at) use (&$wait): void {
			$wait = $at - time();
		});

		$this->service->importOnedriveJob('user1');

		$this->assertCount(2, $this->downloadedFiles);
		$this->assertGreaterThan(268, $wait, '270 seconds from now, not from the start of the batch');
	}

	public function testTheNotificationNamesTenFoldersAndCountsAllOfThem(): void {
		$this->foldersWithoutAList = array_map(static fn (int $i) => 'folder' . $i, range(1, 12));
		$this->statefulDriveWithTwoRootPages(200, ['/sub/nested.jpg']);
		$this->configStore['importing_onedrive'] = '1';
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob();

		$this->assertSame(12, $notified['nbFailedFolders']);
		$this->assertSame(array_map(static fn (int $i) => '/folder' . $i, range(1, 10)), $notified['failedFolders']);
		$this->assertSame(2, $notified['nbImported']);
		$this->assertSame(1, $notified['nbSkipped'], 'the files of other folders are counted as always');
	}

	public function testABatchNamesOnlyTheFoldersItCouldNotListItself(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->failingListings = ['me/drive/root:%2Fsub:/children' => [1], 'page2' => [2, 3]];
		$importTree = [];
		$this->assertSame(['/sub'], $this->service->importFiles('user1', '/Import', null, 0, 0, $importTree)['failedFolders']);

		// the next batch of this process, of another import
		$importTree = [];
		$this->assertSame([''], $this->service->importFiles('user1', '/Import', null, 0, 0, $importTree)['failedFolders']);
		$this->assertArrayHasKey('/sub', $importTree, 'still to do, but it did not fail');
	}

	public static function provideFoldersListedAgain(): array {
		return [
			'the second page fails once' => [['page2' => [1]]],
			'the second page fails, and then the first one' => [['page2' => [1], 'me/drive/root/children' => [2]]],
			'the second page fails for a whole batch' => [['page2' => [1, 2]]],
			'the second page fails for a whole batch and once more' => [['page2' => [1, 2, 3]]],
		];
	}

	#[DataProvider('provideFoldersListedAgain')]
	public function testFilesOfAFolderThatIsListedAgainWereNotAlreadyThere(array $failing): void {
		$this->firstPageFiles = ['first-page.jpg', 'there-before.jpg'];
		$this->statefulDriveWithTwoRootPages(200, ['/there-before.jpg']);
		$this->configStore['importing_onedrive'] = '1';
		$this->failingListings = $failing;
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob();

		$this->assertEqualsCanonicalizing(['first-page.jpg', 'second-page-1.jpg', 'second-page-2.jpg', 'nested.jpg'], $this->downloadedFiles);
		$this->assertSame(4, $notified['nbImported']);
		$this->assertSame(1, $notified['nbSkipped'], 'only the file that was there before the import');
	}

	public function testFilesOnThePagesAfterAFolderWasStartedOverAreCounted(): void {
		$this->firstPageFiles = ['first-page.jpg'];
		$this->statefulDriveWithTwoRootPages(200, ['/first-page.jpg', '/second-page-1.jpg', '/second-page-2.jpg', '/sub/nested.jpg']);
		$this->configStore['importing_onedrive'] = '1';
		$this->failingListings = ['page2' => [1]];
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob();

		$this->assertSame([], $this->downloadedFiles);
		$this->assertSame(4, $notified['nbSkipped']);
	}

	public function testTheNextBatchAsksForThePageThatFailedWhenTheFolderCannotBeStartedOver(): void {
		$this->thirdPageFiles = ['third-page.jpg'];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->failingListings = ['page3' => [1], 'me/drive/root/children' => [2]];
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob();

		$this->assertEqualsCanonicalizing(['second-page-1.jpg', 'second-page-2.jpg', 'third-page.jpg', 'nested.jpg'], $this->downloadedFiles);
		$this->assertSame(0, $notified['nbSkipped']);
		$this->assertSame(1, $this->listingsAsked['page2'], 'the pages before are not listed again');
	}

	public function testOnlyThePageABatchStoppedInIsNotCountedByTheNextOne(): void {
		$this->thirdPageFiles = ['third-page.jpg'];
		$this->statefulDriveWithTwoRootPages(200, ['/second-page-1.jpg', '/third-page.jpg']);
		$importTree = ['' => 'page2'];

		$this->service->importFiles('user1', '/Import', null, 0, 0, $importTree);

		$this->assertSame(['second-page-2.jpg'], $this->downloadedFiles);
		$this->assertSame('1', $this->configStore['nb_skipped_files'] ?? '0');
	}

	public function testTheTriesStartAnewWhenTheImportBringsFilesInBetween(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		// every batch ends after one file
		$this->appConfig->method('getAppValueString')->willReturnCallback(
			static fn (string $key, string $default = '', bool $lazy = false) => $key === 'import_batch_size' && $lazy ? '100' : $default
		);
		$this->failingListings = ['me/drive' => [2, 4], 'me/drive/root:%2Fsub:/children' => [1]];
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob(12);

		$this->assertSame('import_onedrive_finished', $notified['subject'] ?? null);
		$this->assertArrayNotHasKey('nbFailedFolders', $notified);
		$this->assertEqualsCanonicalizing(['second-page-1.jpg', 'second-page-2.jpg', 'nested.jpg'], $this->downloadedFiles);
	}

	public function testAFolderABatchStoppedInStaysStartedWhenItsListFails(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->failingListings = ['me/drive/root/children' => [1]];
		$importTree = ['' => 'started'];

		$this->service->importFiles('user1', '/Import', null, 0, 0, $importTree);

		$this->assertSame(['' => 'started'], $importTree);
	}

	public function testANewImportTriesItsFoldersAsOftenAsTheOneBefore(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->failingListings = ['me/drive/root:%2Fsub:/children' => [1, 2, 3, 4]];
		$notified = null;
		$this->captureNotification($notified);
		$this->runTheImportJob(2);
		// cancelled while it waited for its last try
		$this->configStore['importing_onedrive'] = '0';
		$this->assertSame('2', $this->configStore['onedrive_import_folder_tries']);

		$this->service->startImportOnedrive('user1');
		$this->runTheImportJob(2);

		$this->assertNull($notified, 'it has one more try');
		$this->runTheImportJob(1);
		$this->assertSame('import_onedrive_finished', $notified['subject'] ?? null);
		$this->assertArrayNotHasKey('nbFailedFolders', $notified);
		$this->assertContains('nested.jpg', $this->downloadedFiles);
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
		$this->assertContains($calls[0], [$queued . '270s', $queued . '269s'], 'the next batch is queued first, to look whether this one is alive at the cron run 5 minutes on');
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

		$this->assertContains($runAfter, [269, 270], 'it looks again at the cron run 5 minutes on');
		$this->assertSame('1', $this->configStore['onedrive_import_running']);
	}

	public function testABatchIsNotTakenForDeadWhenTheTimeoutIsLoweredWhileItRuns(): void {
		// it started with the default timeout of an hour and says it is alive once a minute
		$this->useStatefulConfig([
			'importing_onedrive' => '1',
			'onedrive_import_running' => '1',
			'onedrive_import_job_last_start' => (string)(time() - 500),
			'onedrive_import_job_heartbeat' => (string)(time() - 50),
			'onedrive_import_job_timeout' => '3600',
		]);
		$this->appConfig->method('getAppValueString')->willReturnCallback(
			static fn (string $key, string $default = '', bool $lazy = false) => $key === 'import_job_timeout' ? '40' : $default
		);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('get')->willReturn($this->folder);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$this->apiService->expects($this->never())->method('request');
		$this->jobList->expects($this->once())->method('scheduleAfter');

		$this->service->importOnedriveJob('user1');

		$this->assertSame('1', $this->configStore['onedrive_import_running'], 'the live batch is left alone');
		$this->assertSame((string)(time() - 500), $this->configStore['onedrive_import_job_last_start']);
	}

	public function testABatchNotesTheTimeoutItRunsWith(): void {
		$this->useStatefulConfig(['importing_onedrive' => '1']);
		$this->appConfig->method('getAppValueString')->willReturnCallback(
			static fn (string $key, string $default = '', bool $lazy = false) => $key === 'import_job_timeout' ? '600' : $default
		);
		$this->apiService->method('request')->willReturn(['error' => 'stop here']);
		$folder = $this->createUserFolderMock();
		$folder->method('nodeExists')->willReturn(true);
		$folder->method('get')->willReturnSelf();
		$this->rootFolder->method('getUserFolder')->willReturn($folder);
		$noted = null;
		$this->beforeConfigSet = static function (string $key, string $value) use (&$noted): void {
			if ($key === 'onedrive_import_job_timeout') {
				$noted = $value;
			}
		};

		$this->service->importOnedriveJob('user1');

		$this->assertSame('600', $noted);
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
		foreach (['onedrive_import_job_last_start', 'onedrive_import_job_heartbeat', 'onedrive_import_job_process', 'onedrive_import_job_timeout'] as $key) {
			$this->assertArrayNotHasKey($key, $this->configStore, 'the finished import leaves no ' . $key);
		}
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
		$queuedAtOnce = 0;
		$this->jobList->method('add')->willReturnCallback(static function () use (&$queuedAtOnce): void {
			$queuedAtOnce++;
		});

		$this->runTheImportJob(1);

		$this->assertSame(0, $queuedAtOnce, 'the waiting batch does not queue the next one to run at once');

		$this->assertSame(['second-page-1.jpg', 'second-page-2.jpg'], $this->downloadedFiles, 'the batch stops at the locked file');
		$this->assertSame([], $this->deletedFiles);
		$this->assertContains(end($queued), [269, 270], 'it looks again at the cron run 5 minutes on');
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
		$this->assertContains(end($queued), [269, 270], 'it looks again at the cron run 5 minutes on');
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

	public static function cutFilesThatAreNotDeleted(): array {
		$rows = [];
		foreach (['the next batch', 'a batch that waited for its lock', 'the clean-up of a cancelled import', 'Start', 'an import that ends on an error'] as $by) {
			foreach (['exception', 'silent', 'away', 'login'] as $how) {
				// no import can start into a folder whose storage cannot be asked
				foreach (in_array($how, ['away', 'login'], true) ? ['/Elsewhere'] : ['/OneDrive import', '/Elsewhere'] as $folder) {
					$rows[$by . ', ' . $how . ', next import into ' . $folder] = [$by, $how, $folder];
				}
			}
		}
		return $rows;
	}

	/**
	 * A cut file its storage does not delete is never taken for a complete one: every import into its folder says it
	 * could not download it, until one of the next Starts gets to delete it and the import downloads it.
	 */
	#[DataProvider('cutFilesThatAreNotDeleted')]
	public function testACutFileThatIsNotDeletedIsCountedUntilItIs(string $by, string $how, string $folder): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});
		$deletions = [];
		$this->logger->method('info')->willReturnCallback(static function (string $message) use (&$deletions): void {
			if (str_contains($message, ' deleted ')) {
				$deletions[] = $message;
			}
		});
		$first = null;
		$this->captureNotification($first);
		if ($by === 'an import that ends on an error') {
			$this->beforeConfigSet = function (string $key) use ($how): void {
				if ($key === 'nb_imported_files' && in_array('second-page-2.jpg', $this->downloadedFiles, true)) {
					$this->beforeConfigSet = null;
					$this->etags['/second-page-2.jpg'] = json_decode($this->configStore['onedrive_import_downloading'], true)['etag'];
					$this->sizes['/second-page-2.jpg'] = 0;
					$this->deleteRefused = $how;
					throw new \RuntimeException('the database went away');
				}
			};
			$this->runTheImportJob(1);
		} else {
			$this->killTheBatchWhileDownloading('second-page-2.jpg');
			$this->deadLocksStay = $by === 'a batch that waited for its lock';
			$this->runTheImportJob(1);
			$this->killTheBatchWhileDownloading(null);
			if ($by === 'a batch that waited for its lock') {
				$this->runTheImportJob(1);
				$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore);
				$this->lockedFiles = [];
			}
			$this->deleteRefused = $how;
			if ($by === 'the next batch' || $by === 'a batch that waited for its lock') {
				$this->runTheImportJob();
				$reason = ['away' => StorageNotAvailableException::class, 'login' => 'Unauthorized'][$how] ?? null;
				$this->assertSame($reason !== null ? 'import_onedrive_stopped' : 'import_onedrive_finished', $first['subject']);
				$this->assertSame($reason !== null ? ['OneDrive import job failed: ' . $reason, 'OneDrive import of user1 stopped: ' . $reason] : [], array_values(array_unique($this->errors)));
				$this->assertSame(1, $first['nbFailed'], json_encode($first));
			} else {
				$this->configStore['importing_onedrive'] = '0';
				if ($by === 'the clean-up of a cancelled import') {
					$this->service->importOnedriveJob('user1');
				}
			}
		}
		if ($by !== 'Start') {
			$this->assertArrayHasKey('onedrive_import_left_file', $this->configStore, 'noted for the next Start');
		}

		// still not deleted: an import into the file's folder counts it, one into another folder does not
		$this->configStore['onedrive_output_dir'] = $folder;
		$second = null;
		$this->captureNotification($second);
		$this->service->startImportOnedrive('user1');
		$this->assertNotEmpty(preg_grep('#could not delete /user1/files/OneDrive import/second-page-2.jpg, which it cut' . ($how === 'silent' ? '$' : ': \S') . '#', $warnings), implode(PHP_EOL, $warnings));
		$own = $folder === '/OneDrive import';
		$this->assertSame($own ? '1' : '0', $this->configStore['nb_failed_files']);
		$this->runTheImportJob();
		$this->assertSame([], $this->deletedFiles);
		$this->assertSame([], $deletions, 'logged once it is gone, and only then');
		$this->assertArrayHasKey('onedrive_import_left_file', $this->configStore, 'noted as long as it is there');
		$this->assertSame(!$own, in_array('/Elsewhere', $this->touchedFolders, true));
		$this->assertNotContains('', $this->touchedFolders, 'the folder of the cut file gets no date while that is there');

		// deleted at last, and downloaded again
		$this->deleteRefused = null;
		$this->configStore['onedrive_output_dir'] = '/OneDrive import';
		$this->downloadedFiles = [];
		$this->service->startImportOnedrive('user1');
		$this->assertSame('0', $this->configStore['nb_failed_files']);
		$this->runTheImportJob();
		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
		$this->assertContains('second-page-2.jpg', $this->downloadedFiles);
		$this->assertArrayNotHasKey('onedrive_import_left_file', $this->configStore);
		$this->assertContains('', $this->touchedFolders, 'the next import sets the date');
		$this->assertCount(1, $deletions);
	}

	public function testTheImportFolderIsComparedByItsPathWhileItsStorageIsAway(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->deleteRefused = 'away';
		$method = new ReflectionMethod(OnedriveStorageAPIService::class, 'writesIntoFolderOf');

		$this->assertTrue($method->invoke($this->service, 'user1', ['target' => '/user1/files/OneDrive import']));
		$this->assertFalse($method->invoke($this->service, 'user1', ['target' => '/user1/files/Another import']));
		// noted in the form the server keeps, set in another one
		$this->configStore['onedrive_output_dir'] = "/Cafe\u{301}";
		$this->configCache = null;
		$this->assertTrue($method->invoke($this->service, 'user1', ['target' => "/user1/files/Caf\u{e9}"]));
	}

	public static function storagesThatCannotBeAsked(): array {
		return [
			'away' => ['away', StorageNotAvailableException::class],
			'refuses the login' => ['login', 'Unauthorized'],
		];
	}

	#[DataProvider('storagesThatCannotBeAsked')]
	public function testAnImportEndsWithANotificationWhenItsStorageCannotBeAsked(string $why, string $reason): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->logKilledBatches();
		$notified = null;
		$this->captureNotification($notified);
		$this->deleteRefused = $why;

		$this->service->importOnedriveJob('user1');

		$this->assertSame('import_onedrive_stopped', $notified['subject'] ?? null);
		$this->assertSame('0', $this->configStore['importing_onedrive']);
		$this->assertContains('OneDrive import of user1 stopped: ' . $reason, $this->errors);
	}

	public function testAnImportFolderWithAnInvalidPathIsReplacedWithTheRoot(): void {
		$this->useStatefulConfig([]);
		$userFolder = $this->createUserFolderMock();
		// what the server throws for a path with '..'
		$userFolder->method('get')->willThrowException(new NotPermittedException());
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$this->assertSame('/', (new ReflectionMethod(OnedriveStorageAPIService::class, 'getTargetPath'))->invoke($this->service, 'user1'));
	}

	public function testAFileThatFailedIsNotTakenForTheOneAKilledBatchWasWriting(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->failingDownloads = ['second-page-2.jpg'];
		$this->killTheBatchWhileListing('me/drive/root:%2Fsub:/children');

		$this->assertSame(1, $this->runTheImportJob(1));

		$this->assertSame('1', $this->configStore['nb_failed_files']);
		$this->assertArrayNotHasKey('onedrive_import_downloading', $this->configStore);
	}

	public function testOnlyTheFolderOfACutFileThatIsStillThereGetsNoDate(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('nested.jpg');
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->deleteRefused = 'exception';

		$this->runTheImportJob();

		$this->assertSame([''], $this->touchedFolders);
		$this->deleteRefused = null;
		$this->service->startImportOnedrive('user1');
		$this->runTheImportJob();
		$this->assertSame(['/sub/nested.jpg'], $this->deletedFiles);
		$this->assertSame(['', '/sub', ''], $this->touchedFolders);
	}

	public function testABatchKilledInFoldersWithoutFilesGoesOnFromTheLastOne(): void {
		$this->emptyFolders = 5;
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$notified = null;
		$this->captureNotification($notified);
		// as if each folder took longer than that
		(new \ReflectionProperty(OnedriveStorageAPIService::class, 'positionInterval'))->setValue($this->service, 0);
		// each batch gets one folder further than the one before
		$folder = '%2Fsub';
		for ($i = 1; $i <= 4; $i++) {
			$folder .= '%2Fd' . $i;
			$this->killTheBatchWhileListing('me/drive/root:' . $folder . ':/children');
			$this->assertSame(1, $this->runTheImportJob(1));
		}
		$this->killTheBatchWhileListing(null);

		$this->runTheImportJob();

		$this->assertSame('import_onedrive_finished', $notified['subject'], json_encode($notified));
		$this->assertSame([3, 0, 0], [$notified['nbImported'], $notified['nbFailed'], $notified['nbSkipped']]);
	}

	public function testFoldersWithoutFilesDoNotSaveThePositionEachTime(): void {
		$this->emptyFolders = 20;
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$saves = 0;
		$this->beforeConfigSet = function (string $key) use (&$saves): void {
			$saves += $key === 'import_tree' ? 1 : 0;
		};

		$this->runTheImportJob();

		$this->assertSame('0', $this->configStore['importing_onedrive']);
		// the first page, the pages with a file, and one more on a machine that needs seconds for this
		$this->assertLessThanOrEqual(5, $saves);
	}

	public function testFilesOfAFinishedPageAreNotCountedAgainAfterAKill(): void {
		$this->statefulDriveWithTwoRootPages(200, ['/second-page-1.jpg', '/second-page-2.jpg']);
		$this->configStore['importing_onedrive'] = '1';
		$notified = null;
		$this->captureNotification($notified);
		$this->killTheBatchWhileListing('me/drive/root:%2Fsub:/children');
		$this->assertSame(1, $this->runTheImportJob(1));
		$this->killTheBatchWhileListing(null);

		$this->runTheImportJob();

		$this->assertSame([1, 0, 2], [$notified['nbImported'], $notified['nbFailed'], $notified['nbSkipped']], json_encode($notified));
	}

	/**
	 * A batch killed right after it counted what it did comes back to a position saved before, and counts nothing again.
	 */
	#[DataProvider('counters')]
	public function testThePositionIsSavedBeforeTheCounter(string $counter, array $alreadyThere, array $expected): void {
		$this->listedSizes = ['second-page-1.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200, $alreadyThere);
		$this->configStore['importing_onedrive'] = '1';
		$this->logKilledBatches();
		$notified = null;
		$this->captureNotification($notified);
		// killed at the write that follows the first count
		$counted = false;
		$this->beforeConfigSet = function (string $key, string $value) use (&$counted, $counter): void {
			if ($counted) {
				$this->beforeConfigSet = null;
				throw new KilledBatch();
			}
			$counted = $key === $counter && $value !== '0';
		};
		$this->assertSame(1, $this->runTheImportJob(1));

		$this->runTheImportJob();

		$this->assertSame($expected, [$notified['nbImported'], $notified['nbFailed'], $notified['nbSkipped']], json_encode($notified));
	}

	public static function counters(): array {
		return [
			'a downloaded file' => ['nb_imported_files', [], [3, 0, 0]],
			'the files of a page that were already there' => ['nb_skipped_files', ['/second-page-1.jpg', '/second-page-2.jpg'], [1, 0, 2]],
		];
	}


	public static function cutFilesTheWalkLeavesLocked(): array {
		return [
			'unlocked and unchanged by then' => ['unlocked', '/OneDrive import', 0, true],
			'unlocked and rescanned by then' => ['rescanned', '/OneDrive import', 1, false],
			'still locked' => ['locked', '/OneDrive import', 1, false],
			'unlocked and unchanged, into another folder' => ['unlocked', '/Elsewhere', 0, true],
		];
	}

	/**
	 * The walk gives up on a cut file that stays locked: the import counts it as one it could not download, and the
	 * next Start settles it again, as the file may turn out unchanged once unlocked.
	 */
	#[DataProvider('cutFilesTheWalkLeavesLocked')]
	public function testACutFileTheWalkLeavesLockedIsSettledByTheNextStart(string $state, string $folder, int $failed, bool $deleted): void {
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
		$first = null;
		$this->captureNotification($first);
		$this->runTheImportJob();
		$this->assertSame(1, $first['nbFailed'], json_encode($first));
		$this->assertSame([], $this->deletedFiles);
		$this->assertArrayHasKey('onedrive_import_left_file', $this->configStore, 'the file is noted for the next Start');
		$infos = [];
		$this->logger->method('info')->willReturnCallback(static function (string $message) use (&$infos): void {
			$infos[] = $message;
		});
		if ($state !== 'locked') {
			$this->lockedFiles = [];
			$this->deadLocksStay = false;
		}
		if ($state === 'rescanned') {
			$this->etags['/second-page-2.jpg'] = 'etag-rescanned';
			$this->sizes['/second-page-2.jpg'] = 100;
		}
		$this->configStore['onedrive_output_dir'] = $folder;
		$this->downloadedFiles = [];
		$notified = null;
		$this->captureNotification($notified);

		$this->service->startImportOnedrive('user1');
		$this->runTheImportJob();

		$this->assertSame($deleted ? ['/second-page-2.jpg'] : [], $this->deletedFiles);
		$this->assertSame($failed, $notified['nbFailed'], json_encode($notified));
		$this->assertSame(3, $notified['nbImported'] + $notified['nbSkipped'] + $notified['nbFailed'], 'the three files of the drive, once each');
		if ($folder === '/OneDrive import') {
			$this->assertSame($deleted, in_array('second-page-2.jpg', $this->downloadedFiles, true), 'downloaded again only once deleted');
		}
		$deletions = array_values(array_filter($infos, static fn (string $m): bool => str_contains($m, ' deleted ')));
		$this->assertSame($deleted ? ['OneDrive import of user1 deleted /user1/files/OneDrive import/second-page-2.jpg, which it cut'] : [], $deletions, 'logged once deleted, and only then');
		$this->assertSame($state === 'locked', isset($this->configStore['onedrive_import_left_file']), 'noted only while it is still the cut file');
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
		$this->assertSame('1', $this->configStore['nb_failed_files'], 'the new import says it did not import that file');
		$this->assertSame('["second-page-2.jpg"]', $this->configStore['failed_files']);
		$this->assertSame('["\/user1\/files\/OneDrive import\/second-page-2.jpg"]', $this->configStore['onedrive_import_counted']);

		$this->killTheBatchWhileDownloading(null);
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', [
				'nbImported' => 1,
				'nbFailed' => 1,
				'nbSkipped' => 1,
				'failedFiles' => ['second-page-2.jpg'],
				'targetPath' => '/OneDrive import',
			]);

		$this->runTheImportJob();

		$this->assertSame([], $this->deletedFiles, 'counted once, as failed, not also as already there');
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
		$this->assertArrayNotHasKey('onedrive_import_counted', $this->configStore);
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
			'a scan saw it while it was written' => [100],
			'the user wrote a smaller file of their own' => [22],
			'the user wrote a larger file of their own' => [300],
		];
	}

	#[DataProvider('changedCutFiles')]
	public function testACutFileThatChangedIsLeftAsItIsAndReportedAsFailed(int $size): void {
		$this->listedSizes = ['second-page-2.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->etags['/second-page-2.jpg'] = 'etag-after-a-change';
		$this->sizes['/second-page-2.jpg'] = $size;
		$this->killTheBatchWhileDownloading(null);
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

		$this->assertSame('0', $this->configStore['importing_onedrive']);
		$this->assertSame([], $this->deletedFiles, 'a file that changed after the import created it is never deleted');
		$this->assertCount(1, array_keys($this->downloadedFiles, 'second-page-2.jpg'), 'nor written over');
		$this->assertArrayNotHasKey('onedrive_import_left_file', $this->configStore, 'counted once, not again by the next import');
	}

	public function testACutFileFoundLockedThatChangesLaterIsReportedAsFailed(): void {
		$this->listedSizes = ['second-page-2.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		// the next batch finds the cut file locked and notes it
		$this->runTheImportJob(1);
		$this->assertSame(200, json_decode($this->configStore['onedrive_import_cut_file'], true)['expect'] ?? null, 'the note keeps the size the drive lists');
		// the dead lock expires, then a scan sees the cut file
		$this->lockedFiles = [];
		$this->etags['/second-page-2.jpg'] = 'etag-after-a-scan';
		$this->sizes['/second-page-2.jpg'] = 100;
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

		$this->assertSame([], $this->deletedFiles);
		$this->assertCount(1, array_keys($this->downloadedFiles, 'second-page-2.jpg'));
		$this->assertArrayNotHasKey('onedrive_import_cut_file', $this->configStore);
		$this->assertArrayNotHasKey('onedrive_import_left_file', $this->configStore, 'the import that wrote it counted it, the next import does not');
	}

	public function testACutFileFoundLockedAndWrittenToTheEndIsCountedAsImported(): void {
		$this->listedSizes = ['second-page-2.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		// the dead process had written it to the end, a scan saw it complete
		$this->lockedFiles = [];
		$this->etags['/second-page-2.jpg'] = 'etag-after-a-scan';
		$this->sizes['/second-page-2.jpg'] = 200;
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 3 && $p['nbFailed'] === 0 && $p['nbSkipped'] === 0));
		$sizes = [];
		$this->beforeConfigSet = static function (string $key, string $value) use (&$sizes): void {
			if ($key === 'imported_size') {
				$sizes[] = (int)$value;
			}
		};

		$this->runTheImportJob();

		$this->assertSame([], $this->deletedFiles);
		$this->assertSame(600, max($sizes), 'the 200 bytes of the complete file count too');
	}

	public function testACutFileFoundLockedIsSettledBeforeALookupCanRescanIt(): void {
		$this->listedSizes = ['second-page-2.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		// the dead lock expires; from now on looking a path up rescans the file there
		$this->lockedFiles = [];
		$this->lookupsRescan = true;
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 3 && $p['nbFailed'] === 0));

		$this->runTheImportJob();

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles, 'the cut file was deleted before the walk looked it up');
		$this->assertCount(2, array_keys($this->downloadedFiles, 'second-page-2.jpg'));
	}

	public function testACutFileWithADecomposedNameIsDeletedAndDownloadedAgain(): void {
		// é as e and a combining accent, as macOS may write it
		$name = "cafe\u{0301}.jpg";
		$this->secondPageFiles = ['second-page-1.jpg', $name];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading($name);
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 3 && $p['nbSkipped'] === 0));

		$this->runTheImportJob();

		$this->assertSame(['/' . $name], $this->deletedFiles);
		$this->assertCount(2, array_keys($this->downloadedFiles, $name));
	}

	public function testAFileWithADecomposedNameIsNotDownloadedAgainOnceGivenUp(): void {
		$name = "cafe\u{0301}.jpg";
		$this->secondPageFiles = ['second-page-1.jpg', $name];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading($name);
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 2 && $p['nbFailed'] === 1));

		$this->assertSame(3, $this->runTheImportJob());

		$this->assertCount(3, array_keys($this->downloadedFiles, $name));
	}

	public function testTheCutFileOfAFileGivenUpWhileItIsLockedIsDeletedOnceUnlocked(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->assertSame(2, $this->runTheImportJob(2));
		// the third kill leaves its lock behind
		$this->deadLocksStay = true;
		$this->assertSame(1, $this->runTheImportJob(1));
		$this->killTheBatchWhileDownloading(null);
		// the next batch gives up on the file and waits for its lock
		$this->runTheImportJob(1);
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore);
		$this->lockedFiles = [];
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

		$this->assertContains('/second-page-2.jpg', $this->deletedFiles);
		$this->assertNotContains('/second-page-2.jpg', $this->existingFiles, 'no cut file is left');
		$this->assertCount(3, array_keys($this->downloadedFiles, 'second-page-2.jpg'), 'not downloaded again after it was given up');
	}

	public function testAChangedFileThatIsAlsoGivenUpIsCountedOnce(): void {
		$this->listedSizes = ['second-page-2.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->assertSame(3, $this->runTheImportJob(3));
		// before the batch that gives up on it, the user writes the cut file
		$this->etags['/second-page-2.jpg'] = 'etag-of-the-users-file';
		$this->sizes['/second-page-2.jpg'] = 50;
		$this->killTheBatchWhileDownloading(null);
		$deletedBefore = $this->deletedFiles;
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

		$this->assertSame($deletedBefore, $this->deletedFiles, 'the user\'s file is left as it is');
		$this->assertContains('/second-page-2.jpg', $this->existingFiles);
	}

	public function testAnImportThatStopsWhileANotedCutFileIsLockedKeepsAJobUntilItIsDeleted(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore);
		// the batch that waited dies as well, and the batch after it is the third at the same point: the import stops
		$this->configStore['onedrive_import_running'] = '1';
		$this->configStore['onedrive_import_job_last_start'] = (string)(time() - 7200);
		$position = md5($this->configStore['import_tree'] . '|' . $this->configStore['nb_imported_files'] . '|');
		$this->configStore['onedrive_import_interruptions'] = json_encode(['position' => $position, 'count' => 2]);
		$queued = [];
		$this->jobList->method('scheduleAfter')->willReturnCallback(static function (string $job, int $at) use (&$queued): void {
			$queued[] = $at;
		});
		$removed = 0;
		$this->jobList->method('remove')->willReturnCallback(static function () use (&$removed): void {
			$removed++;
		});

		$this->service->importOnedriveJob('user1');

		$this->assertSame('0', $this->configStore['importing_onedrive'], 'the import stopped');
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore, 'the locked cut file keeps its note');
		$this->assertNotEmpty($queued, 'and a job that comes back for it');
		$this->assertSame(0, $removed);
		$this->assertSame([], $this->deletedFiles);

		$this->lockedFiles = [];
		$this->service->importOnedriveJob('user1');

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
		$this->assertArrayNotHasKey('onedrive_import_cut_file', $this->configStore);
		$this->assertSame('0', $this->configStore['onedrive_import_running']);
		$this->assertSame(1, $removed, 'no job is left');
	}

	/** The parameters of the last notification, with its subject. */
	private function captureNotification(?array &$notified): void {
		$this->apiService->method('sendNCNotification')->willReturnCallback(function (string $u, string $subject, array $p) use (&$notified): void {
			$notified = ['subject' => $subject] + $p;
		});
	}

	public function testACompleteNotedFileOnAPageNotWalkedAgainIsCountedOnce(): void {
		// the first file of the root's second page: no progress saved since its page began
		$this->listedSizes = ['second-page-1.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-1.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore);
		$this->lockedFiles = [];
		$this->etags['/second-page-1.jpg'] = 'etag-after-a-scan';
		$this->sizes['/second-page-1.jpg'] = 200;
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob();

		$this->assertSame([], $this->deletedFiles);
		$this->assertSame(['nbImported' => 3, 'nbFailed' => 0, 'nbSkipped' => 0], array_intersect_key($notified, ['nbImported' => 0, 'nbFailed' => 0, 'nbSkipped' => 0]));
	}

	public function testACompleteFileOfADeadBatchOnAPageNotWalkedAgainIsCountedOnce(): void {
		$this->listedSizes = ['second-page-1.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-1.jpg');
		$this->runTheImportJob(1);
		// the dead process had closed the file before it died: the server saw it complete
		$this->etags['/second-page-1.jpg'] = 'etag-after-close';
		$this->sizes['/second-page-1.jpg'] = 200;
		$this->killTheBatchWhileDownloading(null);
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob();

		$this->assertSame([], $this->deletedFiles);
		$this->assertSame(['nbImported' => 3, 'nbFailed' => 0, 'nbSkipped' => 0], array_intersect_key($notified, ['nbImported' => 0, 'nbFailed' => 0, 'nbSkipped' => 0]));
	}

	public function testAChangedNotedFileOnAPageNotWalkedAgainIsCountedOnce(): void {
		$this->listedSizes = ['second-page-1.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-1.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		$this->lockedFiles = [];
		$this->etags['/second-page-1.jpg'] = 'etag-after-a-scan';
		$this->sizes['/second-page-1.jpg'] = 100;
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob();

		$this->assertSame([], $this->deletedFiles);
		$this->assertSame(['nbImported' => 2, 'nbFailed' => 1, 'nbSkipped' => 0], array_intersect_key($notified, ['nbImported' => 0, 'nbFailed' => 0, 'nbSkipped' => 0]));
	}

	public function testStartAfterCancelWithACompleteNoteCountsTheFileOnce(): void {
		$this->listedSizes = ['second-page-2.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore);
		// cancel, the queued job finds the file still locked, then Start
		$this->configStore['importing_onedrive'] = '0';
		$this->service->importOnedriveJob('user1');
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore);
		$this->service->startImportOnedrive('user1');
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore, 'Start leaves the note to the new import');
		$this->lockedFiles = [];
		$this->etags['/second-page-2.jpg'] = 'etag-after-a-scan';
		$this->sizes['/second-page-2.jpg'] = 200;
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob();

		// the file the cancelled import brought is already there; the noted one, complete, counts as imported
		$this->assertSame(['nbImported' => 2, 'nbFailed' => 0, 'nbSkipped' => 1], array_intersect_key($notified, ['nbImported' => 0, 'nbFailed' => 0, 'nbSkipped' => 0]), 'three files on the drive, once each');
	}

	public function testAnImportThatIsOverStaysQueuedWhileItsCutFileIsSettled(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		$this->configStore['importing_onedrive'] = '0';
		$this->lockedFiles = [];
		$queued = 0;
		$removed = 0;
		$this->jobList->method('scheduleAfter')->willReturnCallback(static function () use (&$queued): void {
			$queued++;
		});
		$this->jobList->method('remove')->willReturnCallback(static function () use (&$removed): void {
			$removed++;
		});
		// the run dies right after it deleted the cut file
		$this->beforeConfigDelete = static function (string $key): void {
			if ($key === 'onedrive_import_cut_file') {
				throw new KilledBatch();
			}
		};
		$died = false;
		try {
			$this->service->importOnedriveJob('user1');
		} catch (KilledBatch) {
			$died = true;
		}
		$this->assertTrue($died, 'the run died');
		$this->assertGreaterThan(0, $queued, 'the next run was queued before the work');
		$this->assertSame(0, $removed);

		// the next run finds the dead one and finishes the clean-up
		$this->beforeConfigDelete = null;
		$this->configStore['onedrive_import_job_last_start'] = (string)(time() - 7200);
		$this->service->importOnedriveJob('user1');

		$this->assertArrayNotHasKey('onedrive_import_cut_file', $this->configStore);
		$this->assertSame('0', $this->configStore['onedrive_import_running']);
		$this->assertSame(1, $removed, 'no job is left');
	}

	public function testACutFileReachableAtTwoPathsIsFoundAtItsOwn(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		// the import folder is shared with the user as well, and that path sorts first
		$this->alsoReachableAt = '/user1/files/Shared with me/OneDrive import';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 3 && $p['nbSkipped'] === 0));

		$this->runTheImportJob();

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
		$this->assertCount(2, array_keys($this->downloadedFiles, 'second-page-2.jpg'));
	}

	public function testTheSettleReadsTheFileBeforeTheUserFolderIsLookedUp(): void {
		$this->listedSizes = ['second-page-2.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		// the dead lock expires; from now on looking the user folder up rescans the files in it, as when the import
		// folder is the user's root
		$this->lockedFiles = [];
		$this->userFolderLookupsRescan = true;
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 3 && $p['nbFailed'] === 0));

		$this->runTheImportJob();

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
	}

	public function testStartSettlesTheCutFileBeforeItLooksItsFolderUp(): void {
		$this->listedSizes = ['second-page-2.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		// cancelled; from now on a lookup of the import folder rescans the files in it
		$this->configStore['importing_onedrive'] = '0';
		$this->lookupsRescan = true;

		$this->service->startImportOnedrive('user1');

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles, 'the cut file was deleted before Start looked the folder up');
		$this->assertSame('0', $this->configStore['nb_failed_files']);
	}

	public function testTheCleanUpOfAnImportThatIsOverLeavesTheJobOfAnImportStartedMeanwhile(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		$this->configStore['importing_onedrive'] = '0';
		$this->lockedFiles = [];
		$removed = 0;
		$this->jobList->method('remove')->willReturnCallback(static function () use (&$removed): void {
			$removed++;
		});
		// the user starts a new import while the clean-up run settles the cut file
		$this->beforeConfigDelete = function (string $key): void {
			if ($key === 'onedrive_import_cut_file') {
				$this->configStore['importing_onedrive'] = '1';
			}
		};

		$this->service->importOnedriveJob('user1');

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
		$this->assertSame(0, $removed, 'the new import keeps its job');
	}

	public static function foldersOtherThanTheCutFiles(): array {
		return [
			'another folder' => ['/Elsewhere'],
			'the root' => ['/'],
			'a folder shared with the user, which the import replaces with the root' => ['/Shared'],
		];
	}

	#[DataProvider('foldersOtherThanTheCutFiles')]
	public function testStartLeavesAChangedCutFileInAnotherFolderOutOfTheNewImport(string $folder): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		// the server rescans the cut file once the dead lock is gone; the user cancels and starts into another folder
		$this->etags['/second-page-2.jpg'] = 'etag-rescanned';
		$this->sizes['/second-page-2.jpg'] = 100;
		$this->configStore['importing_onedrive'] = '0';
		$this->configStore['onedrive_output_dir'] = $folder;
		$this->auditLogger->expects($this->once())->method('log')
			->with($this->anything(), $this->anything(), $this->callback(static fn (array $values) => $values['target_path'] === $folder));

		$this->service->startImportOnedrive('user1');

		$this->assertSame('1', $this->configStore['importing_onedrive']);
		$this->assertSame([], $this->deletedFiles, 'the changed file is left as it is');
		$this->assertSame('0', $this->configStore['nb_failed_files'], 'the new import does not write into its folder and does not count it');
		$this->assertArrayNotHasKey('failed_files', $this->configStore);
	}

	public function testStartCountsAChangedCutFileInItsOwnFolderOnce(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->etags['/second-page-2.jpg'] = 'etag-rescanned';
		$this->sizes['/second-page-2.jpg'] = 100;
		$this->configStore['importing_onedrive'] = '0';
		$notified = null;
		$this->captureNotification($notified);

		$this->service->startImportOnedrive('user1');
		$this->runTheImportJob();

		$this->assertSame([], $this->deletedFiles, 'the changed file is left as it is');
		// the first file was there before the new import, the second is the changed one, the third is new
		$this->assertSame(['subject' => 'import_onedrive_finished', 'nbImported' => 1, 'nbFailed' => 1, 'nbSkipped' => 1, 'failedFiles' => ['second-page-2.jpg']], array_intersect_key($notified, array_flip(['subject', 'nbImported', 'nbFailed', 'nbSkipped', 'failedFiles'])));
	}

	public function testStartMarksItsImportAndQueuesItsJobUnderTheClaim(): void {
		$this->useStatefulConfig([]);
		$folder = $this->createMock(Folder::class);
		$folder->method('getType')->willReturn(FileInfo::TYPE_FOLDER);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('get')->willReturn($folder);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$held = [];
		$this->beforeConfigSet = function (string $key, string $value) use (&$held): void {
			if ($key === 'importing_onedrive') {
				$held['in progress'] = $this->claimHeld;
			}
		};
		$this->jobList->method('add')->willReturnCallback(function () use (&$held): void {
			$held['job'] = $this->claimHeld;
		});

		$this->service->startImportOnedrive('user1');

		$this->assertSame(['in progress' => true, 'job' => true], $held);
		$this->assertFalse($this->claimHeld, 'the claim is released');
	}

	public function testStartHoldsOneClaimFromTheSettleUntilItsJobIsQueued(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->configStore['importing_onedrive'] = '0';
		$this->claimsTaken = 0;
		$this->claimHeldAtDelete = [];
		$held = [];
		$this->jobList->method('add')->willReturnCallback(function () use (&$held): void {
			$held[] = $this->claimHeld;
		});

		$this->service->startImportOnedrive('user1');

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
		$this->assertSame([true], $this->claimHeldAtDelete, 'the cut file is settled under the claim');
		$this->assertSame([true], $held, 'and the job queued under it');
		$this->assertSame(1, $this->claimsTaken, 'taken once, so no other process can come in between');
		$this->assertFalse($this->claimHeld);
	}

	public function testStartFindsAnImportStartedMeanwhileUnderTheClaimAndChangesNothing(): void {
		$this->useStatefulConfig(['importing_onedrive' => '0', 'nb_imported_files' => '0']);
		$userFolder = $this->createUserFolderMock();
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		// another request started an import after this one read the flag, and has imported files since
		$this->onClaim = function (): void {
			$this->configStore['importing_onedrive'] = '1';
			$this->configStore['nb_imported_files'] = '5';
		};
		$this->jobList->expects($this->never())->method('add');
		$this->auditLogger->expects($this->never())->method('log');

		$this->assertSame(['targetPath' => '/OneDrive import'], $this->service->startImportOnedrive('user1'));
		$this->assertSame('5', $this->configStore['nb_imported_files'], 'the counters of the running import stay');
	}

	public function testAnImportThatCannotGoOnSettlesANotedCutFileBeforeItLooksItsFolderUp(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore);
		// the batch that waited dies as well, and the batch after it is the third at the same point: the import stops;
		// meanwhile the dead lock expired, and from now on a lookup of the import folder rescans the files in it
		$this->configStore['onedrive_import_running'] = '1';
		$this->configStore['onedrive_import_job_last_start'] = (string)(time() - 7200);
		$position = md5($this->configStore['import_tree'] . '|' . $this->configStore['nb_imported_files'] . '|');
		$this->configStore['onedrive_import_interruptions'] = json_encode(['position' => $position, 'count' => 2]);
		$this->lockedFiles = [];
		$this->lookupsRescan = true;

		$this->service->importOnedriveJob('user1');

		$this->assertSame('0', $this->configStore['importing_onedrive'], 'the import stopped');
		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles, 'the cut file was deleted before the folder was looked up');
		$this->assertArrayNotHasKey('onedrive_import_cut_file', $this->configStore);
	}

	public static function notedCutFilesAfterAKill(): array {
		return [
			'changed since' => [100],
			'written to the end' => [200],
		];
	}

	#[DataProvider('notedCutFilesAfterAKill')]
	public function testANewImportIntoAnotherFolderLeavesTheNotedCutFileOfTheOldOneOut(int $size): void {
		$this->listedSizes = ['second-page-2.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore);
		// cancelled while the cut file is still locked, then started into another folder
		$this->configStore['importing_onedrive'] = '0';
		$this->service->importOnedriveJob('user1');
		$this->configStore['onedrive_output_dir'] = '/Elsewhere';
		$this->service->startImportOnedrive('user1');
		// the dead lock expires; the server rescanned the file, or the dead process had written it to the end
		$this->lockedFiles = [];
		$this->etags['/second-page-2.jpg'] = 'etag-after-a-scan';
		$this->sizes['/second-page-2.jpg'] = $size;
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob();

		$this->assertSame(0, $notified['nbFailed'], json_encode($notified));
		$this->assertSame(3, $notified['nbImported'] + $notified['nbSkipped'], 'the three files of the drive, once each: ' . json_encode($notified));
	}

	public static function foldersTheImportWritesInto(): array {
		return [
			'the folder of the file' => ['/user1/files/OneDrive import', '/OneDrive import', true],
			'another folder' => ['/user1/files/OneDrive import', '/Elsewhere', false],
			'the root, above the folder of the file' => ['/user1/files/OneDrive import', '/', false],
			'a shared folder, replaced with the root' => ['/user1/files/OneDrive import', '/Shared', false],
			'the root, the folder of the file' => ['/user1/files', '/', true],
			'a shared folder, replaced with the root, the folder of the file' => ['/user1/files', '/Shared', true],
			'no folder noted' => [null, '/Elsewhere', true],
		];
	}

	#[DataProvider('foldersTheImportWritesInto')]
	public function testAnImportMeetsACutFileOnlyInTheFolderItWasWrittenInto(?string $target, string $setting, bool $meets): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['onedrive_output_dir'] = $setting;
		$method = new ReflectionMethod(OnedriveStorageAPIService::class, 'writesIntoFolderOf');

		$this->assertSame($meets, $method->invoke($this->service, 'user1', ['path' => '/user1/files/OneDrive import/a.jpg'] + ($target === null ? [] : ['target' => $target])));
	}

	public function testTheCleanUpLeavesTheJobWhileStartHoldsTheClaim(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		$this->configStore['importing_onedrive'] = '0';
		$this->lockedFiles = [];
		$removed = 0;
		$this->jobList->method('remove')->willReturnCallback(static function () use (&$removed): void {
			$removed++;
		});
		// the user presses Start while the clean-up run settles the cut file: Start holds the claim from here on
		$this->beforeConfigSet = function (string $key, string $value): void {
			if ($key === 'onedrive_import_running' && $value === '0') {
				$this->claimBusy = true;
			}
		};

		$this->service->importOnedriveJob('user1');

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
		$this->assertSame(0, $removed, 'the job is left to the import Start may be queueing');

		// a later run finds no import in progress and nothing to settle
		$this->beforeConfigSet = null;
		$this->claimBusy = false;
		$this->configStore['onedrive_import_running'] = '1';
		$this->configStore['onedrive_import_job_last_start'] = (string)(time() - 7200);
		$this->service->importOnedriveJob('user1');

		$this->assertSame(1, $removed);
	}

	public function testAJobReadsTheBatchAgainOnceItHasTheClaim(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		// another cron process starts a batch after this run's first look, and releases the claim before this run gets it
		$this->onClaim = function (): void {
			$this->onClaim = null;
			$this->configStore['onedrive_import_running'] = '1';
			$this->configStore['onedrive_import_job_last_start'] = (string)time();
			$this->configStore['onedrive_import_job_heartbeat'] = (string)time();
			$this->configStore['onedrive_import_job_process'] = '{"pid":4242}';
		};
		$this->batchProcess->method('isGone')->willReturn(false);
		$scheduled = 0;
		$this->jobList->method('scheduleAfter')->willReturnCallback(static function () use (&$scheduled): void {
			$scheduled++;
		});

		$this->service->importOnedriveJob('user1');

		$this->assertSame([], $this->downloadedFiles, 'no second batch');
		$this->assertSame(1, $scheduled, 'it looks again later');
		$this->assertSame('{"pid":4242}', $this->configStore['onedrive_import_job_process']);
	}

	public function testAnImportThatStopsCountsANotedCutFileThatChanged(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore);
		// the batch that waited dies as well, and the batch after it is the third at the same point: the import stops;
		// meanwhile the dead lock expired, and the user wrote to the cut file
		$this->configStore['onedrive_import_running'] = '1';
		$this->configStore['onedrive_import_job_last_start'] = (string)(time() - 7200);
		$position = md5($this->configStore['import_tree'] . '|' . $this->configStore['nb_imported_files'] . '|');
		$this->configStore['onedrive_import_interruptions'] = json_encode(['position' => $position, 'count' => 2]);
		$this->lockedFiles = [];
		$this->etags['/second-page-2.jpg'] = 'etag-of-the-users-write';
		$this->sizes['/second-page-2.jpg'] = 50;
		$notified = null;
		$this->captureNotification($notified);

		$this->service->importOnedriveJob('user1');

		$this->assertSame([], $this->deletedFiles);
		$this->assertSame(['subject' => 'import_onedrive_stopped', 'nbFailed' => 1], array_intersect_key($notified, ['subject' => 0, 'nbFailed' => 0]));
	}

	public static function rootFoldersOfANewImport(): array {
		return [
			'the root, noted while locked' => ['/', true],
			'the root, taken over' => ['/', false],
			'a shared folder, replaced with the root, noted while locked' => ['/Shared', true],
			'a shared folder, replaced with the root, taken over' => ['/Shared', false],
		];
	}

	#[DataProvider('rootFoldersOfANewImport')]
	public function testANewImportIntoTheRootLeavesAChangedCutFileOfTheOldFolderOut(string $folder, bool $noted): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = $noted;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		if ($noted) {
			// noted while locked, cancelled, the clean-up run waits for the lock
			$this->runTheImportJob(1);
			$this->configStore['importing_onedrive'] = '0';
			$this->service->importOnedriveJob('user1');
		} else {
			// cron runs in another container: Start cannot tell the batch dead and leaves its file to the new import
			$this->configStore['onedrive_import_job_last_start'] = (string)time();
			$this->configStore['importing_onedrive'] = '0';
		}
		$this->configStore['onedrive_output_dir'] = $folder;
		$this->service->startImportOnedrive('user1');
		// the dead lock expires, the server rescans the cut file; the next batch settles it, and dies in its first listing
		$this->lockedFiles = [];
		$this->etags['/second-page-2.jpg'] = 'etag-rescanned';
		$this->sizes['/second-page-2.jpg'] = 100;
		$this->configStore['onedrive_import_job_last_start'] = (string)(time() - 7200);
		$this->killTheBatchWhileListing('me/drive/root/children');

		$this->runTheImportJob(1);

		$this->assertArrayNotHasKey('onedrive_import_cut_file', $this->configStore, 'the batch settled the file');
		$this->assertArrayNotHasKey('onedrive_import_downloading', $this->configStore);
		$this->assertSame([], $this->deletedFiles, 'the changed file is left as it is');
		$this->assertSame('0', $this->configStore['nb_failed_files'], 'an import into the root does not meet it');
		$this->assertArrayNotHasKey('onedrive_import_left_file', $this->configStore, 'nor does it note a changed file');
	}

	public function testStartWaitsAMomentForAClaimHeldByAnotherRequest(): void {
		$this->useStatefulConfig([]);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(false);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		// a double click: the first request holds the claim for a few tenths of a second
		$this->claimBusyFor = 3;
		$this->jobList->expects($this->once())->method('add');

		$this->assertSame(['targetPath' => '/OneDrive import'], $this->service->startImportOnedrive('user1'));
		$this->assertSame('1', $this->configStore['importing_onedrive']);
	}

	public function testAStartThatDiesHalfWayLeavesNoImportInProgress(): void {
		$this->useStatefulConfig(['import_tree' => '{"/sub":"todo"}', 'onedrive_import_counted' => '["/user1/files/OneDrive import/x.jpg"]']);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(false);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$this->beforeConfigDelete = static function (string $key): void {
			if ($key === 'import_tree') {
				throw new KilledBatch();
			}
		};

		try {
			$this->service->startImportOnedrive('user1');
		} catch (KilledBatch) {
		}

		$this->assertNotSame('1', $this->configStore['importing_onedrive'] ?? '0', 'no import goes on with the tree of the previous one');
		$this->assertSame('{"/sub":"todo"}', $this->configStore['import_tree']);
	}

	public static function cutFilesTheCleanUpLeaves(): array {
		return [
			'marked, into its folder' => [false, '/OneDrive import', 1],
			'marked, into another folder' => [false, '/Elsewhere', 0],
			'noted while locked, into its folder' => [true, '/OneDrive import', 1],
			'noted while locked, into another folder' => [true, '/Elsewhere', 0],
			'marked, locked for good, into its folder' => [false, '/OneDrive import', 1, 'stays'],
			'noted while locked, locked for good, into its folder' => [true, '/OneDrive import', 1, 'stays'],
			'marked, locked, unlocked and rescanned before Start' => [false, '/OneDrive import', 1, 'rescanned'],
			'noted while locked, locked, unlocked and rescanned before Start' => [true, '/OneDrive import', 1, 'rescanned'],
			'marked, locked, unlocked before Start' => [false, '/OneDrive import', 0, 'gone'],
			'noted while locked, locked, unlocked before Start' => [true, '/OneDrive import', 0, 'gone'],
			'marked, locked, unlocked before a Start whose lookups rescan' => [false, '/OneDrive import', 0, 'gone, lookups rescan'],
		];
	}

	#[DataProvider('cutFilesTheCleanUpLeaves')]
	public function testTheNextStartSettlesACutFileTheCleanUpLeaves(bool $noted, string $folder, int $failed, ?string $lock = null): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = $noted;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		if ($noted) {
			$this->runTheImportJob(1);
			$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore);
		}
		$this->configStore['importing_onedrive'] = '0';
		if ($lock !== null) {
			// cancelled; the lock of the cut file outlives the wait for it
			$this->deadLocksStay = true;
			$this->lockedFiles = ['/second-page-2.jpg'];
			$key = $noted ? 'onedrive_import_cut_file' : 'onedrive_import_downloading';
			$this->configStore[$key] = (string)json_encode(['since' => time() - 3600 - 900 - 10] + json_decode($this->configStore[$key], true));
		} else {
			// cancelled; the dead lock expires and the server rescans the cut file before the clean-up run gets to it
			$this->lockedFiles = [];
			$this->etags['/second-page-2.jpg'] = 'etag-rescanned';
			$this->sizes['/second-page-2.jpg'] = 100;
		}
		$this->service->importOnedriveJob('user1');
		$this->assertArrayNotHasKey('onedrive_import_downloading', $this->configStore, 'the clean-up settled it');
		$this->assertArrayNotHasKey('onedrive_import_cut_file', $this->configStore);
		if ($lock !== null && $lock !== 'stays') {
			// the lock goes before Start; a lookup may rescan the cut file, which the dead process wrote in part
			$this->lockedFiles = [];
			if ($lock === 'rescanned') {
				$this->etags['/second-page-2.jpg'] = 'etag-rescanned';
				$this->sizes['/second-page-2.jpg'] = 100;
			}
			// Start settles the file again before it looks its folder up
			$this->lookupsRescan = $lock === 'gone, lookups rescan';
		}
		$this->configStore['onedrive_output_dir'] = $folder;
		$notified = null;
		$this->captureNotification($notified);

		$this->service->startImportOnedrive('user1');
		$this->runTheImportJob();

		$this->assertSame(str_starts_with((string)$lock, 'gone') ? ['/second-page-2.jpg'] : [], $this->deletedFiles, 'only a cut file that did not change is deleted');
		$this->assertSame($failed, $notified['nbFailed'], json_encode($notified));
		$this->assertSame(3, $notified['nbImported'] + $notified['nbSkipped'] + $notified['nbFailed'], 'the three files of the drive, once each');
		$this->assertSame($lock === 'stays', isset($this->configStore['onedrive_import_left_file']), 'noted only while it is still the cut file');
	}

	public function testAChangedCutFileOfAStartThatDiesAfterItsSettleIsCountedByTheNextStart(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		// cancelled, the server rescans the cut file, the user starts again at once: Start dies right after its settle
		$this->configStore['importing_onedrive'] = '0';
		$this->etags['/second-page-2.jpg'] = 'etag-rescanned';
		$this->sizes['/second-page-2.jpg'] = 100;
		$this->beforeConfigSet = static function (string $key, string $value): void {
			if ($key === 'onedrive_import_running' && $value === '0') {
				throw new KilledBatch();
			}
		};
		$died = false;
		try {
			$this->service->startImportOnedrive('user1');
		} catch (KilledBatch) {
			$died = true;
		}
		$this->assertTrue($died);
		$this->beforeConfigSet = null;
		$this->assertNotSame('1', $this->configStore['importing_onedrive']);
		$notified = null;
		$this->captureNotification($notified);

		// once the claim of the dead Start expired
		$this->service->startImportOnedrive('user1');
		$this->runTheImportJob();

		$this->assertSame(['nbImported' => 1, 'nbFailed' => 1, 'nbSkipped' => 1], array_intersect_key($notified, ['nbImported' => 0, 'nbFailed' => 0, 'nbSkipped' => 0]));
	}

	public static function whatTheUserDoesAfterTheCleanUp(): array {
		return [
			'deletes the cut file' => ['file', ['nbImported' => 2, 'nbFailed' => 0, 'nbSkipped' => 1]],
			'deletes the import folder' => ['folder', ['nbImported' => 3, 'nbFailed' => 0, 'nbSkipped' => 0]],
			'puts the complete file there' => ['replace', ['nbImported' => 1, 'nbFailed' => 0, 'nbSkipped' => 2]],
			'moves the cut file into a folder of its own' => ['move', ['nbImported' => 2, 'nbFailed' => 0, 'nbSkipped' => 1]],
			'nothing' => ['nothing', ['nbImported' => 1, 'nbFailed' => 1, 'nbSkipped' => 1]],
		];
	}

	#[DataProvider('whatTheUserDoesAfterTheCleanUp')]
	public function testANoteOfALeftFileCountsOnlyWhileTheFileIsAsItWasLeft(string $action, array $counts): void {
		$this->listedSizes = ['second-page-2.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		// cancelled, rescanned once the dead lock expired, settled and noted by the clean-up run
		$this->configStore['importing_onedrive'] = '0';
		$this->etags['/second-page-2.jpg'] = 'etag-rescanned';
		$this->sizes['/second-page-2.jpg'] = 100;
		$this->service->importOnedriveJob('user1');
		$this->assertArrayHasKey('onedrive_import_left_file', $this->configStore);
		if ($action === 'file') {
			$this->existingFiles = array_values(array_diff($this->existingFiles, ['/second-page-2.jpg']));
		} elseif ($action === 'folder') {
			$this->existingFiles = [];
		} elseif ($action === 'replace') {
			$this->etags['/second-page-2.jpg'] = 'etag-of-the-users-copy';
			$this->sizes['/second-page-2.jpg'] = 200;
		} elseif ($action === 'move') {
			$id = (int)array_search('/second-page-2.jpg', $this->fileIds, true);
			$this->fileIds[$id] = '/kept/second-page-2.jpg';
			$this->etags['/kept/second-page-2.jpg'] = $this->etags['/second-page-2.jpg'];
			$this->existingFiles = array_values(array_diff($this->existingFiles, ['/second-page-2.jpg']));
			$this->existingFiles[] = '/kept/second-page-2.jpg';
		}
		$notified = null;
		$this->captureNotification($notified);

		$this->service->startImportOnedrive('user1');
		$this->runTheImportJob();

		$this->assertSame($counts, array_intersect_key($notified, $counts), json_encode($notified));
		$this->assertContains('/second-page-2.jpg', $this->existingFiles, 'the file of the drive is there');
	}

	public function testAnImportThatEndsOnAnErrorNotesAChangedFileItWasWriting(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		// the database fails while the batch counts the file it wrote, which the server sees only half written
		$this->beforeConfigSet = function (string $key): void {
			if ($key === 'nb_imported_files' && in_array('second-page-2.jpg', $this->downloadedFiles, true)) {
				$this->beforeConfigSet = null;
				$this->etags['/second-page-2.jpg'] = 'etag-half-written';
				$this->sizes['/second-page-2.jpg'] = 100;
				throw new \RuntimeException('the database went away');
			}
		};

		$this->runTheImportJob(1);

		$this->assertSame('0', $this->configStore['importing_onedrive'], 'the import stopped');
		$this->assertSame([], $this->deletedFiles, 'the changed file is left as it is');
		$this->assertSame('/user1/files/OneDrive import/second-page-2.jpg', json_decode($this->configStore['onedrive_import_left_file'] ?? '{}', true)['path'] ?? null);

		$this->service->startImportOnedrive('user1');

		$this->assertSame('1', $this->configStore['nb_failed_files'], 'the next import into the folder counts it');
	}

	public static function filesAnImportThatEndsOnAnErrorLeaves(): array {
		return [
			'locked, rescanned once unlocked' => [true, 1],
			'locked, unlocked unchanged' => [false, 0],
		];
	}

	#[DataProvider('filesAnImportThatEndsOnAnErrorLeaves')]
	public function testAnImportThatEndsOnAnErrorNotesALockedFileItWasWriting(bool $rescanned, int $failed): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		// the database fails while the batch counts the file it wrote, which someone holds locked
		$this->beforeConfigSet = function (string $key): void {
			if ($key === 'nb_imported_files' && in_array('second-page-2.jpg', $this->downloadedFiles, true)) {
				$this->beforeConfigSet = null;
				$this->lockedFiles[] = '/second-page-2.jpg';
				$this->etags['/second-page-2.jpg'] = $this->configStore['onedrive_import_downloading'] !== null ? json_decode($this->configStore['onedrive_import_downloading'], true)['etag'] : '';
				$this->sizes['/second-page-2.jpg'] = 0;
				throw new \RuntimeException('the database went away');
			}
		};
		$this->runTheImportJob(1);
		$this->assertArrayHasKey('onedrive_import_left_file', $this->configStore);
		// the lock goes before the next Start
		$this->lockedFiles = [];
		if ($rescanned) {
			$this->etags['/second-page-2.jpg'] = 'etag-rescanned';
			$this->sizes['/second-page-2.jpg'] = 100;
		}

		$this->service->startImportOnedrive('user1');

		$this->assertSame((string)$failed, $this->configStore['nb_failed_files']);
		$this->assertSame($rescanned ? [] : ['/second-page-2.jpg'], $this->deletedFiles, 'a cut file that did not change is deleted');
	}

	public function testACutFileIsJudgedByTheFolderTheImportWroteItIn(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->assertSame('/user1/files/OneDrive import', json_decode($this->configStore['onedrive_import_downloading'], true)['target'] ?? null);
		// the user chooses another import folder before the next batch
		$this->configStore['onedrive_output_dir'] = '/Elsewhere';

		$this->runTheImportJob(1);

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles, 'the cut file in the folder the import wrote into is deleted');
	}

	public function testAFileCountedAlreadyIsNotCountedAgainWhenItsNoteFindsItComplete(): void {
		$this->listedSizes = ['second-page-2.jpg' => 200];
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		// counted once already, as a file the import gave up on
		$this->configStore['onedrive_import_counted'] = json_encode(['/user1/files/OneDrive import/second-page-2.jpg']);
		$this->configStore['nb_failed_files'] = '1';
		$this->lockedFiles = [];
		$this->etags['/second-page-2.jpg'] = 'etag-after-a-scan';
		$this->sizes['/second-page-2.jpg'] = 200;
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob();

		$this->assertSame(3, $notified['nbImported'] + $notified['nbSkipped'] + $notified['nbFailed'], 'three files on the drive: ' . json_encode($notified));
	}

	public function testCancellingWhileTheImportWaitsForALockedCutFileDeletesItOnceUnlocked(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore, 'the walk waits for the locked cut file');
		$this->assertSame('0', $this->configStore['onedrive_import_running'], 'between two looks no batch runs');
		// what the settings page sends
		$this->configStore['importing_onedrive'] = '0';
		$this->apiService->expects($this->never())->method('sendNCNotification');

		$this->service->importOnedriveJob('user1');

		$this->assertSame([], $this->deletedFiles, 'still locked');
		$this->assertArrayHasKey('onedrive_import_cut_file', $this->configStore);

		$this->lockedFiles = [];
		$this->service->importOnedriveJob('user1');

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
		$this->assertArrayNotHasKey('onedrive_import_cut_file', $this->configStore);
		$this->assertSame('0', $this->configStore['onedrive_import_running']);
		$this->assertSame(['second-page-1.jpg', 'second-page-2.jpg'], $this->downloadedFiles, 'nothing else downloaded');
	}

	public function testStartingWhileTheBatchCannotBeToldDeadKeepsItsCountersOutOfTheNewImport(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		// cron runs in another container: this process cannot see that the batch is gone, and it showed life just now
		$this->configStore['onedrive_import_job_last_start'] = (string)time();
		$this->configStore['onedrive_import_job_heartbeat'] = (string)time();
		$this->configStore['importing_onedrive'] = '0';

		$this->service->startImportOnedrive('user1');

		$this->assertSame([], $this->deletedFiles, 'a batch that may be alive is left alone');
		$this->assertSame('1', $this->configStore['onedrive_import_running']);
		$unfinished = json_decode($this->configStore['onedrive_import_downloading'], true);
		$this->assertSame('/user1/files/OneDrive import/second-page-2.jpg', $unfinished['path']);
		$this->assertArrayNotHasKey('nb', $unfinished, 'the counters of the previous import are dropped');
		$this->assertArrayNotHasKey('size', $unfinished);

		// cron finds the batch dead an hour later
		$this->configStore['onedrive_import_job_last_start'] = (string)(time() - 7200);
		$this->configStore['onedrive_import_job_heartbeat'] = (string)(time() - 7200);
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 2 && $p['nbSkipped'] === 1 && $p['nbFailed'] === 0));

		$this->runTheImportJob();

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
	}

	public function testANewImportIntoAnotherFolderLeavesAChangedFileOfABatchItTakesOverOut(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		// cron runs in another container: Start cannot see that the batch is gone, and leaves its file to the new import
		$this->configStore['onedrive_import_job_last_start'] = (string)time();
		$this->configStore['onedrive_import_job_heartbeat'] = (string)time();
		$this->configStore['importing_onedrive'] = '0';
		$this->configStore['onedrive_output_dir'] = '/Elsewhere';
		$this->service->startImportOnedrive('user1');
		// the server rescans the cut file; cron finds the batch dead an hour later
		$this->etags['/second-page-2.jpg'] = 'etag-rescanned';
		$this->sizes['/second-page-2.jpg'] = 100;
		$this->configStore['onedrive_import_job_last_start'] = (string)(time() - 7200);
		$this->configStore['onedrive_import_job_heartbeat'] = (string)(time() - 7200);
		$notified = null;
		$this->captureNotification($notified);

		$this->runTheImportJob();

		$this->assertSame([], $this->deletedFiles, 'the changed file is left as it is');
		$this->assertSame(['nbImported' => 3, 'nbFailed' => 0, 'nbSkipped' => 0], array_intersect_key($notified, ['nbImported' => 0, 'nbFailed' => 0, 'nbSkipped' => 0]), 'the three files of the drive, in the new folder');
	}

	public function testTheFinishedImportDeletesACutFileItDidNotReach(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		// the file is no longer on the drive, and the dead lock expired
		$this->secondPageFiles = ['second-page-1.jpg'];
		$this->lockedFiles = [];
		$this->apiService->expects($this->once())
			->method('sendNCNotification')
			->with('user1', 'import_onedrive_finished', $this->callback(static fn (array $p) => $p['nbImported'] === 2 && $p['nbFailed'] === 0));

		$this->runTheImportJob();

		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles);
		$this->assertArrayNotHasKey('onedrive_import_cut_file', $this->configStore);
	}

	public function testAnImportThatStopsOnAnErrorDeletesACutFileItDidNotReach(): void {
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->killTheBatchWhileDownloading(null);
		$this->runTheImportJob(1);
		$this->lockedFiles = [];
		$this->driveAnswersError = true;
		$this->apiService->expects($this->once())->method('sendNCNotification')->with('user1', 'import_onedrive_stopped', $this->anything());

		$this->runTheImportJob();

		$this->assertSame('0', $this->configStore['importing_onedrive']);
		$this->assertSame(['/second-page-2.jpg'], $this->deletedFiles, 'no cut file is left behind');
		$this->assertArrayNotHasKey('onedrive_import_cut_file', $this->configStore);
	}

	public static function lockTimeouts(): array {
		return [
			// a quarter of an hour is added to each
			'the default, an hour' => [null, 3000, 4501],
			'two minutes, set by the admin' => [120, 1000, 1021],
		];
	}

	#[DataProvider('lockTimeouts')]
	public function testACancelledImportWaitsForTheServersLockTimeout(?int $ttl, int $waits, int $over): void {
		$this->config->method('getSystemValueInt')->willReturnCallback(
			static fn (string $key, int $default = 0): int => $key === 'filelocking.ttl' ? $ttl ?? $default : $default
		);
		$this->statefulDriveWithTwoRootPages(200);
		$this->configStore['importing_onedrive'] = '1';
		$this->killTheBatchWhileDownloading('second-page-2.jpg');
		$this->deadLocksStay = true;
		$this->runTheImportJob(1);
		$this->configStore['importing_onedrive'] = '0';
		$unfinished = json_decode($this->configStore['onedrive_import_downloading'], true);
		$unfinished['since'] = time() - $waits;
		$this->configStore['onedrive_import_downloading'] = json_encode($unfinished);

		$this->service->importOnedriveJob('user1');

		$this->assertArrayHasKey('onedrive_import_downloading', $this->configStore, 'it still waits');
		$this->assertSame('1', $this->configStore['onedrive_import_running']);

		$unfinished['since'] = time() - $over;
		$this->configStore['onedrive_import_downloading'] = json_encode($unfinished);
		$this->service->importOnedriveJob('user1');

		$this->assertSame([], $this->deletedFiles, 'a lock that outlives any dead process is someone else\'s');
		$this->assertArrayNotHasKey('onedrive_import_downloading', $this->configStore);
		$this->assertSame('0', $this->configStore['onedrive_import_running']);
	}

	public function testAJobThatCannotTakeTheClaimLooksAgainLater(): void {
		$this->useStatefulConfig([
			'importing_onedrive' => '1',
			'onedrive_import_running' => '1',
			'onedrive_import_job_last_start' => (string)(time() - 7200),
		]);
		$this->claimBusy = true;
		$this->apiService->expects($this->never())->method('request');
		$this->jobList->expects($this->once())->method('scheduleAfter');

		$this->service->importOnedriveJob('user1');

		$this->assertSame((string)(time() - 7200), $this->configStore['onedrive_import_job_last_start'], 'the dead batch is left to the process that holds the claim');
	}

	public function testABatchSaysItIsAliveWhileADownloadGoesOn(): void {
		$this->useStatefulConfig(['importing_onedrive' => '1']);
		// a timeout of 4 seconds: the batch says it is alive every second
		$this->appConfig->method('getAppValueString')->willReturnCallback(
			static fn (string $key, string $default = '', bool $lazy = false) => $key === 'import_job_timeout' ? '4' : $default
		);
		$this->apiService->method('request')->willReturnCallback(static function (string $userId, string $endPoint) {
			if ($endPoint === 'me/drive') {
				return ['quota' => ['used' => 1000]];
			}
			if ($endPoint === 'me/drive/root/children') {
				return ['value' => [['name' => 'big.bin', 'id' => 'id-big', 'file' => [], 'size' => 10, '@microsoft.graph.downloadUrl' => 'https://dl.example.org/big.bin']]];
			}
			return [];
		});
		$seen = [];
		$start = null;
		$this->apiService->method('fileRequest')->willReturnCallback(function (string $url, $resource, ?callable $onProgress = null) use (&$seen, &$start) {
			$start = $this->configStore['onedrive_import_job_last_start'] ?? null;
			// a download of almost two seconds, which reports its progress as curl does
			for ($i = 0; $i < 3; $i++) {
				usleep(600000);
				if ($onProgress !== null) {
					$onProgress();
				}
				$seen[] = $this->configStore['onedrive_import_job_heartbeat'] ?? null;
			}
			return ['success' => true];
		});
		$target = $this->createMock(Folder::class);
		$target->method('nodeExists')->willReturnCallback(static fn (string $name) => $name === '');
		$target->method('get')->willReturnSelf();
		$target->method('newFile')->willReturn($this->file);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('get')->willReturn($target);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$this->service->importOnedriveJob('user1');

		$this->assertCount(3, $seen, 'the file was downloaded');
		$this->assertNotNull(end($seen), 'the batch said it is alive while the download went on');
		$this->assertGreaterThan((int)$start, (int)end($seen));
	}

	public static function markedFilesThatAreNotTheImports(): array {
		return [
			'outside the target folder' => ['/user1/files/Elsewhere/a.jpg', '/user1/files/Elsewhere/a.jpg'],
			'moved away since' => ['/user1/files/OneDrive import/a.jpg', '/user1/files/OneDrive import/moved/a.jpg'],
		];
	}

	#[DataProvider('markedFilesThatAreNotTheImports')]
	public function testOnlyTheImportsFileAtTheMarkedPathIsDeleted(string $marked, string $nodePath): void {
		$this->useStatefulConfig([]);
		$node = $this->createMock(File::class);
		$node->method('getPath')->willReturn($nodePath);
		$node->method('getEtag')->willReturn('etag-1');
		$node->expects($this->never())->method('delete');
		$target = $this->createMock(Folder::class);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('getPath')->willReturn('/user1/files');
		$userFolder->method('get')->willReturn($target);
		$this->rootFolder->method('getByIdInPath')->willReturn([$node]);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});
		$method = new ReflectionMethod(OnedriveStorageAPIService::class, 'settleUnfinishedFile');

		$this->assertSame('foreign', $method->invoke($this->service, 'user1', ['path' => $marked, 'id' => 7, 'etag' => 'etag-1']));
		$this->assertSame([$marked === $nodePath
			? 'OneDrive import of user1 leaves ' . $marked . ' as it is, it is not the file the import was writing any more'
			: 'OneDrive import of user1 leaves the file it was writing at ' . $marked . ' as it is, it is at ' . $nodePath . ' now'], $warnings);
	}

	public static function filesFoundWithoutAnId(): array {
		return [
			'empty, as the import creates it' => [0, 'gone'],
			'with content, someone else\'s' => [5, 'foreign'],
			'empty, and its storage refuses to delete it' => [0, 'kept'],
		];
	}

	#[DataProvider('filesFoundWithoutAnId')]
	public function testAFileKilledBeforeItsIdWasNotedIsDeletedOnlyWhileEmpty(int $size, string $outcome): void {
		$this->useStatefulConfig([]);
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(100);
		$node->method('getSize')->willReturn($size);
		$node->expects($outcome === 'foreign' ? $this->never() : $this->once())->method('delete')->willReturnCallback(static function () use ($outcome): void {
			if ($outcome === 'kept') {
				throw new NotPermittedException();
			}
		});
		$target = $this->createMock(Folder::class);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('getPath')->willReturn('/user1/files');
		$userFolder->method('getRelativePath')->willReturn('/OneDrive import/a.jpg');
		$userFolder->method('get')->willReturnCallback(static fn (string $path) => $path === '/OneDrive import/a.jpg' ? $node : $target);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$this->rootFolder->method('getByIdInPath')->willReturn([]);
		$method = new ReflectionMethod(OnedriveStorageAPIService::class, 'settleUnfinishedFile');

		$this->assertSame($outcome, $method->invoke($this->service, 'user1', ['path' => '/user1/files/OneDrive import/a.jpg']));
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
		$started = microtime(true);

		$this->assertSame(['error' => 'The previous import is still stopping, try again later'], $this->service->startImportOnedrive('user1'));
		$this->assertSame(10, $this->claimTries, 'Start tries for about a second, then answers');
		$this->assertGreaterThanOrEqual(0.85, microtime(true) - $started);
		$this->assertLessThan(2.0, microtime(true) - $started);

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
		// no batch runs, its job is queued
		$this->useStatefulConfig(['importing_onedrive' => '1']);
		$this->jobList->method('has')->willReturnOnConsecutiveCalls(true, false);
		$this->jobList->expects($this->never())->method('add');

		$this->assertFalse($this->service->queueIfStuck('user1'), 'its job is queued');

		// no job, its batch is alive
		$this->configStore['onedrive_import_running'] = '1';
		$this->configStore['onedrive_import_job_heartbeat'] = (string)(time() - 10);
		$this->assertFalse($this->service->queueIfStuck('user1'), 'its batch is alive');
	}
}

/** Stands for the process running a batch being killed. */
class KilledBatch extends \RuntimeException {
}
