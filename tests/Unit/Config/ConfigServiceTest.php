<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_cloudflare, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_cloudflare
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

namespace Somethingwithproof\Cloudflare\Tests\Unit\Config;

use Somethingwithproof\Cloudflare\Account\AccountRepository;
use Somethingwithproof\Cloudflare\Config\ConfigCodec;
use Somethingwithproof\Cloudflare\Config\ConfigService;
use Somethingwithproof\Cloudflare\Discovery\TunnelRepository;
use Somethingwithproof\Cloudflare\Metrics\MetricMappingRepository;
use Somethingwithproof\Cloudflare\Storage\Database;
use Somethingwithproof\Cloudflare\Tests\Support\FrozenClock;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

final class ConfigServiceTest extends TestCase {
	private static function sqliteDb(): Database {
		$pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
		$pdo->exec('CREATE TABLE plugin_cloudflare_accounts (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			cf_account_id TEXT NOT NULL UNIQUE,
			name TEXT NOT NULL,
			token_source TEXT NOT NULL DEFAULT "vault",
			token_ciphertext TEXT NULL,
			token_file TEXT NULL,
			enabled INTEGER NOT NULL DEFAULT 1,
			status TEXT NOT NULL DEFAULT "unverified",
			status_message TEXT NOT NULL DEFAULT "",
			permissions TEXT NULL,
			last_checked_at INTEGER NULL,
			last_verified_at INTEGER NULL,
			collect_tunnels INTEGER NOT NULL DEFAULT 1,
			collect_analytics INTEGER NOT NULL DEFAULT 0,
			create_graphs INTEGER NOT NULL DEFAULT 0,
			discovery_interval INTEGER NOT NULL DEFAULT 300,
			created_at INTEGER NOT NULL DEFAULT 1,
			updated_at INTEGER NOT NULL DEFAULT 1
		)');
		$pdo->exec('CREATE TABLE plugin_cloudflare_zones (
			account_id INTEGER NOT NULL,
			zone_id TEXT NOT NULL,
			name TEXT NOT NULL,
			listed INTEGER NOT NULL DEFAULT 1
		)');
		$pdo->exec('CREATE TABLE plugin_cloudflare_tunnels (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			account_id INTEGER NOT NULL,
			cf_tunnel_id TEXT NOT NULL,
			name TEXT NOT NULL,
			lifecycle TEXT NOT NULL DEFAULT "active",
			cf_status TEXT NOT NULL DEFAULT "healthy"
		)');
		$pdo->exec('CREATE TABLE plugin_cloudflare_metric_mappings (
			metric_name TEXT PRIMARY KEY,
			schema_version INTEGER NOT NULL,
			ds_type TEXT NOT NULL,
			unit TEXT NOT NULL,
			query_field TEXT NOT NULL,
			data_template_hash TEXT NOT NULL,
			rrd_ds_name TEXT NOT NULL
		)');

		return new Database($pdo);
	}

	private function service(Database $db, string $tokenDirectory = ''): ConfigService {
		return new ConfigService(
			$db,
			new AccountRepository($db),
			new TunnelRepository($db),
			new MetricMappingRepository($db),
			new FrozenClock(1700000000),
			$tokenDirectory
		);
	}

	public function testExportsSecretReferencesInYamlAndXmlAndNeverExposesRawTokens(): void {
		if (!extension_loaded('pdo_sqlite')) {
			$this->markTestSkipped('pdo_sqlite is not loaded');
		}

		$db     = self::sqliteDb();
		$cfId   = str_repeat('a', 32);
		$secret = 'v1:' . base64_encode(str_repeat('x', 48));
		$db->execute(
			'INSERT INTO plugin_cloudflare_accounts (cf_account_id, name, token_source, token_ciphertext, enabled, collect_tunnels, collect_analytics, create_graphs, discovery_interval)
			VALUES (?, ?, ?, ?, 1, 1, 1, 0, 300)',
			array($cfId, 'Prod Edge', 'vault', $secret)
		);
		$db->execute('INSERT INTO plugin_cloudflare_zones (account_id, zone_id, name, listed) VALUES (1, ?, ?, 1)', array(str_repeat('b', 32), 'edge.example'));

		$service = $this->service($db);

		foreach (array(ConfigCodec::FORMAT_YAML, ConfigCodec::FORMAT_XML) as $format) {
			$exported = $service->export($format);
			$this->assertStringContainsString('vault:' . $cfId, $exported);
			$this->assertStringNotContainsString($secret, $exported);
			$this->assertStringNotContainsString('token_ciphertext', $exported);

			$validated = $service->validate($exported, $format);
			$this->assertTrue($validated['valid'], implode('; ', $validated['errors']));

			$plan = $service->plan($exported, $format);
			$this->assertTrue($plan['valid']);
			$this->assertTrue($plan['empty']);
			$this->assertNotSame('', $plan['plan_hash']);
		}
	}

