<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Tests;

use OCA\Onedrive\AuditLog\AuditLogger;
use OCA\Onedrive\AuditLog\Operation;
use OCA\Onedrive\Controller\ConfigController;
use OCA\Onedrive\Service\OnedriveAPIService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Services\IInitialState;
use OCP\Contacts\IManager as IContactManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

/**
 * Drives ConfigController with the requests the settings pages send and checks
 * every entry it writes to the audit log.
 */
class ConfigControllerAuditLogTest extends TestCase {
	private const ACCESS_TOKEN = 'oauth-access-token';
	private const REFRESH_TOKEN = 'oauth-refresh-token';
	private const CLIENT_ID = 'the-client-id';
	private const CLIENT_SECRET = 'the-client-secret';

	/** @var array<string, string> */
	private array $userValues = [];
	/** @var array<string, array{string, bool}> value and whether it is stored lazily */
	private array $appValues = [];
	/** @var list<array{Operation, string, array<string, mixed>, string, array<string, string>, array<string, array{string, bool}>}> operation, message, parameters, the message as admin_audit writes it, the user values and the app values at that moment */
	private array $entries = [];
	/** @var array<string, mixed> Microsoft Graph's answer to /me */
	private array $me = ['displayName' => 'Jane Doe'];
	/** @var array<string, mixed> Microsoft's answer to the token request */
	private array $tokenResponse = ['access_token' => self::ACCESS_TOKEN, 'refresh_token' => self::REFRESH_TOKEN, 'scope' => 'Files.Read', 'expires_in' => '3600', 'user_id' => 'ms-user-1'];

