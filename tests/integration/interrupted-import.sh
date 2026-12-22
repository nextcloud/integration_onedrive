#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Kills the cron process while it runs a OneDrive files import and checks that the import
# continues on its own, with nothing but cron running, and ends with exactly the files of the drive.
#
# Run it from the Nextcloud root as the user cron runs as, with the app pointed at the Graph stub
# and the stub started with a few workers, its log going to STUB_LOG:
#
#   PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8099 apps/integration_onedrive/tests/integration/graph-stub.php > stub.log 2>&1 &
#   occ config:app:set integration_onedrive api_base_url --value http://127.0.0.1:8099/v1.0/ --lazy
#   bash apps/integration_onedrive/tests/integration/interrupted-import.sh [scenario...]
#
# Without arguments every scenario runs. Each one imports for its own user, the exit code is the
# number of scenarios that failed.

set -u

# occ without the warnings some PHP builds print first (PCNTL functions disabled), the script parses its output
occ() {
	php occ --no-warnings "$@"
}

APP=integration_onedrive
STUB=${STUB:-http://127.0.0.1:8099}
STUB_LOG=${STUB_LOG:-stub.log}
NC_URL=${NC_URL:-http://localhost:8080}
# seconds of cron runs an import gets to continue after cron was killed
RECOVERY_DEADLINE=${RECOVERY_DEADLINE:-120}
# a batch that shows no sign of life for this many seconds counts as dead
JOB_TIMEOUT=${JOB_TIMEOUT:-10}
# the locks a killed process leaves expire after this many seconds
LOCK_TTL=5
# 1 MB batches: the drive takes three of them
BATCH_SIZE=1000000

DATADIR=$(occ config:system:get datadirectory)
CRON_PID=
USER_ID=
LOG_START=0
NC_LOG_START=0
FAILURES=()
# files of the folder that check_folder leaves out of the comparison
KEPT_FILES=()

log() {
	echo "[$(date -u +%H:%M:%S)] $*"
}

problem() {
	echo "FAIL [$USER_ID]: $*"
	SCENARIO_OK=0
}

# a user setting, empty if it is not set
setting() {
	occ user:setting "$1" "$APP" "$2" 2>/dev/null | grep -v '^The setting does not exist' | tail -1
}

target() {
	echo "$DATADIR/$USER_ID/files/OneDrive import"
}

password() {
	echo "test-$1-pass"
}

# --- cron ---------------------------------------------------------------------------------

cron_alive() {
	local state
	[ -n "$CRON_PID" ] || return 1
	state=$(cut -d' ' -f3 "/proc/$CRON_PID/stat" 2>/dev/null)
	[ -n "$state" ] && [ "$state" != Z ]
}

start_cron() {
	php -f cron.php >/dev/null 2>&1 &
	CRON_PID=$!
}

reap_cron() {
	if [ -n "$CRON_PID" ]; then
		wait "$CRON_PID" 2>/dev/null
		CRON_PID=
	fi
}

importing() {
	[ "$(setting "$USER_ID" importing_onedrive)" = "1" ]
}

# the server removes expired file locks with a job every 5 minutes, the test runs it at once
expire_dead_locks() {
	occ background-job:execute "$LOCK_CLEANUP_JOB" --force-execute >/dev/null 2>&1
}

# a queued job waits five minutes before it looks at a batch again, the test does not wait for that
jobs_due_now() {
	php -r 'require "lib/base.php";
		$qb = \OCP\Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
		$qb->update("jobs")->set("last_checked", $qb->createNamedParameter(0))
			->where($qb->expr()->eq("class", $qb->createNamedParameter("OCA\\Onedrive\\BackgroundJob\\ImportOnedriveJob")))->executeStatement();'
}

# the watchdog stays off, so that a case shows what the queued job does on its own
watchdog_off() {
	php -r 'require "lib/base.php";
		$qb = \OCP\Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
		$qb->update("jobs")->set("last_run", $qb->createNamedParameter(time() + 86400))
			->where($qb->expr()->eq("class", $qb->createNamedParameter("OCA\\Onedrive\\BackgroundJob\\ResumeImportsJob")))->executeStatement();'
}

# the watchdog is due now, whatever interval an earlier case left it with
watchdog_due_now() {
	php -r 'require "lib/base.php";
		$qb = \OCP\Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
		$qb->update("jobs")->set("last_run", $qb->createNamedParameter(0))->set("last_checked", $qb->createNamedParameter(0))
			->where($qb->expr()->eq("class", $qb->createNamedParameter("OCA\\Onedrive\\BackgroundJob\\ResumeImportsJob")))->executeStatement();'
}

# the user's import jobs are gone from the job list
remove_jobs() {
	local id
	for id in $(occ background-job:list -c 'OCA\Onedrive\BackgroundJob\ImportOnedriveJob' --output=json 2>/dev/null | php -r 'foreach (json_decode(stream_get_contents(STDIN), true) ?: [] as $j) { $a = is_string($j["argument"]) ? json_decode($j["argument"], true) : $j["argument"]; if (($a["user_id"] ?? "") === $argv[1]) echo $j["id"], "\n"; }' "$USER_ID"); do
		echo y | occ background-job:delete "$id" >/dev/null 2>&1
	done
	log "job removed: $(occ background-job:list -c 'OCA\Onedrive\BackgroundJob\ImportOnedriveJob' 2>/dev/null | grep -c "\"user_id\":\"$USER_ID\"") left"
}

# Run cron back to back until the condition "$@" holds, then send the cron process that is
# running the signal. Gives up when the import ends or after the given seconds.
kill_cron_when() { # signal, seconds, condition...
	local signal=$1 deadline=$(($(date +%s) + $2)) next_check=0
	shift 2
	while [ "$(date +%s)" -lt "$deadline" ]; do
		if ! cron_alive; then
			reap_cron
			start_cron
		fi
		if "$@"; then
			kill -s "$signal" "$CRON_PID"
			reap_cron
			# the stub stops serving the killed process
			curl -fs "$STUB/control/release" >/dev/null
			log "sent SIG$signal to cron ($*)"
			return 0
		fi
		if [ "$(date +%s)" -ge "$next_check" ]; then
			if ! importing; then
				reap_cron
				return 2
			fi
			expire_dead_locks
			next_check=$(($(date +%s) + 2))
		fi
		sleep 0.1
	done
	# a cron run still busy with a slowed download would take long to end by itself
	cron_alive && kill -s KILL "$CRON_PID"
	reap_cron
	return 1
}

# Run cron back to back, as a busy instance would, until the import is over.
cron_until_done() { # seconds
	local deadline=$(($(date +%s) + $1)) runs=0
	while [ "$(date +%s)" -lt "$deadline" ]; do
		php -f cron.php >/dev/null 2>&1
		runs=$((runs + 1))
		expire_dead_locks
		if ! importing; then
			log "import over after $runs more cron run(s)"
			return 0
		fi
		sleep 1
	done
	log "import still not over after $runs cron runs in $1 seconds: importing_onedrive=$(setting "$USER_ID" importing_onedrive) onedrive_import_running=$(setting "$USER_ID" onedrive_import_running)"
	return 1
}

# the server log since the case began
server_log() {
	tail -n +$((NC_LOG_START + 1)) "$DATADIR/nextcloud.log"
}

# --- conditions ---------------------------------------------------------------------------

manifest() { # sha1 size path, one line per file of the drive
	curl -fs "$STUB/control/manifest" | php -r '
		foreach (json_decode(stream_get_contents(STDIN), true)["files"] as $f) {
			echo $f["sha1"], " ", $f["size"], " ", $f["path"], "\n";
		}' | LC_ALL=C sort -k3
}

size_on_drive() { # path
	manifest | awk -v p="$1" '{ line = $0; sub(/^[^ ]+ [^ ]+ /, "", line); if (line == p) print $2 }'
}

# the file is there, but not complete
partial() { # path, full size
	local f
	f="$(target)/$1"
	[ -f "$f" ] || return 1
	local size
	size=$(stat -c%s "$f")
	[ "$size" -gt 0 ] && [ "$size" -lt "$2" ]
}

# the stub has been asked for the slowed point the given number of times or more
stub_waited() { # point, times
	[ "$(tail -n +$((LOG_START + 1)) "$STUB_LOG" | grep -cF "stub WAIT $1")" -ge "$2" ]
}

# the file is on its way for the given time, the slowed download of it has begun and part of it
# has arrived
downloading() { # path, full size, times
	stub_waited "download:/$1" "$3" && partial "$1" "$2"
}

# --- checks -------------------------------------------------------------------------------

notifications() { # "subject | message", one line per notification of the app
	curl -s -u "$USER_ID:$(password "$USER_ID")" -H 'OCS-APIRequest: true' -H 'Accept: application/json' \
		"$NC_URL/ocs/v2.php/apps/notifications/api/v2/notifications" | php -r '
		foreach (json_decode(stream_get_contents(STDIN), true)["ocs"]["data"] ?? [] as $n) {
			if (($n["app"] ?? "") === "integration_onedrive") {
				echo $n["subject"], " | ", $n["message"] ?? "", "\n";
			}
		}'
}

clear_notifications() {
	curl -fs -X DELETE -u "$USER_ID:$(password "$USER_ID")" -H 'OCS-APIRequest: true' \
		"$NC_URL/ocs/v2.php/apps/notifications/api/v2/notifications" >/dev/null
}

check_folder() { # paths of the drive that must not be in the folder
	local expected actual
	expected=$(manifest | while read -r sha size path; do
		for skip in "$@"; do [ "$path" = "$skip" ] && continue 2; done
		echo "$sha $size $path"
	done)
	actual=$(cd "$(target)" && find . -type f -printf '%P\n' | LC_ALL=C sort | while IFS= read -r f; do
		for keep in "${KEPT_FILES[@]}"; do [ "$f" = "$keep" ] && continue 2; done
		echo "$(sha1sum < "$f" | cut -d' ' -f1) $(stat -c%s "$f") $f"
	done)
	if [ "$expected" != "$actual" ]; then
		problem "the target folder does not hold the files of the drive (< drive, > folder):"
		diff <(echo "$expected") <(echo "$actual") | grep '^[<>]'
	else
		log "the target folder holds the $(echo "$actual" | grep -c .) expected files, sizes and SHA-1 hashes match"
	fi
}

check_notification() { # expected "subject | message"
	local said
	said=$(notifications)
	if [ "$said" != "$1" ]; then
		problem "expected exactly this notification: $1"
		echo "got: ${said:-nothing}"
	else
		log "notification: $said"
	fi
}

check_over() {
	if importing; then
		problem "the import is still in progress"
	fi
	local queued
	queued=$(occ background-job:list -c 'OCA\Onedrive\BackgroundJob\ImportOnedriveJob' 2>/dev/null | grep -c "\"user_id\":\"$USER_ID\"")
	if [ "$queued" != "0" ]; then
		problem "an import job is still queued"
	fi
}

# how often each file was downloaded from the stub since the scenario began
check_downloads() { # path=times for the files not downloaded exactly once
	local id path times expected
	while read -r id path; do
		expected=1
		for e in "$@"; do [ "${e%=*}" = "$path" ] && expected=${e##*=}; done
		times=$(tail -n +$((LOG_START + 1)) "$STUB_LOG" | grep -cE "stub GET /download/$id\?source=listing -> 200")
		if [ "$times" != "$expected" ]; then
			problem "$path was downloaded $times time(s), expected $expected"
		fi
	done < <(curl -fs "$STUB/control/manifest" | php -r '
		foreach (json_decode(stream_get_contents(STDIN), true)["files"] as $f) {
			echo $f["id"], " ", $f["path"], "\n";
		}')
}

# --- scenarios ----------------------------------------------------------------------------

begin() { # user, slowed points as point=seconds
	USER_ID=$1
	shift
	SCENARIO_OK=1
	echo
	log "=== $USER_ID ==="
	# a run before this one on the same instance left the user
	occ user:delete "$USER_ID" >/dev/null 2>&1
	OC_PASS=$(password "$USER_ID") occ user:add --password-from-env "$USER_ID" >/dev/null
	# the first login sets up the user's files, not to be mixed up with the import
	notifications >/dev/null
	ONEDRIVE_REFRESH_TOKEN=stub-refresh-token ONEDRIVE_ACCESS_TOKEN=stub-access-token \
		occ "$APP:setup-user" "$USER_ID" stub-user --tokens-from-env >/dev/null
	# the stub has no token endpoint, keep the stored token valid
	occ user:setting "$USER_ID" "$APP" token_expires_at "$(($(date +%s) + 86400))"
	curl -fs "$STUB/control/use-drive?name=interrupt" >/dev/null
	for point in "$@"; do
		curl -fs -G "$STUB/control/slow" --data-urlencode "what=${point%=*}" --data-urlencode "seconds=${point##*=}" >/dev/null
	done
	LOG_START=$(wc -l < "$STUB_LOG")
	NC_LOG_START=$(wc -l < "$DATADIR/nextcloud.log" 2>/dev/null || echo 0)
	occ "$APP:start-import" "$USER_ID"
}

end() {
	if [ "$SCENARIO_OK" = "1" ]; then
		log "PASS $USER_ID"
	else
		log "FAIL $USER_ID"
		FAILURES+=("$USER_ID")
	fi
}

# SIGKILL, as the OOM killer sends it, while a file of the first batch is being downloaded
scenario_download_kill() {
	begin kill-download "download:/big.bin=8"
	if kill_cron_when KILL 120 downloading big.bin "$(size_on_drive big.bin)" 1; then
		cron_until_done "$RECOVERY_DEADLINE"
	else
		problem "big.bin was never caught being downloaded"
	fi
	check_over
	check_folder
	check_notification "11 files were imported from OneDrive storage. | "
	# only the file that was being downloaded is fetched again
	check_downloads big.bin=2
	end
}

# SIGTERM, as a service manager stopping cron sends it, while a later batch downloads a file
# from the second listing page of a sub-folder
scenario_download_term() {
	begin term-download "download:/photos/p3.jpg=8"
	if kill_cron_when TERM 120 downloading photos/p3.jpg "$(size_on_drive photos/p3.jpg)" 1; then
		cron_until_done "$RECOVERY_DEADLINE"
	else
		problem "p3.jpg was never caught being downloaded"
	fi
	check_over
	check_folder
	check_notification "11 files were imported from OneDrive storage. | "
	check_downloads photos/p3.jpg=2
	end
}

# killed while waiting for a listing page, no download going on
scenario_listing_kill() {
	begin kill-listing "listing:/photos#2=8"
	if kill_cron_when KILL 120 stub_waited "listing:/photos#2" 1; then
		cron_until_done "$RECOVERY_DEADLINE"
	else
		problem "the listing was never caught being waited for"
	fi
	check_over
	check_folder
	check_notification "11 files were imported from OneDrive storage. | "
	check_downloads
	end
}

# killed at the very end of the import, every file is there but the import is not over
scenario_end_kill() {
	begin kill-end "folder:/photos=6"
	if kill_cron_when KILL 120 stub_waited "folder:/photos" 1; then
		cron_until_done "$RECOVERY_DEADLINE"
	else
		problem "the end of the import was never caught"
	fi
	check_over
	check_folder
	check_notification "11 files were imported from OneDrive storage. | "
	check_downloads
	end
}

# a file that cannot be downloaded before cron is killed, every time: the import goes on
# without it and reports it, instead of trying forever
scenario_poison_file() {
	begin poison-file "download:/photos/p3.jpg=600"
	local kills=0 size
	size=$(size_on_drive photos/p3.jpg)
	while [ "$kills" -lt 8 ]; do
		kill_cron_when KILL "$RECOVERY_DEADLINE" downloading photos/p3.jpg "$size" $((kills + 1))
		case $? in
			0) kills=$((kills + 1)) ;;
			2) break ;;
			*)
				problem "the import did not get back to p3.jpg after $kills kill(s)"
				break
				;;
		esac
	done
	log "cron was killed $kills time(s) while downloading p3.jpg"
	if [ "$SCENARIO_OK" = "1" ]; then
		cron_until_done "$RECOVERY_DEADLINE"
	fi
	check_over
	check_folder photos/p3.jpg
	check_notification "10 files were imported from OneDrive storage. 1 file could not be downloaded, check the server logs for details. | Could not download: p3.jpg"
	end
}

