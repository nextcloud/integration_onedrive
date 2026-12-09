<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Tests;

use OCA\Onedrive\Command\Setup;
use OCA\Onedrive\Command\SetupUser;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The setup commands read the client secret and the tokens from the environment or a prompt: admin_audit writes
 * every occ command with its arguments to the audit log.
 */
class SetupCommandsTest extends TestCase {
	private const VARIABLES = ['ONEDRIVE_CLIENT_SECRET', 'ONEDRIVE_REFRESH_TOKEN', 'ONEDRIVE_ACCESS_TOKEN'];

	/** @var array<string, string> */
	private array $appValues = [];
	/** @var array<string, string> */
	private array $userValues = [];

	protected function setUp(): void {
		parent::setUp();
		// the test reads the prompt's answer from a stream, not from a terminal
		QuestionHelper::disableStty();
	}

	protected function tearDown(): void {
		foreach (self::VARIABLES as $variable) {
			putenv($variable);
		}
		parent::tearDown();
	}

	private function crypto(): ICrypto {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $value): string => 'encrypted:' . $value);
		return $crypto;
	}

	private function tester(Command $command): CommandTester {
		$command->setHelperSet(new HelperSet([new QuestionHelper()]));
		return new CommandTester($command);
	}

	private function setupTester(): CommandTester {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('setAppValueString')->willReturnCallback(function (string $key, string $value, bool $lazy = false): bool {
			$this->appValues[$key] = $value;
			return true;
		});
		return $this->tester(new Setup($appConfig, $this->crypto()));
	}

	private function setupUserTester(): CommandTester {
		$config = $this->createMock(IConfig::class);
		$config->method('setUserValue')->willReturnCallback(function (string $userId, string $app, string $key, $value): void {
			$this->userValues[$userId . ':' . $key] = (string)$value;
		});
		return $this->tester(new SetupUser($config, $this->crypto()));
	}

	public function testSetupReadsTheSecretFromTheEnvironment(): void {
		putenv('ONEDRIVE_CLIENT_SECRET=the-secret');
		$tester = $this->setupTester();

		$exitCode = $tester->execute(['client_id' => 'the-id', '--secret-from-env' => true], ['interactive' => false]);

		$this->assertSame(0, $exitCode);
		$this->assertSame(['client_id' => 'the-id', 'client_secret' => 'encrypted:the-secret'], $this->appValues);
		$this->assertStringNotContainsString('audit log', $tester->getDisplay());
	}

	public function testSetupStopsWhenTheVariableIsEmpty(): void {
		putenv('ONEDRIVE_CLIENT_SECRET=');
		$tester = $this->setupTester();

		$exitCode = $tester->execute(['client_id' => 'the-id', '--secret-from-env' => true], ['interactive' => false]);

		$this->assertSame(1, $exitCode);
		$this->assertSame([], $this->appValues);
		$this->assertStringContainsString('ONEDRIVE_CLIENT_SECRET is empty', $tester->getDisplay());
	}

	public function testSetupAsksForTheSecret(): void {
		$tester = $this->setupTester();
		$tester->setInputs(['the-typed-secret']);

		$exitCode = $tester->execute(['client_id' => 'the-id']);

		$this->assertSame(0, $exitCode);
		$this->assertSame(['client_id' => 'the-id', 'client_secret' => 'encrypted:the-typed-secret'], $this->appValues);
		$this->assertStringContainsString('Client secret: ', $tester->getDisplay());
	}

	public function testThePromptHidesTheInput(): void {
		$asked = [];
		$questionHelper = new class($asked) extends QuestionHelper {
			public function __construct(
				private array &$asked,
			) {
			}

			public function ask(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output, \Symfony\Component\Console\Question\Question $question): mixed {
				// whether the question is hidden at the moment it is asked
				$this->asked[] = $question->isHidden();
				return 'the-typed-secret';
			}
		};
		$appConfig = $this->createMock(IAppConfig::class);
		$command = new Setup($appConfig, $this->crypto());
		$command->setHelperSet(new HelperSet(['question' => $questionHelper]));

		$exitCode = (new CommandTester($command))->execute(['client_id' => 'the-id']);

		$this->assertSame(0, $exitCode);
		$this->assertSame([true], $asked);
	}

	public function testSetupStopsWhenNoSecretIsEntered(): void {
		$tester = $this->setupTester();
		$tester->setInputs(['']);

		$exitCode = $tester->execute(['client_id' => 'the-id']);

		$this->assertSame(1, $exitCode);
		$this->assertSame([], $this->appValues);
		$this->assertStringContainsString('No client secret was entered', $tester->getDisplay());
	}

	public function testSetupWithoutASecretFailsWhenItCannotAsk(): void {
		$tester = $this->setupTester();

		$exitCode = $tester->execute(['client_id' => 'the-id'], ['interactive' => false]);

		$this->assertSame(1, $exitCode);
		$this->assertSame([], $this->appValues);
		$this->assertStringContainsString('--secret-from-env', $tester->getDisplay());
	}

	public function testTheSecretAsAnArgumentStillWorksWithAWarning(): void {
		$tester = $this->setupTester();

		$exitCode = $tester->execute(['client_id' => 'the-id', 'client_secret' => 'the-secret'], ['interactive' => false]);

		$this->assertSame(0, $exitCode);
		$this->assertSame(['client_id' => 'the-id', 'client_secret' => 'encrypted:the-secret'], $this->appValues);
		$this->assertStringContainsString('the audit log', $tester->getDisplay());
	}

	public function testSetupUserReadsTheTokensFromTheEnvironment(): void {
		putenv('ONEDRIVE_REFRESH_TOKEN=the-refresh-token');
		putenv('ONEDRIVE_ACCESS_TOKEN=the-access-token');
		$tester = $this->setupUserTester();

		$exitCode = $tester->execute(['userId' => 'alice', 'userName' => 'Jane Doe', '--tokens-from-env' => true], ['interactive' => false]);

		$this->assertSame(0, $exitCode);
		$this->assertSame([
			'alice:user_name' => 'Jane Doe',
			'alice:refresh_token' => 'encrypted:the-refresh-token',
			'alice:token' => 'encrypted:the-access-token',
			'alice:token_expires_at' => '0',
		], $this->userValues);
		$this->assertStringNotContainsString('audit log', $tester->getDisplay());
	}

	public function testSetupUserStoresNothingWhenATokenIsMissing(): void {
		// ONEDRIVE_ACCESS_TOKEN is not set at all
		putenv('ONEDRIVE_REFRESH_TOKEN=the-refresh-token');
		$tester = $this->setupUserTester();

		$exitCode = $tester->execute(['userId' => 'alice', 'userName' => 'Jane Doe', '--tokens-from-env' => true], ['interactive' => false]);

		$this->assertSame(1, $exitCode);
		$this->assertSame([], $this->userValues);
		$this->assertStringContainsString('ONEDRIVE_ACCESS_TOKEN is empty', $tester->getDisplay());
	}

	public function testSetupUserAsksForTheTokens(): void {
		$tester = $this->setupUserTester();
		$tester->setInputs(['the-typed-refresh-token', 'the-typed-access-token']);

		$exitCode = $tester->execute(['userId' => 'alice', 'userName' => 'Jane Doe']);

		$this->assertSame(0, $exitCode);
		$this->assertSame('encrypted:the-typed-refresh-token', $this->userValues['alice:refresh_token'] ?? null);
		$this->assertSame('encrypted:the-typed-access-token', $this->userValues['alice:token'] ?? null);
	}

	public function testTheTokensAsArgumentsStillWorkWithAWarning(): void {
		$tester = $this->setupUserTester();

		$exitCode = $tester->execute(['userId' => 'alice', 'userName' => 'Jane Doe', 'refresh_token' => 'the-refresh-token', 'access_token' => 'the-access-token'], ['interactive' => false]);

		$this->assertSame(0, $exitCode);
		$this->assertSame('encrypted:the-refresh-token', $this->userValues['alice:refresh_token'] ?? null);
		$this->assertSame('encrypted:the-access-token', $this->userValues['alice:token'] ?? null);
		$this->assertStringContainsString('the audit log', $tester->getDisplay());
	}
}
