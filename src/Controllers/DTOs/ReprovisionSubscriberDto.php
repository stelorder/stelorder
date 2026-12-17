<?php

namespace Stel\Verifactu\Controllers\DTOs;

use Stel\Verifactu\Vendor\Symfony\Component\Serializer\Attribute\SerializedName;
use Stel\Verifactu\Vendor\Symfony\Component\Validator\Constraints as Assert;

/**
 * Suscriptor del MS dentro del body de `POST …/integration` (PL-8): sus webhooks de WooCommerce
 * deben existir en la tienda.
 */
class ReprovisionSubscriberDto {

	public function __construct(
		#[Assert\Type('string')]
		#[Assert\NotBlank]
		#[Assert\Uuid]
		#[SerializedName('subscriber_id')]
		public ?string $subscriberId = null,

		#[Assert\Type('string')]
		#[Assert\NotBlank]
		#[Assert\Regex(
			pattern: '/^wc\.[a-z_]{1,40}$/D',
			message: 'topic must be a WooCommerce topic of the microservice (e.g. "wc.order").'
		)]
		public ?string $topic = null,

		#[Assert\Type('string')]
		#[Assert\Uuid]
		#[SerializedName('platform_id')]
		public ?string $platformId = null,
	) {}

	/** Entidad del suscriptor en el plugin (`wc.order` → `order`). */
	public function getName(): string {
		return substr( (string) $this->topic, 3 );
	}
}
