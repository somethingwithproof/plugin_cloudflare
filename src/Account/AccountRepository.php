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

namespace Somethingwithproof\Cloudflare\Account;

use Somethingwithproof\Cloudflare\Storage\Database;
use InvalidArgumentException;
use OutOfBoundsException;

/** Account repository component for plugin_cloudflare. */
final class AccountRepository {
	/** @var string Table. */
	private const TABLE = 'plugin_cloudflare_accounts';

	/* token_ciphertext is deliberately absent; only tokenMaterial() reads it. */
	/** @var string Read columns. */
	private const READ_COLUMNS = 'id, cf_account_id, name, token_source, token_file,
		(token_ciphertext IS NOT NULL AND token_ciphertext <> \'\') AS has_ciphertext,
		enabled, status, status_message, permissions, last_checked_at,
		last_verified_at, collect_tunnels, collect_analytics, create_graphs, discovery_interval,
		created_at, updated_at';

	/** Writable. */
	private const WRITABLE = array(
		'cf_account_id',
		'name',
		'token_source',
		'token_ciphertext',
		'token_file',
		'enabled',
		'status',
		'status_message',
		'permissions',
		'last_checked_at',
		'last_verified_at',
		'collect_tunnels',
		'collect_analytics',
		'create_graphs',
		'discovery_interval',
		'created_at',
		'updated_at',
	);

	/** @var Database */
	private $db;

	/**
	 * Initialize AccountRepository.
	 *
	 * @param Database $db
	 */
	public function __construct(Database $db) {
		$this->db = $db;
	}

	/**
	 * Find.
	 *
	 * @param int $id
	 * @return ?Account
	 */
	public function find(int $id): ?Account {
		$row = $this->db->fetchRow('SELECT ' . self::READ_COLUMNS . ' FROM ' . self::TABLE . ' WHERE id = ?', array($id));

		return $row === null ? null : Account::fromRow($row);
	}

	/**
	 * @return array<int, Account>
	 */
	public function all(): array {
		$accounts = array();

		foreach ($this->db->fetchAll(
			'SELECT ' . self::READ_COLUMNS . ' FROM ' . self::TABLE . ' ORDER BY name, id'
		) as $row) {
			$accounts[] = Account::fromRow($row);
		}

		return $accounts;
	}

	/**
	 * @param array<string, scalar|null> $row
	 */
	public function insert(array $row): int {
		$columns = self::columns($row);

		$this->db->execute(
			'INSERT INTO ' .
				self::TABLE .
				' (' .
				implode(', ', $columns) .
				') VALUES (' .
				implode(', ', array_fill(0, count($columns), '?')) .
				')',
			array_values($row)
		);

		return $this->db->lastInsertId();
	}

	/**
	 * @param array<string, scalar|null> $row
	 */
	public function update(int $id, array $row): void {
		$this->updateIfMatches($id, $row, array());
	}

	/**
	 * Conditionally update an account row only if every column in $expected
	 * still holds its planned value, preventing lost updates under concurrency.
	 *
	 * @param int                        $id       Account row ID
	 * @param array<string, scalar|null> $row      Columns to update
	 * @param array<string, scalar|null> $expected Columns and values that must still match
	 * @return bool True when the row matched and was updated
	 */
	public function updateIfMatches(int $id, array $row, array $expected): bool {
		$assignments = array();
		foreach (self::columns($row) as $column) {
			$assignments[] = $column . ' = ?';
		}

		$params   = array_values($row);
		$where    = array('id = ?');
		$params[] = $id;

		if ($expected !== array()) {
			self::columns($expected);
			foreach ($expected as $column => $value) {
				if ($value === null) {
					$where[] = $column . ' IS NULL';
				} else {
					$where[]  = $column . ' = ?';
					$params[] = $value;
				}
			}
		}

		$query = 'UPDATE ' . self::TABLE . ' SET ' . implode(', ', $assignments) . ' WHERE ' . implode(' AND ', $where);
		if (!isset($row['cf_account_id'])) {
			return $this->db->execute($query, $params) === 1;
		}

		return $this->db->transactional(function () use ($id, $row, $query, $params): bool {
			$previous = $this->db->fetchCell('SELECT cf_account_id FROM ' . self::TABLE . ' WHERE id = ? FOR UPDATE', array($id));
			$updated = $this->db->execute($query, $params) === 1;
			if ($updated && $previous !== $row['cf_account_id']) {
				// Readers and pollers must never see the old account's inventory under its replacement.
				$this->db->execute('DELETE FROM plugin_cloudflare_zones WHERE account_id = ?', array($id));
				$this->db->execute('DELETE FROM plugin_cloudflare_zone_scan WHERE account_id = ?', array($id));
			}
			return $updated;
		});
	}

	/**
	 * Delete.
	 *
	 * @param int $id
	 * @return void
	 */
	public function delete(int $id): void {
		$this->db->execute('DELETE FROM ' . self::TABLE . ' WHERE id = ?', array($id));
	}

	/**
	 * For AccountService only: the returned ciphertext must not leave it.
	 *
	 * @return array{source: string, ciphertext: string|null, file: string|null, cf_account_id: string}
	 */
	public function tokenMaterial(int $id): array {
		$row = $this->db->fetchRow(
			'SELECT token_source, token_ciphertext, token_file, cf_account_id FROM ' . self::TABLE . ' WHERE id = ?',
			array($id)
		);

		if ($row === null) {
			throw new OutOfBoundsException('Cloudflare account not found');
		}

		return array(
			'source'        => (string) $row['token_source'],
			'ciphertext'    => $row['token_ciphertext'] === null ? null : (string) $row['token_ciphertext'],
			'file'          => $row['token_file'] === null ? null : (string) $row['token_file'],
			'cf_account_id' => (string) $row['cf_account_id'],
		);
	}

	/**
	 * Column names come from callers in this package, but are checked against
	 * a fixed list so no array key can reach the SQL text unvetted.
	 *
	 * @param array<string, scalar|null> $row
	 * @return array<int, string>
	 */
	private static function columns(array $row): array {
		if ($row === array()) {
			throw new InvalidArgumentException('no columns to write');
		}

		$columns = array_keys($row);
		foreach ($columns as $column) {
			if (!in_array($column, self::WRITABLE, true)) {
				throw new InvalidArgumentException('unknown account column');
			}
		}

		return $columns;
	}
}
