<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Tests;

use OCA\Onedrive\BackgroundJob\ResumeImportsJob;
use OCA\Onedrive\Service\OnedriveStorageAPIService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

class ResumeImportsJobTest extends TestCase {

	public function testEveryImportInProgressOfAKnownUserIsLookedAt(): void {
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('searchUsersByValueString')
			->with('integration_onedrive', 'importing_onedrive', '1')
			->willReturnCallback(static function () {
				yield 'alice';
				yield 'gone';
				yield 'bob';
			});
		// a user the backend no longer knows
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('userExists')->willReturnCallback(static fn (string $userId) => $userId !== 'gone');
		$service = $this->createMock(OnedriveStorageAPIService::class);
		$service->method('getJobTimeout')->willReturn(3600);
		$looked = [];
		$service->method('queueIfStuck')->willReturnCallback(static function (string $userId) use (&$looked): bool {
			$looked[] = $userId;
			return true;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(10000);

		$job = new ResumeImportsJob($time, $service, $userConfig, $userManager);
		$job->start($this->createMock(IJobList::class));

		$this->assertSame(['alice', 'bob'], $looked);
		$this->assertSame(900, $job->getInterval(), 'every 15 minutes with the default timeout');
	}

	public function testItLooksAsOftenAsABatchCanCountAsDeadWhenThatIsSooner(): void {
		$service = $this->createMock(OnedriveStorageAPIService::class);
		$service->method('getJobTimeout')->willReturn(600);

		$job = new ResumeImportsJob($this->createMock(ITimeFactory::class), $service, $this->createMock(IUserConfig::class), $this->createMock(IUserManager::class));

		$this->assertSame(600, $job->getInterval());
	}
}
