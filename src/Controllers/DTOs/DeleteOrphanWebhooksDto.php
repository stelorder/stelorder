<?php

namespace Stel\Verifactu\Controllers\DTOs;

use Stel\Verifactu\Vendor\Symfony\Component\Validator\Constraints as Assert;

/**
 * Body de `DELETE …/webhooks/orphans` (PL-9): ids de los webhooks de WooCommerce que el panel de
 * soporte ha visto huérfanos en `POST …/webhooks/dry-run`.
 */
class DeleteOrphanWebhooksDto {

	/**
	 * @param int[]|null $ids
	 */
	public function __construct(
		#[Assert\NotNull]
		#[Assert\Type('array')]
		#[Assert\Count(min: 1, max: 50)]
		#[Assert\All([
			new Assert\Type('integer'),
			new Assert\Positive(),
		])]
		public ?array $ids = null,
	) {}
}
