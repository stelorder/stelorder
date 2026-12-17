<?php

namespace Stel\Verifactu\Controllers\DTOs;

use Stel\Verifactu\Vendor\Symfony\Component\Validator\Constraints as Assert;

/**
 * Body de `POST …/views`: acceso a una vista de la SPA del plugin (`ViewTracker`).
 */
class RegisterViewAccessDto {

	/** Vistas que envía `ViewTracker`; si se añade una allí, hay que añadirla aquí. */
	public const VIEWS = [
		'dashboard',
		'orders',
		'invoices',
		'configuration',
		'jobs',
		'error',
		'onboarding',
		'not_found',
	];

	public function __construct(
		#[Assert\Type('string')]
		#[Assert\NotBlank]
		#[Assert\Choice(
			choices: self::VIEWS,
			message: 'view must be one of: dashboard, orders, invoices, configuration, jobs, error, onboarding, not_found.'
		)]
		public ?string $view = null,

		#[Assert\Type('string')]
		#[Assert\NotBlank]
		#[Assert\Length(max: 255)]
		#[Assert\Regex(
			pattern: '/^\/([a-zA-Z0-9]+([-_][a-zA-Z0-9]+)*(\/[a-zA-Z0-9]+([-_][a-zA-Z0-9]+)*)*)?$/D',
			message: 'path must be "/" or a route with letters and numbers per segment, optionally separated by - or _ (e.g. "/configuration" or "/order/sales-orders").'
		)]
		public ?string $path = null,
	) {}
}
