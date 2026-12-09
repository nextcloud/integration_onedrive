<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Command;

use OCP\AppFramework\Services\IAppConfig;
use OCP\Security\ICrypto;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Setup extends Command {
	public function __construct(
		private IAppConfig $appConfig,
		private ICrypto $crypto,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('integration_onedrive:setup')
			->addArgument('client_id', InputArgument::REQUIRED)
			->addArgument('client_secret', InputArgument::OPTIONAL, 'Deprecated: an argument ends up in the audit log, use --secret-from-env or the prompt')
			->addOption('secret-from-env', null, InputOption::VALUE_NONE, 'Read the client secret from the environment variable ONEDRIVE_CLIENT_SECRET')
			->setDescription('Setup the OneDrive OAuth client credentials');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$clientSecret = SecretInput::read($input, $output, $this, 'client_secret', 'secret-from-env', 'ONEDRIVE_CLIENT_SECRET', 'client secret');
		if ($clientSecret === null) {
			return 1;
		}
		try {
			$this->appConfig->setAppValueString('client_id', $input->getArgument('client_id'), lazy: true);
			$encryptedSecret = $this->crypto->encrypt($clientSecret);
			$this->appConfig->setAppValueString('client_secret', $encryptedSecret, lazy: true);
		} catch (\Exception $ex) {
			$output->writeln('<error>Failed to setup client credentials</error>');
			$output->writeln($ex->getMessage());
			return 1;
		}

		return 0;
	}
}
