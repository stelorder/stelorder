<?php

namespace Stel\Verifactu\Services\Exceptions;

/**
 * Reprovisión (PL-8) rechazada sin haber cambiado nada en el plugin. Lleva el código y el estado
 * HTTP que devuelve `POST …/integration`; el mensaje nunca contiene el token.
 */
class ReprovisionException extends \Exception {

	/** El MS no acepta el token recibido para esta integración (401/404 del MS). */
	public const TOKEN_REJECTED = 'rest_token_rejected';
	/** El plugin ya tiene otra integración. */
	public const INTEGRATION_CONFLICT = 'rest_integration_conflict';
	/** No se pudo comprobar el token porque el MS no responde. */
	public const MICROSERVICE_UNREACHABLE = 'rest_microservice_unreachable';

	private string $errorCode;
	private int $status;

	public function __construct( string $errorCode, string $message, int $status, ?\Throwable $previous = null ) {
		parent::__construct( $message, 0, $previous );
		$this->errorCode = $errorCode;
		$this->status    = $status;
	}

	public function getErrorCode(): string {
		return $this->errorCode;
	}

	public function getStatus(): int {
		return $this->status;
	}
}