# a batch that is killed again and again before it gets any further, outside of a download:
# the import stops and says so instead of staying in progress forever
scenario_no_progress() {
	begin no-progress "listing:/photos#2=600"
	local kills=0
	while [ "$kills" -lt 8 ]; do
		kill_cron_when KILL "$RECOVERY_DEADLINE" stub_waited "listing:/photos#2" $((kills + 1))
		case $? in
			0) kills=$((kills + 1)) ;;
			2) break ;;
			*)
				problem "the import did not get back to the listing after $kills kill(s)"
				break
				;;
		esac
	done
	log "cron was killed $kills time(s) while waiting for the listing"
	check_over
	check_folder photos/p3.jpg photos/p4.jpg
	check_notification "The import of your OneDrive files stopped before it was finished, check the server logs for details. | 9 files were imported from OneDrive storage."
	if ! server_log | grep -q "import of $USER_ID stopped"; then
		problem "the log does not say why the import stopped"
	fi
	end
}

# the user cancels the import that was interrupted and starts it again right away
scenario_cancel_restart() {
	begin cancel-restart "download:/big.bin=8"
	if kill_cron_when KILL 120 downloading big.bin "$(size_on_drive big.bin)" 1; then
		cancel
		curl -fs -G "$STUB/control/slow" --data-urlencode "what=download:/big.bin" --data-urlencode "seconds=0" >/dev/null
		occ "$APP:start-import" "$USER_ID"
		cron_until_done "$RECOVERY_DEADLINE"
	else
		problem "big.bin was never caught being downloaded"
	fi
	check_over
	check_folder
	check_notification "9 files were imported from OneDrive storage. 2 files were already there. | "
	end
}

