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

namespace Somethingwithproof\Cloudflare\Tests\Integration\Discovery;

use Somethingwithproof\Cloudflare\Account\AccountRepository;
use Somethingwithproof\Cloudflare\Account\CredentialResolver;
use Somethingwithproof\Cloudflare\Api\CloudflareClient;
use Somethingwithproof\Cloudflare\Api\ZoneAnalytics;
use Somethingwithproof\Cloudflare\Api\RetryPolicy;
use Somethingwithproof\Cloudflare\Discovery\AnalyticsCollector;
use Somethingwithproof\Cloudflare\Metrics\ZoneReader;
use Somethingwithproof\Cloudflare\Http\Response;
use Somethingwithproof\Cloudflare\Storage\Database;
use Somethingwithproof\Cloudflare\Storage\Migrator;
use Somethingwithproof\Cloudflare\Tests\Support\TestDatabase;
use Somethingwithproof\Cloudflare\Tests\Support\FakeTransport;
use Somethingwithproof\Cloudflare\Tests\Support\FrozenClock;
use Somethingwithproof\Cloudflare\Tests\Support\RecordingSleeper;
use Somethingwithproof\Cloudflare\Tests\Integration\IntegrationTestCase;

final class AnalyticsCollectorTest extends IntegrationTestCase {
	public function testCollectsAndServesCachedRatesThenInvalidatesOnOutageAndDisable(): void {
		TestDatabase::skipIfUnavailable($this);
		TestDatabase::reset();
		$db = new Database(TestDatabase::pdo());
		(new Migrator($db, Migrator::defaultMigrations()))->migrate();
		$dir = sys_get_temp_dir() . '/cf-zone-test-' . bin2hex(random_bytes(6));
		mkdir($dir, 0700);
		$file = $dir . '/token';
		file_put_contents($file, 'cfut_' . str_repeat('a', 40));
		chmod($file, 0600);
		$account = str_repeat('a', 32);
		$zone = str_repeat('b', 32);

		try {
			$db->execute("INSERT INTO plugin_cloudflare_accounts (id, cf_account_id, name, token_source, token_file, enabled, collect_analytics, created_at, updated_at) VALUES (1, ?, 'account', 'file', ?, 1, 1, 1, 1)", array($account, $file));
			$db->execute("INSERT INTO plugin_cloudflare_resources (account_id, kind, host_id, created_at) VALUES (1, 'device', 10, 1)");
			$transport = new FakeTransport();
			$transport->queue(new Response(200, array(), json_encode(array('success' => true, 'errors' => array(), 'result' => array(array('id' => $zone, 'name' => 'zone.example', 'account' => array('id' => $account)))), JSON_THROW_ON_ERROR)));
			$transport->queue(new Response(200, array(), '{"data":{"viewer":{"zones":[{"settings":{"httpRequestsAdaptiveGroups":{"enabled":true,"maxDuration":86400,"notOlderThan":86400,"maxPageSize":1000,"maxNumberOfFields":40}}}]}},"errors":null}'));
			$transport->queue(new Response(200, array(), '{"data":{"viewer":{"zones":[{"total":[{"count":600,"sum":{"edgeResponseBytes":9000},"avg":{"sampleInterval":1}}],"errors":[{"count":30}]}]}},"errors":null}'));
			$clock = new FrozenClock();
			$repo = new AccountRepository($db);
			$collector = new AnalyticsCollector($db, $repo, new CredentialResolver($repo, null), new ZoneAnalytics(new CloudflareClient($transport, new RetryPolicy($clock, new RecordingSleeper(), 0))), $clock, function (): bool { return true; });
			$collector->run();
			$reader = new ZoneReader($db, $clock);
			$this->assertSame(array($zone => 'zone.example'), $reader->index(10));
			$this->assertSame('2.000000', $reader->value(10, $zone, 'requests'));
			$this->assertSame('30.000000', $reader->value(10, $zone, 'bytes'));
			$this->assertSame('5.000000', $reader->value(10, $zone, 'errorPct'));
			$this->assertSame('U', $reader->value(11, $zone, 'requests'));
			$db->execute("UPDATE plugin_cloudflare_jobs SET next_run_at = 0 WHERE job_type = 'analytics'");
			$transport->queue(new Response(503, array(), '{}'));
			$clock->advance(300);
			$collector->run();
			$this->assertSame('U', $reader->value(10, $zone, 'requests'));
			$this->assertSame('300', $reader->value(10, $zone, 'age'));
			$db->execute('UPDATE plugin_cloudflare_accounts SET collect_analytics = 0');
			$this->assertSame(array(), $reader->index(10));
		} finally {
			unlink($file);
			rmdir($dir);
			TestDatabase::reset();
		}
	}

