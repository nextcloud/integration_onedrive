<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Controller;

use DateTime;
use OCA\Onedrive\AppInfo\Application;
use OCA\Onedrive\AuditLog\AuditLogger;
use OCA\Onedrive\AuditLog\Operation;
use OCA\Onedrive\Service\OnedriveAPIService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Services\IInitialState;
use OCP\Constants;
use OCP\Contacts\IManager as IContactManager;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Security\ICrypto;

class ConfigController extends Controller {

	/**
	 * The app config keys the admin settings send to setAdminConfig
	 */
	private const ADMIN_CONFIG_KEYS = ['use_popup'];

	/**
	 * The app config keys the admin settings send to setSensitiveAdminConfig
	 */
	private const SENSITIVE_ADMIN_CONFIG_KEYS = ['client_id', 'client_secret'];

	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $appConfig,
		private IConfig $config,
		private IURLGenerator $urlGenerator,
		private IL10N $l,
		private IInitialState $initialStateService,
		private IContactManager $contactsManager,
		private OnedriveAPIService $onedriveAPIService,
		private ICrypto $crypto,
		private AuditLogger $auditLogger,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Set config values
	 *
	 * @param array<string,string> $values key/value pairs to store in user preferences
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function setConfig(array $values): DataResponse {
		if ($this->userId === null) {
			return new DataResponse([], Http::STATUS_BAD_REQUEST);
		}
		// the connected account, read before this request changes anything
		$onedriveUserName = $this->config->getUserValue($this->userId, Application::APP_ID, 'user_name');
		$onedriveUserId = $this->config->getUserValue($this->userId, Application::APP_ID, 'user_id');
		foreach ($values as $key => $value) {
			if ($key === 'token' && $value === 'dummyToken') {
				continue;  // Skip writing if 'token' equals 'dummyToken'
			}

			if (in_array($key, ['token', 'refresh_token']) && $value !== '') {
				$value = $this->crypto->encrypt($value);
			}
			$this->config->setUserValue($this->userId, Application::APP_ID, $key, $value);
		}
		$result = [];

		if (isset($values['user_name']) && $values['user_name'] === '') {
			$this->config->deleteUserValue($this->userId, Application::APP_ID, 'token');
			$this->config->deleteUserValue($this->userId, Application::APP_ID, 'refresh_token');
			$this->config->deleteUserValue($this->userId, Application::APP_ID, 'user_id');
			$this->config->deleteUserValue($this->userId, Application::APP_ID, 'user_name');
			$this->config->deleteUserValue($this->userId, Application::APP_ID, 'oauth_state');
			$this->config->deleteUserValue($this->userId, Application::APP_ID, 'redirect_uri');
			$result['user_name'] = '';
			if ($onedriveUserName !== '') {
				$this->auditLogger->log(Operation::AccountDisconnected, 'User disconnected the OneDrive account %s', [
					'onedrive_user' => $onedriveUserName,
					'onedrive_user_id' => $onedriveUserId,
				]);
			}
		}
		return new DataResponse($result);
	}

	/**
	 * Set admin config values
	 *
	 * @param array<string,string> $values key/value pairs to store in app config
	 * @return DataResponse
	 */
	public function setAdminConfig(array $values): DataResponse {
		if (!$this->isAdminConfig($values, self::ADMIN_CONFIG_KEYS)) {
			return new DataResponse([], Http::STATUS_BAD_REQUEST);
		}
		foreach ($values as $key => $value) {
			// the popup is off until an admin turns it on, as the settings pages and oauthRedirect() read it
			$changed = $this->appConfig->getAppValueString($key, '0', lazy: true) !== $value;
			$this->appConfig->setAppValueString($key, $value, lazy: true);
			if ($changed) {
				$this->auditLogger->log(Operation::AdminConfigUpdated, 'OneDrive admin setting %s was changed to %s', [
					'config_key' => $key,
					'config_value' => $value,
				]);
			}
		}
		return new DataResponse(1);
	}

	#[PasswordConfirmationRequired]
	public function setSensitiveAdminConfig(array $values): DataResponse {
		if (!$this->isAdminConfig($values, self::SENSITIVE_ADMIN_CONFIG_KEYS)) {
			return new DataResponse([], Http::STATUS_BAD_REQUEST);
		}
		foreach ($values as $key => $value) {
			$changed = $this->getSensitiveAdminValue($key) !== $value;
			if (in_array($key, ['client_secret'], true) && $value !== '') {
				$value = $this->crypto->encrypt($value);
			}
			$this->appConfig->setAppValueString($key, $value, lazy: true);
			if ($changed) {
				$this->auditLogger->log(Operation::AdminConfigUpdated, 'OneDrive admin setting %s was changed', [
					'config_key' => $key,
				]);
			}
		}
		return new DataResponse([]);
	}

	/**
	 * The client secret is stored encrypted with a random IV, so it is compared by its decrypted value. A stored
	 * secret that cannot be decrypted counts as empty, so that a new one can still be saved.
	 */
	private function getSensitiveAdminValue(string $key): string {
		$value = $this->appConfig->getAppValueString($key, lazy: true);
		if ($key !== 'client_secret' || $value === '') {
			return $value;
		}
		try {
			return $this->crypto->decrypt($value);
		} catch (\Exception) {
			return '';
		}
	}

