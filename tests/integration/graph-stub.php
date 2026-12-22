<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * A stand-in for Microsoft Graph, for the integration test that has no credentials.
 *
 * Run it as the router of the PHP development server and point the app at it:
 *
 *   php -S 127.0.0.1:8099 tests/integration/graph-stub.php
 *   occ config:app:set integration_onedrive api_base_url --value http://127.0.0.1:8099/v1.0/ --lazy
 *
 * It serves a fixed drive that produces every outcome an import has to handle, which a real
 * account cannot be made to produce on demand:
 *
 *   normal.txt   downloads
 *   empty.txt    downloads, and is empty
 *   flaky.txt    fails with the URL from the listing, succeeds with a freshly fetched one
 *   broken.txt   fails both times
 *   already.txt  is never downloaded, the test puts it in the target folder beforehand
 *   sub/         a folder, holding nested.txt, which downloads
 *
 * A request to /control/break-drive makes the drive itself unreachable, which is how an
 * import that stops before it is finished is produced. /control/repair-drive undoes that and
 * every other /control setting below.
 *
 * The first listing page carries an @odata.nextLink, so paging is covered as well.
 *
 * /control/use-drive?name=interrupt swaps in a bigger drive for the tests that kill an import
 * while it runs: nested folders, listings in two pages and files of up to a few MB, see
 * INTERRUPT_DRIVE. /control/slow?what=<point>&seconds=<n> makes one point of it take that long,
 * so that a test can kill the import right there:
 *
 *   download:<path>  the file is sent in small pieces spread over that time
 *   listing:<path>#<page>  the listing page answers after that time
 *   folder:<path>  the folder itself, asked for at the end of its import, answers after that time
 *
 * Another /control/slow call ends the waits under way, /control/release does nothing else.
 *
 * /control/busy?what=<path> answers the next download of that file with a 503 and an error page of BUSY_PAGE_SIZE bytes.
 *
 * /control/manifest lists the files of the drive in use, with their ids, sizes and SHA-1 hashes, and says for how many
 * files the "busy" answer has not been asked for yet.
 */

// the router of a development server is the only thing this is ever meant to be
if (PHP_SAPI !== 'cli-server') {
	http_response_code(404);
	return;
}

const MODIFIED = '2026-09-01T10:00:00Z';

const BUSY_PAGE_SIZE = 8000;

/** Every file of the fake drive, with what its download URLs should answer. */
const FILES = [
	'f1' => ['name' => 'normal.txt', 'content' => 'hello import', 'download' => 'always'],
	'f2' => ['name' => 'empty.txt', 'content' => '', 'download' => 'always'],
	'f3' => ['name' => 'flaky.txt', 'content' => 'retry me!', 'download' => 'fresh-url-only'],
	'f4' => ['name' => 'broken.txt', 'content' => 'never arrives', 'download' => 'never'],
	'f5' => ['name' => 'already.txt', 'content' => 'already there', 'download' => 'never'],
	'f6' => ['name' => 'nested.txt', 'content' => 'in a folder', 'download' => 'always'],
];

/**
 * @param string $id id of the file in FILES
 * @param string $source 'listing' for the URL a listing hands out, 'fresh' for a refetched one
 */
function fileItem(string $id, string $source = 'listing'): array {
	$file = FILES[$id];
	return [
		'id' => $id,
		'name' => $file['name'],
		'size' => strlen($file['content']),
		'lastModifiedDateTime' => MODIFIED,
		'file' => ['mimeType' => 'text/plain'],
		'@microsoft.graph.downloadUrl' => baseUrl() . '/download/' . $id . '?source=' . $source,
	];
}

function folderItem(string $name): array {
	return [
		'id' => 'folder-' . $name,
		'name' => $name,
		'lastModifiedDateTime' => MODIFIED,
		'folder' => ['childCount' => 1],
	];
}

/**
 * The drive of the kill tests: every folder with its listing pages, a trailing slash marks a
 * sub-folder. File contents are derived from their paths, see interruptContent().
 */
const INTERRUPT_DRIVE = [
	'' => [['a.txt', 'b.bin', 'docs/'], ['big.bin', 'notes é.txt', 'photos/']],
	'/docs' => [['d1.txt', 'd2.txt', 'deep/']],
	'/docs/deep' => [['e.bin']],
	'/photos' => [['p1.jpg', 'p2.jpg'], ['p3.jpg', 'p4.jpg']],
];