	public function testRejectsRawTokensVaultCiphertextsAndXmlDoctype(): void {
		$rawTokenYaml = "schema_version: 1\naccounts:\n  - cf_account_id: " . str_repeat('a', 32) . "\n    name: Bad\n    discovery_interval: 300\n    token_ref: cfut_" . str_repeat('z', 40) . "\n";

		try {
			ConfigCodec::decode(ConfigCodec::FORMAT_YAML, $rawTokenYaml);
			$this->fail('raw token should be rejected');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('secret reference', $e->getMessage());
		}

		$validXml = ConfigCodec::encode(ConfigCodec::FORMAT_XML, array(
			'schema_version' => 1,
			'accounts'       => array(
				array(
					'cf_account_id'      => str_repeat('a', 32),
					'name'               => 'Valid XML',
					'enabled'            => true,
					'collect_tunnels'    => true,
					'collect_analytics'  => false,
					'create_graphs'      => false,
					'discovery_interval' => 300,
					'token_ref'          => 'vault:' . str_repeat('a', 32),
				),
			),
		));

		$decoded = ConfigCodec::decode(ConfigCodec::FORMAT_XML, $validXml);
		$this->assertSame(1, $decoded['schema_version']);

		$xxe = preg_replace(
			'/<\?xml[^>]*\?>/',
			'<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>',
			$validXml,
			1
		);
		$this->assertIsString($xxe);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('DOCTYPE');
		ConfigCodec::decode(ConfigCodec::FORMAT_XML, $xxe);
	}

	public function testPlanAndConfirmedApplyRequiresExactPlanHash(): void {
		if (!extension_loaded('pdo_sqlite')) {
			$this->markTestSkipped('pdo_sqlite is not loaded');
		}

		$db      = self::sqliteDb();
		$service = $this->service($db);
		$cfId    = str_repeat('c', 32);

		$yaml = ConfigCodec::encode(ConfigCodec::FORMAT_YAML, array(
			'schema_version' => 1,
			'accounts'       => array(
				array(
					'cf_account_id'      => $cfId,
					'name'               => 'New Account',
					'enabled'            => true,
					'collect_tunnels'    => true,
					'collect_analytics'  => true,
					'create_graphs'      => false,
					'discovery_interval' => 600,
					'token_ref'          => 'vault:' . $cfId,
				),
			),
		));

		$plan = $service->plan($yaml, ConfigCodec::FORMAT_YAML);
		$this->assertTrue($plan['valid']);
		$this->assertFalse($plan['empty']);
		$this->assertCount(1, $plan['changes']);

		$rejected = $service->apply($yaml, 'wrong-hash', ConfigCodec::FORMAT_YAML);
		$this->assertFalse($rejected['applied']);
		$this->assertSame(0, (int) $db->fetchCell('SELECT COUNT(*) FROM plugin_cloudflare_accounts'));

		$applied = $service->apply($yaml, $plan['plan_hash'], ConfigCodec::FORMAT_YAML);
		$this->assertTrue($applied['applied']);
		$this->assertSame(1, (int) $db->fetchCell('SELECT COUNT(*) FROM plugin_cloudflare_accounts'));

		$secondPlan = $service->plan($yaml, ConfigCodec::FORMAT_YAML);
		$this->assertTrue($secondPlan['empty']);

		// Seed a metric mapping so the XML round-trip includes unchanged export-only metadata.
		$db->execute(
			'INSERT INTO plugin_cloudflare_metric_mappings (metric_name, schema_version, ds_type, unit, query_field, data_template_hash, rrd_ds_name)
			VALUES (?, ?, ?, ?, ?, ?, ?)',
			array('zone_requests', 1, 'GAUGE', 'requests', 'requests', str_repeat('e', 32), 'requests')
		);

		// Update existing account (including token_ref) and verify XML round-trip apply.
		$xml = ConfigCodec::encode(ConfigCodec::FORMAT_XML, array(
			'schema_version'  => 1,
			'accounts'        => array(
				array(
					'cf_account_id'      => $cfId,
					'name'               => 'Renamed Account',
					'enabled'            => false,
					'collect_tunnels'    => true,
					'collect_analytics'  => false,
					'create_graphs'      => true,
					'discovery_interval' => 900,
					'token_ref'          => 'file:/etc/cacti/cloudflare/prod.token',
				),
			),
			'metric_mappings' => array(
				array(
					'metric_name'        => 'zone_requests',
					'schema_version'     => 1,
					'ds_type'            => 'GAUGE',
					'unit'               => 'requests',
					'query_field'        => 'requests',
					'data_template_hash' => str_repeat('e', 32),
					'rrd_ds_name'        => 'requests',
				),
			),
		));

		$updatePlan = $service->plan($xml, ConfigCodec::FORMAT_XML);
		$this->assertTrue($updatePlan['valid'], implode('; ', $updatePlan['errors']));
		$this->assertFalse($updatePlan['empty']);
		$this->assertCount(1, $updatePlan['changes']);

		$updateApplied = $service->apply($xml, $updatePlan['plan_hash'], ConfigCodec::FORMAT_XML);
		$this->assertTrue($updateApplied['applied']);
		$this->assertSame('Renamed Account', $db->fetchCell('SELECT name FROM plugin_cloudflare_accounts WHERE cf_account_id = ?', array($cfId)));
		$this->assertSame('file', $db->fetchCell('SELECT token_source FROM plugin_cloudflare_accounts WHERE cf_account_id = ?', array($cfId)));
		$this->assertSame('/etc/cacti/cloudflare/prod.token', $db->fetchCell('SELECT token_file FROM plugin_cloudflare_accounts WHERE cf_account_id = ?', array($cfId)));
	}

