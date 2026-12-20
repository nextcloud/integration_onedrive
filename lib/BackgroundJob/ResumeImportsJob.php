<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Onedrive\BackgroundJob;

use OCA\Onedrive\AppInfo\Application;
use OCA\Onedrive\Service\OnedriveStorageAPIService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Config\IUserConfig;
use OCP\IUserManager;

/**
 * Queues the import job again for every import in progress that has no job and no live batch.
 */
class ResumeImportsJob extends TimedJob {

	/** How often it looks, at most, in seconds; it looks as often as a batch can count as dead when that is sooner. */
	private const INTERVAL = 900;

	public function __construct(
		ITimeFactory $time,
		private OnedriveStorageAPIService $service,
		private IUserConfig $userConfig,
		private IUserManager $userManager,
	) {
		parent::__construct($time);
		$this->setInterval(min(self::INTERVAL, $this->service->getJobTimeout()));
	}

	/**
	 * @param mixed $argument
	 */
	protected function run($argument): void {
		foreach ($this->userConfig->searchUsersByValueString(Application::APP_ID, 'importing_onedrive', '1') as $userId) {
			// a user the backend no longer knows, the import job cannot run for them
			if ($this->userManager->userExists($userId)) {
				$this->service->queueIfStuck($userId);
			}
		}
	}
}
