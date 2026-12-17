<?php

namespace Stel\Verifactu\Services;

use Stel\Verifactu\Logs\Logger;
use Stel\Verifactu\Repositories\IntegrationRepository;
use Throwable;

/**
 * Eliminación de webhooks de WooCommerce huérfanos (`DELETE …/webhooks/orphans` panel de soporte).
 *
 * Un webhook es huérfano con el mismo criterio que `POST …/webhooks/dry-run`: lo creó el plugin
 * (nombre con el prefijo "STEL ") y no pertenece a ninguna suscripción de la integración local. Sólo
 * se borran esos: cualquier otro id se devuelve sin tocarlo, así que el panel no puede borrar
 * webhooks de otros plugins ni los de una suscripción en uso. Idempotente: un id que ya no existe
 * es `NOT_FOUND`.
 */
class OrphanWebhookService {

	public const DELETED    = 'DELETED';
	public const NOT_FOUND  = 'NOT_FOUND';
	public const NOT_ORPHAN = 'NOT_ORPHAN';
	public const FAILED     = 'FAILED';

	private const PLUGIN_PREFIX = 'STEL ';

	private static ?OrphanWebhookService $instance = null;

	private IntegrationRepository $repository;
	private WCWebhookService $wcWebhookService;

	public static function getInstance(): OrphanWebhookService {
		if ( self::$instance === null ) {
			self::$instance = new OrphanWebhookService();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->repository       = IntegrationRepository::getInstance();
		$this->wcWebhookService = WCWebhookService::getInstance();
	}

	/**
	 * @param int[] $ids
	 * @return array{webhooks: array<int, array{id: int, status: string, error: ?string}>}
	 */
	public function deleteOrphans( array $ids ): array {
		$referenced = $this->referencedIds();
		$results    = array();
		foreach ( array_values( array_unique( $ids ) ) as $id ) {
			$results[] = $this->deleteOrphan( (int) $id, $referenced );
		}
		return array( 'webhooks' => $results );
	}

	/** @param int[] $referenced */
	private function deleteOrphan( int $id, array $referenced ): array {
		$webhook = wc_get_webhook( $id );
		if ( empty( $webhook ) ) {
			return $this->result( $id, self::NOT_FOUND );
		}
		if ( in_array( $id, $referenced, true ) || 0 !== strpos( $webhook->get_name(), self::PLUGIN_PREFIX ) ) {
			return $this->result( $id, self::NOT_ORPHAN );
		}
		try {
			if ( ! $this->wcWebhookService->deleteWCWebhook( $id ) ) {
				return $this->result( $id, self::FAILED, 'WooCommerce did not delete the webhook' );
			}
			Logger::addLog( "Webhook huérfano {$id} ({$webhook->get_topic()}) eliminado" );
			return $this->result( $id, self::DELETED );
		} catch ( Throwable $e ) {
			return $this->result( $id, self::FAILED, $e->getMessage() );
		}
	}

	/** @return int[] ids de los webhooks de las suscripciones de la integración local */
	private function referencedIds(): array {
		$integration = $this->repository->get();
		$ids         = array();
		foreach ( empty( $integration ) ? array() : ( $integration->getSubscriptions() ?? array() ) as $subscription ) {
			foreach ( $subscription->getLocalIds() as $localId ) {
				$ids[] = (int) $localId;
			}
		}
		return $ids;
	}

	private function result( int $id, string $status, ?string $error = null ): array {
		return array(
			'id'     => $id,
			'status' => $status,
			'error'  => $error,
		);
	}
}
