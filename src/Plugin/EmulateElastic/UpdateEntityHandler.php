<?php declare(strict_types=1);

/*
 Copyright (c) 2024, Manticore Software LTD (https://manticoresearch.com)

 This program is free software; you can redistribute it and/or modify
 it under the terms of the GNU General Public License version 3 or any later
 version. You should have received a copy of the GPL license along with this
 program; if you did not, you can find it at http://www.gnu.org/
 */

namespace Manticoresearch\Buddy\Base\Plugin\EmulateElastic;

use Manticoresearch\Buddy\Core\ManticoreSearch\Client as HTTPClient;
use Manticoresearch\Buddy\Core\Task\Task;
use Manticoresearch\Buddy\Core\Task\TaskResult;
use RuntimeException;

/**
 * This is the class to create Kibana-related entities, like dashboards, visualizations, etc.
 */
class UpdateEntityHandler extends BaseEntityHandler {

	/**
	 * Process the request and return self for chaining
	 *
	 * @return Task
	 * @throws RuntimeException
	 */
	public function run(): Task {
		$taskFn = static function (Payload $payload, HTTPClient $manticoreClient): TaskResult {
			$entity = Entity::fromPath($payload->path, $manticoreClient);
			/** @var array{error?:string,0:array{data?:array<array{_source:string}>}} $queryResult */
			$queryResult = $entity->selectSource()->getResult();
			if (!isset($queryResult[0]['data'])) {
				throw new \Exception('Unknown error on Kibana entity select');
			}
			if (!$queryResult[0]['data']) {
				/** @var array{doc?:array<mixed>} $payloadObj */
				$payloadObj = simdjson_decode($payload->body, true);
				$entitySource = array_key_exists('doc', $payloadObj) ? $payloadObj['doc'] : $payloadObj;
				$source = (string)json_encode($entitySource);
				$entity->add($source);
				AddEntityHandler::updateImportedPattern($entity, $source, $manticoreClient);
			} else {
				$entity->update($payload->body, $queryResult[0]['data'][0]['_source']);
			}

			$response = self::buildResponse($entity, 'updated')
				+ self::buildUpdateData($payload->body);
			return TaskResult::raw($response);
		};

		return Task::create(
			$taskFn, [$this->payload, $this->manticoreClient]
		)->run();
	}

	/**
	 * @param string $source
	 * @return array<mixed>
	 * @throws \Exception
	 */
	protected static function buildUpdateData(string $source): array {
		$sourceData = (array)simdjson_decode($source, true);
		$entityKey = array_key_first($sourceData);
		if ($entityKey === null) {
			throw new \Exception('Unknown error on Kibana entity update');
		}
		$entity = (array)$sourceData[$entityKey];
		$type = array_key_first($entity);

		return [
			'get' => [
				'_primary_term' => 1,
				'_seq_no' => 0,
				'_source' => $entity + [
					'references' => [],
					'type' => $type,
				],
				'found' => true,
			],
		];
	}
}
