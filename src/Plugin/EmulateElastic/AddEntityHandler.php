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
 * This is the class to update Kibana-related entities, like dashboards, visualizations, etc.
 */
class AddEntityHandler extends BaseEntityHandler {

	/**
	 * Process the request and return self for chaining
	 *
	 * @return Task
	 * @throws RuntimeException
	 */
	public function run(): Task {
		$taskFn = static function (Payload $payload, HTTPClient $manticoreClient): TaskResult {
			$entity = Entity::fromPath($payload->path, $manticoreClient);
			$result = $entity->add($payload->body, $payload->createOnly);
			self::updateImportedPattern($entity, $payload->body, $manticoreClient);

			return TaskResult::raw(
				self::buildResponse($entity, $result)
			);
		};

		return Task::create(
			$taskFn, [$this->payload, $this->manticoreClient]
		)->run();
	}

	/**
	 * Reconcile imported references after a new index pattern is written.
	 *
	 * @param Entity $entity
	 * @param string $entitySource
	 * @param HTTPClient $manticoreClient
	 * @return void
	 */
	public static function updateImportedPattern(
		Entity $entity,
		string $entitySource,
		HTTPClient $manticoreClient
	): void {
		if ($entity->type !== 'index-pattern') {
			return;
		}
		$importedPatternId = ImportKibanaHandler::checkEntityPatterns(
			$entitySource,
			'import',
			$manticoreClient
		);
		if (!$importedPatternId) {
			return;
		}
		ImportKibanaHandler::updateEntityPatterns($importedPatternId, $entity->id, $manticoreClient);
	}
}
