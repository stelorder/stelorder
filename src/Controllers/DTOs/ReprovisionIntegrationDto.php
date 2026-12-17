<?php

namespace Stel\Verifactu\Controllers\DTOs;

use Stel\Verifactu\Vendor\Symfony\Component\Serializer\Attribute\SerializedName;
use Stel\Verifactu\Vendor\Symfony\Component\Validator\Constraints as Assert;

/**
 * Body de `POST …/integration` (PL-8, CU-C03 del panel de soporte): la integración tal como la
 * tiene el MS, con el token que el MS acaba de generar con su firma actual.
 *
 * Ningún mensaje de validación repite el token.
 */
class ReprovisionIntegrationDto {

	public const STATUSES = array( 'ACTIVE', 'PAUSED' );

	/**
	 * @param ReprovisionSubscriberDto[]|null $subscribers
	 */
	public function __construct(
		#[Assert\Type('string')]
		#[Assert\NotBlank]
		#[Assert\Uuid]
		#[SerializedName('integration_id')]
		public ?string $integrationId = null,

		/** Plataforma `stel` de la integración: la que guarda el plugin. */
		#[Assert\Type('string')]
		#[Assert\NotBlank]
		#[Assert\Uuid]
		#[SerializedName('platform_id')]
		public ?string $platformId = null,

		#[Assert\Type('string')]
		#[Assert\NotBlank]
		#[Assert\Choice(
			choices: self::STATUSES,
			message: 'status must be ACTIVE or PAUSED.'
		)]
		public ?string $status = null,

		/** Token de integración (JWT) con el que el plugin habla con el MS. */
		#[Assert\Type('string')]
		#[Assert\NotBlank]
		#[Assert\Length(max: 4096)]
		#[Assert\Regex(
			pattern: '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D',
			message: 'token must be a JWT.'
		)]
		public ?string $token = null,

		#[Assert\NotNull]
		#[Assert\Type('array')]
		#[Assert\Count(max: 20)]
		#[Assert\Valid]
		public ?array $subscribers = null,
	) {}
}
