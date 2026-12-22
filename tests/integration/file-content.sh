#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Imports a drive that answers "busy" first for a small and a big file, without and with server-side
# encryption, and checks that every file can be read from Nextcloud with the content it has on the drive.
#
# Run it as interrupted-import.sh, see there. It leaves the encryption app disabled.

set -u

occ() {
	php occ --no-warnings "$@"
}

APP=integration_onedrive
STUB=${STUB:-http://127.0.0.1:8099}
FAILED=0

import_and_compare() { # user
	local user=$1 compared=0 size sha1 path file
	file=$(mktemp)
	OC_PASS="test-$1-pass" occ user:add --password-from-env "$user" >/dev/null || return 1
	ONEDRIVE_REFRESH_TOKEN=stub-refresh-token ONEDRIVE_ACCESS_TOKEN=stub-access-token \
		occ "$APP:setup-user" "$user" stub-user --tokens-from-env >/dev/null
	occ user:setting "$user" "$APP" token_expires_at "$(($(date +%s) + 86400))"
	curl -fs "$STUB/control/use-drive?name=interrupt" >/dev/null || return 1
	for path in /a.txt /big.bin; do
		curl -fs -G "$STUB/control/busy" --data-urlencode "what=$path" >/dev/null || return 1
	done
	occ "$APP:start-import" "$user" >/dev/null
	# a cron run in the second the job was queued in can end before it reaches the job
	for _ in {1..30}; do
		php -f cron.php >/dev/null 2>&1
		[ "$(occ user:setting "$user" "$APP" importing_onedrive 2>/dev/null | tail -1)" = 1 ] || break
		sleep 1
	done
	while read -r size sha1 path; do
		compared=$((compared + 1))
		: > "$file"
		if ! occ files:get "$user/files/OneDrive import/$path" "$file" >/dev/null 2>&1; then
			echo "FAIL [$user]: $path cannot be read"
			FAILED=$((FAILED + 1))
		elif [ "$(sha1sum < "$file" | cut -d' ' -f1)" != "$sha1" ]; then
			echo "FAIL [$user]: $path has $(stat -c %s "$file") bytes and not the content of the drive, $size bytes"
			FAILED=$((FAILED + 1))
		fi
	done < <(curl -fs "$STUB/control/manifest" | php -r '
		foreach (json_decode(stream_get_contents(STDIN), true)["files"] as $file) {
			echo $file["size"], " ", $file["sha1"], " ", $file["path"], "\n";
		}')
	rm -f "$file"
	if [ "$compared" -lt 2 ]; then
		echo "FAIL [$user]: the stub does not say which files its drive has"
		FAILED=$((FAILED + 1))
	fi
	if ! curl -fs "$STUB/control/manifest" | grep -q '"busy":0'; then
		echo "FAIL [$user]: a download did not get the busy answer"
		FAILED=$((FAILED + 1))
	fi
	echo "[$user] $compared files compared, $FAILED problem(s) so far"
}

import_and_compare plain || FAILED=$((FAILED + 1))

occ app:enable encryption && occ encryption:enable || FAILED=$((FAILED + 1))
import_and_compare encrypted || FAILED=$((FAILED + 1))
# the files must really be encrypted, or the comparison says nothing
if ! head -c 6 "$(occ config:system:get datadirectory)/encrypted/files/OneDrive import/a.txt" | grep -q HBEGIN; then
	echo "FAIL [encrypted]: the imported files are not encrypted"
	FAILED=$((FAILED + 1))
fi
occ encryption:disable
occ app:disable encryption

exit "$FAILED"
