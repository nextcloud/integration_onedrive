<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Onedrive\Service;

/**
 * Tells whether the process that ran an import batch is gone, where the system lets it see that.
 */
class BatchProcessService {

	/**
	 * This process as another one on the same machine can find it again, empty when the system does not tell.
	 */
	public function current(): string {
		if (!function_exists('getmypid') || !function_exists('gethostname') || !function_exists('readlink')) {
			// disabled by some hosts
			return '';
		}
		$start = $this->startTime('self');
		$namespace = @readlink('/proc/self/ns/pid');
		$bootId = @file_get_contents('/proc/sys/kernel/random/boot_id');
		if ($start === null || $namespace === false || $bootId === false) {
			return '';
		}
		return (string)json_encode([
			'machine' => gethostname() . '|' . trim($bootId) . '|' . $namespace,
			'pid' => getmypid(),
			'start' => $start,
		]);
	}

	/**
	 * Whether the process described by current() is gone for sure, false when this process cannot tell.
	 */
	public function isGone(string $process): bool {
		$then = json_decode($process, true);
		$now = json_decode($this->current(), true);
		if (!is_array($then) || !is_array($now) || ($then['machine'] ?? null) !== $now['machine'] || !is_int($then['pid'] ?? null)) {
			return false;
		}
		if (!file_exists('/proc/1')) {
			// mounted with hidepid: a process that is not there can be hidden, as the ones of the web server are
			return false;
		}
		if (!file_exists('/proc/' . $then['pid'])) {
			return true;
		}
		$start = $this->startTime((string)$then['pid']);
		// another process that got the same id
		return $start !== null && $start !== ($then['start'] ?? null);
	}

	/**
	 * When the process started, in clock ticks since boot, null when it cannot be read.
	 */
	private function startTime(string $pid): ?string {
		$stat = @file_get_contents('/proc/' . $pid . '/stat');
		if ($stat === false || ($end = strrpos($stat, ')')) === false) {
			return null;
		}
		// the fields after the command name, the start time is the 22nd field of the line
		$fields = explode(' ', trim(substr($stat, $end + 2)));
		return $fields[19] ?? null;
	}
}
