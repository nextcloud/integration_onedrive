<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Service;

use DateTime;
use Exception;
use OCA\Onedrive\AppInfo\Application;
use OCA\Onedrive\AuditLog\AuditLogger;
use OCA\Onedrive\AuditLog\Operation;
use OCA\Onedrive\BackgroundJob\ImportOnedriveJob;
use OCA\Onedrive\Exceptions\MaxDownloadSizeReachedException;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\ForbiddenException;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\PreConditionNotMetException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @psalm-type OneDriveItem = array{
 *   "name": string,
 *   "id"?: string,
 *   "file"?: array<string,mixed>,
 *   "folder"?: array<string,mixed>,
 *   "@microsoft.graph.downloadUrl"?: string,
 *   "@odata.nextLink"?: string,
 *   "lastModifiedDateTime"?: string
 * }
 */

class OnedriveStorageAPIService {

	/** A directory of the import tree that has not been listed at all yet. */
	private const DIR_NOT_STARTED = 'todo';

	/** A directory whose first listing page a batch has begun but not finished. */
	private const DIR_STARTED = 'started';

	private const FILE_DOWNLOADED = 'downloaded';
	private const FILE_ALREADY_THERE = 'already there';
	private const FILE_FAILED = 'failed';
	/** A file counted once already: given up, left as it is because it changed, stayed locked or was not deleted, or found complete. */
	private const FILE_COUNTED = 'counted';

	/** What became of the file a dead batch was writing. */
	private const UNFINISHED_GONE = 'gone';
	private const UNFINISHED_COMPLETE = 'complete';
	private const UNFINISHED_FOREIGN = 'foreign';
	private const UNFINISHED_LOCKED = 'locked';
	/** The import's own cut file, but the storage did not delete it: refused, or not reachable. */
	private const UNFINISHED_KEPT = 'kept';
	/** It changed after the import created it and is not the size of the drive's file: left as it is, never deleted. */
	private const UNFINISHED_CHANGED = 'changed';
	/** Locked, and kept marked until it can be settled, see settleDeadBatchFile(). */
	private const UNFINISHED_WAITING = 'waiting';

	/**
	 * How many failed file names are kept to be shown in the import finished
	 * notification. The full list is in the server log.
	 */
	private const MAX_REPORTED_FAILED_FILES = 10;

	/** How often a running batch says that it is still alive, at most, in seconds. */
	private const HEARTBEAT_INTERVAL = 60;

	/** How often a running batch saves its position after a page without a file to count, at most, in seconds. */
	private const POSITION_INTERVAL = 5;

	/**
	 * How often a queued job looks whether the batch before it is still alive, at most, in seconds. It is queued a tenth
	 * of that earlier, see nextCheck(): a batch starts some seconds after the cron run, so with cron every five minutes
	 * a job due exactly five minutes after the batch start would wait for the run after the next one.
	 */
	private const CHECK_INTERVAL = 300;

	/** How long past filelocking.ttl the import waits for the lock of a file a dead batch was writing, in seconds. */
	private const LOCK_GRACE = 900;

	/** How often Start tries to take the claim, a tenth of a second apart. */
	private const START_CLAIM_TRIES = 10;

	/** After this many interruptions in a row at the same point the import gives up on the file being downloaded, or stops. */
	private const MAX_INTERRUPTIONS = 3;

	/** how often an import tries what OneDrive does not answer for, without a full batch in between */
	private const MAX_FOLDER_TRIES = 3;

	/**
	 * @var string
	 */
	private $appName;
	/**
	 * @var LoggerInterface
	 */
	private $logger;
	/**
	 * @var IRootFolder
	 */
	private $root;
	/**
	 * @var IConfig
	 */
	private $config;
	/**
	 * @var IAppConfig
	 */
	private $appConfig;
	/**
	 * @var IJobList
	 */
	private $jobList;
	/**
	 * @var OnedriveAPIService
	 */
	private $onedriveApiService;
	/**
	 * @var UserScopeService
	 */
	private $userScopeService;

	/** When the running batch last said that it is alive, and how often it says so. */
	private int $lastHeartbeat = 0;
	private int $heartbeatInterval = self::HEARTBEAT_INTERVAL;

	/** The import tree as the running batch last saved it. */
	private string $savedImportTree = '';
	private int $positionSavedAt = 0;
	private int $positionInterval = self::POSITION_INTERVAL;

	/** @var list<string> the files counted once already, see FILE_COUNTED */
	private array $countedFiles = [];

	/** @var array<string, true> the folders the running batch could not list, by their path */
	private array $failedFolders = [];

	/** The folder the running batch imports into, noted with the file it writes, see isInImportFolder(). */
	private ?string $importFolderPath = null;

	/**
	 * Service to make requests to Onedrive API
	 */
	public function __construct(
		string $appName,
		LoggerInterface $logger,
		IRootFolder $root,
		IConfig $config,
		IAppConfig $appConfig,
		IJobList $jobList,
		UserScopeService $userScopeService,
		OnedriveAPIService $onedriveApiService,
		private AuditLogger $auditLogger,
		private IUserConfig $userConfig,
		private ILockingProvider $lockingProvider,
		private BatchProcessService $batchProcess,
		private IMountManager $mountManager,
	) {
		$this->appName = $appName;
		$this->logger = $logger;
		$this->root = $root;
		$this->config = $config;
		$this->appConfig = $appConfig;
		$this->jobList = $jobList;
		$this->onedriveApiService = $onedriveApiService;
		$this->userScopeService = $userScopeService;
	}

	/**
	 * @param string $userId
	 * @return array
	 */
	public function getStorageSize(string $userId): array {
		// onedrive storage size
		//		$onedriveUserId = $this->config->getUserValue($userId, Application::APP_ID, 'user_id');
		$result = $this->onedriveApiService->request($userId, 'me/drive');
		if (isset($result['error']) || !isset($result['quota'], $result['quota']['used'])) {
			return $result;
		}
		//		$driveId = $result['id'] ?? '';
		return [
			'usageInStorage' => $result['quota']['used'],
		];
	}

