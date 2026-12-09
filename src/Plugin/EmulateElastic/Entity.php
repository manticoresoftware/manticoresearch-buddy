<?php declare(strict_types=1);

/*
 Copyright (c) 2026, Manticore Software LTD (https://manticoresearch.com)

 This program is free software; you can redistribute it and/or modify
 it under the terms of the GNU General Public License version 3 or any later
 version. You should have received a copy of the GPL license along with this
 program; if not, see <https://www.gnu.org/licenses/>.
*/

namespace Manticoresearch\Buddy\Base\Plugin\EmulateElastic;

use Manticoresearch\Buddy\Core\Error\GenericError;
use Manticoresearch\Buddy\Core\ManticoreSearch\Client as HTTPClient;
use Manticoresearch\Buddy\Core\ManticoreSearch\Response;

/**
 * A Kibana/Opensearch entity
 */
final class Entity {
	/**
	 * @param HTTPClient $client
	 * @param string $id
	 * @param string $type
	 * @param string $index
	 * @param string $indexAlias
	 */
	public function __construct(
		private readonly HTTPClient $client,
		public readonly string $id,
		public readonly string $type,
		public readonly string $index,
		public readonly string $indexAlias
	) {
	}

	/**
	 * Parse the request path and resolve its index alias.
	 *
	 * @param string $path
	 * @param HTTPClient $client
	 * @return self
	 * @throws \Exception
	 */
	public static function fromPath(string $path, HTTPClient $client): self {
		$pathParts = explode('/', $path);
		if (sizeof($pathParts) !== 3) {
			throw new \Exception('Cannot parse request');
		}

		$indexAlias = urldecode($pathParts[0]);
		$query = 'SELECT index FROM ' . BaseEntityHandler::ALIAS_TABLE . " WHERE alias='{$indexAlias}'";
		/** @var array{0:array{data?:array<array{index:string}>}} $queryResult */
		$queryResult = $client->getSystemClient()->sendRequest($query)->getResult();
		if (isset($queryResult[0]['data']) && $queryResult[0]['data']) {
			$index = $queryResult[0]['data'][0]['index'];
		} else {
			$index = $indexAlias;
		}
		$id = urldecode(end($pathParts));
		$type = explode(':', $id)[0];

		return new self($client, $id, $type, $index, $indexAlias);
	}

	/**
	 * Select the stored source for the entity
	 *
	 * @param bool $matchEmptyIndex
	 * @return Response
	 */
	public function selectSource(bool $matchEmptyIndex = true): Response {
		$query = 'SELECT _source FROM ' . BaseEntityHandler::ENTITY_TABLE . " WHERE _id='{$this->id}'";
		if ($matchEmptyIndex || $this->index) {
			$query .= " AND _index='{$this->index}'";
		}
		return $this->client->getSystemClient()->sendRequest($query);
	}

	/**
	 * @param string $source
	 * @param bool $createOnly
	 * @return string
	 */
	public function add(string $source, bool $createOnly = false): string {
		$query = 'CREATE TABLE IF NOT EXISTS ' . BaseEntityHandler::ENTITY_TABLE
			. ' (_id string, _index string, _index_alias string, _type string, _source json)';
		$this->client->getSystemClient()->sendRequest($query);
		$entityExists = $this->entityExists();
		if ($createOnly && $entityExists) {
			throw $this->createVersionConflictError();
		}

		if (!$createOnly && $entityExists) {
			$this->deleteEntity();
		}

		$this->writeEntity($source, $createOnly);
		return $entityExists ? 'updated' : 'created';
	}

	/**
	 * @param string $source
	 * @param string $prevSource
	 * @return void
	 */
	public function update(string $source, string $prevSource): void {
		/** @var array{doc?:array<mixed>} $sourceObj */
		$sourceObj = simdjson_decode($source, true);
		if (!$sourceObj) {
			$source = str_replace('\\"', '\\\\"', $source);
			/** @var array{doc?:array<mixed>} $sourceObj */
			$sourceObj = simdjson_decode($source, true);
		}
		if (array_key_exists('doc', $sourceObj)) {
			$sourceObj = $sourceObj['doc'];
		}
		if ($prevSource) {
			/** @var array<int|string,mixed> $prevSourceObj */
			$prevSourceObj = simdjson_decode($prevSource, true);
		} else {
			$prevSourceObj = [];
		}
		foreach ($sourceObj as $k => $v) {
			if (is_array($v)) {
				$prevSourceObj[$k] = $v + $prevSourceObj[$k];
			} else {
				$prevSourceObj[$k] = $v;
			}
		}
		$updatedSource = str_replace('\\"', '\\\\"', (string)json_encode($prevSourceObj));
		$query = 'UPDATE ' . BaseEntityHandler::ENTITY_TABLE
			. " SET _source='{$updatedSource}' WHERE _id='{$this->id}'";
		if ($this->index) {
			$query .= " AND _index='{$this->index}'";
		}
		$this->executeQuery($query, 'entity update');
	}

