<?php declare(strict_types=1);

/*
  Copyright (c) 2024-present, Manticore Software LTD (https://manticoresearch.com)

  This program is free software; you can redistribute it and/or modify
  it under the terms of the GNU General Public License version 2 or any later
  version. You should have received a copy of the GPL license along with this
  program; if you did not, you can find it at http://www.gnu.org/
*/

namespace Manticoresearch\Buddy\Base\Plugin\EmulateElastic;

use Manticoresearch\Buddy\Core\Plugin\BaseHandlerWithClient;

abstract class BaseEntityHandler extends BaseHandlerWithClient {

	const ALIAS_TABLE = 'system.kibana_aliases';
	const ENTITY_TABLE = 'system.kibana_entities';
	const TEMPLATE_TABLE = 'system.kibana_templates';

	/**
	 *  Initialize the executor
	 *
	 * @param Payload $payload
	 * @return void
	 */
	public function __construct(public Payload $payload) {
	}

	/**
	 * @param Entity $entity
	 * @param string $result
	 * @return array<mixed>
	 */
	protected static function buildResponse(Entity $entity, string $result): array {
		return [
			'_id' => $entity->id,
			'_index' => $entity->index,
			'_primary_term' => 1,
			'_seq_no' => 0,
			'_shards' => [
				'failed' => 0,
				'successful' => 1,
				'total' => 1,
			],
			'_type' => '_doc',
			'_version' => 1,
			'result' => $result,
		];
	}

}
