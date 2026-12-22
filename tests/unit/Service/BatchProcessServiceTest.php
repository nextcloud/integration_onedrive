<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Tests;

use OCA\Onedrive\Service\BatchProcessService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BatchProcessServiceTest extends TestCase {

	private BatchProcessService $service;

	public function setUp(): void {
		parent::setUp();
		$this->service = new BatchProcessService();
		if ($this->service->current() === '') {
			$this->markTestSkipped('this system does not show its processes under /proc');
		}
	}

	public function testALiveProcessIsNotGone(): void {
		$this->assertFalse($this->service->isGone($this->service->current()));
	}

	public function testAProcessThatExitedIsGone(): void {
		$child = proc_open([PHP_BINARY, '-r', ''], [], $pipes);
		$this->assertIsResource($child);
		$pid = proc_get_status($child)['pid'];
		proc_close($child);
		$process = json_decode($this->service->current(), true);
		$process['pid'] = $pid;

		$this->assertTrue($this->service->isGone((string)json_encode($process)));
	}

	public function testAnotherProcessThatGotTheSameIdLaterMeansTheBatchIsGone(): void {
		$process = json_decode($this->service->current(), true);
		// this process's id, but a process that started at another time
		$process['start'] = (string)((int)$process['start'] + 1);

		$this->assertTrue($this->service->isGone((string)json_encode($process)));
	}

	public function testAProcessOfAnotherMachineOrOfAnOlderVersionIsNeverGone(): void {
		$process = json_decode($this->service->current(), true);
		$process['machine'] = 'another-host|another-boot|pid:[1]';
		$process['pid'] = 999999999;

		$this->assertFalse($this->service->isGone((string)json_encode($process)), 'only the timeout can tell for another machine');
		$this->assertFalse($this->service->isGone(''), 'an older version did not note its process');
	}

	public static function functionsAHostCanDisable(): array {
		return [['getmypid'], ['gethostname'], ['readlink']];
	}

	#[DataProvider('functionsAHostCanDisable')]
	public function testAPhpWithADisabledFunctionCannotTell(string $function): void {
		$process = json_decode($this->service->current(), true);
		$process['pid'] = 999999999;

		$this->assertSame('["",false]', $this->runInAnotherPhp(
			['-d', 'disable_functions=' . $function],
			'require $argv[1]; $s = new OCA\Onedrive\Service\BatchProcessService(); echo json_encode([$s->current(), $s->isGone($argv[2])]);',
			(string)json_encode($process),
		));
	}

	public function testAHiddenProcessIsNotGone(): void {
		// /proc mounted with hidepid: it does not show the processes of other users and of a web server
		$this->assertSame('false', $this->runInAnotherPhp(
			[],
			'namespace OCA\Onedrive\Service; function file_exists(string $path): bool { return !preg_match("~^/proc/\d+~", $path); }'
				. ' require $argv[1]; echo json_encode((new BatchProcessService())->isGone($argv[2]));',
			$this->service->current(),
		));
	}

	private function runInAnotherPhp(array $options, string $code, string $process): string {
		$child = proc_open(
			[PHP_BINARY, ...$options, '-r', $code, '--', __DIR__ . '/../../../lib/Service/BatchProcessService.php', $process],
			[1 => ['pipe', 'w']],
			$pipes,
		);
		$this->assertIsResource($child);
		$output = (string)stream_get_contents($pipes[1]);
		proc_close($child);
		return $output;
	}
}