# what the settings page sends when the import is cancelled
cancel() {
	occ user:setting "$USER_ID" "$APP" importing_onedrive 0
	occ user:setting "$USER_ID" "$APP" last_onedrive_import_timestamp 0
	occ user:setting "$USER_ID" "$APP" imported_size 0
}

# the same with the default timeout of an hour: the killed process is gone, the new import does not wait for the timeout
scenario_cancel_restart_default() {
	occ config:app:delete "$APP" import_job_timeout >/dev/null
	begin cancel-restart-default "download:/big.bin=8"
	if kill_cron_when KILL 120 downloading big.bin "$(size_on_drive big.bin)" 1; then
		sleep $((LOCK_TTL + 1))
		expire_dead_locks
		cancel
		curl -fs -G "$STUB/control/slow" --data-urlencode "what=download:/big.bin" --data-urlencode "seconds=0" >/dev/null
		occ "$APP:start-import" "$USER_ID"
		cron_until_done 60
	else
		problem "big.bin was never caught being downloaded"
	fi
	check_over
	check_folder
	check_notification "9 files were imported from OneDrive storage. 2 files were already there. | "
	occ config:app:set "$APP" import_job_timeout --value "$JOB_TIMEOUT" --lazy >/dev/null
	end
}

# cancelled after a kill and not started again: the cut file goes, nothing is left marked as running
scenario_cancel_only() {
	begin cancel-only "download:/big.bin=8"
	if kill_cron_when KILL 120 downloading big.bin "$(size_on_drive big.bin)" 1; then
		cancel
		local i
		for i in $(seq 1 20); do
			php -f cron.php >/dev/null 2>&1
			expire_dead_locks
			[ "$(setting "$USER_ID" onedrive_import_running)" = "0" ] && break
			sleep 1
		done
	else
		problem "big.bin was never caught being downloaded"
	fi
	if [ -e "$(target)/big.bin" ]; then
		problem "the cut big.bin is still there ($(stat -c%s "$(target)/big.bin") bytes)"
	fi
	if [ "$(setting "$USER_ID" onedrive_import_running)" != "0" ] || [ -n "$(setting "$USER_ID" onedrive_import_downloading)" ]; then
		problem "the dead batch is still marked: running=$(setting "$USER_ID" onedrive_import_running) downloading=$(setting "$USER_ID" onedrive_import_downloading)"
	fi
	check_over
	check_notification ""
	end
}