	/**
	 * @param string $userId
	 * @return array
	 */
	public function startImportOnedrive(string $userId): array {
		$this->userConfig->clearCache($userId);
		$targetPath = $this->config->getUserValue($userId, Application::APP_ID, 'onedrive_output_dir', '/OneDrive import');
		$targetPath = $targetPath ?: '/OneDrive import';
		$alreadyImporting = $this->config->getUserValue($userId, Application::APP_ID, 'importing_onedrive', '0') === '1';
		if ($alreadyImporting) {
			return ['targetPath' => $targetPath];
		}

		// One claim from the settle of a dead batch to the queued job: a run cleaning up after the previous import
		// decides under it whether to remove the job, and no run of the job or other Start comes in between.
		if (!$this->claimBatchWaiting($userId)) {
			return ['error' => 'The previous import is still stopping, try again later'];
		}
		try {
			$this->userConfig->clearCache($userId);
			if ($this->config->getUserValue($userId, Application::APP_ID, 'importing_onedrive', '0') === '1') {
				// started by another request meanwhile
				return ['targetPath' => $targetPath];
			}
			// before the folder is looked up: a lookup of it can make the server rescan a cut file in it
			$this->settleDeadBatchBeforeStart($userId);
			$left = $this->settleLeftFile($userId);
			// create root folder
			$userFolder = $this->root->getUserFolder($userId);
			if (!$userFolder->nodeExists($targetPath)) {
				$userFolder->newFolder($targetPath);
			} else {
				$folder = $userFolder->get($targetPath);
				if ($folder->getType() !== FileInfo::TYPE_FOLDER) {
					return ['error' => 'Impossible to create Onedrive folder'];
				}
			}
			$this->config->setUserValue($userId, Application::APP_ID, 'imported_size', '0');
			$this->config->setUserValue($userId, Application::APP_ID, 'nb_imported_files', '0');
			$this->config->setUserValue($userId, Application::APP_ID, 'nb_failed_files', '0');
			$this->config->setUserValue($userId, Application::APP_ID, 'nb_skipped_files', '0');
			$this->config->setUserValue($userId, Application::APP_ID, 'last_onedrive_import_timestamp', '0');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'failed_files');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'import_tree');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_interruptions');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_folder_tries');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_counted');
			// a cut file the previous import left, and that is still there: the new import says so when it writes into
			// the same folder, where it meets that file
			if ($left !== null && $this->writesIntoFolderOf($userId, $left)) {
				$this->reportFileOnce($userId, (string)$left['path']);
			}
			// kept while the file is still the cut one: a later Start may get to delete it
			if ($left === null || $left['outcome'] === self::UNFINISHED_CHANGED) {
				$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_left_file');
			}
			// last: a Start that dies before leaves no import in progress with the values of the previous one
			$this->config->setUserValue($userId, Application::APP_ID, 'importing_onedrive', '1');
			$this->jobList->add(ImportOnedriveJob::class, ['user_id' => $userId]);
		} finally {
			$this->releaseBatch($userId);
		}
		$this->auditLogger->log(Operation::FileImportStarted, 'OneDrive file import of user %s into %s was started', [
			'user_id' => $userId,
			'target_path' => $targetPath,
		]);
		return ['targetPath' => $targetPath];
	}

	/**
	 * Clean up after a dead batch of the previous import, leaving a live one alone. Called under the claim.
	 */
	private function settleDeadBatchBeforeStart(string $userId): void {
		if (!$this->isMarkedRunning($userId)) {
			return;
		}
		if ($this->isBatchAlive($userId)) {
			// alive, or dead where this process cannot see it (cron in another container): the counters of the
			// previous import must not come back into the new one when a later batch settles its file
			$this->forgetCountersOfUnfinishedDownload($userId);
			return;
		}
		$unfinished = $this->getUnfinishedDownload($userId);
		if ($unfinished !== null) {
			// the counters of the previous import do not apply to the new one
			unset($unfinished['nb'], $unfinished['size']);
		}
		try {
			if ($this->settleDeadBatchFile($userId, $unfinished, false) === self::UNFINISHED_CHANGED && $unfinished !== null) {
				$this->noteLeftFile($userId, $unfinished);
			}
		} finally {
			$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_running', '0');
		}
	}

	/**
	 * Note a cut file left as it is for the next Start, which settles it again, see settleLeftFile(), and counts it when
	 * it is still left as it is and the new import writes into its folder.
	 */
	private function noteLeftFile(string $userId, array $unfinished): void {
		unset($unfinished['nb'], $unfinished['size']);
		$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_left_file', (string)json_encode($unfinished));
	}

	/**
	 * Settle again the cut file of the left file note, see noteLeftFile(), as the file of a dead batch is: its lock
	 * may be gone by now, and the user may have deleted, moved or replaced it.
	 *
	 * @return ?array the note with the 'outcome', when the file is still left as it is, see isLeft()
	 */
	private function settleLeftFile(string $userId): ?array {
		$left = json_decode($this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_left_file'), true);
		if (!is_array($left) || !is_string($left['path'] ?? null)) {
			return null;
		}
		$outcome = $this->settleUnfinishedFile($userId, $left);
		return $this->isLeft($outcome) ? ['outcome' => $outcome] + $left : null;
	}

	/**
	 * Whether a settled file is still there and not complete: changed, locked, or not deleted by its storage.
	 */
	private function isLeft(?string $outcome): bool {
		return in_array($outcome, [self::UNFINISHED_CHANGED, self::UNFINISHED_LOCKED, self::UNFINISHED_KEPT], true);
	}

	/**
	 * Drop the counters of a previous import from the note of the file a batch was writing.
	 */
	private function forgetCountersOfUnfinishedDownload(string $userId): void {
		$unfinished = $this->getUnfinishedDownload($userId);
		if ($unfinished !== null && (isset($unfinished['nb']) || isset($unfinished['size']))) {
			unset($unfinished['nb'], $unfinished['size']);
			$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_downloading', (string)json_encode($unfinished));
		}
	}

	/**
	 * Queue the import job again for an import in progress that has no job and no live batch.
	 *
	 * @return bool whether the job was queued
	 */
	public function queueIfStuck(string $userId): bool {
		$this->userConfig->clearCache($userId);
		$argument = ['user_id' => $userId];
		if ($this->config->getUserValue($userId, Application::APP_ID, 'importing_onedrive', '0') !== '1'
			|| $this->jobList->has(ImportOnedriveJob::class, $argument)
			|| $this->isBatchAlive($userId)) {
			return false;
		}
		$this->jobList->add(ImportOnedriveJob::class, $argument);
		$this->logger->warning('The OneDrive import of ' . $userId . ' had no job, it is queued again', ['app' => Application::APP_ID]);
		return true;
	}

	/**
	 * @param string $userId
	 * @return void
	 */
	public function importOnedriveJob(string $userId): void {
		$this->logger->info('Importing onedrive files for ' . $userId);

		// in case SSE is enabled
		$this->userScopeService->setUserScope($userId);
		$this->userScopeService->setFilesystemScope($userId);

		// another process may have changed the values this one has cached
		$this->userConfig->clearCache($userId);
		if ($this->config->getUserValue($userId, Application::APP_ID, 'importing_onedrive', '0') !== '1' && !$this->isMarkedRunning($userId) && !$this->hasCutFileNote($userId)) {
			return;
		}
		$jobArgument = ['user_id' => $userId];
		$timeout = $this->getJobTimeout();
		$nowTs = (new DateTime())->getTimestamp();
		$nextCheck = $this->nextCheck($nowTs, $timeout);
		if (!$this->claimBatch($userId)) {
			// another run of this job is deciding right now
			$this->jobList->scheduleAfter(ImportOnedriveJob::class, $nextCheck, $jobArgument);
			return;
		}
		try {
			// read again under the claim, the values may have changed until it was taken
			$this->userConfig->clearCache($userId);
			$importingOnedrive = $this->config->getUserValue($userId, Application::APP_ID, 'importing_onedrive', '0') === '1';
			$markedRunning = $this->isMarkedRunning($userId);
			if ($this->isBatchAlive($userId)) {
				// another batch is at work, look again later
				$this->jobList->scheduleAfter(ImportOnedriveJob::class, $nextCheck, $jobArgument);
				return;
			}
			if (!$importingOnedrive && !$markedRunning && !$this->hasCutFileNote($userId)) {
				return;
			}
			// the job list dropped this job before running it, so the next run is queued before any work, also when
			// the run only settles what an import that is over left
			$this->jobList->scheduleAfter(ImportOnedriveJob::class, $nextCheck, $jobArgument);
			// what a dead batch left is settled after the claim, by this process as the running batch
			$this->markBatchRunning($userId, $nowTs, $timeout);
		} finally {
			$this->releaseBatch($userId);
		}
		$unfinished = $markedRunning ? $this->getUnfinishedDownload($userId) : null;
		if (!$importingOnedrive) {
			// over: cancelled while its batch was dead or while it waited for a locked cut file, or ended with a
			// noted cut file still locked; its counters no longer matter
			if ($unfinished !== null) {
				unset($unfinished['nb'], $unfinished['size']);
			}
			$fileWaits = $this->settleDeadBatchFile($userId, $unfinished, true) === self::UNFINISHED_WAITING;
			// the file an earlier batch found locked and noted
			$cutFileWaits = !$this->settleCutFileNote($userId, false);
			if (!$fileWaits && !$cutFileWaits) {
				$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_running', '0');
				// nothing is left to settle; the job stays for an import the user started meanwhile, decided under
				// the claim, under which Start marks its import as in progress and queues its job
				if ($this->claimBatch($userId)) {
					try {
						$this->userConfig->clearCache($userId);
						if ($this->config->getUserValue($userId, Application::APP_ID, 'importing_onedrive', '0') !== '1') {
							$this->jobList->remove(ImportOnedriveJob::class, $jobArgument);
						}
					} finally {
						$this->releaseBatch($userId);
					}
				}
			} else {
				// a cut file is still locked: left marked as a dead batch for the next run
				if ($fileWaits) {
					$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_downloading', (string)json_encode($unfinished));
				}
				$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_job_last_start', '0');
				$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_job_heartbeat');
				$this->jobList->scheduleAfter(ImportOnedriveJob::class, $nextCheck, $jobArgument);
			}
			return;
		}
		$takenOver = $markedRunning ? $this->settleDeadBatchFile($userId, $unfinished, false) : null;
		$this->lastHeartbeat = $nowTs;
		$this->heartbeatInterval = max(1, min(self::HEARTBEAT_INTERVAL, intdiv($timeout, 4)));

		// get previous progress
		$importTreeStr = $this->config->getUserValue($userId, Application::APP_ID, 'import_tree', '[]');
		$this->savedImportTree = $importTreeStr;
		/** @var array $importTree */
		$importTree = ($importTreeStr === '[]' || $importTreeStr === '') ? [] : json_decode($importTreeStr, true);
		// import by batches, 500 MB each unless the admin asked for another size
		$batchSize = (int)$this->appConfig->getAppValueString('import_batch_size', (string)Application::IMPORT_BATCH_SIZE, lazy: true);
		if ($batchSize <= 0) {
			$batchSize = Application::IMPORT_BATCH_SIZE;
		}
		$cannotGoOn = $markedRunning ? $this->countInterruption($userId, $importTreeStr, $unfinished['path'] ?? '') : null;
		// a cut file a batch found locked is settled by its id before any path is looked up: with
		// filesystem_check_changes, or on external storage, a lookup makes the server rescan it
		$cutFileWaits = !$this->settleCutFileNote($userId, true);
		// what follows looks folders up, after both settles
		if (($takenOver === self::UNFINISHED_CHANGED || $takenOver === self::UNFINISHED_KEPT)
			&& $unfinished !== null && $this->writesIntoFolderOf($userId, $unfinished)) {
			$this->reportFileOnce($userId, (string)$unfinished['path']);
		}
		// looked up after the settle: with filesystem_check_changes, or on external storage, a lookup of the folder
		// can rescan the files in it
		$targetPath = $this->getTargetPath($userId);
		$alreadyImportedSize = (float)$this->config->getUserValue($userId, Application::APP_ID, 'imported_size', '0');
		$alreadyImportedNumber = (int)$this->config->getUserValue($userId, Application::APP_ID, 'nb_imported_files', '0');
		$counted = json_decode($this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_counted', '[]'), true);
		$this->countedFiles = is_array($counted) ? $counted : [];
		if ($cannotGoOn !== null) {
			$result = ['error' => $cannotGoOn];
		} elseif ($cutFileWaits) {
			$result = [
				'targetPath' => $targetPath,
				'finished' => false,
				'waitForLock' => true,
			];
		} else {
			try {
				$result = $this->importFiles($userId, $targetPath, $batchSize, $alreadyImportedSize, $alreadyImportedNumber, $importTree);
			} catch (Exception|Throwable $e) {
				$this->logger->error('OneDrive import job failed: ' . $this->reasonOf($e), ['app' => Application::APP_ID, 'exception' => $e]);
				$result = [
					'error' => $this->reasonOf($e),
				];
			}
		}
		$failedFolders = $result['failedFolders'] ?? [];
		if ($failedFolders !== []) {
			$tries = (int)$this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_folder_tries', '0') + 1;
			if ($tries < self::MAX_FOLDER_TRIES) {
				$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_folder_tries', (string)$tries);
				$result = ['targetPath' => $targetPath, 'finished' => false, 'tryFoldersLater' => true];
			}
		}
		if (isset($result['error']) || (isset($result['finished']) && $result['finished'])) {
			// a noted cut file that stays locked keeps its note and a job, which delete it once it is unlocked
			$cutFileWaits = !$this->settleCutFileNote($userId, false);
			// the settings page cancels an import by clearing this while a batch runs: the
			// user knows it is over and does not need to hear about it
			$this->userConfig->clearCache($userId);
			$cancelled = $this->config->getUserValue($userId, Application::APP_ID, 'importing_onedrive', '0') !== '1';
			// read the counters accumulated over all batches before resetting them
			$nbImported = (int)$this->config->getUserValue($userId, Application::APP_ID, 'nb_imported_files', '0');
			$nbFailed = (int)$this->config->getUserValue($userId, Application::APP_ID, 'nb_failed_files', '0');
			$nbSkipped = (int)$this->config->getUserValue($userId, Application::APP_ID, 'nb_skipped_files', '0');
			$failedFiles = json_decode($this->config->getUserValue($userId, Application::APP_ID, 'failed_files', '[]'), true) ?: [];
			$unfinished = $this->getUnfinishedDownload($userId);
			if ($unfinished !== null) {
				// the error came while this file was being written
				$outcome = $this->settleUnfinishedFile($userId, $unfinished);
				if ($this->isLeft($outcome)) {
					$this->noteLeftFile($userId, $unfinished);
				}
				$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_downloading');
			}
			$this->config->setUserValue($userId, Application::APP_ID, 'importing_onedrive', '0');
			$this->config->setUserValue($userId, Application::APP_ID, 'imported_size', '0');
			$this->config->setUserValue($userId, Application::APP_ID, 'nb_imported_files', '0');
			$this->config->setUserValue($userId, Application::APP_ID, 'nb_failed_files', '0');
			$this->config->setUserValue($userId, Application::APP_ID, 'nb_skipped_files', '0');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'failed_files');
			$this->config->setUserValue($userId, Application::APP_ID, 'last_onedrive_import_timestamp', '0');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'import_tree');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_interruptions');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_folder_tries');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_counted');
			$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_running', '0');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_job_last_start');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_job_heartbeat');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_job_process');
			$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_job_timeout');
			if ($cutFileWaits) {
				$this->jobList->scheduleAfter(ImportOnedriveJob::class, $this->nextCheck($nowTs, $timeout), $jobArgument);
			} else {
				// no next batch
				$this->jobList->remove(ImportOnedriveJob::class, $jobArgument);
			}
			if ($cancelled) {
				$this->logger->info('The OneDrive import of ' . $userId . ' was cancelled', ['app' => Application::APP_ID]);
			} elseif (isset($result['finished']) && $result['finished']) {
				$this->onedriveApiService->sendNCNotification($userId, 'import_onedrive_finished', [
					'nbImported' => $nbImported,
					'nbFailed' => $nbFailed,
					'nbSkipped' => $nbSkipped,
					'failedFiles' => $failedFiles,
					'targetPath' => $targetPath,
				] + ($failedFolders === [] ? [] : [
					'nbFailedFolders' => count($failedFolders),
					'failedFolders' => array_map(
						static fn (string $path): string => $path === '' ? '/' : $path,
						array_slice($failedFolders, 0, self::MAX_REPORTED_FAILED_FILES)
					),
				]));
			} else {
				// the import ends here without having seen the whole drive, say so instead
				// of leaving the user with an import that stopped for no visible reason
				$this->logger->error('OneDrive import of ' . $userId . ' stopped: ' . $result['error'], ['app' => Application::APP_ID]);
				$this->onedriveApiService->sendNCNotification($userId, 'import_onedrive_stopped', [
					'nbImported' => $nbImported,
					'nbFailed' => $nbFailed,
					'nbSkipped' => $nbSkipped,
					'targetPath' => $targetPath,
				]);
			}
		} else {
			// save progress
			$this->config->setUserValue($userId, Application::APP_ID, 'import_tree', json_encode($importTree));
			$ts = (new DateTime())->getTimestamp();
			$this->config->setUserValue($userId, Application::APP_ID, 'last_onedrive_import_timestamp', (string)$ts);
			// marked as over before the next batch is due, so that no cron process takes this one for alive
			$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_running', '0');
			if (!empty($result['waitForLock']) || !empty($result['tryFoldersLater'])) {
				$this->jobList->scheduleAfter(ImportOnedriveJob::class, $this->nextCheck($ts, $timeout), $jobArgument);
			} else {
				// a full batch, so the import gets on: the tries start anew
				$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_folder_tries');
				$this->jobList->add(ImportOnedriveJob::class, $jobArgument);
			}
		}
	}

	/**
	 * When the queued job looks again whether a batch started at $nowTs is alive, see CHECK_INTERVAL.
	 */
	private function nextCheck(int $nowTs, int $timeout): int {
		$interval = min(self::CHECK_INTERVAL, $timeout);
		return $nowTs + $interval - intdiv($interval, 10);
	}

	/**
	 * A path in the Unicode form the server keeps paths in, NFC.
	 */
	private function normalizeUnicode(string $path): string {
		// the server ships a polyfill of it for PHP without intl
		$normalized = normalizer_normalize($path, \Normalizer::FORM_C);
		return is_string($normalized) ? $normalized : $path;
	}

	/**
	 * How long a batch may show no sign of life before it counts as dead, in seconds.
	 */
	public function getJobTimeout(): int {
		$timeout = (int)$this->appConfig->getAppValueString('import_job_timeout', (string)Application::IMPORT_JOB_TIMEOUT, lazy: true);
		return $timeout > 0 ? $timeout : Application::IMPORT_JOB_TIMEOUT;
	}

	/**
	 * Mark this process as the one running the user's batch, under the claim.
	 */
	private function markBatchRunning(string $userId, int $nowTs, int $timeout): void {
		$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_running', '1');
		$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_job_last_start', strval($nowTs));
		$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_job_process', $this->batchProcess->current());
		// the batch says it is alive as often as this timeout asks, also when the setting changes while it runs
		$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_job_timeout', (string)$timeout);
	}

	private function isMarkedRunning(string $userId): bool {
		return $this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_running', '0') === '1';
	}

	/**
	 * Whether the batch marked as running is alive: it showed a sign of life within the timeout and its process is not gone.
	 */
	private function isBatchAlive(string $userId): bool {
		if (!$this->isMarkedRunning($userId)) {
			return false;
		}
		$lastSignOfLife = max(
			(int)$this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_job_last_start', '0'),
			(int)$this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_job_heartbeat', '0'),
		);
		// the timeout the batch runs with, when the setting was lowered since it started
		$timeout = max($this->getJobTimeout(), (int)$this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_job_timeout', '0'));
		if (time() - $lastSignOfLife >= $timeout) {
			return false;
		}
		return !$this->batchProcess->isGone($this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_job_process'));
	}

	/**
	 * Take the right to decide about the user's batches, false if another process holds it.
	 */
	private function claimBatch(string $userId): bool {
		try {
			$this->lockingProvider->acquireLock($this->batchLockKey($userId), ILockingProvider::LOCK_EXCLUSIVE, 'OneDrive import of ' . $userId);
			return true;
		} catch (LockedException) {
			return false;
		}
	}

	/**
	 * The claim for Start, which waits a moment for it: another Start (a double click) or a run of the job holds it for
	 * a short time.
	 */
	private function claimBatchWaiting(string $userId): bool {
		for ($try = 1; !$this->claimBatch($userId); $try++) {
			if ($try === self::START_CLAIM_TRIES) {
				return false;
			}
			usleep(100000);
		}
		return true;
	}

	private function releaseBatch(string $userId): void {
		$this->lockingProvider->releaseLock($this->batchLockKey($userId), ILockingProvider::LOCK_EXCLUSIVE);
	}

	private function batchLockKey(string $userId): string {
		return Application::APP_ID . '/import/' . md5($userId);
	}

	/**
	 * Say that the running batch is still alive, at most once per heartbeat interval.
	 */
	private function heartbeat(string $userId): void {
		$now = time();
		if ($now - $this->lastHeartbeat < $this->heartbeatInterval) {
			return;
		}
		$this->lastHeartbeat = $now;
		$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_job_heartbeat', (string)$now);
	}

	/**
	 * Save where the import stands, before the counters of what it just did: a batch killed from here on is continued from this point.
	 */
	private function saveProgress(string $userId, array $importTree): void {
		$tree = (string)json_encode($importTree);
		$this->positionSavedAt = time();
		if ($tree !== $this->savedImportTree) {
			$this->config->setUserValue($userId, Application::APP_ID, 'import_tree', $tree);
			$this->savedImportTree = $tree;
		}
	}

	/**
	 * The file a batch was downloading when it died, see getFile(), null if none.
	 *
	 * @return ?array{path: string, since?: int, nb?: int, size?: float, expect?: int, id?: int, etag?: string}
	 */
	private function getUnfinishedDownload(string $userId): ?array {
		$unfinished = json_decode($this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_downloading'), true);
		return (is_array($unfinished) && is_string($unfinished['path'] ?? null)) ? $unfinished : null;
	}

	/**
	 * Delete or count the file a dead batch left and clear its marker.
	 *
	 * @param ?array $unfinished see getUnfinishedDownload()
	 * @param bool $importOver whether the import is over (cancelled): a locked file then keeps the marker until it
	 *                         can be settled, else it is noted, and the batch settles it before its walk, see
	 *                         settleCutFileNote()
	 * @return ?string one of the UNFINISHED_* constants, UNFINISHED_WAITING when the marker was kept,
	 *                 null when there was no file to settle
	 */
	private function settleDeadBatchFile(string $userId, ?array $unfinished, bool $importOver): ?string {
		if ($unfinished === null) {
			return null;
		}
		$outcome = null;
		$nbImported = (int)$this->config->getUserValue($userId, Application::APP_ID, 'nb_imported_files', '0');
		// the counters are written after a download is complete: a file counted already is complete
		if (!isset($unfinished['nb']) || $nbImported <= (int)$unfinished['nb']) {
			$outcome = $this->settleUnfinishedFile($userId, $unfinished);
			$locked = $outcome === self::UNFINISHED_LOCKED;
			if ($locked && $importOver && !$this->lockWaitIsOver($unfinished)) {
				return self::UNFINISHED_WAITING;
			}
			if (isset($unfinished['nb'], $unfinished['size'])) {
				$complete = $outcome === self::UNFINISHED_COMPLETE;
				$this->config->setUserValue($userId, Application::APP_ID, 'imported_size', (string)((float)$unfinished['size'] + ($complete ? (float)($unfinished['expect'] ?? 0) : 0.0)));
				$this->config->setUserValue($userId, Application::APP_ID, 'nb_imported_files', (string)((int)$unfinished['nb'] + ($complete ? 1 : 0)));
				if ($complete) {
					// the walk finds it there, and does not count it again
					$this->addCountedFile($userId, (string)$unfinished['path']);
				}
			}
			if ($outcome === self::UNFINISHED_KEPT || ($importOver && $this->isLeft($outcome))) {
				if ($locked) {
					$this->logger->warning('OneDrive import of ' . $userId . ' leaves ' . $unfinished['path'] . ' cut, it stays locked', ['app' => Application::APP_ID]);
				}
				$this->noteLeftFile($userId, $unfinished);
			} elseif ($locked) {
				unset($unfinished['nb'], $unfinished['size']);
				$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_cut_file', (string)json_encode($unfinished));
			}
		}
		$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_downloading');
		return $outcome;
	}

	/**
	 * Settle the file of the cut file note, the file a batch found locked when it took over a dead one.
	 *
	 * A file that is left as it is gets noted for the next Start, see noteLeftFile(), a changed one only without $report.
	 *
	 * @param bool $report whether an import is in progress that counts the file if it writes into its folder: as
	 *                     imported when it is complete, as not downloaded when it is left as it is
	 * @return bool false while the file is locked and the lock can still be the one of a dead process
	 */
	private function settleCutFileNote(string $userId, bool $report): bool {
		$cutFile = json_decode($this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_cut_file'), true);
		if (is_array($cutFile) && is_string($cutFile['path'] ?? null)) {
			$outcome = $this->settleUnfinishedFile($userId, $cutFile);
			if ($outcome === self::UNFINISHED_LOCKED) {
				if (!$this->lockWaitIsOver($cutFile)) {
					$this->logger->info('OneDrive import of ' . $userId . ' waits for ' . $cutFile['path'] . ' to be unlocked', ['app' => Application::APP_ID]);
					return false;
				}
				$this->logger->warning('OneDrive import of ' . $userId . ' leaves ' . $cutFile['path'] . ' cut, it stays locked', ['app' => Application::APP_ID]);
			}
			$left = $this->isLeft($outcome);
			if ($left && (!$report || $outcome !== self::UNFINISHED_CHANGED)) {
				$this->noteLeftFile($userId, $cutFile);
			}
			// looked up after the settle
			$report = $report && $this->writesIntoFolderOf($userId, $cutFile);
			if ($report && $outcome === self::UNFINISHED_COMPLETE && $this->addCountedFile($userId, $cutFile['path'])) {
				// complete, and not counted by any import yet
				$this->config->setUserValue($userId, Application::APP_ID, 'imported_size', (string)((float)$this->config->getUserValue($userId, Application::APP_ID, 'imported_size', '0') + (float)($cutFile['expect'] ?? 0)));
				$this->config->setUserValue($userId, Application::APP_ID, 'nb_imported_files', (string)((int)$this->config->getUserValue($userId, Application::APP_ID, 'nb_imported_files', '0') + 1));
			} elseif ($report && $left) {
				$this->reportFileOnce($userId, $cutFile['path']);
			}
		}
		$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_cut_file');
		return true;
	}

	/**
	 * Whether a batch noted a cut file it found locked, see settleDeadBatchFile(): a cancelled import still has to settle it.
	 */
	private function hasCutFileNote(string $userId): bool {
		return $this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_cut_file') !== '';
	}

	/**
	 * Count a file the import does not bring, given up or left as it is, as one it could not download, once, and keep
	 * the walk from counting it again.
	 */
	private function reportFileOnce(string $userId, string $path): void {
		if ($this->addCountedFile($userId, $path)) {
			$this->countFailedFile($userId, basename($path));
		}
	}

	/**
	 * Note a file as counted, see FILE_COUNTED.
	 *
	 * @return bool false when it was counted already
	 */
	private function addCountedFile(string $userId, string $path): bool {
		$counted = json_decode($this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_counted', '[]'), true);
		$counted = is_array($counted) ? $counted : [];
		if (in_array($path, $counted, true)) {
			return false;
		}
		$counted[] = $path;
		$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_counted', (string)json_encode($counted));
		return true;
	}

	/**
	 * Whether a locked cut file has been locked for longer than a dead process's lock can last.
	 */
	private function lockWaitIsOver(array $unfinished): bool {
		// the server's default
		$lockTtl = $this->config->getSystemValueInt('filelocking.ttl', max(3600, (int)ini_get('max_execution_time')));
		return time() >= (int)($unfinished['since'] ?? 0) + $lockTtl + self::LOCK_GRACE;
	}

	/**
	 * Delete the file a dead batch was writing if it is the import's own and did not change since it was created.
	 *
	 * @param array $unfinished see getUnfinishedDownload()
	 * @return string one of the UNFINISHED_* constants
	 */
	private function settleUnfinishedFile(string $userId, array $unfinished): string {
		$path = (string)$unfinished['path'];
		try {
			if (isset($unfinished['id'])) {
				// By its id from the file cache, before any folder is looked up: getFirstNodeById() may look the
				// path up, and a lookup of the user folder or the target folder can make the server rescan the files
				// in it, after which the file looks changed. A file can be reachable at more than one path (a share
				// of the import folder, a group folder): the import's is the one at the noted path.
				$nodes = $this->root->getByIdInPath((int)$unfinished['id'], '/' . $userId . '/files');
				if ($nodes === []) {
					$this->checkStorageOf($path);
					return self::UNFINISHED_GONE;
				}
				$node = null;
				foreach ($nodes as $candidate) {
					if ($candidate->getPath() === $path) {
						$node = $candidate;
						break;
					}
				}
				if (!($node instanceof File)) {
					// moved away since, or replaced: not the import's any more
					return $this->leaveForeignFile($userId, $path, $nodes[0]->getPath());
				}
				$etag = $node->getEtag();
				$size = $node->getSize();
				$own = $this->isInImportFolder($userId, $unfinished);
				if ($own && $etag !== ($unfinished['etag'] ?? null)) {
					// It changed after the import created it: written to the end before the batch died, rescanned by
					// the server once the batch's lock was gone, or written by someone else since. Which one cannot be
					// told apart for sure, so a file that changed is never deleted.
					$expect = $unfinished['expect'] ?? null;
					if ($expect !== null && (float)$size === (float)$expect) {
						$this->logger->info('OneDrive import of ' . $userId . ' finds ' . $path . ' complete', ['app' => Application::APP_ID]);
						return self::UNFINISHED_COMPLETE;
					}
					$this->logger->warning('OneDrive import of ' . $userId . ' finds ' . $path . ' changed since it was cut, it is left as it is', ['app' => Application::APP_ID]);
					return self::UNFINISHED_CHANGED;
				}
			} else {
				// killed between the marker and the file: only an empty file at that path can be the import's own
				$userFolder = $this->root->getUserFolder($userId);
				$relativePath = $userFolder->getRelativePath($path);
				$node = $relativePath === null ? null : $userFolder->get($relativePath);
				$own = $node instanceof File && (int)$node->getSize() === 0 && $this->isInImportFolder($userId, $unfinished);
			}
			if (!$own || $node === null) {
				return $this->leaveForeignFile($userId, $path);
			}
			$id = $node->getId();
			$node->delete();
			foreach ($this->root->getByIdInPath($id, '/' . $userId . '/files') as $candidate) {
				if ($candidate->getPath() === $path) {
					// a storage can refuse a delete without an exception
					$this->logger->warning('OneDrive could not delete ' . $path . ', which it cut', ['app' => Application::APP_ID]);
					return self::UNFINISHED_KEPT;
				}
			}
			$this->logger->info('OneDrive import of ' . $userId . ' deleted ' . $path . ', which it cut', ['app' => Application::APP_ID]);
			return self::UNFINISHED_GONE;
		} catch (NotFoundException) {
			return self::UNFINISHED_GONE;
		} catch (LockedException) {
			return self::UNFINISHED_LOCKED;
		} catch (Exception $e) {
			$this->logger->warning('OneDrive could not delete ' . $path . ', which it cut: ' . $this->reasonOf($e), ['app' => Application::APP_ID]);
			return self::UNFINISHED_KEPT;
		}
	}

	/**
	 * Throw when the storage of a path is not available. For ten minutes after a storage failed, the server mounts it
	 * without its files: a file on it is not found then, but not gone.
	 *
	 * @throws StorageNotAvailableException
	 */
	private function checkStorageOf(string $path): void {
		$mount = $this->mountManager->find($path);
		$mount?->getStorage()?->file_exists($mount->getInternalPath($path));
	}

	/**
	 * @param ?string $foundAt where the file of the marker or note is now, when it is not at its path any more
	 */
	private function leaveForeignFile(string $userId, string $path, ?string $foundAt = null): string {
		$this->logger->warning(
			'OneDrive import of ' . $userId . ' leaves ' . ($foundAt === null
				? $path . ' as it is, it is not the file the import was writing any more'
				: 'the file it was writing at ' . $path . ' as it is, it is at ' . $foundAt . ' now'),
			['app' => Application::APP_ID]
		);
		return self::UNFINISHED_FOREIGN;
	}

	/**
	 * Whether the file of a marker or note lies in the folder the import wrote into when it created the file, the
	 * setting can name another folder since; without that folder noted, whether it lies in the folder of the setting.
	 */
	private function isInImportFolder(string $userId, array $unfinished): bool {
		$target = $unfinished['target'] ?? null;
		if (!is_string($target) || $target === '') {
			$target = $this->root->getUserFolder($userId)->getPath() . $this->getTargetPath($userId);
		}
		return str_starts_with((string)$unfinished['path'], rtrim($target, '/') . '/');
	}

	/**
	 * Whether the import in progress writes into the folder the file of a marker or note was written into, and so
	 * meets that file: an import started after a cancel can write into another folder.
	 */
	private function writesIntoFolderOf(string $userId, array $unfinished): bool {
		$target = $unfinished['target'] ?? null;
		if (!is_string($target) || $target === '') {
			// without that folder noted, the import in progress is taken to be the one that wrote the file
			return true;
		}
		try {
			return $this->root->getUserFolder($userId)->get($this->getTargetPath($userId))->getPath() === $target;
		} catch (NotFoundException) {
			return false;
		} catch (Exception) {
			// its storage cannot be asked: compared as it is set
			return $this->normalizeUnicode($this->root->getUserFolder($userId)->getPath() . $this->getTargetPath($userId)) === $target;
		}
	}

	/**
	 * Count the interruption of the batch before, and give up on what such batches cannot get past.
	 *
	 * @param string $downloading the file it was downloading, if any
	 * @return ?string why the import cannot go on, null if it can
	 */
	private function countInterruption(string $userId, string $importTree, string $downloading): ?string {
		$this->logger->warning(
			'The last OneDrive import batch of ' . $userId . ' was interrupted' . ($downloading === '' ? '' : ' while downloading ' . $downloading) . ', continuing the import',
			['app' => Application::APP_ID]
		);
		// the point a batch died at: where the import stood, how many files it had brought and the file it was downloading
		$nbImported = $this->config->getUserValue($userId, Application::APP_ID, 'nb_imported_files', '0');
		$position = md5($importTree . '|' . $nbImported . '|' . $downloading);
		$last = json_decode($this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_interruptions', '{}'), true);
		$count = (is_array($last) && ($last['position'] ?? null) === $position) ? (int)($last['count'] ?? 0) + 1 : 1;
		if ($count >= self::MAX_INTERRUPTIONS) {
			if ($downloading === '') {
				return 'its batches were interrupted ' . $count . ' times in a row without getting any further';
			}
			$this->logger->error(
				'OneDrive import of ' . $userId . ' gives up on ' . $downloading . ', its download was interrupted ' . $count . ' times in a row',
				['app' => Application::APP_ID]
			);
			$this->reportFileOnce($userId, $downloading);
			$count = 0;
		}
		$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_interruptions', (string)json_encode(['position' => $position, 'count' => $count]));
		return null;
	}

	/**
	 * Count a file that could not be downloaded, keeping the first few names for the notification.
	 */
	private function countFailedFile(string $userId, string $name): void {
		$nbFailed = (int)$this->config->getUserValue($userId, Application::APP_ID, 'nb_failed_files', '0');
		$this->config->setUserValue($userId, Application::APP_ID, 'nb_failed_files', (string)($nbFailed + 1));
		if ($nbFailed < self::MAX_REPORTED_FAILED_FILES) {
			$failedFiles = json_decode($this->config->getUserValue($userId, Application::APP_ID, 'failed_files', '[]'), true) ?: [];
			$failedFiles[] = $name;
			$this->config->setUserValue($userId, Application::APP_ID, 'failed_files', (string)json_encode($failedFiles));
		}
	}

	/**
	 * What to log of an error: the server throws some without a message, as for a storage that is not available.
	 */
	private function reasonOf(Throwable $e): string {
		return $e->getMessage() ?: $e::class;
	}

	/**
	 * The folder of the user the import writes into, relative to the user folder.
	 */
	private function getTargetPath(string $userId): string {
		$targetPath = $this->config->getUserValue($userId, Application::APP_ID, 'onedrive_output_dir', '/OneDrive import');
		$targetPath = $targetPath ?: '/OneDrive import';
		try {
			$targetNode = $this->root->getUserFolder($userId)->get($targetPath);
			if ($targetNode->isShared()) {
				$this->logger->error('Target path ' . $targetPath . 'is shared, resorting to user root folder');
				return '/';
			}
		} catch (NotPermittedException) {
			$this->logger->error('Cannot determine if target path ' . $targetPath . 'is shared, resorting to root folder');
			return '/';
		} catch (Exception) {
			// A missing folder is created by the import. When its storage cannot be asked, the import ends on that error
			// as soon as it writes there.
		}
		return $targetPath;
	}

	/**
	 * @param string $userId
	 * @param string $targetPath
	 * @param ?int $maxDownloadSize
	 * @param float $alreadyImportedSize
	 * @param int $alreadyImportedNumber
	 * @param array $importTree
	 * @return array
	 * @throws \OCP\Files\NotFoundException
	 * @throws \OCP\Files\NotPermittedException
	 * @throws \OC\User\NoUserException
	 */
	public function importFiles(string $userId, string $targetPath,
		?int $maxDownloadSize = null, float $alreadyImportedSize = 0, int $alreadyImportedNumber = 0,
		array &$importTree = []): array {
		// create root folder
		$userFolder = $this->root->getUserFolder($userId);
		if (!$userFolder->nodeExists($targetPath)) {
			$topFolder = $userFolder->newFolder($targetPath);
		} else {
			$topFolder = $userFolder->get($targetPath);
			if (!$topFolder instanceof Folder) {
				return ['error' => 'Impossible to create ' . $targetPath . ' folder'];
			}
		}

		$this->importFolderPath = $topFolder->getPath();

		$info = $this->getStorageSize($userId);
		if (isset($info['error'])) {
			// what an import in progress has left is tried again, see importOnedriveJob()
			return $info + ['failedFolders' => array_map(strval(...), array_keys($importTree))];
		}
		//		$onedriveStorageSize = $info['usageInStorage'];

		$this->failedFolders = [];
		// iterate on unfinished directory list retrieved with getUserValue
		try {
			if (count($importTree) === 0) {
				$downloadResult = $this->downloadDir(
					$userId, $topFolder, $maxDownloadSize, 0, 0, 0, '', $alreadyImportedSize, $alreadyImportedNumber, $importTree
				);
			} else {
				// what this batch brought so far, carried from one unfinished directory to the next
				$downloadResult = ['downloadedSize' => 0, 'totalSeenNumber' => 0, 'nbDownloaded' => 0];
				foreach ($importTree as $path => $state) {
					if (!isset($importTree[$path])) {
						// a directory this batch already finished on its way through a parent
						continue;
					}
					// an unfinished directory is remembered as not started at all, as begun
					// on its first page, or with the listing page the last batch stopped in
					$startedBefore = $state !== self::DIR_NOT_STARTED;
					$resumeToken = (!$startedBefore || $state === self::DIR_STARTED || !is_string($state) || $state === '')
						? null
						: $state;
					$downloadResult = $this->downloadDir(
						$userId, $topFolder, $maxDownloadSize,
						(int)$downloadResult['downloadedSize'], (int)$downloadResult['totalSeenNumber'], (int)$downloadResult['nbDownloaded'],
						(string)$path, $alreadyImportedSize, $alreadyImportedNumber, $importTree, $resumeToken, $startedBefore
					);
				}
			}
		} catch (MaxDownloadSizeReachedException $e) {
			return [
				'targetPath' => $targetPath,
				'finished' => false,
			];
		}

		return [
			'targetPath' => $targetPath,
			'finished' => true,
			'totalSeenNumber' => $downloadResult['totalSeenNumber'],
			// not all that is left in the tree: the subfolders of such a folder can be there again, already imported
			'failedFolders' => array_keys(array_intersect_key($this->failedFolders, $importTree)),
		];
	}

	private function downloadDir(
		string $userId,
		Folder $topFolder,
		?int $maxDownloadSize,
		int $downloadedSize,
		int $totalSeenNumber,
		int $nbDownloaded,
		string $path,
		float $alreadyImportedSize,
		int $alreadyImportedNumber,
		array &$importTree,
		?string $resumeToken = null,
		bool $resuming = false,
	): array {
		$newDownloadedSize = (float)$downloadedSize;
		$newTotalSeenNumber = $totalSeenNumber;
		$newNbDownloaded = $nbDownloaded;

		// ensure local folder exists
		if (!$topFolder->nodeExists($path)) {
			$folder = $topFolder->newFolder($path);
		} else {
			$folder = $topFolder->get($path);
		}

		// build Graph endpoint
		$encPath = rawurlencode($path);
		$reqPath = $encPath === '' ? '' : ':' . $encPath . ':';
		$endPoint = 'me/drive/root' . $reqPath . '/children';

		// collect sub-folders for recursive traversal
		/** @var string[] $subDirs */
		$subDirs = [];
		$params = [];
		if ($resumeToken !== null) {
			$params['$skiptoken'] = $resumeToken;
		}
		// Remember this directory as unfinished for as long as its listing is not
		// exhausted. A batch that stops in the middle of it, because it reached its
		// download size, has to come back to it, and to the page it stopped in.
		$importTree[$path] = $resumeToken ?? ($resuming ? self::DIR_STARTED : self::DIR_NOT_STARTED);
		$listingStartedOver = false;
		// the files of a page that is walked again are not files that were "already there": this import downloaded
		// them itself. An earlier batch had already started the first page of a resumed directory.
		$pagesToWalkAgain = $resuming ? 1 : 0;
		$pagesWalked = 0;
		do {
			$this->heartbeat($userId);
			$result = $this->onedriveApiService->request($userId, $endPoint, $params);
			if (isset($result['error']) || !isset($result['value']) || !is_array($result['value'])) {
				if (isset($params['$skiptoken']) && !$listingStartedOver) {
					// the page cannot be listed any more, its token may simply have expired:
					// start the directory over once, the files it already brought are skipped
					// as existing ones
					$this->logger->info(
						'OneDrive could not list a page of ' . ($path === '' ? 'the import folder' : $path) . ', starting the folder over',
						['app' => Application::APP_ID]
					);
					$listingStartedOver = true;
					// how many pages earlier batches walked is not known
					$pagesToWalkAgain = $resuming ? PHP_INT_MAX : $pagesWalked;
					// the tree keeps the page: a later batch tries it first when the first page fails now, too
					unset($params['$skiptoken']);
					$subDirs = [];
					continue;
				}
				// the directory stays in the tree: a later batch tries it again, and an
				// import that ends without it tells the user, see importOnedriveJob()
				$this->logger->warning(
					'OneDrive error listing ' . ($path === '' ? 'the import folder' : $path) . ': ' . ($result['error'] ?? 'no file list in the answer'),
					['app' => Application::APP_ID]
				);
				$this->failedFolders[$path] = true;
				return [
					'downloadedSize' => $newDownloadedSize,
					'totalSeenNumber' => $newTotalSeenNumber,
					'nbDownloaded' => $newNbDownloaded,
				];
			}

			$pageSkipped = 0;
			if (!isset($params['$skiptoken'])) {
				// the first page has begun: a batch that stops inside it has to come back
				// to it, and must not count its files as files that were already there
				$importTree[$path] = self::DIR_STARTED;
			}
			/** @var OneDriveItem $item */
			foreach ($result['value'] as $item) {
				$this->heartbeat($userId);
				if (isset($item['file'])) {
					$newTotalSeenNumber++;
					$fileResult = $this->getFile($userId, $folder, $item, $alreadyImportedSize + $newDownloadedSize, $alreadyImportedNumber + $newNbDownloaded);
					if ($fileResult['status'] === self::FILE_DOWNLOADED) {
						$newDownloadedSize += $fileResult['size'];
						$newNbDownloaded++;
						// the position first and the file count last: a batch killed in between is settled by settleDeadBatchFile()
						$this->saveProgress($userId, $importTree);
						$this->config->setUserValue($userId, Application::APP_ID, 'imported_size', (string)($alreadyImportedSize + $newDownloadedSize));
						$this->config->setUserValue($userId, Application::APP_ID, 'nb_imported_files', (string)($alreadyImportedNumber + $newNbDownloaded));
						$this->config->setUserValue($userId, Application::APP_ID, 'last_onedrive_import_timestamp', (string)(new \DateTime())->getTimestamp());
						$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_downloading');
						if ($maxDownloadSize !== null && $newDownloadedSize >= $maxDownloadSize) {
							throw new MaxDownloadSizeReachedException('Download size limit reached');
						}
					} elseif ($fileResult['status'] === self::FILE_ALREADY_THERE) {
						$pageSkipped++;
					} elseif ($fileResult['status'] === self::FILE_FAILED) {
						$this->saveProgress($userId, $importTree);
						$this->countFailedFile($userId, $item['name']);
						$this->config->deleteUserValue($userId, Application::APP_ID, 'onedrive_import_downloading');
					}
				}
				// folders: remember for recursion
				if (isset($item['folder'])) {
					$subDirs[] = $item['name'];
					// mark for progress tracking
					$subPath = ltrim($path . '/' . $item['name']);
					$importTree[$subPath] = self::DIR_NOT_STARTED;
				}
			}
			if ($pageSkipped > 0 && $pagesToWalkAgain <= 0) {
				// once per listing page, not per file: skipped files are frequent on re-imports
				$this->saveProgress($userId, $importTree);
				$nbSkipped = (int)$this->config->getUserValue($userId, Application::APP_ID, 'nb_skipped_files', '0');
				$this->config->setUserValue($userId, Application::APP_ID, 'nb_skipped_files', (string)($nbSkipped + $pageSkipped));
			} elseif (time() - $this->positionSavedAt >= $this->positionInterval) {
				// For a batch killed in folders without files. Not after each page: that would write the list of all
				// folders left as often as a drive has folders.
				$this->saveProgress($userId, $importTree);
			}
			$pagesToWalkAgain--;
			$pagesWalked++;

			// prepare next page if any
			if (isset($result['@odata.nextLink'])
				&& $result['@odata.nextLink']
				&& preg_match('/\$skiptoken=/i', $result['@odata.nextLink'])
			) {
				$params['$skiptoken'] = preg_replace('/.*\$skiptoken=/', '', $result['@odata.nextLink']);
				// come back to this page, not to the first one, if the import stops here
				$importTree[$path] = $params['$skiptoken'];
			} else {
				// the whole directory has been listed
				unset($importTree[$path]);
				break;
			}
		} while (true);

		// recurse into each sub-directory
		foreach ($subDirs as $dirName) {
			$subResult = $this->downloadDir(
				$userId,
				$topFolder,
				$maxDownloadSize,
				(int)$newDownloadedSize,
				(int)$newTotalSeenNumber,
				(int)$newNbDownloaded,
				$path . '/' . $dirName,
				$alreadyImportedSize,
				$alreadyImportedNumber,
				$importTree
			);
			// update totals from recursive call
			$newDownloadedSize = $subResult['downloadedSize'];
			$newTotalSeenNumber = $subResult['totalSeenNumber'];
			$newNbDownloaded = $subResult['nbDownloaded'];
		}

		// update directory timestamp to match remote lastModifiedDateTime
		$this->touchFolder($userId, $folder, $path);

		return [
			'downloadedSize' => $newDownloadedSize,
			'totalSeenNumber' => $newTotalSeenNumber,
			'nbDownloaded' => $newNbDownloaded,
		];
	}

	/**
	 * @param string $userId
	 * @param Folder $folder
	 * @param string $onedrivePath
	 * @return void
	 * @throws InvalidPathException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws PreConditionNotMetException
	 */
	private function touchFolder(string $userId, Folder $folder, string $onedrivePath): void {
		$left = json_decode($this->config->getUserValue($userId, Application::APP_ID, 'onedrive_import_left_file'), true);
		if (is_array($left) && dirname((string)($left['path'] ?? '')) === $this->normalizeUnicode($folder->getPath())) {
			// The server rescans the files of a folder it touches, after which the cut file left in this one looks
			// changed, and the next Start would not delete it. An import into this folder sets the date once the file is gone.
			return;
		}
		$encPath = rawurlencode($onedrivePath);
		$reqPath = ($encPath === '')
			? ''
			: ':' . $encPath . ':';
		$endPoint = 'me/drive/root' . $reqPath;
		$remoteFolderInfo = $this->onedriveApiService->request($userId, $endPoint);
		if (isset($remoteFolderInfo['lastModifiedDateTime'])) {
			$d = new DateTime($remoteFolderInfo['lastModifiedDateTime']);
			$ts = $d->getTimestamp();
			$folder->touch($ts);
		}
	}

	/**
	 * @param string $userId
	 * @param Folder $folder
	 * @param array $fileItem
	 * @param float $importedSize imported_size before this file
	 * @param int $nbImported nb_imported_files before this file
	 * @return array{status: string, size: float} status is one of the FILE_* constants,
	 *                                            size is only meaningful for FILE_DOWNLOADED
	 */
	private function getFile(string $userId, Folder $folder, array $fileItem, float $importedSize = 0, int $nbImported = 0): array {
		$fileName = $fileItem['name'];
		// the path as the server keeps it: the drive may give a name in another Unicode form
		$path = $this->normalizeUnicode($folder->getPath() . '/' . $fileName);
		// counted already, whether a cut or changed file of it is there or not
		if (in_array($path, $this->countedFiles, true)) {
			return ['status' => self::FILE_COUNTED, 'size' => 0.0];
		}
		try {
			$fileExists = $folder->nodeExists($fileName);
		} catch (ForbiddenException $e) {
			// it is counted as a failed file below, so say why: the notification that
			// reports it points at the log
			$this->logger->warning('OneDrive cannot check whether file ' . $fileName . ' is already there: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			return ['status' => self::FILE_FAILED, 'size' => 0.0];
		}
		if ($fileExists) {
			return ['status' => self::FILE_ALREADY_THERE, 'size' => 0.0];
		}

		// which file a batch killed from here on leaves cut, with the counters it does not cover yet
		$unfinished = ['path' => $path, 'since' => time(), 'nb' => $nbImported, 'size' => $importedSize];
		if ($this->importFolderPath !== null) {
			$unfinished['target'] = $this->importFolderPath;
		}
		if (isset($fileItem['size']) && is_int($fileItem['size'])) {
			$unfinished['expect'] = $fileItem['size'];
		}
		$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_downloading', (string)json_encode($unfinished));
		$savedFile = $folder->newFile($fileName);
		$unfinished['id'] = $savedFile->getId();
		$unfinished['etag'] = $savedFile->getEtag();
		$this->config->setUserValue($userId, Application::APP_ID, 'onedrive_import_downloading', (string)json_encode($unfinished));
		$res = $this->downloadFile($userId, $savedFile, $fileItem['@microsoft.graph.downloadUrl'] ?? null);
		if (isset($res['error'])) {
			// The URL from the folder listing is only valid for about an hour, so on a long
			// import it may have expired by the time this file is reached. Fetch a fresh URL
			// for the item and try once more; this also covers transient network errors.
			$freshUrl = isset($fileItem['id'])
				? $this->onedriveApiService->getDownloadUrl($userId, $fileItem['id'])
				: null;
			if ($freshUrl !== null) {
				$res = $this->downloadFile($userId, $savedFile, $freshUrl);
			}
		}
		if (isset($res['error'])) {
			$this->logger->warning('OneDrive error downloading file ' . $fileName . ' : ' . $res['error'], ['app' => Application::APP_ID]);
			if ($savedFile->isDeletable()) {
				$savedFile->delete();
			}
			return ['status' => self::FILE_FAILED, 'size' => 0.0];
		}

		if (isset($fileItem['lastModifiedDateTime'])) {
			$d = new DateTime($fileItem['lastModifiedDateTime']);
			$ts = $d->getTimestamp();
			$savedFile->touch($ts);
		} else {
			$savedFile->touch();
		}
		$stat = $savedFile->stat();
		return ['status' => self::FILE_DOWNLOADED, 'size' => (float)($stat['size'] ?? 0)];
	}

	/**
	 * Download $url into $file, truncating whatever an earlier attempt may have written.
	 *
	 * @param string $userId
	 * @param File $file
	 * @param ?string $url
	 * @return array request result, error under 'error' on failure
	 */
	private function downloadFile(string $userId, File $file, ?string $url): array {
		if ($url === null) {
			return ['error' => 'no download URL'];
		}
		$resource = $file->fopen('w');
		if ($resource === false) {
			return ['error' => 'could not open local file for writing'];
		}
		// a big file takes a while, the batch is alive as long as it arrives
		$res = $this->onedriveApiService->fileRequest($url, $resource, fn () => $this->heartbeat($userId));
		if (is_resource($resource)) {
			fclose($resource);
		}
		if (isset($res['size'])) {
			// SMB and SFTP storages write the end of a file when it is closed, and do not say when that fails
			$size = $file->stat()['size'] ?? 0;
			if ((float)$size !== (float)$res['size']) {
				return ['error' => 'only ' . $size . ' of ' . $res['size'] . ' bytes are in the file, is the storage full?'];
			}
		}
		return $res;
	}
}