	private function deleteEntity(): void {
		$query = 'DELETE FROM ' . BaseEntityHandler::ENTITY_TABLE
			. " WHERE _id='{$this->id}' AND _index='{$this->index}'";
		$this->executeQuery($query, 'entity replacement');
	}

	private function writeEntity(string $source, bool $createOnly): void {
		$documentId = $this->getDocumentId();
		$updatedSource = str_replace('\\"', '\\\\"', $source);
		$operation = $createOnly ? 'INSERT' : 'REPLACE';
		$query = $operation . ' INTO ' . BaseEntityHandler::ENTITY_TABLE
			. '(id, _id, _index, _index_alias, _type, _source) '
			. "VALUES({$documentId}, '{$this->id}', '{$this->index}', "
			. "'{$this->indexAlias}', '{$this->type}', '{$updatedSource}')";
		/** @var array{error?:string,0?:array{data?:array<mixed>}} $queryResult */
		$queryResult = $this->client->getSystemClient()->sendRequest($query)->getResult();
		if (!isset($queryResult['error'])) {
			return;
		}

		// A concurrent create may have inserted the deterministic document id
		// after the existence check. Translate that race to OpenSearch semantics.
		if ($createOnly && $this->entityExists()) {
			throw $this->createVersionConflictError();
		}
		throw new \Exception('Unknown error on Kibana entity creation');
	}

	/**
	 * @return bool
	 */
	private function entityExists(): bool {
		$query = 'SELECT id FROM ' . BaseEntityHandler::ENTITY_TABLE
			. " WHERE _id='{$this->id}' AND _index='{$this->index}' ORDER BY id DESC";
		/** @var array{error?:string,0?:array{data?:array<array{id:int}>}} $queryResult */
		$queryResult = $this->client->getSystemClient()->sendRequest($query)->getResult();
		if (isset($queryResult['error'])) {
			throw new \Exception('Unknown error on Kibana entity lookup');
		}
		$entities = $queryResult[0]['data'] ?? [];
		if (sizeof($entities) > 1) {
			$this->deleteDuplicateEntities(array_slice($entities, 1));
		}
		return (bool)$entities;
	}

	/**
	 * @param array<array{id:int}> $entities
	 * @return void
	 */
	private function deleteDuplicateEntities(array $entities): void {
		$ids = array_column($entities, 'id');
		$query = 'DELETE FROM ' . BaseEntityHandler::ENTITY_TABLE . ' WHERE id IN (' . implode(',', $ids) . ')';
		/** @var array{error?:string} $queryResult */
		$queryResult = $this->client->getSystemClient()->sendRequest($query)->getResult();
		if (isset($queryResult['error'])) {
			throw new \Exception('Unknown error while removing duplicate Kibana entities');
		}
	}

	/**
	 *
	 * @return int
	 */
	private function getDocumentId(): int {
		$id = (int)hexdec(substr(hash('sha256', "{$this->index}\0{$this->id}"), 0, 15));
		return max(1, $id);
	}

	/**
	 * @return GenericError
	 */
	private function createVersionConflictError(): GenericError {
		$reason = "[{$this->id}]: version conflict, document already exists (current version [1])";
		$details = [
			'type' => 'version_conflict_engine_exception',
			'reason' => $reason,
			'index_uuid' => '_na_',
			'shard' => '0',
			'index' => $this->index,
		];
		return GenericError::create($reason)
			->setResponseErrorBody(
				[
					'error' => [
						'root_cause' => [$details],
					] + $details,
					'status' => 409,
				]
			)
			->setResponseErrorCode(409);
	}

	/**
	 * @param string $query
	 * @param string $queryType
	 * @return void
	 * @throws \Exception
	 */
	private function executeQuery(string $query, string $queryType): void {
		/** @var array{error?:string,0:array{data?:array<mixed>}} $queryResult */
		$queryResult = $this->client->getSystemClient()->sendRequest($query)->getResult();
		if (isset($queryResult['error'])) {
			throw new \Exception("Unknown error on Kibana {$queryType}");
		}
	}
}
