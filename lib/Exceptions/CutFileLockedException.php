<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Exceptions;

use Exception;

/** The walk reached the file a dead batch cut while that file is still locked. */
class CutFileLockedException extends Exception {
}
