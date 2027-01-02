<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use OCA\Onedrive\Service\OnedriveAPIService;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Notification\IManager as INotificationManager;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;

class OnedriveAPIServiceTest extends TestCase {

	private LoggerInterface|MockObject $logger;
	private IConfig|MockObject $config;
	private IAppConfig|MockObject $appConfig;
	private IClient|MockObject $client;

	private OnedriveAPIService $apiService;

	public function setUp(): void {
		parent::setUp();

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->config = $this->createMock(IConfig::class);
		// IConfig::getUserValue has no native return type, so the mock would return
		// null instead of the empty-string default the code relies on
		$this->config->method('getUserValue')->willReturnArgument(3);
		// what the server answers for a lazy value
		$this->config->method('getAppValue')->willReturnArgument(2);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->client = $this->createMock(IClient::class);

		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);

		$this->apiService = new OnedriveAPIService(
			$this->logger,
			$this->createMock(IL10N::class),
			$this->config,
			$this->appConfig,
			$this->createMock(ICrypto::class),
			$this->createMock(INotificationManager::class),
			$this->createMock(IAppManager::class),
			$clientService,
		);
	}

	public function testGetDownloadUrlFetchesTheItem(): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn(json_encode([
			'id' => 'item1',
			'@microsoft.graph.downloadUrl' => 'https://fresh.example.org/download',
		]));
		$this->client->expects($this->once())
			->method('get')
			->with($this->stringContains('me/drive/items/item1'))
			->willReturn($response);

		$this->assertSame(
			'https://fresh.example.org/download',
			$this->apiService->getDownloadUrl('user1', 'item1')
		);
	}

	public function testGetDownloadUrlReturnsNullWhenTheItemHasNoUrl(): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn(json_encode(['id' => 'item1']));
		$this->client->method('get')->willReturn($response);

		$this->assertNull($this->apiService->getDownloadUrl('user1', 'item1'));
	}

	public function testGetDownloadUrlReturnsNullOnRequestError(): void {
		$this->client->method('get')->willReturnCallback(static function (string $url) {
			throw new ConnectException('Connection refused', new Request('GET', $url));
		});

		$this->assertNull($this->apiService->getDownloadUrl('user1', 'item1'));
	}

	public static function provideRefusedRequests(): array {
		return [
			'contact without a photo' => ['me/contacts/contact1/photo/$value', 404, 'debug'],
			'photo that cannot be read' => ['me/contacts/contact1/photo/$value', 403, 'warning'],
			'folder that does not exist' => ['me/drive/items/photo', 404, 'warning'],
		];
	}

	#[DataProvider('provideRefusedRequests')]
	public function testOnlyAMissingPhotoIsNotLoggedAsAWarning(string $endPoint, int $status, string $level): void {
		$this->client->method('get')->willReturnCallback(static function (string $url) use ($status): void {
			throw new ClientException('refused', new Request('GET', $url), new Response($status, [], 'the answer'));
		});
		foreach (['debug', 'warning'] as $method) {
			$this->logger->expects($method === $level ? $this->once() : $this->never())->method($method)->with('OneDrive API error : the answer');
		}

		$this->assertSame(['error' => 'the answer'], $this->apiService->request('user1', $endPoint, [], 'GET', false));
	}

	public function testNoConnectionIsAnErrorInTheAnswer(): void {
		$this->client->method('get')->willThrowException(new ConnectException('Operation timed out', new Request('GET', 'me/contacts')));

		$this->assertSame(['error' => 'Operation timed out'], $this->apiService->request('user1', 'me/contacts'));
	}

	public static function provideConnectionErrorsTheCallerHandles(): array {
		$request = new Request('GET', 'https://graph.microsoft.com');
		return [
			'no answer in time for a photo' => ['me/contacts/contact1/photo/$value', new ConnectException('Operation timed out', $request)],
			'the connection breaks at a photo' => ['me/contacts/contact1/photo/$value', new RequestException('Connection reset', $request)],
			// the files import stops and tells the user, it does not leave the folder out
			'the connection breaks at a list of files' => ['me/drive/root/children', new RequestException('Connection reset', $request)],
		];
	}

	#[DataProvider('provideConnectionErrorsTheCallerHandles')]
	public function testAConnectionErrorTheCallerHandlesIsThrown(string $endPoint, \Exception $error): void {
		$this->client->method('get')->willThrowException($error);

		$this->expectExceptionObject($error);
		$this->apiService->request('user1', $endPoint, [], 'GET', false);
	}

	public function testFileRequestKeepsUrlsOutOfErrorsAndLogs(): void {
		$url = 'https://my.example.org/download.aspx?tempauth=SECRETTOKEN&ApiVersion=2.0';
		$this->client->method('get')->willReturnCallback(static function () use ($url) {
			throw new ConnectException(
				'cURL error 28: Operation too slow for ' . $url,
				new Request('GET', $url)
			);
		});
		$this->logger->expects($this->once())
			->method('error')
			->with($this->callback(static function (string $message): bool {
				return !str_contains($message, 'SECRETTOKEN') && str_contains($message, '<url removed>');
			}));

		$sink = fopen('php://temp', 'w+');
		$result = $this->apiService->fileRequest($url, $sink);

		$this->assertArrayHasKey('error', $result);
		$this->assertStringNotContainsString('SECRETTOKEN', $result['error']);
		$this->assertStringContainsString('<url removed>', $result['error']);
	}

	public static function busyAnswers(): array {
		$page = str_repeat('try again in a few minutes ', 300);
		return [
			'503, a file smaller than the page' => [[503], $page, 'the content'],
			'429, a file smaller than the page' => [[429], $page, 'the content'],
			'504, a file larger than the page' => [[504], $page, str_repeat('the content', 1000)],
			'twice, and an empty file' => [[503, 429], $page, ''],
		];
	}

	#[DataProvider('busyAnswers')]
	public function testABusyAnswerIsNotWrittenIntoTheFile(array $statuses, string $page, string $content): void {
		$answers = array_map(static fn (int $status) => new Response($status, [], $page), $statuses);

		[$result, $written] = $this->download([...$answers, new Response(200, [], $content)]);

		$this->assertSame(['success' => true, 'size' => strlen($content)], $result);
		$this->assertSame($content, $written);
	}

	public function testTheBodyOfAnErrorIsNotWrittenIntoTheFile(): void {
		[$result, $written] = $this->download([new Response(404, [], 'not found')]);

		$this->assertArrayHasKey('error', $result);
		$this->assertSame('', $written);
	}

	public function testGuzzleCannotRewindTheFile(): void {
		$seekable = null;
		$this->client->method('get')->willReturnCallback(function (string $url, array $options) use (&$seekable): IResponse {
			$seekable = Utils::streamFor($options['sink'])->isSeekable();
			return $this->createMock(IResponse::class);
		});
		$this->apiService->fileRequest('https://my.example.org/file', fopen('php://temp', 'w+'));

		$this->assertFalse($seekable, 'a rewind after the download breaks a file on an encrypted or an SFTP storage');
	}

	public function testTheTargetOfARedirectIsWrittenAndNotItsPage(): void {
		[$result, $written] = $this->download([
			new Response(302, ['Location' => 'https://other.example.org/file'], str_repeat('the file has moved ', 100)),
			new Response(200, [], 'the content'),
		]);

		$this->assertSame(['success' => true, 'size' => 11], $result);
		$this->assertSame('the content', $written);
	}

	public function testTheSizeIsTheOneOfAllPiecesOfTheFile(): void {
		$this->client->method('get')->willReturnCallback(function (string $url, array $options): IResponse {
			$options['on_headers'](new Response(200));
			$options['sink']->write('the first piece, ');
			$options['sink']->write('the second');
			return $this->createMock(IResponse::class);
		});

		$result = $this->apiService->fileRequest('https://my.example.org/file', fopen('php://temp', 'w+'));

		$this->assertSame(['success' => true, 'size' => 27], $result);
	}

	public function testAnAnswerWithoutTheFileIsAnError(): void {
		[$result, $written] = $this->download([new Response(304)]);

		$this->assertArrayHasKey('error', $result);
		$this->assertSame('', $written);
	}

	public function testAWriteThatIsCutShortIsAnError(): void {
		stream_wrapper_register('fullstorage', FullStorage::class);
		try {
			[$result] = $this->download([new Response(200, [], 'the content')], 'fullstorage://file');
		} finally {
			stream_wrapper_unregister('fullstorage');
		}

		$this->assertArrayHasKey('error', $result);
	}

	/**
	 * Let the service download a file, with its own retries, from a server that gives these answers.
	 *
	 * @param Response[] $answers
	 * @param ?string $target what to write into, a temporary file by default
	 * @return array{array, string} the result and what the temporary file holds
	 */
	private function download(array $answers, ?string $target = null): array {
		$this->client->method('get')->willReturnCallback(
			function (string $url, array $options) use (&$answers): IResponse {
				// what Guzzle's curl handler does with an answer, there is no server here
				$options['handler']->setHandler(static function (RequestInterface $request, array $options) use (&$answers) {
					$answer = array_shift($answers);
					$sink = Utils::streamFor($options['sink']);
					if (isset($options['on_headers'])) {
						$options['on_headers']($answer);
					}
					$body = (string)$answer->getBody();
					if ($body !== '' && $sink->write($body) !== strlen($body)) {
						return Create::rejectionFor(new RequestException('cURL error 23: Failed writing received data', $request));
					}
					if ($sink->isSeekable()) {
						$sink->rewind();
					}
					return Create::promiseFor($answer->withBody($sink));
				});
				// the retries wait before they try again
				$options['handler']->push(static fn (callable $next) => static function (RequestInterface $request, array $options) use ($next) {
					unset($options['delay']);
					return $next($request, $options);
				});
				$answer = (new Client())->get($url, $options);
				$response = $this->createMock(IResponse::class);
				$response->method('getStatusCode')->willReturn($answer->getStatusCode());
				return $response;
			}
		);
		$file = (string)tempnam(sys_get_temp_dir(), 'onedrive');
		try {
			$result = $this->apiService->fileRequest('https://my.example.org/file', fopen($target ?? $file, 'w'));
			$this->assertSame([], $answers, 'every answer was asked for');
			return [$result, (string)file_get_contents($file)];
		} finally {
			unlink($file);
		}
	}

	public function testRequestsGoToMicrosoftGraphByDefault(): void {
		$this->assertSame(
			'https://graph.microsoft.com/v1.0/me/drive',
			$this->urlOfRequest('me/drive')
		);
	}

	public function testTheApiBaseUrlCanBeOverriddenForTests(): void {
		$this->appConfig->method('getAppValueString')->willReturnCallback(
			static fn (string $key, string $default = '', bool $lazy = false): string
				=> $key === 'api_base_url' && $lazy ? 'http://127.0.0.1:8099/v1.0' : $default
		);

		$this->assertSame(
			'http://127.0.0.1:8099/v1.0/me/drive',
			$this->urlOfRequest('me/drive')
		);
	}

	/**
	 * The URL the service asks the HTTP client for when requesting an endpoint.
	 */
	private function urlOfRequest(string $endPoint): string {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn('{}');
		$requested = '';
		$this->client->method('get')->willReturnCallback(
			function (string $url) use (&$requested, $response): IResponse {
				$requested = $url;
				return $response;
			}
		);

		$this->apiService->request('user1', $endPoint);
		return $requested;
	}
}

/**
 * A stream that is full after a few bytes.
 */
class FullStorage {
	/** @var ?resource */
	public $context;

	private int $free = 4;

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		return true;
	}

	public function stream_write(string $data): int {
		$written = min(strlen($data), $this->free);
		$this->free -= $written;
		return $written;
	}

	public function stream_eof(): bool {
		return false;
	}
}