# two files on one listing page that are killed every time: each is given up once and counted once
scenario_two_poison() {
	begin two-poison "download:/photos/p3.jpg=600" "download:/photos/p4.jpg=600"
	local kills=0
	either() { stub_waited "download:/photos/p" "$1" && { partial photos/p3.jpg "$(size_on_drive photos/p3.jpg)" || partial photos/p4.jpg "$(size_on_drive photos/p4.jpg)"; }; }
	while [ "$kills" -lt 12 ]; do
		kill_cron_when KILL "$RECOVERY_DEADLINE" either $((kills + 1))
		case $? in
			0) kills=$((kills + 1)) ;;
			2) break ;;
			*)
				problem "the import did not get back to p3.jpg or p4.jpg after $kills kill(s)"
				break
				;;
		esac
	done
	log "cron was killed $kills time(s)"
	if [ "$SCENARIO_OK" = "1" ]; then
		cron_until_done "$RECOVERY_DEADLINE"
	fi
	check_over
	check_folder photos/p3.jpg photos/p4.jpg
	check_notification "9 files were imported from OneDrive storage. 2 files could not be downloaded, check the server logs for details. | Could not download: p3.jpg, p4.jpg"
	end
}

# the default timeout of an hour: the killed process is gone, so the queued job takes over as soon as it is due
scenario_download_kill_default() {
	occ config:app:delete "$APP" import_job_timeout >/dev/null
	begin kill-download-default "download:/big.bin=8"
	if kill_cron_when KILL 120 downloading big.bin "$(size_on_drive big.bin)" 1; then
		sleep $((LOCK_TTL + 1))
		expire_dead_locks
		jobs_due_now
		cron_until_done 60
	else
		problem "big.bin was never caught being downloaded"
	fi
	check_over
	check_folder
	check_notification "11 files were imported from OneDrive storage. | "
	check_downloads big.bin=2
	occ config:app:set "$APP" import_job_timeout --value "$JOB_TIMEOUT" --lazy >/dev/null
	end
}