	public function testLargeInventoryResumesAndSamplesEveryZoneWithinTheRequestBudget(): void {
		TestDatabase::skipIfUnavailable($this);
		TestDatabase::reset();
		$db = new Database(TestDatabase::pdo());
		(new Migrator($db, Migrator::defaultMigrations()))->migrate();
		$dir = sys_get_temp_dir() . '/cf-zone-test-' . bin2hex(random_bytes(6));
		mkdir($dir, 0700);
		$file = $dir . '/token';
		file_put_contents($file, 'cfut_' . str_repeat('a', 40));
		chmod($file, 0600);
		$account = str_repeat('a', 32);
		try {
			$db->execute("INSERT INTO plugin_cloudflare_accounts (id, cf_account_id, name, token_source, token_file, enabled, collect_analytics, created_at, updated_at) VALUES (1, ?, 'account', 'file', ?, 1, 1, 1, 1)", array($account, $file));
			$transport = new FakeTransport();
			$clock = new FrozenClock();
			$repo = new AccountRepository($db);
			$collector = new AnalyticsCollector($db, $repo, new CredentialResolver($repo, null), new ZoneAnalytics(new CloudflareClient($transport, new RetryPolicy($clock, new RecordingSleeper(), 0))), $clock, function (): bool { return true; });

			// Eighteen full pages require a nineteenth (empty) response to complete the listing.
			for ($cycle = 0; $cycle < 118; $cycle++) {
				$page = 1 + ($cycle % 19);
				$zones = array();
				if ($page < 19) {
					for ($i = 0; $i < 50; $i++) {
						$id = sprintf('%032x', ($page - 1) * 50 + $i + 1);
						$zones[] = array('id' => $id, 'name' => $id . '.example', 'account' => array('id' => $account));
					}
				}
				$transport->queue(function ($request) use ($page, $zones) {
					parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
					$this->assertSame($page, (int) $query['page']);
					return new Response(200, array(), (string) json_encode(array('success' => true, 'errors' => array(), 'result' => $zones)));
				});
				if ($cycle >= 18) {
					for ($i = 0; $i < 9; $i++) {
						$transport->queue(new Response(200, array(), '{"data":{"viewer":{"zones":[{"settings":{"httpRequestsAdaptiveGroups":{"enabled":true,"maxDuration":86400,"notOlderThan":86400,"maxPageSize":1000,"maxNumberOfFields":40}}}]}},"errors":null}'));
						$transport->queue(new Response(200, array(), '{"data":{"viewer":{"zones":[{"total":[{"count":600,"sum":{"edgeResponseBytes":9000},"avg":{"sampleInterval":1}}],"errors":[{"count":30}]}]}},"errors":null}'));
					}
				}
				$before = count($transport->requests());
				$collector->run(15, 20);
				$job = $db->fetchRow("SELECT last_status, last_error_class FROM plugin_cloudflare_jobs WHERE job_type = 'analytics'");
				$this->assertSame('partial', $job['last_status'], 'cycle ' . $cycle . ' ' . $job['last_error_class']);
				$this->assertLessThanOrEqual(20, count($transport->requests()) - $before);
				$clock->advance(300);
			}
			$this->assertSame(900, (int) $db->fetchCell("SELECT COUNT(*) FROM plugin_cloudflare_zones WHERE listed = 1 AND status = 'ok'"));
			// A replacement with multiple pages must not sample or expose its predecessor's zones.
			$staged = (int) $db->fetchCell('SELECT COUNT(*) FROM plugin_cloudflare_zone_scan');
			$this->assertGreaterThan(0, $staged);
			$repo->update(1, array('cf_account_id' => $account, 'name' => 'renamed'));
			$this->assertSame($staged, (int) $db->fetchCell('SELECT COUNT(*) FROM plugin_cloudflare_zone_scan'));
			$this->assertSame(900, (int) $db->fetchCell('SELECT COUNT(*) FROM plugin_cloudflare_zones'));
			$replacement = str_repeat('b', 32);
			$repo->update(1, array('cf_account_id' => $replacement));
			$this->assertSame(0, (int) $db->fetchCell('SELECT COUNT(*) FROM plugin_cloudflare_zones'));
			$replacementZones = array();
			for ($i = 1; $i <= 50; $i++) {
				$replacementZones[] = array('id' => sprintf('%032x', 900 + $i), 'name' => 'replacement-' . $i, 'account' => array('id' => $replacement));
			}
			$transport->queue(function ($request) use ($replacementZones) {
				parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
				$this->assertSame(1, (int) $query['page']);
				return new Response(200, array(), (string) json_encode(array('success' => true, 'errors' => array(), 'result' => $replacementZones)));
			});
			$before = count($transport->requests());
			$collector->run(15, 20);
			$this->assertSame($before + 1, count($transport->requests()));
			$this->assertSame(50, (int) $db->fetchCell('SELECT COUNT(*) FROM plugin_cloudflare_zone_scan'));
			$this->assertSame(0, (int) $db->fetchCell('SELECT COUNT(*) FROM plugin_cloudflare_zones'));

			// A late listing from the previous account cannot publish or restore its staged zones.
			$clock->advance(300);
			$transport->queue(function () use ($repo) {
				$repo->update(1, array('cf_account_id' => str_repeat('c', 32)));
				return new Response(200, array(), '{"success":true,"errors":[],"result":[]}');
			});
			$collector->run(15, 1);
			$this->assertSame('partial', $db->fetchCell("SELECT last_status FROM plugin_cloudflare_jobs WHERE job_type = 'analytics'"));
			$this->assertSame(0, (int) $db->fetchCell('SELECT COUNT(*) FROM plugin_cloudflare_zones'));
			$this->assertSame(0, (int) $db->fetchCell('SELECT COUNT(*) FROM plugin_cloudflare_zone_scan'));

			// An in-flight sample must not attach to an identically named zone after the account changes.
			$clock->advance(300);
			$zone = array('id' => str_repeat('e', 32), 'name' => 'shared.example', 'account' => array('id' => str_repeat('c', 32)));
			$transport->queue(new Response(200, array(), (string) json_encode(array('success' => true, 'errors' => array(), 'result' => array($zone)))));
			$transport->queue(function () use ($repo, $db, $zone) {
				$repo->update(1, array('cf_account_id' => str_repeat('d', 32)));
				$db->execute('INSERT INTO plugin_cloudflare_zones (account_id, zone_id, name) VALUES (1, ?, ?)', array($zone['id'], $zone['name']));
				return new Response(200, array(), '{"data":{"viewer":{"zones":[{"settings":{"httpRequestsAdaptiveGroups":{"enabled":false}}}]}},"errors":null}');
			});
			$collector->run(15, 20);
			$this->assertSame('partial', $db->fetchCell("SELECT last_status FROM plugin_cloudflare_jobs WHERE job_type = 'analytics'"));
			$this->assertSame('never', $db->fetchCell('SELECT status FROM plugin_cloudflare_zones WHERE zone_id = ?', array($zone['id'])));
		} finally {
			unlink($file);
			rmdir($dir);
			TestDatabase::reset();
		}
	}