	/**
	 * Whether every key of $values is one of $keys and every value a string. Any other key would be
	 * stored as a lazy value of this app, Nextcloud's own ones like "enabled" included.
	 *
	 * @param list<string> $keys
	 */
	private function isAdminConfig(array $values, array $keys): bool {
		foreach ($values as $key => $value) {
			if (!in_array($key, $keys, true) || !is_string($value)) {
				return false;
			}
		}
		return true;
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function popupSuccessPage(string $username): TemplateResponse {
		$this->initialStateService->provideInitialState('popup-data', ['user_name' => $username]);
		return new TemplateResponse(Application::APP_ID, 'popupSuccess', [], TemplateResponse::RENDER_AS_GUEST);
	}

	/**
	 * Receive oauth code and get oauth access token
	 *
	 * @param string $code request code to use when requesting oauth token
	 * @param string $state the value the settings page sent to Microsoft, it comes back with the code
	 * @return RedirectResponse to user settings
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function oauthRedirect(string $code = '', string $state = ''): RedirectResponse {
		$configState = $this->config->getUserValue($this->userId, Application::APP_ID, 'oauth_state');
		$clientID = $this->appConfig->getAppValueString('client_id', lazy: true);
		$clientSecret = $this->appConfig->getAppValueString('client_secret', lazy: true);
		$clientSecret = $clientSecret === '' ? '' : $this->crypto->decrypt($clientSecret);

		// anyway, reset state
		$this->config->setUserValue($this->userId, Application::APP_ID, 'oauth_state', '');

		if ($clientID && $clientSecret && $code !== '' && $configState !== '' && hash_equals($configState, $state)) {
			$redirectUri = $this->config->getUserValue($this->userId, Application::APP_ID, 'redirect_uri');
			/** @var array{error?: string, access_token?: string, refresh_token?: string, scope?: string, expires_in?: string, user_id?: string} $result */
			$result = $this->onedriveAPIService->requestOAuthAccessToken([
				'client_id' => $clientID,
				'client_secret' => $clientSecret,
				'code' => $code,
				'grant_type' => 'authorization_code',
				'redirect_uri' => $redirectUri,
			]);
			if (isset($result['access_token'], $result['refresh_token'])) {
				$accessToken = $result['access_token'];
				$encryptedAccessToken = $accessToken === '' ? '' : $this->crypto->encrypt($accessToken);
				$this->config->setUserValue($this->userId, Application::APP_ID, 'token', $encryptedAccessToken);
				$refreshToken = $result['refresh_token'];
				$encryptedRefreshToken = $refreshToken === '' ? '' : $this->crypto->encrypt($refreshToken);
				$this->config->setUserValue($this->userId, Application::APP_ID, 'refresh_token', $encryptedRefreshToken);
				$this->config->setUserValue($this->userId, Application::APP_ID, 'scope', $result['scope'] ?? '');
				if (isset($result['expires_in'])) {
					$nowTs = (new DateTime())->getTimestamp();
					$expiresAt = $nowTs + (int)$result['expires_in'];
					$this->config->setUserValue($this->userId, Application::APP_ID, 'token_expires_at', (string)$expiresAt);
				}

				$this->config->setUserValue($this->userId, Application::APP_ID, 'user_id', $result['user_id'] ?? '');
				$info = $this->onedriveAPIService->request($this->userId, 'me');
				/** @psalm-suppress InvalidArrayOffset the declared shape of request() does not cover decoded JSON keys */
				$userName = $info['displayName'] ?? '??';
				$this->config->setUserValue($this->userId, Application::APP_ID, 'user_name', $userName);
				// the settings page shows an account without a name as not connected
				if ($userName !== '') {
					$this->auditLogger->log(Operation::AccountConnected, 'User connected the OneDrive account %s with OAuth', [
						'onedrive_user' => $userName,
						'onedrive_user_id' => $result['user_id'] ?? '',
					]);
				}
				$usePopup = $this->appConfig->getAppValueString('use_popup', '0', lazy: true) === '1';
				if ($usePopup) {
					return new RedirectResponse(
						$this->urlGenerator->linkToRoute(Application::APP_ID . '.config.popupSuccessPage', ['username' => $userName])
					);
				} else {
					return new RedirectResponse(
						$this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'migration'])
						. '?onedriveToken=success'
					);
				}
			}
			$result = $this->l->t('Error getting OAuth access token') . ' ' . ($result['error'] ?? '');
		} else {
			$result = $this->l->t('Error during OAuth exchanges');
		}
		return new RedirectResponse(
			$this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'migration'])
			. '?onedriveToken=error&message=' . urlencode($result)
		);
	}

	/**
	 * Get local address book list
	 *
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function getLocalAddressBooks(): DataResponse {
		$addressBooks = $this->contactsManager->getUserAddressBooks();
		$result = [];
		foreach ($addressBooks as $ab) {
			if ($ab->getUri() !== 'system') {
				/** @var int $perms */
				$perms = $ab->getPermissions();
				$result[$ab->getKey()] = [
					'uri' => $ab->getUri(),
					'name' => $ab->getDisplayName(),
					'canEdit' => (bool)(($perms & Constants::PERMISSION_CREATE)),
				];
			}
		}
		return new DataResponse($result);
	}
}