# what a batch of an older version left when it was killed: marked as running for hours, no job,
# nothing noted about its process or the file it was at
scenario_stuck_before_update() {
	occ config:app:delete "$APP" import_job_timeout >/dev/null
	begin stuck-before-update
	remove_jobs
	occ user:setting "$USER_ID" "$APP" onedrive_import_running 1
	occ user:setting "$USER_ID" "$APP" onedrive_import_job_last_start "$(($(date +%s) - 7200))"
	watchdog_due_now
	cron_until_done 60
	watchdog_off
	check_over
	check_folder
	check_notification "11 files were imported from OneDrive storage. | "
	occ config:app:set "$APP" import_job_timeout --value "$JOB_TIMEOUT" --lazy >/dev/null
	end
}

# an import whose job is gone without a batch running, as a kill right after the job list dropped the job leaves it
scenario_lost_job() {
	begin lost-job
	watchdog_due_now
	remove_jobs
	cron_until_done "$RECOVERY_DEADLINE"
	watchdog_off
	check_over
	check_folder
	check_notification "11 files were imported from OneDrive storage. | "
	if ! server_log | grep -q "import of $USER_ID had no job, it is queued again"; then
		problem "the log does not say that the job was queued again"
	fi
	end
}

# no kill: a second cron process while a batch downloads a file for longer than the job timeout
# must not start a second batch next to it
scenario_concurrent_cron() {
	begin concurrent-cron "download:/big.bin=$((JOB_TIMEOUT * 2 + 6))"
	local size
	size=$(size_on_drive big.bin)
	start_cron
	local first=$CRON_PID waited=0
	until partial big.bin "$size" || [ "$waited" -gt 1200 ]; do
		if ! cron_alive; then
			reap_cron
			start_cron
			first=$CRON_PID
		fi
		sleep 0.1
		waited=$((waited + 1))
	done
	sleep $((JOB_TIMEOUT + 2))
	log "second cron run while big.bin has $(stat -c%s "$(target)/big.bin") of $size bytes"
	php -f cron.php >/dev/null 2>&1
	sleep 5
	log "third cron run while big.bin has $(stat -c%s "$(target)/big.bin") of $size bytes"
	php -f cron.php >/dev/null 2>&1
	CRON_PID=$first
	reap_cron
	cron_until_done "$RECOVERY_DEADLINE"
	check_over
	check_folder
	check_notification "11 files were imported from OneDrive storage. | "
	check_downloads
	if server_log | grep -q "batch of $USER_ID was interrupted"; then
		problem "a cron run took the live batch for dead"
	fi
	end
}