/** The size of each file of INTERRUPT_DRIVE, in bytes. */
const INTERRUPT_SIZES = [
	'/a.txt' => 1000,
	'/b.bin' => 200000,
	'/big.bin' => 2000000,
	'/notes é.txt' => 5000,
	'/docs/d1.txt' => 10000,
	'/docs/d2.txt' => 0,
	'/docs/deep/e.bin' => 300000,
	'/photos/p1.jpg' => 100000,
	'/photos/p2.jpg' => 150000,
	'/photos/p3.jpg' => 2500000,
	'/photos/p4.jpg' => 50000,
];

function interruptContent(string $path): string {
	$size = INTERRUPT_SIZES[$path];
	return substr(str_repeat(hash('sha256', $path, true), intdiv($size, 32) + 1), 0, $size);
}

function interruptId(string $path): string {
	return 'i' . substr(md5($path), 0, 12);
}

function interruptPathOf(string $id): ?string {
	foreach (array_keys(INTERRUPT_SIZES) as $path) {
		if (interruptId($path) === $id) {
			return $path;
		}
	}
	return null;
}

function interruptItem(string $path, string $source = 'listing'): array {
	$content = interruptContent($path);
	return [
		'id' => interruptId($path),
		'name' => basename($path),
		'size' => strlen($content),
		'lastModifiedDateTime' => MODIFIED,
		'file' => ['mimeType' => 'application/octet-stream', 'hashes' => ['sha1Hash' => strtoupper(sha1($content))]],
		'@microsoft.graph.downloadUrl' => baseUrl() . '/download/' . interruptId($path) . '?source=' . $source,
	];
}

/** The state the test set through /control, kept in a file next to the broken drive flag. */
function controlFile(string $what): string {
	return sys_get_temp_dir() . '/graph-stub-' . $what . '-' . ($_SERVER['SERVER_PORT'] ?? 'x');
}

/** The file that says that the next download of $path gets a "busy" answer. */
function busyFlag(string $path): string {
	return controlFile('busy-' . interruptId($path));
}

/** @return string[] the flags of the "busy" answers that were not asked for yet */
function busyFlags(): array {
	return array_values(array_filter(array_map(busyFlag(...), array_keys(INTERRUPT_SIZES)), file_exists(...)));
}

function interruptDriveInUse(): bool {
	return @file_get_contents(controlFile('drive')) === 'interrupt';
}

/** The slowed points the test set, and the number of /control/slow and /control/release calls since the drive was set. */
function slowState(): array {
	$state = json_decode(@file_get_contents(controlFile('slow')) ?: '{}', true);
	return ['points' => $state['points'] ?? [], 'generation' => $state['generation'] ?? 0];
}

/** How long the test asked the given point of the drive to take, in seconds. */
function slowness(string $point): float {
	return (float)(slowState()['points'][$point] ?? 0);
}

/** Whether the test ended the waits since $generation. */
function released(int $generation): bool {
	return slowState()['generation'] !== $generation;
}

/** Wait at this point for as long as the test asked for, or until a /control call ends the wait. The log says so. */
function pause(string $point): void {
	$seconds = slowness($point);
	if ($seconds <= 0) {
		return;
	}
	error_log('stub WAIT ' . $point);
	$generation = slowState()['generation'];
	$until = microtime(true) + $seconds;
	while (microtime(true) < $until && !released($generation)) {
		usleep(200000);
	}
}

function serveInterruptDownload(string $path): void {
	$busy = busyFlag($path);
	if (@unlink($busy)) {
		http_response_code(503);
		header('Retry-After: 1');
		logRequest(503);
		echo str_pad('try again in a few minutes', BUSY_PAGE_SIZE, '.');
		return;
	}
	$content = interruptContent($path);
	header('Content-Type: application/octet-stream');
	header('Content-Length: ' . strlen($content));
	logRequest(200);
	$seconds = slowness('download:' . $path);
	if ($seconds <= 0) {
		echo $content;
		return;
	}
	error_log('stub WAIT download:' . $path);
	$generation = slowState()['generation'];
	// small pieces spread over the requested time, so that the file grows on the other end
	$pieces = str_split($content, 16384) ?: [''];
	$pause = (int)($seconds * 1000000 / count($pieces));
	foreach ($pieces as $piece) {
		echo $piece;
		flush();
		if (connection_aborted() || released($generation)) {
			return;
		}
		usleep($pause);
	}
}