	public function testYamlParserRejectsUnreadLinesDuplicateKeysAndHandlesInlineComments(): void {
		$cfId = str_repeat('a', 32);

		// Leading indented key followed by root-level key must be rejected instead of silently ignored.
		$misaligned = "  schema_version: 1\naccounts:\n  - cf_account_id: " . $cfId . "\n    name: Edge\n    discovery_interval: 300\n    token_ref: vault:" . $cfId . "\n";
		try {
			ConfigCodec::decode(ConfigCodec::FORMAT_YAML, $misaligned);
			$this->fail('Misaligned YAML with unread input must fail');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('line 2', $e->getMessage());
		}

		// Inline comment after boolean false must decode to boolean false, while '#' in quoted strings stays literal.
		$commented = "schema_version: 1 # top comment\naccounts: # list comment\n  - cf_account_id: " . $cfId . " # id\n    name: \"Edge #1\" # quoted hash\n    enabled: false # paused\n    collect_tunnels: true # active\n    collect_analytics: false # off\n    create_graphs: false\n    discovery_interval: 300 # 5m\n    token_ref: 'file:/tokens/edge#1.token' # single-quoted hash\n";
		$parsed    = ConfigCodec::decode(ConfigCodec::FORMAT_YAML, $commented);
		$this->assertSame(1, $parsed['schema_version']);
		$this->assertSame('Edge #1', $parsed['accounts'][0]['name']);
		$this->assertFalse($parsed['accounts'][0]['enabled']);
		$this->assertTrue($parsed['accounts'][0]['collect_tunnels']);
		$this->assertSame(300, $parsed['accounts'][0]['discovery_interval']);
		$this->assertSame('file:/tokens/edge#1.token', $parsed['accounts'][0]['token_ref']);

		// Duplicate keys in a map must fail.
		$dupMap = "schema_version: 1\nschema_version: 1\n";
		try {
			ConfigCodec::decode(ConfigCodec::FORMAT_YAML, $dupMap);
			$this->fail('Duplicate map key must fail');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('Duplicate YAML key', $e->getMessage());
		}

		// Duplicate key between inline list item and continuation must fail.
		$dupList = "schema_version: 1\naccounts:\n  - enabled: false\n    enabled: true\n";
		try {
			ConfigCodec::decode(ConfigCodec::FORMAT_YAML, $dupList);
			$this->fail('Duplicate key in list item must fail');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('Duplicate YAML key', $e->getMessage());
		}

		// Unterminated quotes and trailing garbage after closing quote must fail.
		foreach (array(
			"schema_version: 1\nname: \"unterminated\n",
			"schema_version: 1\nname: 'unterminated\n",
			"schema_version: 1\nname: \"ok\" trailing\n",
			"schema_version: 1\nname: 'ok' trailing\n",
		) as $badQuoted) {
			try {
				ConfigCodec::decode(ConfigCodec::FORMAT_YAML, $badQuoted);
				$this->fail('Malformed quoted YAML must fail: ' . $badQuoted);
			} catch (InvalidArgumentException $e) {
				$this->assertNotSame('', $e->getMessage());
			}
		}

		// Plain scalar with embedded '#' (no preceding whitespace) stays literal; colon in comment is ignored.
		$literalHash = "schema_version: 1\nitems:\n  - foo#bar # note: keep\n  - # comment before nested map\n    k: 'it''s #1' # trailing\n";
		$hashParsed  = ConfigCodec::decode(ConfigCodec::FORMAT_YAML, $literalHash);
		$this->assertSame('foo#bar', $hashParsed['items'][0]);
		$this->assertSame("it's #1", $hashParsed['items'][1]['k']);
	}