# after a kill the user writes a smaller file of their own over the cut one: it stays, and the import says it did
# not import that file
scenario_user_file_after_kill() {
	begin user-file-after-kill "download:/big.bin=8"
	if kill_cron_when KILL 120 downloading big.bin "$(size_on_drive big.bin)" 1; then
		sleep $((LOCK_TTL + 1))
		expire_dead_locks
		# through the files API, as WebDAV writes it: the app's dev dependencies hold a sabre/dav that does not fit
		# stable34's, so WebDAV cannot be used here, and occ files:put does not update the file cache of a file that exists
		php -r 'require "lib/base.php";
			\OC_Util::setupFS($argv[1]);
			\OCP\Server::get(\OCP\Files\IRootFolder::class)->getUserFolder($argv[1])->get("OneDrive import/big.bin")->putContent("my own corrected notes\n");' \
			"$USER_ID" || problem "the user could not write big.bin"
		cron_until_done "$RECOVERY_DEADLINE"
	else
		problem "big.bin was never caught being downloaded"
	fi
	check_over
	# the user's own file, checked below
	KEPT_FILES=(big.bin)
	check_folder big.bin
	KEPT_FILES=()
	if [ "$(cat "$(target)/big.bin" 2>/dev/null)" != "my own corrected notes" ]; then
		problem "the user's big.bin was not kept ($(stat -c%s "$(target)/big.bin" 2>/dev/null || echo no) bytes)"
	fi
	check_notification "10 files were imported from OneDrive storage. 1 file could not be downloaded, check the server logs for details. | Could not download: big.bin"
	end
}

# the file is on its way for the given time and at least this many bytes of it have arrived
downloading_at_least() { # path, bytes, times
	local f
	f="$(target)/$1"
	stub_waited "download:/$1" "$3" && [ -f "$f" ] && [ "$(stat -c%s "$f")" -ge "$2" ]
}

# filesystem_check_changes makes the server rescan a file a lookup reaches: the cut file a batch found locked is
# settled before the walk looks it up, so that the rescan does not make it look like someone else's
scenario_check_changes_lock_wait() {
	local ttl=30
	occ config:system:set filelocking.ttl --value "$ttl" --type integer >/dev/null
	occ config:system:set filesystem_check_changes --value 1 --type integer >/dev/null
	begin check-changes-lock-wait "download:/big.bin=8"
	# a second or more into the download, so that the cut file on disk is newer than its entry in the file cache
	if kill_cron_when KILL 120 downloading_at_least big.bin 600000 1; then
		cron_until_done $((ttl + RECOVERY_DEADLINE))
	else
		problem "big.bin was never caught being downloaded"
	fi
	check_over
	check_folder
	check_notification "11 files were imported from OneDrive storage. | "
	check_downloads big.bin=2
	occ config:system:delete filesystem_check_changes >/dev/null
	occ config:system:set filelocking.ttl --value "$LOCK_TTL" --type integer >/dev/null
	end
}

# cancelled while the walk waits for a cut file whose dead lock is still held: the cut file goes once the lock expires
scenario_cancel_during_lock_wait() {
	local ttl=30
	occ config:system:set filelocking.ttl --value "$ttl" --type integer >/dev/null
	begin cancel-during-lock-wait "download:/big.bin=8"
	if kill_cron_when KILL 120 downloading big.bin "$(size_on_drive big.bin)" 1; then
		local i
		for i in $(seq 1 20); do
			php -f cron.php >/dev/null 2>&1
			[ -n "$(setting "$USER_ID" onedrive_import_cut_file)" ] && break
			sleep 1
		done
		[ -n "$(setting "$USER_ID" onedrive_import_cut_file)" ] || problem "the walk did not wait for the locked cut file"
		cancel
		for i in $(seq 1 $((ttl + 30))); do
			php -f cron.php >/dev/null 2>&1
			expire_dead_locks
			[ -z "$(setting "$USER_ID" onedrive_import_cut_file)" ] && [ "$(setting "$USER_ID" onedrive_import_running)" = "0" ] && break
			sleep 1
		done
	else
		problem "big.bin was never caught being downloaded"
	fi
	if [ -e "$(target)/big.bin" ]; then
		problem "the cut big.bin is still there ($(stat -c%s "$(target)/big.bin") bytes)"
	fi
	if [ -n "$(setting "$USER_ID" onedrive_import_cut_file)" ] || [ "$(setting "$USER_ID" onedrive_import_running)" != "0" ]; then
		problem "still marked: cut_file=$(setting "$USER_ID" onedrive_import_cut_file) running=$(setting "$USER_ID" onedrive_import_running)"
	fi
	check_over
	check_notification ""
	occ config:system:set filelocking.ttl --value "$LOCK_TTL" --type integer >/dev/null
	end
}

