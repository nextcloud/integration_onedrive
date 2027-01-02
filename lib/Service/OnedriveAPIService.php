<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Service;

use DateTime;
use Exception;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use Microsoft\Kiota\Http\Middleware\KiotaMiddleware;
use Microsoft\Kiota\Http\Middleware\RetryHandler;
use OCA\Onedrive\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Notification\IManager as INotificationManager;
use OCP\Security\ICrypto;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class OnedriveAPIService {
	/**
	 * Microsoft Graph, overridable through the app config so that tests can point the app at a
	 * local stub instead of reaching out to Microsoft.
	 */
	private const API_BASE_URL = 'https://graph.microsoft.com/v1.0/';

	/**
	 * Give up on a file download that has transferred nothing for this many seconds.
	 */
	private const DOWNLOAD_STALL_TIMEOUT = 30;

	private IClient $client;

	private string $userAgent;

	/**
	 * Service to make requests to OneDrive v3 (JSON) API
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly IL10N $l10n,
		private readonly IConfig $config,
		private readonly IAppConfig $appConfig,
		private readonly ICrypto $crypto,
		private readonly INotificationManager $notificationManager,
		private readonly IAppManager $appManager,
		IClientService $clientService,
	) {
		$this->client = $clientService->newClient();

		$this->userAgent = sprintf(
			'Nextcloud/%s nextcloud-onedrive/%s',
			$this->config->getSystemValueString('version', '0.0.0'),
			$this->appManager->getAppVersion(Application::APP_ID)
		);
	}

	/**
	 * @param string $userId
	 * @param string $subject
	 * @param array $params
	 * @return void
	 */
	public function sendNCNotification(string $userId, string $subject, array $params): void {
		$manager = $this->notificationManager;
		$notification = $manager->createNotification();

		$notification->setApp(Application::APP_ID)
			->setUser($userId)
			->setDateTime(new DateTime())
			->setObject('dum', 'dum')
			->setSubject($subject, $params);

		$manager->notify($notification);
	}

	/**
	 * Download a file. $resource is closed afterwards.
	 *
	 * @param string $url
	 * @param resource $resource
	 * @param ?callable $onProgress called again and again while the download is going on
	 * @return array{success: true, size: int}|array{error: string} size is the number of bytes given to the file
	 */
	public function fileRequest(string $url, $resource, ?callable $onProgress = null): array {
		try {
			$isContent = false;
			$size = 0;
			// Guzzle rewinds a sink after the download, which breaks a file on an encrypted or an SFTP storage.
			$file = new NoSeekStream(Utils::streamFor($resource));
			$options = [
				// The body of every answer goes to the sink, also the one of a "busy" answer before the request is sent
				// again, see getKiotaHandlerStack(). Only the body of a good answer belongs in the file.
				'sink' => FnStream::decorate($file, [
					'write' => static function (string $data) use ($file, &$isContent, &$size): int {
						if (!$isContent) {
							return strlen($data);
						}
						$written = $file->write($data);
						$size += $written;
						return $written;
					},
				]),
				'on_headers' => static function (ResponseInterface $response) use (&$isContent): void {
					$isContent = intdiv($response->getStatusCode(), 100) === 2;
				},
				// No total transfer timeout, a big file may legitimately take a long time.
				'timeout' => 0,
				// A download URL that expired while the import was running can be accepted
				// by the remote end without any data ever being sent. Without this the job
				// would block on such a connection forever.
				'curl' => [
					CURLOPT_LOW_SPEED_LIMIT => 1,
					CURLOPT_LOW_SPEED_TIME => self::DOWNLOAD_STALL_TIMEOUT,
				],
				'headers' => [
					'User-Agent' => $this->userAgent,
				],
				'handler' => $this->getKiotaHandlerStack(),
			];
			if ($onProgress !== null) {
				$options['progress'] = $onProgress;
			}

			$this->client->get($url, $options);

			if (!$isContent) {
				return ['error' => $this->l10n->t('Bad credentials')];
			}
			return ['success' => true, 'size' => $size];
		} catch (ServerException|ClientException $e) {
			$error = $this->withoutUrls($e->getMessage());
			$this->logger->warning('OneDrive API error : ' . $error, ['app' => Application::APP_ID]);
			return ['error' => $error];
		} catch (ConnectException $e) {
			$error = $this->withoutUrls($e->getMessage());
			$this->logger->error('OneDrive API request connection error: ' . $error, ['app' => Application::APP_ID]);
			return ['error' => $error];
		} catch (Exception|Throwable $e) {
			$error = $this->withoutUrls($e->getMessage());
			$this->logger->error('OneDrive API request connection error: ' . $error, ['app' => Application::APP_ID]);
			return ['error' => $error];
		}
	}

	/**
	 * Strip URLs out of an error message before it is logged or handed to the caller.
	 *
	 * Guzzle includes the requested URL in its exception messages. A OneDrive download
	 * URL carries a short lived access token in its query string, so such a message must
	 * never end up in the log, where it gets copied into bug reports.
	 */
	private function withoutUrls(string $message): string {
		return preg_replace('/https?:\/\/\S+/', '<url removed>', $message) ?? $message;
	}

	/**
	 * Get a fresh download URL for a drive item.
	 *
	 * The download URL a folder listing returns is only valid for about an hour, so on
	 * a long import it may have expired by the time a file is reached. Fetching the
	 * single item returns a newly issued URL.
	 *
	 * @param string $userId
	 * @param string $itemId
	 * @return string|null
	 */
	public function getDownloadUrl(string $userId, string $itemId): ?string {
		try {
			$result = $this->request($userId, 'me/drive/items/' . rawurlencode($itemId));
		} catch (Exception|Throwable $e) {
			return null;
		}
		/** @psalm-suppress InvalidArrayOffset the declared shape of request() does not cover decoded JSON keys */
		$url = $result['@microsoft.graph.downloadUrl'] ?? null;
		return is_string($url) ? $url : null;
	}

	/**
	 * Microsoft Graph answers with one page of a list and a link to the next page. Depending on the list, this link has
	 * the number of entries to skip or a token.
	 *
	 * @param array $result the answer with the current page
	 * @return ?array the query parameters for the next page, null after the last page
	 */
	public static function getNextPageParams(array $result): ?array {
		parse_str((string)parse_url($result['@odata.nextLink'] ?? '', PHP_URL_QUERY), $params);
		return $params === [] ? null : $params;
	}

	/**
	 * Make the HTTP request. When the connection breaks in the middle of the answer, the exception goes to the caller,
	 * for the photo of a contact also when there is no answer in time.
	 *
	 * @param string $userId
	 * @param string $endPoint The path to reach in api.onedrive.com
	 * @param array $params Query parameters (key/val pairs)
	 * @param string $method HTTP query method
	 * @return array{body?: resource|string, headers?: array, error?: string} decoded request result or error
	 * @throws \OCP\PreConditionNotMetException
	 */
	public function request(string $userId, string $endPoint, array $params = [], string $method = 'GET',
		bool $jsonResponse = true): array {
		$this->checkTokenExpiration($userId);
		$accessToken = $this->config->getUserValue($userId, Application::APP_ID, 'token');
		$accessToken = $accessToken === '' ? '' : $this->crypto->decrypt($accessToken);
		$isPhoto = str_ends_with($endPoint, '/photo/$value');
		try {
			$url = $this->getApiBaseUrl() . $endPoint;
			$options = [
				'headers' => [
					'Authorization' => 'bearer ' . $accessToken,
					'User-Agent' => $this->userAgent,
				],
				'handler' => $this->getKiotaHandlerStack(),
			];
			if ($method === 'POST') {
				$options['headers']['Content-Type'] = 'application/json';
			}

			if (count($params) > 0) {
				if ($method === 'GET') {
					$paramsContent = http_build_query($params);
					$url .= '?' . $paramsContent;
				} else {
					$options['body'] = json_encode($params);
				}
			}

			if ($method === 'GET') {
				$response = $this->client->get($url, $options);
			} elseif ($method === 'POST') {
				$response = $this->client->post($url, $options);
			} elseif ($method === 'PUT') {
				$response = $this->client->put($url, $options);
			} elseif ($method === 'DELETE') {
				$response = $this->client->delete($url, $options);
			} else {
				return ['error' => $this->l10n->t('Bad HTTP method')];
			}
			$body = $response->getBody();
			$respCode = $response->getStatusCode();

			if ($respCode >= 400) {
				return ['error' => $this->l10n->t('Bad credentials')];
			} else {
				if ($jsonResponse) {
					if (is_resource($body)) {
						$stream_body = stream_get_contents($body);
						fclose($body);
						$body = $stream_body;
					}
					return json_decode($body, true) ?: [];
				} else {
					if ($body === null) {
						$body = '';
					}
					/** @var resource|string $body */
					return [
						'body' => $body,
						'headers' => $response->getHeaders(),
					];
				}
			}
		} catch (ServerException|ClientException $e) {
			// a string, so that whoever reports this error does not have to read a stream
			$body = (string)$e->getResponse()->getBody();
			if ($e->getResponse()->getStatusCode() === Http::STATUS_NOT_FOUND && $isPhoto) {
				// most contacts have no photo
				$this->logger->debug('OneDrive API error : ' . $body, ['app' => Application::APP_ID]);
			} else {
				$this->logger->warning('OneDrive API error : ' . $body, ['app' => Application::APP_ID]);
			}
			return ['error' => $body];
		} catch (ConnectException $e) {
			if ($isPhoto) {
				// not the same as a contact without a photo, see OnedriveContactAPIService::importFolder()
				throw $e;
			}
			$this->logger->warning('OneDrive API connection error : ' . $e->getMessage(), ['app' => Application::APP_ID]);
			return ['error' => $e->getMessage()];
		}
	}

	/**
	 * Make the request to get an OAuth token
	 * @param array $params Query parameters (key/val pairs)
	 * @param string $method HTTP query method
	 * @return array{error?: string} parsed result or error
	 * @throws Exception
	 */
	public function requestOAuthAccessToken(array $params = [], string $method = 'POST'): array {
		try {
			$url = 'https://login.live.com/oauth20_token.srf';
			$options = [
				'headers' => [
					'User-Agent' => $this->userAgent,
					'Content-Type' => 'application/x-www-form-urlencoded',
				],
			];

			if (count($params) > 0) {
				if ($method === 'GET') {
					$paramsContent = http_build_query($params);
					$url .= '?' . $paramsContent;
				} else {
					$options['body'] = $params;
				}
			}

			if ($method === 'GET') {
				$response = $this->client->get($url, $options);
			} elseif ($method === 'POST') {
				$response = $this->client->post($url, $options);
			} elseif ($method === 'PUT') {
				$response = $this->client->put($url, $options);
			} elseif ($method === 'DELETE') {
				$response = $this->client->delete($url, $options);
			} else {
				return ['error' => $this->l10n->t('Bad HTTP method')];
			}
			$body = $response->getBody();
			$respCode = $response->getStatusCode();

			if ($respCode >= 400) {
				return ['error' => $this->l10n->t('OAuth access token refused')];
			} else {
				if (is_resource($body)) {
					$body = stream_get_contents($body);
				}
				return json_decode($body, true);
			}
		} catch (ConnectException|ServerException|ClientException $e) {
			$this->logger->warning('OneDrive OAuth error : ' . $e->getMessage(), ['app' => Application::APP_ID]);
			return ['error' => $e->getMessage()];
		}
	}

	/**
	 * The Microsoft Graph base URL, with a trailing slash. The app config value is only meant for
	 * tests; when it is unset the real Graph endpoint is used.
	 */
	private function getApiBaseUrl(): string {
		$baseUrl = $this->appConfig->getAppValueString('api_base_url', self::API_BASE_URL, lazy: true);
		if ($baseUrl === '') {
			$baseUrl = self::API_BASE_URL;
		}
		return rtrim($baseUrl, '/') . '/';
	}

	private function checkTokenExpiration(string $userId): void {
		$refreshToken = $this->config->getUserValue($userId, Application::APP_ID, 'refresh_token');
		$refreshToken = $refreshToken === '' ? '' : $this->crypto->decrypt($refreshToken);
		$expireAt = $this->config->getUserValue($userId, Application::APP_ID, 'token_expires_at');
		if ($refreshToken !== '' && $expireAt !== '') {
			$nowTs = (new DateTime())->getTimestamp();
			$expireAt = (int)$expireAt;
			// if token expires in less than 2 minutes or has already expired
			if ($nowTs > $expireAt - 120) {
				$this->refreshToken($userId);
			}
		}
	}

	public function refreshToken(string $userId): array {
		$this->logger->debug('Trying to REFRESH the access token', ['app' => Application::APP_ID]);
		$clientId = $this->appConfig->getAppValueString('client_id', lazy: true);
		$clientSecret = $this->appConfig->getAppValueString('client_secret', lazy: true);
		$clientSecret = $clientSecret === '' ? '' : $this->crypto->decrypt($clientSecret);
		$redirectUri = $this->config->getUserValue($userId, Application::APP_ID, 'redirect_uri');
		$refreshToken = $this->config->getUserValue($userId, Application::APP_ID, 'refresh_token');
		$refreshToken = $refreshToken === '' ? '' : $this->crypto->decrypt($refreshToken);
		/** @var array{access_token?: string, expires_in?: string} $result */
		$result = $this->requestOAuthAccessToken([
			'client_id' => $clientId,
			'client_secret' => $clientSecret,
			'grant_type' => 'refresh_token',
			'redirect_uri' => $redirectUri,
			'refresh_token' => $refreshToken,
		], 'POST');

		if (isset($result['access_token'])) {
			$this->logger->debug('OneDrive access token successfully refreshed', ['app' => Application::APP_ID]);
			$accessToken = $result['access_token'];
			$encryptedToken = $accessToken === '' ? '' : $this->crypto->encrypt($accessToken);
			$this->config->setUserValue($userId, Application::APP_ID, 'token', $encryptedToken);
			if (isset($result['expires_in'])) {
				$nowTs = (new DateTime())->getTimestamp();
				$expiresAt = $nowTs + (int)$result['expires_in'];
				$this->config->setUserValue($userId, Application::APP_ID, 'token_expires_at', (string)$expiresAt);
			}
		} else {
			$responseTxt = json_encode($result);
			$this->logger->warning('OneDrive API error, impossible to refresh the token. Response: ' . $responseTxt, ['app' => Application::APP_ID]);
		}

		return $result;
	}

	private function getKiotaHandlerStack(): HandlerStack {
		$handlerStack = HandlerStack::create();
		/** @psalm-suppress MixedArgumentTypeCoercion */
		$handlerStack->push(KiotaMiddleware::retry(), RetryHandler::HANDLER_NAME);
		return $handlerStack;
	}
}