	public function testXmlParserRejectsEmptyInputMalformedScalarsDuplicateElementsAndOversizedExports(): void {
		try {
			ConfigCodec::decode(ConfigCodec::FORMAT_XML, '');
			$this->fail('Empty XML must throw InvalidArgumentException');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('Invalid XML', $e->getMessage());
		}

		$badInt = '<?xml version="1.0" encoding="UTF-8"?><cloudflare_config><schema_version type="int">1oops</schema_version></cloudflare_config>';
		try {
			ConfigCodec::decode(ConfigCodec::FORMAT_XML, $badInt);
			$this->fail('Malformed XML integer must fail');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('Invalid XML integer', $e->getMessage());
		}

		$badBool = '<?xml version="1.0" encoding="UTF-8"?><cloudflare_config><enabled type="bool">yes</enabled></cloudflare_config>';
		try {
			ConfigCodec::decode(ConfigCodec::FORMAT_XML, $badBool);
			$this->fail('Malformed XML boolean must fail');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('Invalid XML boolean', $e->getMessage());
		}

		$badFloat = '<?xml version="1.0" encoding="UTF-8"?><cloudflare_config><rate type="float">1.2bad</rate></cloudflare_config>';
		try {
			ConfigCodec::decode(ConfigCodec::FORMAT_XML, $badFloat);
			$this->fail('Malformed XML float must fail');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('Invalid XML float', $e->getMessage());
		}

		$dupEl = '<?xml version="1.0" encoding="UTF-8"?><cloudflare_config><schema_version type="int">1</schema_version><schema_version type="int">1</schema_version></cloudflare_config>';
		try {
			ConfigCodec::decode(ConfigCodec::FORMAT_XML, $dupEl);
			$this->fail('Duplicate XML mapping element must fail');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('Duplicate XML element', $e->getMessage());
		}

		try {
			ConfigCodec::encode(ConfigCodec::FORMAT_YAML, array('schema_version' => 1, 'blob' => str_repeat('a', ConfigCodec::MAX_BYTES)));
			$this->fail('Oversized export must fail');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('maximum size limit', $e->getMessage());
		}
	}