# cancelled after a kill; once the dead lock expired the server rescans the cut file, as filesystem_check_changes or
# external storage do on a lookup, before the run that cleans up settles it: the clean-up leaves the changed file as
# it is and notes it, and the next import into the folder counts it as one it could not download
scenario_cancel_scan_start() {
	begin cancel-scan-start "download:/big.bin=8"
	if kill_cron_when KILL 120 downloading_at_least big.bin 600000 1; then
		cancel
		sleep $((LOCK_TTL + 1))
		expire_dead_locks
		occ files:scan --path="$USER_ID/files/OneDrive import" >/dev/null
		jobs_due_now
		local i
		for i in $(seq 1 20); do
			php -f cron.php >/dev/null 2>&1
			[ "$(setting "$USER_ID" onedrive_import_running)" = "0" ] && [ -n "$(setting "$USER_ID" onedrive_import_left_file)" ] && break
			sleep 1
		done
		[ -n "$(setting "$USER_ID" onedrive_import_left_file)" ] || problem "the clean-up run noted no file it left"
		curl -fs -G "$STUB/control/slow" --data-urlencode "what=download:/big.bin" --data-urlencode "seconds=0" >/dev/null
		occ "$APP:start-import" "$USER_ID"
		cron_until_done "$RECOVERY_DEADLINE"
	else
		problem "big.bin was never caught being downloaded"
	fi
	check_over
	# the cut file, left as it is, checked below
	KEPT_FILES=(big.bin)
	check_folder big.bin
	KEPT_FILES=()
	local size
	size=$(stat -c%s "$(target)/big.bin" 2>/dev/null || echo 0)
	if [ "$size" -lt 600000 ] || [ "$size" -ge "$(size_on_drive big.bin)" ]; then
		problem "big.bin is not the cut file left as it is ($size bytes)"
	fi
	check_downloads big.bin=1
	check_notification "8 files were imported from OneDrive storage. 2 files were already there. 1 file could not be downloaded, check the server logs for details. | Could not download: big.bin"
	end
}

# cancelled after a kill, and the cut file stays locked through the whole lock wait of the run that cleans up (its
# marker is moved back for that, the wait is filelocking.ttl and fifteen minutes): the clean-up leaves the file as it
# is and notes it. The next Start settles it again once the lock is gone: rescanned, the file is changed and counted as
# one that could not be downloaded; not rescanned, it is deleted and downloaded again, also where Start's own lookup of
# its folder would rescan it (filesystem_check_changes, the folder changed on disk): Start settles it before
scenario_locked_left_scanned() {
	locked_left scanned
}

scenario_locked_left_unscanned() {
	locked_left unscanned
}

scenario_locked_left_lookup() {
	locked_left lookup
}

locked_left() { # scanned, unscanned or lookup
	local ttl=30 i
	occ config:system:set filelocking.ttl --value "$ttl" --type integer >/dev/null
	begin "locked-left-$1" "download:/big.bin=8"
	if kill_cron_when KILL 120 downloading_at_least big.bin 600000 1; then
		cancel
		occ user:setting "$USER_ID" "$APP" onedrive_import_downloading "$(setting "$USER_ID" onedrive_import_downloading \
			| php -r '$m = json_decode(stream_get_contents(STDIN), true); $m["since"] -= $argv[1] + 901; echo json_encode($m);' "$ttl")"
		jobs_due_now
		for i in $(seq 1 10); do
			php -f cron.php >/dev/null 2>&1
			[ "$(setting "$USER_ID" onedrive_import_running)" = "0" ] && [ -n "$(setting "$USER_ID" onedrive_import_left_file)" ] && break
			sleep 1
		done
		[ -n "$(setting "$USER_ID" onedrive_import_left_file)" ] || problem "the clean-up run noted no file it left"
		[ -f "$(target)/big.bin" ] || problem "the clean-up run deleted the locked cut file"
		sleep $((ttl + 1))
		expire_dead_locks
		if [ "$1" = scanned ]; then
			occ files:scan --path="$USER_ID/files/OneDrive import" >/dev/null
		elif [ "$1" = lookup ]; then
			touch "$(target)"
			occ config:system:set filesystem_check_changes --value 1 --type integer >/dev/null
		fi
		curl -fs -G "$STUB/control/slow" --data-urlencode "what=download:/big.bin" --data-urlencode "seconds=0" >/dev/null
		occ "$APP:start-import" "$USER_ID"
		occ config:system:delete filesystem_check_changes >/dev/null
		cron_until_done "$RECOVERY_DEADLINE"
	else
		problem "big.bin was never caught being downloaded"
	fi
	check_over
	if [ "$1" = scanned ]; then
		# the cut file, left as it is, checked below
		KEPT_FILES=(big.bin)
		check_folder big.bin
		KEPT_FILES=()
		local size
		size=$(stat -c%s "$(target)/big.bin" 2>/dev/null || echo 0)
		if [ "$size" -lt 600000 ] || [ "$size" -ge "$(size_on_drive big.bin)" ]; then
			problem "big.bin is not the cut file left as it is ($size bytes)"
		fi
		check_downloads big.bin=1
		check_notification "8 files were imported from OneDrive storage. 2 files were already there. 1 file could not be downloaded, check the server logs for details. | Could not download: big.bin"
	else
		check_folder
		check_downloads big.bin=2
		check_notification "9 files were imported from OneDrive storage. 2 files were already there. | "
	fi
	occ config:system:set filelocking.ttl --value "$LOCK_TTL" --type integer >/dev/null
	end
}