function serveInterruptListing(string $folder): void {
	$pages = INTERRUPT_DRIVE[$folder] ?? null;
	if ($pages === null) {
		respond(['error' => ['code' => 'itemNotFound', 'message' => $folder]], 404);
		return;
	}
	$token = $_GET['$skiptoken'] ?? '';
	$page = $token === '' ? 1 : (int)substr($token, strlen('page'));
	if ($page < 1 || $page > count($pages)) {
		respond(['error' => ['code' => 'invalidRequest', 'message' => 'bad skiptoken']], 400);
		return;
	}
	pause('listing:' . $folder . '#' . $page);
	$items = [];
	foreach ($pages[$page - 1] as $name) {
		$items[] = str_ends_with($name, '/')
			? folderItem(rtrim($name, '/'))
			: interruptItem($folder . '/' . $name);
	}
	$body = ['value' => $items];
	if ($page < count($pages)) {
		$listing = $folder === '' ? 'root' : 'root:' . rawurlencode($folder) . ':';
		$body['@odata.nextLink'] = baseUrl() . '/v1.0/me/drive/' . $listing . '/children?$skiptoken=page' . ($page + 1);
	}
	respond($body);
}

function interruptManifest(): array {
	$files = [];
	foreach (array_keys(INTERRUPT_SIZES) as $path) {
		$content = interruptContent($path);
		$files[] = ['path' => ltrim($path, '/'), 'id' => interruptId($path), 'size' => strlen($content), 'sha1' => sha1($content)];
	}
	return $files;
}

function baseUrl(): string {
	return 'http://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8099');
}

/**
 * The file that says the drive has been made unreachable on purpose. It carries the port
 * so that two stubs on one machine, or a later run, do not inherit it.
 */
function brokenDriveFlag(): string {
	return sys_get_temp_dir() . '/graph-stub-broken-drive-' . ($_SERVER['SERVER_PORT'] ?? 'x');
}

function respond(array $body, int $status = 200): void {
	http_response_code($status);
	header('Content-Type: application/json');
	logRequest($status);
	echo json_encode($body);
}

/** The requests the app made, so that a failing test can be read from the server log. */
function logRequest(int $status): void {
	error_log(sprintf(
		'stub %s %s -> %d',
		$_SERVER['REQUEST_METHOD'] ?? '?',
		$_SERVER['REQUEST_URI'] ?? '?',
		$status
	));
}

