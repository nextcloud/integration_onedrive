<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Command;

use OCA\Onedrive\AppInfo\Application;
use OCP\IConfig;
use OCP\Security\ICrypto;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SetupUser extends Command {
	public function __construct(
		private IConfig $config,
		private ICrypto $crypto,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('integration_onedrive:setup-user')
			->addArgument('userId', InputArgument::REQUIRED)
			->addArgument('userName', InputArgument::REQUIRED)
			->addArgument('refresh_token', InputArgument::OPTIONAL, 'Deprecated: an argument ends up in the audit log, use --tokens-from-env or the prompt')
			->addArgument('access_token', InputArgument::OPTIONAL, 'Deprecated: an argument ends up in the audit log, use --tokens-from-env or the prompt')
			->addOption('tokens-from-env', null, InputOption::VALUE_NONE, 'Read the tokens from the environment variables ONEDRIVE_REFRESH_TOKEN and ONEDRIVE_ACCESS_TOKEN')
			->setDescription('Setup user OAuth tokens for OneDrive');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$refreshToken = SecretInput::read($input, $output, $this, 'refresh_token', 'tokens-from-env', 'ONEDRIVE_REFRESH_TOKEN', 'refresh token');
		if ($refreshToken === null) {
			return 1;
		}
		$accessToken = SecretInput::read($input, $output, $this, 'access_token', 'tokens-from-env', 'ONEDRIVE_ACCESS_TOKEN', 'access token');
		if ($accessToken === null) {
			return 1;
		}
		try {
			$userId = $input->getArgument('userId');
			$this->config->setUserValue($userId, Application::APP_ID, 'user_name', $input->getArgument('userName'));
			$encryptedRefreshToken = $this->crypto->encrypt($refreshToken);
			$this->config->setUserValue($userId, Application::APP_ID, 'refresh_token', $encryptedRefreshToken);
			$encryptedAccessToken = $this->crypto->encrypt($accessToken);
			$this->config->setUserValue($userId, Application::APP_ID, 'token', $encryptedAccessToken);
			// Set token_expires_at to 0 so the token gets refreshed on first use
			$this->config->setUserValue($userId, Application::APP_ID, 'token_expires_at', '0');
		} catch (\Exception $ex) {
			$output->writeln('<error>Failed to setup user credentials</error>');
			$output->writeln($ex->getMessage());
			return 1;
		}

		return 0;
	}
}
