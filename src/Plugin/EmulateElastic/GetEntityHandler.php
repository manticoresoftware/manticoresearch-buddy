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
 * This is the class to get info on a requested Kibana entity
 */
class GetEntityHandler extends BaseEntityHandler {

	/**
	 *  Initialize the executor
	 *
	 * @param Payload $payload
	 * @return void
	 */
	public function __construct(public Payload $payload) {
	}

	/**
	 * Process the request and return self for chaining
	 *
	 * @return Task
	 * @throws RuntimeException
	 */
	public function run(): Task {
		$taskFn = static function (Payload $payload, HTTPClient $manticoreClient): TaskResult {
			$entity = Entity::fromPath($payload->path, $manticoreClient);

			$resp = self::get($entity);
			return TaskResult::raw($resp);
		};

		return Task::create(
			$taskFn, [$this->payload, $this->manticoreClient]
		)->run();
	}

	/**
	 *
	 * @param Entity $entity
	 * @return array{
	 * found: bool,
	 * _source?: array<mixed>,
	 * _index:string,
	 * _type:string,
	 * _primary_term?:int,
	 * _seq_no?:int,
	 * _id:string,
	 * _version?:int
	 * }
	 */
	public static function get(Entity $entity): array {
		/** @var array{error?:string,0:array{data?:array<array{_source:string}>}} $queryResult */
		$queryResult = $entity->selectSource(matchEmptyIndex: false)->getResult();
		if (isset($queryResult['error']) || !isset($queryResult[0]['data']) || !$queryResult[0]['data']) {
			//! try to get from query map ( map name from request info? )
			return [
				'_id' => $entity->id,
				'_index' => $entity->index,
				'_type' => '_doc',
				'found' => false,
			];
		}
		return [
			'_id' => $entity->id,
			'_index' => $entity->index,
			'_primary_term' => 1,
			'_seq_no' => 0,
			'_source' => (array)simdjson_decode($queryResult[0]['data'][0]['_source'], true),
			'_type' => '_doc',
			'_version' => 1,
			'found' => true,
		];
	}
}