function serveDownload(string $id): void {
	if (!isset(FILES[$id])) {
		respond(['error' => ['code' => 'itemNotFound']], 404);
		return;
	}
	$file = FILES[$id];
	$source = $_GET['source'] ?? 'listing';
	$allowed = $file['download'] === 'always'
		|| ($file['download'] === 'fresh-url-only' && $source === 'fresh');
	if (!$allowed) {
		// what an expired or revoked download URL looks like
		respond(['error' => ['code' => 'accessDenied', 'message' => 'the download URL is no good']], 403);
		return;
	}
	header('Content-Type: text/plain');
	header('Content-Length: ' . strlen($file['content']));
	logRequest(200);
	echo $file['content'];
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rawurldecode($path);

// the test asks for the drive to be broken and repaired, no access token involved
if ($path === '/control/break-drive') {
	touch(brokenDriveFlag());
	respond(['broken' => true]);
	return;
}
if ($path === '/control/repair-drive') {
	// back to the drive as it starts, whatever an earlier run left behind
	@unlink(brokenDriveFlag());
	@unlink(controlFile('drive'));
	@unlink(controlFile('slow'));
	array_map(unlink(...), busyFlags());
	respond(['broken' => false]);
	return;
}
if ($path === '/control/use-drive') {
	$name = ($_GET['name'] ?? '') === 'interrupt' ? 'interrupt' : 'default';
	file_put_contents(controlFile('drive'), $name);
	@unlink(controlFile('slow'));
	array_map(unlink(...), busyFlags());
	respond(['drive' => $name]);
	return;
}
if ($path === '/control/slow' || $path === '/control/release') {
	// every call ends the waits under way, which stand for requests of a cron process that was killed
	$state = slowState();
	if ($path === '/control/slow') {
		$state['points'][(string)($_GET['what'] ?? '')] = (float)($_GET['seconds'] ?? 0);
	}
	$state['generation']++;
	file_put_contents(controlFile('slow'), json_encode($state));
	respond($state);
	return;
}
if ($path === '/control/busy') {
	touch(busyFlag((string)($_GET['what'] ?? '')));
	respond(['busy' => $_GET['what'] ?? '']);
	return;
}
if ($path === '/control/manifest') {
	respond(['files' => interruptDriveInUse() ? interruptManifest() : [], 'busy' => count(busyFlags())]);
	return;
}

// downloads carry their own authorisation in the URL, everything else needs the access token
if (!str_starts_with($path, '/download/') && !preg_match('/^bearer .+/i', $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
	respond(['error' => ['code' => 'unauthenticated', 'message' => 'no access token']], 401);
	return;
}

if (preg_match('#^/download/([^/?]+)$#', $path, $matches)) {
	$interruptPath = interruptDriveInUse() ? interruptPathOf($matches[1]) : null;
	if ($interruptPath !== null) {
		serveInterruptDownload($interruptPath);
		return;
	}
	serveDownload($matches[1]);
	return;
}

if ($path === '/v1.0/me/drive') {
	if (file_exists(brokenDriveFlag())) {
		// what a revoked consent looks like: the import cannot even read the drive
		respond(['error' => ['code' => 'accessDenied', 'message' => 'the drive is not yours any more']], 403);
		return;
	}
	respond(['id' => 'stub-drive', 'quota' => ['total' => 1073741824, 'used' => 42, 'remaining' => 1073741782]]);
	return;
}

// the folder itself, asked for to copy its modification time
if ($path === '/v1.0/me/drive/root' || preg_match('#^/v1\.0/me/drive/root:(/[^:]*):$#', $path, $matches)) {
	if (interruptDriveInUse()) {
		pause('folder:' . ($matches[1] ?? ''));
	}
	respond(['id' => 'root', 'name' => 'root', 'lastModifiedDateTime' => MODIFIED, 'folder' => ['childCount' => 6]]);
	return;
}

if (interruptDriveInUse()) {
	if ($path === '/v1.0/me/drive/root/children') {
		serveInterruptListing('');
		return;
	}
	if (preg_match('#^/v1\.0/me/drive/root:(/[^:]*):/children$#', $path, $matches)) {
		serveInterruptListing($matches[1]);
		return;
	}
	if (preg_match('#^/v1\.0/me/drive/items/([^/]+)$#', $path, $matches) && interruptPathOf($matches[1]) !== null) {
		respond(interruptItem((string)interruptPathOf($matches[1]), 'fresh'));
		return;
	}
}

// the listing of a folder, the root one in two pages
if ($path === '/v1.0/me/drive/root/children') {
	if (($_GET['$skiptoken'] ?? '') === 'page2') {
		respond(['value' => [fileItem('f3'), fileItem('f4'), fileItem('f5'), folderItem('sub')]]);
		return;
	}
	respond([
		'value' => [fileItem('f1'), fileItem('f2')],
		'@odata.nextLink' => baseUrl() . '/v1.0/me/drive/root/children?$skiptoken=page2',
	]);
	return;
}

if (preg_match('#^/v1\.0/me/drive/root:(/[^:]*):/children$#', $path, $matches)) {
	respond(['value' => $matches[1] === '/sub' ? [fileItem('f6')] : []]);
	return;
}

// a single item, asked for when a download failed and a fresh URL is needed
if (preg_match('#^/v1\.0/me/drive/items/([^/]+)$#', $path, $matches)) {
	if (!isset(FILES[$matches[1]])) {
		respond(['error' => ['code' => 'itemNotFound']], 404);
		return;
	}
	respond(fileItem($matches[1], 'fresh'));
	return;
}

respond(['error' => ['code' => 'unknownEndpoint', 'message' => $path]], 404);
