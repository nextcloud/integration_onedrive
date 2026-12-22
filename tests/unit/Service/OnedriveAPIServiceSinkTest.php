<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Tests;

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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;

class OnedriveAPIServiceSinkTest extends TestCase {

	private IClient|MockObject $client;
	private OnedriveAPIService $apiService;

	public function setUp(): void {
		parent::setUp();

		$this->client = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);

		$this->apiService = new OnedriveAPIService(
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			$this->createMock(IConfig::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(ICrypto::class),
			$this->createMock(INotificationManager::class),
			$this->createMock(IAppManager::class),
			$clientService,
		);
	}

	/**
	 * Download into $resource the way Guzzle does with a sink: write the body,
	 * then rewind the sink if it is seekable.
	 *
	 * @param resource $resource
	 */
	private function downloadLikeGuzzle($resource, string $body): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$this->client->expects($this->once())
			->method('get')
			->willReturnCallback(static function (string $url, array $options) use ($response, $body): IResponse {
				$sink = $options['sink'];
				if ($sink instanceof StreamInterface) {
					$sink->write($body);
					if ($sink->isSeekable()) {
						$sink->rewind();
					}
				} else {
					fwrite($sink, $body);
					rewind($sink);
				}
				return $response;
			});

		$this->assertSame(['success' => true], $this->apiService->fileRequest('https://download.example.org/file', $resource));
	}

	public function testSinkIsNotRewoundAfterTheDownload(): void {
		$resource = fopen('php://temp', 'w+');
		$this->downloadLikeGuzzle($resource, 'file content');

		// like the last block an encryption stream writes when it is closed
		$this->assertSame(ftell($resource), 12);
		fwrite($resource, ' final block');
		rewind($resource);
		$this->assertSame('file content final block', stream_get_contents($resource));
		fclose($resource);
	}

	public function testSinkDoesNotNeedASeekableStream(): void {
		$resource = fopen('php://output', 'w');
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$seekable = null;
		$this->client->method('get')->willReturnCallback(static function (string $url, array $options) use ($response, &$seekable): IResponse {
			$sink = $options['sink'];
			$seekable = $sink instanceof StreamInterface ? $sink->isSeekable() : true;
			return $response;
		});

		ob_start();
		$result = $this->apiService->fileRequest('https://download.example.org/file', $resource);
		ob_end_clean();
		fclose($resource);

		$this->assertSame(['success' => true], $result);
		$this->assertFalse($seekable);
	}
}
