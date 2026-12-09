<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Onedrive\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
 * Reads a secret for an occ command without it being on the command line: admin_audit writes every occ command
 * with its arguments to the audit log. Like occ user:add, the secret comes from an environment variable when the
 * option is given, otherwise from a prompt with hidden input. The old argument still works, with a warning.
 */
final class SecretInput {
	/**
	 * @param string $argument the deprecated argument that used to carry the secret
	 * @param string $option the option that reads the secret from $variable
	 * @return string|null the secret, or null when there is none (an error is written)
	 */
	public static function read(
		InputInterface $input,
		OutputInterface $output,
		Command $command,
		string $argument,
		string $option,
		string $variable,
		string $label,
	): ?string {
		if ($input->getOption($option)) {
			$value = getenv($variable);
			if ($value === false || $value === '') {
				$output->writeln('<error>--' . $option . ' is given, but ' . $variable . ' is empty</error>');
				return null;
			}
			return $value;
		}

		$value = $input->getArgument($argument);
		if (is_string($value) && $value !== '') {
			$output->writeln('<comment>The ' . $label . ' was given as an argument, so it is in the audit log when admin_audit is enabled. Use --' . $option . ' or the prompt instead.</comment>');
			return $value;
		}

		if (!$input->isInteractive()) {
			$output->writeln('<error>Give --' . $option . ' with ' . $variable . ' set, or run the command interactively to enter the ' . $label . '</error>');
			return null;
		}
		$question = new Question(ucfirst($label) . ': ');
		// hidden on a terminal; like occ user:add, it falls back to visible input where it cannot be hidden
		$question->setHidden(true);
		$value = $command->getHelper('question')->ask($input, $output, $question);
		if (!is_string($value) || $value === '') {
			$output->writeln('<error>No ' . $label . ' was entered</error>');
			return null;
		}
		return $value;
	}
}