	public function testExhaustedBudgetIsAPartialRetryNotAConfigFailure(): void {
		TestDatabase::skipIfUnavailable($this);
		TestDatabase::reset();
		$db = new Database(TestDatabase::pdo());
		(new Migrator($db, Migrator::defaultMigrations()))->migrate();
		$dir = sys_get_temp_dir() . '/cf-zone-test-' . bin2hex(random_bytes(6));
		mkdir($dir, 0700);
		$file = $dir . '/token';
		file_put_contents($file, 'cfut_' . str_repeat('a', 40));
		chmod($file, 0600);

		try {
			$db->execute("INSERT INTO plugin_cloudflare_accounts (id, cf_account_id, name, token_source, token_file, enabled, collect_analytics, created_at, updated_at) VALUES (1, ?, 'account', 'file', ?, 1, 1, 1, 1)", array(str_repeat('a', 32), $file));
			$clock = new FrozenClock();
			$repo = new AccountRepository($db);
			$transport = new FakeTransport();
			$collector = new AnalyticsCollector($db, $repo, new CredentialResolver($repo, null), new ZoneAnalytics(new CloudflareClient($transport, new RetryPolicy($clock, new RecordingSleeper(), 0))), $clock, function (): bool { return false; });
			$collector->run();
			$job = $db->fetchRow("SELECT last_status, last_error_class, next_run_at FROM plugin_cloudflare_jobs WHERE job_type = 'analytics'");
			$this->assertNotNull($job);
			$this->assertSame('partial', $job['last_status']);
			$this->assertNull($job['last_error_class']);
			$this->assertSame($clock->now() + 30, (int) $job['next_run_at']);
		} finally {
			unlink($file);
			rmdir($dir);
			TestDatabase::reset();
		}
	}
}