	private function createController(): ConfigController {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(fn ($u, $a, $k, $d = '') => $this->userValues[$k] ?? $d);
		$config->method('setUserValue')->willReturnCallback(function ($u, $a, $k, $v): void {
			$this->userValues[$k] = (string)$v;
		});
		$config->method('deleteUserValue')->willReturnCallback(function ($u, $a, $k): void {
			unset($this->userValues[$k]);
		});

		$appConfig = $this->createMock(IAppConfig::class);
		// like on the server before lazy values are loaded, a read without lazy: true gets the default for a value stored lazily (a lazy read sees both)
		$appConfig->method('getAppValueString')->willReturnCallback(function ($k, $d = '', $lazy = false): string {
			[$value, $storedLazy] = $this->appValues[$k] ?? [$d, $lazy];
			return !$storedLazy || $lazy ? $value : $d;
		});
		$appConfig->method('setAppValueString')->willReturnCallback(function ($k, $v, $lazy = false, $sensitive = false): bool {
			$this->appValues[$k] = [$v, $lazy];
			return true;
		});

		// ICrypto::encrypt() uses a random IV, so the same value never encrypts to the same string twice
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $v) => 'enc:' . bin2hex(random_bytes(4)) . ':' . base64_encode($v));
		$crypto->method('decrypt')->willReturnCallback(function (string $v): string {
			if (!str_starts_with($v, 'enc:')) {
				throw new \Exception('HMAC does not match.');
			}
			return base64_decode(explode(':', $v, 3)[2]);
		});

		$apiService = $this->createMock(OnedriveAPIService::class);
		$apiService->method('requestOAuthAccessToken')->willReturnCallback(fn () => $this->tokenResponse);
		$apiService->method('request')->willReturnCallback(fn ($userId, string $endPoint) => $endPoint === 'me' ? $this->me : []);

		$auditLogger = $this->createMock(AuditLogger::class);
		$auditLogger->method('log')->willReturnCallback(function (Operation $operation, string $message, array $parameters = []): void {
			// the real AuditLogger formats the message, and admin_audit runs vsprintf() on it with the parameters
			$events = [];
			$dispatcher = $this->createMock(IEventDispatcher::class);
			$dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event) use (&$events): void {
				$events[] = $event;
			});
			(new AuditLogger($dispatcher))->log($operation, $message, $parameters);
			$written = vsprintf($events[0]->getLogMessage(), array_values($events[0]->getParameters()));
			$this->entries[] = [$operation, $message, $parameters, $written, $this->userValues, $this->appValues];
		});

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/route');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new ConfigController(
			'integration_onedrive',
			$this->createMock(IRequest::class),
			$appConfig,
			$config,
			$urlGenerator,
			$l10n,
			$this->createMock(IInitialState::class),
			$this->createMock(IContactManager::class),
			$apiService,
			$crypto,
			$auditLogger,
			'alice',
		);
	}

	/** @return list<array{Operation, array<string, mixed>}> */
	private function operationsAndParameters(): array {
		return array_map(static fn (array $entry) => [$entry[0], $entry[2]], $this->entries);
	}

	private function storeClient(): void {
		$this->appValues['client_id'] = [self::CLIENT_ID, true];
		$this->appValues['client_secret'] = ['enc:0:' . base64_encode(self::CLIENT_SECRET), true];
	}

	private function connectWithOauth(): void {
		$this->storeClient();
		// PersonalSettings.vue onOAuthClick(), then Microsoft redirects back
		$this->createController()->setConfig(['oauth_state' => 'the-state', 'redirect_uri' => 'https://cloud.example/index.php/apps/integration_onedrive/oauth-redirect']);
		$this->createController()->oauthRedirect('the-code', 'the-state');
	}

	public function testOauthConnectWritesOneConnectedEntry(): void {
		$this->connectWithOauth();

		$this->assertSame([[Operation::AccountConnected, ['onedrive_user' => 'Jane Doe', 'onedrive_user_id' => 'ms-user-1']]], $this->operationsAndParameters());
		$this->assertSame('User connected the OneDrive account Jane Doe with OAuth', $this->entries[0][3]);
		// written after the connection is stored
		$this->assertSame('Jane Doe', $this->entries[0][4]['user_name'] ?? null);
	}

	public function testOauthConnectWithoutTheAccountNameWritesTheNameTheSettingsPageShows(): void {
		// the app stores ?? when Microsoft does not answer /me, and the settings page shows "Connected as ??"
		$this->me = ['error' => 'Bad credentials'];

		$this->connectWithOauth();

		$this->assertSame('User connected the OneDrive account ?? with OAuth', $this->entries[0][3] ?? null);
	}

	public function testOauthConnectWithAnEmptyNameWritesNoEntry(): void {
		// the settings page shows an account without a name as not connected
		$this->me = ['displayName' => ''];

		$this->connectWithOauth();

		$this->assertSame([], $this->entries);
	}

	public static function provideAnswersThatDoNotBelongToTheSignIn(): array {
		return [
			'no sign-in was started, no state' => [null, ''],
			'no sign-in was started' => [null, 'the-state'],
			'the sign-in is over, no state' => ['', ''],
			'no state' => ['the-state', ''],
			'a part of the state' => ['the-state', 'the-stat'],
			'another state, as long' => ['the-state', 'THE-STATE'],
		];
	}

	/**
	 * @dataProvider provideAnswersThatDoNotBelongToTheSignIn
	 */
	public function testAnAnswerThatDoesNotBelongToTheSignInChangesNothing(?string $storedState, string $state): void {
		$this->storeClient();
		$connection = ['token' => 'enc:0:old', 'refresh_token' => 'enc:0:old', 'user_id' => 'ms-user-0', 'user_name' => 'John Doe', 'redirect_uri' => 'https://cloud.example/'];
		$this->userValues = $connection + ($storedState === null ? [] : ['oauth_state' => $storedState]);

		$response = $this->createController()->oauthRedirect('the-code', $state);

		$this->assertSame($connection + ['oauth_state' => ''], $this->userValues);
		$this->assertSame([], $this->entries);
		$this->assertStringContainsString('onedriveToken=error', $response->getRedirectURL());
	}

	public function testTheStateIsGoodForOneAnswerOnly(): void {
		$this->connectWithOauth();
		$this->me = ['displayName' => 'John Doe'];

		$this->createController()->oauthRedirect('another-code', 'the-state');

		$this->assertSame('Jane Doe', $this->userValues['user_name']);
		$this->assertCount(1, $this->entries);
	}

	public function testFailedOauthRedirectWritesNoEntry(): void {
		$this->tokenResponse = ['error' => 'invalid_grant'];
		$this->connectWithOauth();
		$this->createController()->oauthRedirect('');

		$this->assertSame([], $this->entries);
	}

	public function testDisconnectWritesOneDisconnectedEntry(): void {
		$this->connectWithOauth();
		$this->entries = [];

		// PersonalSettings.vue onLogoutClick()
		$this->createController()->setConfig(['user_name' => '']);

		$this->assertSame([[Operation::AccountDisconnected, ['onedrive_user' => 'Jane Doe', 'onedrive_user_id' => 'ms-user-1']]], $this->operationsAndParameters());
		$this->assertSame('User disconnected the OneDrive account Jane Doe', $this->entries[0][3]);
		// written after the connection is removed
		$this->assertArrayNotHasKey('token', $this->entries[0][4]);
	}

	public function testDisconnectWhileNotConnectedWritesNoEntry(): void {
		$this->createController()->setConfig(['user_name' => '']);

		$this->assertSame([], $this->entries);
	}

	public function testUserPreferencesWriteNoEntry(): void {
		$this->connectWithOauth();
		$this->entries = [];

		$this->createController()->setConfig(['navigation_enabled' => '1']);
		$this->createController()->setConfig(['onedrive_output_dir' => '/OneDrive import']);

		$this->assertSame([], $this->entries);
	}

	public function testPopupSwitchWritesOneEntryWithItsValue(): void {
		// AdminSettings.vue onUsePopupChanged()
		$this->createController()->setAdminConfig(['use_popup' => '1']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'use_popup', 'config_value' => '1']]], $this->operationsAndParameters());
		$this->assertSame('OneDrive admin setting use_popup was changed to 1', $this->entries[0][3]);
		// written after the value is stored
		$this->assertSame(['1', true], $this->entries[0][5]['use_popup'] ?? null);
	}

	public function testPopupSwitchThatDidNotChangeWritesNoEntry(): void {
		// the popup is off until an admin turns it on
		$this->createController()->setAdminConfig(['use_popup' => '0']);
		$this->appValues['use_popup'] = ['1', true];
		$this->createController()->setAdminConfig(['use_popup' => '1']);

		$this->assertSame([], $this->entries);
	}

	public function testSensitiveAdminConfigWritesAnEntryOnlyForTheValuesThatChanged(): void {
		$this->storeClient();

		// AdminSettings.vue onInput() always sends the client ID, and the secret once it was typed
		$this->createController()->setSensitiveAdminConfig(['client_id' => self::CLIENT_ID, 'client_secret' => 'the-new-secret']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_secret']]], $this->operationsAndParameters());
		$this->assertSame('OneDrive admin setting client_secret was changed', $this->entries[0][3]);
		// written after the new secret is stored
		$this->assertStringEndsWith(':' . base64_encode('the-new-secret'), $this->entries[0][5]['client_secret'][0] ?? '');
	}

	public function testANewClientIdWritesItsNameOnly(): void {
		$this->storeClient();

		$this->createController()->setSensitiveAdminConfig(['client_id' => 'another-client-id']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_id']]], $this->operationsAndParameters());
	}

	public function testSensitiveAdminConfigOnAFreshInstallWritesOnlyTheTypedValue(): void {
		// on a fresh install the empty secret is sent along with the client ID
		$this->createController()->setSensitiveAdminConfig(['client_id' => self::CLIENT_ID, 'client_secret' => '']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_id']]], $this->operationsAndParameters());
	}

	public function testTheSameSecretTypedAgainWritesNoEntry(): void {
		$this->storeClient();

		$this->createController()->setSensitiveAdminConfig(['client_id' => self::CLIENT_ID, 'client_secret' => self::CLIENT_SECRET]);

		$this->assertSame([], $this->entries);
	}

	public function testClearingTheSecretWritesOneEntry(): void {
		$this->storeClient();

		$this->createController()->setSensitiveAdminConfig(['client_secret' => '']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_secret']]], $this->operationsAndParameters());
		$this->assertSame('', $this->appValues['client_secret'][0]);
	}

	public function testASecretThatCannotBeDecryptedCountsAsEmpty(): void {
		$this->appValues['client_secret'] = ['not-a-ciphertext', true];
		$this->createController()->setSensitiveAdminConfig(['client_secret' => '']);
		$this->appValues['client_secret'] = ['not-a-ciphertext', true];
		$this->createController()->setSensitiveAdminConfig(['client_secret' => 'the-new-secret']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_secret']]], $this->operationsAndParameters());
		$this->assertStringStartsWith('enc:', $this->appValues['client_secret'][0]);
	}

	public function testRejectedRequestWritesNoEntry(): void {
		$this->createController()->setAdminConfig(['use_popup' => '1', 'enabled' => 'no']);
		$this->createController()->setSensitiveAdminConfig(['client_id' => ['not', 'a', 'string']]);

		$this->assertSame([], $this->entries);
	}

	public function testNoSecretReachesTheAuditLog(): void {
		$this->connectWithOauth();
		$this->createController()->setConfig(['user_name' => '']);
		$this->createController()->setSensitiveAdminConfig(['client_id' => 'another-client-id', 'client_secret' => 'another-secret']);

		$this->assertCount(4, $this->entries);
		$written = json_encode(array_map(static fn (array $e) => [$e[2], $e[3]], $this->entries), JSON_UNESCAPED_SLASHES);
		// the client ID is not a secret, but the README says that only the name of that setting is written
		foreach ([self::ACCESS_TOKEN, self::REFRESH_TOKEN, self::CLIENT_ID, self::CLIENT_SECRET, 'another-client-id', 'another-secret'] as $secret) {
			$this->assertStringNotContainsString($secret, $written);
		}
	}
}
