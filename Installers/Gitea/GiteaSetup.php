<?php

declare(strict_types=1);

namespace Hestia\WebApp\Installers\Gitea;

use Hestia\WebApp\BaseSetup;
use Hestia\WebApp\InstallationTarget\InstallationTarget;
use RuntimeException;

class GiteaSetup extends BaseSetup {
	protected array $info = [
		"name" => "Gitea",
		"group" => "development",
		"version" => "latest",
		"thumbnail" => "gitea-thumb.png",
	];

	protected array $config = [
		"form" => [
			"gitea_username" => [
				"type" => "text",
				"value" => "giteaadmin",
				"label" => "Gitea Admin Username",
			],
			"gitea_email" => [
				"type" => "text",
				"value" => "",
				"label" => "Gitea Admin Email",
			],
			"gitea_password" => [
				"type" => "password",
				"value" => "",
				"label" => "Gitea Admin Password",
			],
		],
		"database" => false,
		"resources" => [],
		"server" => [
			"nginx" => [],
			"php" => [
				// Gitea doesn't use PHP; list broadly so the app is always installable
				"supported" => ["7.4", "8.0", "8.1", "8.2", "8.3", "8.4", "8.5"],
			],
		],
	];

	// Skip BaseSetup's public_html cleanup and web/backend template changes; gitea_setup configures the proxy
	public function install(InstallationTarget $target, array $options): void {
		global $hcpp;

		$username = trim((string) ($options['gitea_username'] ?? ''));
		$email = trim((string) ($options['gitea_email'] ?? ''));
		$password = (string) ($options['gitea_password'] ?? '');
		if ($username === '') {
			throw new RuntimeException('Gitea administrator username is required.');
		}
		if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
			throw new RuntimeException('A valid Gitea administrator email is required.');
		}
		if (strlen($password) < 8) {
			throw new RuntimeException('The Gitea administrator password must be at least 8 characters.');
		}

		$setup = [
			'user' => $this->appcontext->user(),
			'domain' => $target->domain->domainName,
			'gitea_username' => $username,
			'gitea_email' => $email,
			'gitea_password' => $password,
		];
		$result = trim(
			(string) $hcpp->run('v-invoke-plugin gitea_setup ' . escapeshellarg(json_encode($setup))),
		);
		if (preg_match('/^ERROR:\s*(.*)$/m', $result, $matches)) {
			throw new RuntimeException($matches[1]);
		}
		if (strpos($result, 'OK:') === false) {
			throw new RuntimeException('Gitea setup failed: ' . $result);
		}
	}

	protected function setupApplication(InstallationTarget $target, array $options): void {
	}
}