	public function testConfigServiceEnforcesBooleansTokenRefUpdatesTokenDirectoryExportOnlySectionsAndConcurrency(): void {
		if (!extension_loaded('pdo_sqlite')) {
			$this->markTestSkipped('pdo_sqlite is not loaded');
		}

		$tokenDir = sys_get_temp_dir() . '/cf-casc-tokendir-' . bin2hex(random_bytes(6));
		mkdir($tokenDir, 0700);

		try {
			$db      = self::sqliteDb();
			$service = $this->service($db, $tokenDir);
			$cfId    = str_repeat('d', 32);
			$oldFile = $tokenDir . '/old.token';
			$newFile = $tokenDir . '/new.token';

			// String "false" for enabled must fail validation in both YAML and XML.
			$badBoolYaml = "schema_version: 1\naccounts:\n  - cf_account_id: " . $cfId . "\n    name: Edge\n    enabled: \"false\"\n    discovery_interval: 300\n    token_ref: file:" . $oldFile . "\n";
			$badRes      = $service->validate($badBoolYaml, ConfigCodec::FORMAT_YAML);
			$this->assertFalse($badRes['valid']);
			$this->assertStringContainsString('enabled must be a boolean', implode('; ', $badRes['errors']));

			// Out-of-directory file: reference must be rejected when token directory is configured.
			$outsideYaml = "schema_version: 1\naccounts:\n  - cf_account_id: " . $cfId . "\n    name: Edge\n    enabled: true\n    discovery_interval: 300\n    token_ref: file:/etc/outside.token\n";
			$outRes      = $service->validate($outsideYaml, ConfigCodec::FORMAT_YAML);
			$this->assertFalse($outRes['valid']);
			$this->assertStringContainsString('configured token directory', implode('; ', $outRes['errors']));

			// Invalid UTF-8 in account name must be rejected cleanly with no plan hash.
			$badUtf8Yaml = "schema_version: 1\naccounts:\n  - cf_account_id: " . $cfId . "\n    name: Bad\xFFName\n    enabled: true\n    discovery_interval: 300\n    token_ref: file:" . $oldFile . "\n";
			$utf8Plan    = $service->plan($badUtf8Yaml, ConfigCodec::FORMAT_YAML);
			$this->assertFalse($utf8Plan['valid']);
			$this->assertSame('', $utf8Plan['plan_hash']);

			// Create account with omitted optional boolean flags (defaults apply) and valid in-directory file ref.
			$createYaml = "schema_version: 1\naccounts:\n  - cf_account_id: " . $cfId . "\n    name: Edge\n    discovery_interval: 300\n    token_ref: file:" . $oldFile . "\n";
			$createPlan = $service->plan($createYaml, ConfigCodec::FORMAT_YAML);
			$this->assertTrue($createPlan['valid'], implode('; ', $createPlan['errors']));
			$createApplied = $service->apply($createYaml, $createPlan['plan_hash'], ConfigCodec::FORMAT_YAML);
			$this->assertTrue($createApplied['applied']);
			$this->assertSame(1, (int) $db->fetchCell('SELECT enabled FROM plugin_cloudflare_accounts WHERE cf_account_id = ?', array($cfId)));
			$this->assertSame(1, (int) $db->fetchCell('SELECT collect_tunnels FROM plugin_cloudflare_accounts WHERE cf_account_id = ?', array($cfId)));
			$this->assertSame(0, (int) $db->fetchCell('SELECT collect_analytics FROM plugin_cloudflare_accounts WHERE cf_account_id = ?', array($cfId)));
			$this->assertSame(0, (int) $db->fetchCell('SELECT create_graphs FROM plugin_cloudflare_accounts WHERE cf_account_id = ?', array($cfId)));

			// Changing ONLY token_ref from old.token to new.token must produce a plan and update the row.
			$rotateYaml = "schema_version: 1\naccounts:\n  - cf_account_id: " . $cfId . "\n    name: Edge\n    enabled: true\n    collect_tunnels: true\n    collect_analytics: false\n    create_graphs: false\n    discovery_interval: 300\n    token_ref: file:" . $newFile . "\n";
			$rotatePlan = $service->plan($rotateYaml, ConfigCodec::FORMAT_YAML);
			$this->assertTrue($rotatePlan['valid'], implode('; ', $rotatePlan['errors']));
			$this->assertFalse($rotatePlan['empty']);
			$this->assertArrayHasKey('token_ref', $rotatePlan['changes'][0]['fields']);

			$rotateApplied = $service->apply($rotateYaml, $rotatePlan['plan_hash'], ConfigCodec::FORMAT_YAML);
			$this->assertTrue($rotateApplied['applied']);
			$this->assertSame($newFile, $db->fetchCell('SELECT token_file FROM plugin_cloudflare_accounts WHERE cf_account_id = ?', array($cfId)));
			$this->assertTrue($service->plan($rotateYaml, ConfigCodec::FORMAT_YAML)['empty']);

			// Inline comment on enabled: false # paused must disable the account on apply.
			$disableYaml = "schema_version: 1\naccounts:\n  - cf_account_id: " . $cfId . "\n    name: Edge\n    enabled: false # paused\n    collect_tunnels: true\n    collect_analytics: false\n    create_graphs: false\n    discovery_interval: 300\n    token_ref: file:" . $newFile . "\n";
			$disablePlan = $service->plan($disableYaml, ConfigCodec::FORMAT_YAML);
			$this->assertTrue($disablePlan['valid']);
			$this->assertFalse($disablePlan['empty']);
			$this->assertFalse($disablePlan['changes'][0]['fields']['enabled']);
			$this->assertTrue($service->apply($disableYaml, $disablePlan['plan_hash'], ConfigCodec::FORMAT_YAML)['applied']);
			$this->assertSame(0, (int) $db->fetchCell('SELECT enabled FROM plugin_cloudflare_accounts WHERE cf_account_id = ?', array($cfId)));

			// Editing export-only section (metric_mappings) must fail planning explicitly.
			$editedExportOnly = ConfigCodec::encode(ConfigCodec::FORMAT_YAML, array(
				'schema_version'  => 1,
				'accounts'        => array(
					array(
						'cf_account_id'      => $cfId,
						'name'               => 'Edge',
						'enabled'            => false,
						'collect_tunnels'    => true,
						'collect_analytics'  => false,
						'create_graphs'      => false,
						'discovery_interval' => 300,
						'token_ref'          => 'file:' . $newFile,
					),
				),
				'metric_mappings' => array(
					array('metric_name' => 'injected_metric'),
				),
			));
			$exportOnlyPlan = $service->plan($editedExportOnly, ConfigCodec::FORMAT_YAML);
			$this->assertFalse($exportOnlyPlan['valid']);
			$this->assertStringContainsString('export-only', implode('; ', $exportOnlyPlan['errors']));

			// Conditional update guard rejects stale expected state and preserves concurrent state.
			$repo    = new AccountRepository($db);
			$account = $repo->all()[0];
			$this->assertFalse($repo->updateIfMatches(
				$account->id(),
				array('name' => 'Stale Write'),
				array('enabled' => 1) // actual value is 0
			));
			$this->assertSame('Edge', $db->fetchCell('SELECT name FROM plugin_cloudflare_accounts WHERE id = ?', array($account->id())));
			$this->assertTrue($repo->updateIfMatches(
				$account->id(),
				array('name' => 'Edge Matched'),
				array('enabled' => 0, 'token_file' => $newFile)
			));
			$this->assertSame('Edge Matched', $db->fetchCell('SELECT name FROM plugin_cloudflare_accounts WHERE id = ?', array($account->id())));

			// Vault ref with mismatched account ID must be rejected.
			$mismatchVaultYaml = "schema_version: 1\naccounts:\n  - cf_account_id: " . $cfId . "\n    name: Edge\n    enabled: true\n    discovery_interval: 300\n    token_ref: vault:" . str_repeat('a', 32) . "\n";
			$this->assertFalse($service->validate($mismatchVaultYaml, ConfigCodec::FORMAT_YAML)['valid']);

			// Switching from file: back to vault:<cf_account_id> clears token_file and updates token_source.
			$backToVaultYaml = "schema_version: 1\naccounts:\n  - cf_account_id: " . $cfId . "\n    name: Edge Matched\n    enabled: false\n    collect_tunnels: true\n    collect_analytics: false\n    create_graphs: false\n    discovery_interval: 300\n    token_ref: vault:" . $cfId . "\n";
			$backPlan        = $service->plan($backToVaultYaml, ConfigCodec::FORMAT_YAML);
			$this->assertTrue($backPlan['valid'], implode('; ', $backPlan['errors']));
			$this->assertFalse($backPlan['empty']);
			$this->assertTrue($service->apply($backToVaultYaml, $backPlan['plan_hash'], ConfigCodec::FORMAT_YAML)['applied']);
			$this->assertSame('vault', $db->fetchCell('SELECT token_source FROM plugin_cloudflare_accounts WHERE cf_account_id = ?', array($cfId)));
			$this->assertNull($db->fetchCell('SELECT token_file FROM plugin_cloudflare_accounts WHERE cf_account_id = ?', array($cfId)));
		} finally {
			@rmdir($tokenDir);
		}
	}
}
