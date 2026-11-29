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

namespace Somethingwithproof\Cloudflare\Discovery;

use Somethingwithproof\Cloudflare\Storage\Database;

/**
 * Poller-scoped metadata replication for remote data collectors through the
 * replicate_out hook.
 *
 * Only accounts configured with a local token file (token_source = 'file' with
 * a non-empty token_file path) and their dependent inventory rows (tunnels,
 * connectors, zones, resources) are replicated to remote data collectors, along
 * with global metric mappings. Vault-backed accounts are intentionally excluded
 * because raw vault key material and token_ciphertext are NEVER replicated;
 * operators running remote collectors must provision token files on each remote
 * collector host.
 */
final class RemoteReplication {
	/** @var Database */
	private $db;

	/**
	 * Initialize RemoteReplication.
	 *
	 * @param Database $db
	 */
	public function __construct(Database $db) {
		$this->db = $db;
	}

	/**
	 * Build metadata payloads for a remote data collector, replicating only
	 * file-backed accounts (with token_ciphertext forced to NULL) and their
	 * dependent inventory tables. Vault-backed accounts and vault key material
	 * never cross poller replication boundaries.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public function payloadForPoller(int $remotePollerId): array {
		if ($remotePollerId <= 1) {
			return array();
		}

		/* Replicate only file-backed accounts so remote collectors never receive
		 * enabled vault-backed rows whose token_ciphertext cannot be decrypted. */
		$accounts = $this->db->fetchAll(
			"SELECT id, cf_account_id, name, token_source, NULL AS token_ciphertext, token_file,
				enabled, status, status_message, permissions, last_checked_at, last_verified_at,
				collect_tunnels, collect_analytics, create_graphs, discovery_interval, created_at, updated_at
			FROM plugin_cloudflare_accounts
			WHERE token_source = 'file' AND token_file IS NOT NULL AND token_file <> ''
			ORDER BY id"
		);

		$accountIds = array();
		foreach ($accounts as $account) {
			$accountIds[] = (int) $account['id'];
		}

		$tunnels    = array();
		$connectors = array();
		$zones      = array();
		$resources  = array();

		if ($accountIds !== array()) {
			$placeholders = implode(', ', array_fill(0, count($accountIds), '?'));
			$tunnels      = $this->db->fetchAll(
				'SELECT * FROM plugin_cloudflare_tunnels WHERE account_id IN (' . $placeholders . ') ORDER BY id',
				$accountIds
			);
			$zones = $this->db->fetchAll(
				'SELECT * FROM plugin_cloudflare_zones WHERE account_id IN (' . $placeholders . ') ORDER BY account_id, zone_id',
				$accountIds
			);
			$resources = $this->db->fetchAll(
				'SELECT * FROM plugin_cloudflare_resources WHERE account_id IN (' . $placeholders . ') ORDER BY id',
				$accountIds
			);

			$tunnelIds = array();
			foreach ($tunnels as $tunnel) {
				$tunnelIds[] = (int) $tunnel['id'];
			}

			if ($tunnelIds !== array()) {
				$tunnelPlaceholders = implode(', ', array_fill(0, count($tunnelIds), '?'));
				$connectors         = $this->db->fetchAll(
					'SELECT * FROM plugin_cloudflare_connectors WHERE tunnel_id IN (' . $tunnelPlaceholders . ') ORDER BY id',
					$tunnelIds
				);
			}
		}

		return array(
			'plugin_cloudflare_accounts'        => $accounts,
			'plugin_cloudflare_tunnels'         => $tunnels,
			'plugin_cloudflare_connectors'      => $connectors,
			'plugin_cloudflare_zones'           => $zones,
			'plugin_cloudflare_metric_mappings' => $this->db->fetchAll('SELECT * FROM plugin_cloudflare_metric_mappings ORDER BY metric_name'),
			'plugin_cloudflare_resources'       => $resources,
		);
	}

	/**
	 * @param array<string, mixed>                                                            $data
	 * @param callable(mixed, array<int, array<string, mixed>>, string, int): void|null       $replicator
	 * @return array<string, mixed>
	 */
	public function handle(array $data, ?callable $replicator = null): array {
		$pollerId = isset($data['remote_poller_id']) && is_numeric($data['remote_poller_id'])
			? (int) $data['remote_poller_id']
			: (isset($data['poller_id']) && is_numeric($data['poller_id']) ? (int) $data['poller_id'] : 0);
		$rcnnId = $data['rcnn_id'] ?? false;
		$class  = isset($data['class']) && is_string($data['class']) ? $data['class'] : 'all';

		if ($pollerId <= 1 || $rcnnId === false || ($class !== 'all' && $class !== 'plugins')) {
			return $data;
		}

		$payload = $this->payloadForPoller($pollerId);

		foreach ($payload as $table => $rows) {
			if ($replicator !== null) {
				$replicator($rcnnId, $rows, $table, $pollerId);
			} elseif (function_exists('replicate_out_table')) {
				replicate_out_table($rcnnId, $rows, $table, $pollerId);
			}
		}

		return $data;
	}
}
