<?php

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Onedrive\Service;

/**
 * What an imported calendar, address book or event is called in Nextcloud: in its address, and where users read it.
 */
class DavName {
	/** the longest address the server takes, in bytes */
	private const MAX_URI_LENGTH = 255;

	/** the longest name that fits into the database, in characters */
	private const MAX_DISPLAY_NAME_LENGTH = 255;

	/**
	 * The last part of the DAV address. A name that works there is used as it is, as in earlier versions: the next import
	 * finds what is there by it.
	 */
	public static function uri(string $name): string {
		// a slash would split the address in two
		$uri = str_replace('/', '%2F', $name);
		if (strlen($uri) <= self::MAX_URI_LENGTH) {
			return $uri;
		}
		// the checksum tells long names apart that only differ at the end
		$checksum = '-' . md5($name);
		return mb_strcut($uri, 0, self::MAX_URI_LENGTH - strlen($checksum), 'UTF-8') . $checksum;
	}

	public static function displayName(string $name): string {
		return mb_strlen($name, 'UTF-8') <= self::MAX_DISPLAY_NAME_LENGTH
			? $name
			: mb_substr($name, 0, self::MAX_DISPLAY_NAME_LENGTH - 1, 'UTF-8') . '…';
	}
}