# the walk gives up on a cut file that stays locked through its lock wait (the note is moved back for that): the import
# counts it as one it could not download. Once the lock is gone, the next import into the folder finds it unchanged,
# deletes it and downloads it again
scenario_walk_locked_left() {
	local ttl=30 i
	occ config:system:set filelocking.ttl --value "$ttl" --type integer >/dev/null
	begin walk-locked-left "download:/big.bin=8"
	if kill_cron_when KILL 120 downloading_at_least big.bin 600000 1; then
		jobs_due_now
		for i in $(seq 1 10); do
			php -f cron.php >/dev/null 2>&1
			[ -n "$(setting "$USER_ID" onedrive_import_cut_file)" ] && break
			sleep 1
		done
		[ -n "$(setting "$USER_ID" onedrive_import_cut_file)" ] || problem "the walk did not wait for the locked cut file"
		occ user:setting "$USER_ID" "$APP" onedrive_import_cut_file "$(setting "$USER_ID" onedrive_import_cut_file \
			| php -r '$m = json_decode(stream_get_contents(STDIN), true); $m["since"] -= $argv[1] + 901; echo json_encode($m);' "$ttl")"
		# one batch walks the rest, to the end of the root folder: there the server rescans the files of a folder that
		# is given its date, the cut one too. And a batch that stops inside a page does not count the files of that
		# page it found already there.
		occ config:app:set "$APP" import_batch_size --value $((BATCH_SIZE * 100)) --lazy >/dev/null
		curl -fs -G "$STUB/control/slow" --data-urlencode "what=download:/big.bin" --data-urlencode "seconds=0" >/dev/null
		jobs_due_now
		php -f cron.php >/dev/null 2>&1
		[ -n "$(setting "$USER_ID" onedrive_import_left_file)" ] || problem "the walk noted no file it left"
		cron_until_done "$RECOVERY_DEADLINE"
		check_notification "10 files were imported from OneDrive storage. 1 file could not be downloaded, check the server logs for details. | Could not download: big.bin"
		clear_notifications
		sleep $((ttl + 1))
		expire_dead_locks
		occ "$APP:start-import" "$USER_ID"
		cron_until_done "$RECOVERY_DEADLINE"
		occ config:app:set "$APP" import_batch_size --value "$BATCH_SIZE" --lazy >/dev/null
	else
		problem "big.bin was never caught being downloaded"
	fi
	check_over
	check_folder
	check_downloads big.bin=2
	check_notification "1 file was imported from OneDrive storage. 10 files were already there. | "
	occ config:system:set filelocking.ttl --value "$LOCK_TTL" --type integer >/dev/null
	end
}

# --- main ---------------------------------------------------------------------------------

occ config:app:set "$APP" import_batch_size --value "$BATCH_SIZE" --lazy >/dev/null
occ config:app:set "$APP" import_job_timeout --value "$JOB_TIMEOUT" --lazy >/dev/null
occ config:system:set filelocking.ttl --value "$LOCK_TTL" --type integer >/dev/null
LOCK_CLEANUP_JOB=$(occ background-job:list -c 'OCA\Files\BackgroundJob\CleanupFileLocks' --output=json | php -r 'echo json_decode(stream_get_contents(STDIN), true)[0]["id"] ?? "";')
# the jobs a fresh instance has queued would otherwise take the first scenario's time
started=$(date +%s)
php -f cron.php >/dev/null 2>&1
log "first cron run done in $(($(date +%s) - started)) seconds"
# the queued next batch must carry each case on its own, the watchdog runs only where it is the subject
watchdog_off

ALL=(download_kill download_term listing_kill end_kill poison_file two_poison no_progress cancel_only cancel_restart cancel_restart_default cancel_during_lock_wait check_changes_lock_wait cancel_scan_start locked_left_scanned locked_left_unscanned locked_left_lookup walk_locked_left user_file_after_kill download_kill_default stuck_before_update lost_job concurrent_cron)
if [ $# -gt 0 ]; then
	ALL=("$@")
fi
for scenario in "${ALL[@]}"; do
	if ! declare -F "scenario_${scenario//-/_}" >/dev/null; then
		log "FAIL there is no case $scenario"
		FAILURES+=("$scenario")
		continue
	fi
	"scenario_${scenario//-/_}"
done

curl -fs "$STUB/control/use-drive?name=default" >/dev/null
occ config:app:delete "$APP" import_batch_size >/dev/null
occ config:app:delete "$APP" import_job_timeout >/dev/null
occ config:system:delete filelocking.ttl >/dev/null

echo
if [ ${#FAILURES[@]} -eq 0 ]; then
	log "all ${#ALL[@]} scenario(s) passed"
else
	log "${#FAILURES[@]} of ${#ALL[@]} scenario(s) failed: ${FAILURES[*]}"
fi
exit ${#FAILURES[@]}
