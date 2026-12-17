<?php
/**
 * phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
 */

namespace Stel\Verifactu\Services;

use Exception;
use Stel\Verifactu\Controllers\DTOs\CreateLocalSubscriptionDto;
use Stel\Verifactu\Controllers\DTOs\ReprovisionIntegrationDto;
use Stel\Verifactu\Controllers\DTOs\ReprovisionSubscriberDto;
use Stel\Verifactu\Domain\Integration;
use Stel\Verifactu\Domain\Subscription;
use Stel\Verifactu\Exceptions\EntityNotFound;
use Stel\Verifactu\Logs\Logger;
use Stel\Verifactu\Repositories\IntegrationRepository;
use Stel\Verifactu\Services\Exceptions\IntegrationServiceException;
use Stel\Verifactu\Services\Exceptions\ReprovisionException;
use Stel\Verifactu\Services\Factory\SubscriptionServiceFactory;
use Throwable;

/**
 * Reprovisión de la integración local desde el MS.
 *
 * Repara el plugin cuando la integración se creó en el ERP y en el MS pero no aquí, o cuando el
 * token local dejó de validar porque cambió la firma del MS (el plugin borra la integración al
 * recibir un 401). Pasos:
 *
 * 1. Si el plugin tiene otra integración, no hace nada (409). Comprueba el token con el MS
 *    (`GET …/integrations/{id}`) antes de tocar nada.
 * 2. Guarda la integración con el token nuevo; si ya existía, conserva sus suscripciones.
 * 3. Por cada suscriptor `wc.*` del MS: si su suscripción local ya tiene sus webhooks, la deja
 *    (`EXISTING`); si no, crea los webhooks de WooCommerce (`CREATED`) como `POST …/subscriptions/local`.
 *    Un webhook que no se puede crear es `FAILED` y no interrumpe al resto.
 * 4. Activa o pausa los webhooks según el estado de la integración en el MS.
 *
 * Idempotente: repetirlo con los mismos datos no crea webhooks nuevos. Las suscripciones locales
 * que el MS no envía no se tocan (las elimina otro caso de uso).
 */
class ReprovisionService {

	public const OUTCOME_CREATED = 'CREATED';
	public const OUTCOME_UPDATED = 'UPDATED';

	public const WEBHOOK_CREATED  = 'CREATED';
	public const WEBHOOK_EXISTING = 'EXISTING';
	public const WEBHOOK_FAILED   = 'FAILED';

	/** Entidades con suscripción local en el plugin (`DELETE …/subscriptions/{name}/local`). */
	private const SUPPORTED = array( 'order', 'product' );

	private static ?ReprovisionService $instance = null;

	private IntegrationRepository $repository;
	private StelService $stelService;
	private WCWebhookService $wcWebhookService;
	private SubscriptionServiceFactory $factory;

	public static function getInstance(): ReprovisionService {
		if ( self::$instance === null ) {
			self::$instance = new ReprovisionService();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->repository       = IntegrationRepository::getInstance();
		$this->stelService      = StelService::getInstance();
		$this->wcWebhookService = WCWebhookService::getInstance();
		$this->factory          = SubscriptionServiceFactory::getInstance();
	}

	/**
	 * @return array{integration_id: string, outcome: string, webhooks: array<int, array{subscriber_id: string, topic: string, status: string, error: ?string}>}
	 * @throws ReprovisionException si el MS no acepta el token, no responde o el plugin tiene otra integración (no se cambia nada)
	 * @throws IntegrationServiceException si no se puede guardar la integración
	 */
	public function reprovision( ReprovisionIntegrationDto $dto ): array {
		$current = $this->repository->get();
		if ( $current !== null && $current->getIntegrationId() !== $dto->integrationId ) {
			throw new ReprovisionException(
				ReprovisionException::INTEGRATION_CONFLICT,
				'The plugin already has the integration ' . $current->getIntegrationId() . ': nothing was changed',
				409
			);
		}
		$this->checkToken( $dto );
		$outcome  = $current === null ? self::OUTCOME_CREATED : self::OUTCOME_UPDATED;
		$existing = $current === null ? array() : array_values( $current->getSubscriptions() );

		// El token se guarda antes de crear los webhooks: sus entregas (y el ping inicial) ya lo usan
		$integration = new Integration( $dto->integrationId, $dto->token, $dto->platformId, $existing );
		$this->save( $integration );

		$results      = array();
		$provisioned  = array();
		$replaced     = array();
		$created      = array();
		$seenNames    = array();
		foreach ( $dto->subscribers as $subscriber ) {
			$result    = array(
				'subscriber_id' => $subscriber->subscriberId,
				'topic'         => $subscriber->topic,
				'status'        => self::WEBHOOK_FAILED,
				'error'         => null,
			);
			$name      = $subscriber->getName();
			$match     = $this->findByExternalId( $existing, $subscriber->subscriberId );
			$sameName  = $match ?? $this->findByName( $existing, $name );

			if ( ! in_array( $name, self::SUPPORTED, true ) ) {
				$result['error'] = 'The plugin has no local subscriptions for ' . $subscriber->topic;
			} elseif ( in_array( $name, $seenNames, true ) ) {
				$result['error'] = 'Duplicated topic ' . $subscriber->topic . ' in the request';
			} elseif ( $match !== null && $this->hasWebhooks( $match, $name ) ) {
				$result['status'] = self::WEBHOOK_EXISTING;
				$provisioned[]    = $match;
			} else {
				try {
					$subscription = $this->createSubscription( $subscriber, $integration, $sameName );
					$created      = array_merge( $created, $subscription->getLocalIds() );
					$provisioned[] = $subscription;
					if ( $sameName !== null ) {
						$replaced[] = $sameName;
					}
					$result['status'] = self::WEBHOOK_CREATED;
				} catch ( Throwable $e ) {
					$result['error'] = substr( $e->getMessage(), 0, 200 );
					Logger::addLog( 'No se pudieron crear los webhooks de ' . $subscriber->topic . ': ' . $result['error'] );
				}
			}
			$seenNames[] = $name;
			$results[]   = $result;
		}

		// Las suscripciones locales que no se han reemplazado se conservan tal cual
		$untouched = array_filter( $existing, function ( Subscription $subscription ) use ( $provisioned, $replaced ) {
			return ! in_array( $subscription, $provisioned, true ) && ! in_array( $subscription, $replaced, true );
		} );
		$integration->setSubscriptions( array_values( array_merge( $provisioned, $untouched ) ) );
		try {
			$this->save( $integration );
		} catch ( IntegrationServiceException $e ) {
			// sin guardar, los webhooks nuevos quedarían huérfanos en WooCommerce
			$this->deleteWebhooks( $created );
			throw $e;
		}
		foreach ( $replaced as $subscription ) {
			$this->deleteWebhooks( $subscription->getLocalIds() );
		}
		$this->applyStatus( $integration, $dto->status );

		return array(
			'integration_id' => $dto->integrationId,
			'outcome'        => $outcome,
			'webhooks'       => $results,
		);
	}

	/** El MS tiene que aceptar el token para esta integración; si no, guardarlo dejaría el plugin igual de roto. */
	private function checkToken( ReprovisionIntegrationDto $dto ): void {
		try {
			$this->stelService->getIntegration( $dto->integrationId, $dto->token );
		} catch ( EntityNotFound $e ) {
			throw new ReprovisionException(
				ReprovisionException::TOKEN_REJECTED,
				'The microservice did not accept the token for this integration: nothing was changed',
				409,
				$e
			);
		} catch ( Exception $e ) {
			throw new ReprovisionException(
				ReprovisionException::MICROSERVICE_UNREACHABLE,
				'The microservice could not be reached to check the token: nothing was changed',
				503,
				$e
			);
		}
	}

	/**
	 * Crea los webhooks del suscriptor igual que `POST …/subscriptions/local` (los pedidos, con las
	 * propiedades de la suscripción que crea el plugin al conectarse). Conserva las propiedades de la
	 * suscripción anterior de la misma entidad.
	 */
	private function createSubscription( ReprovisionSubscriberDto $subscriber, Integration $integration, ?Subscription $previous ): Subscription {
		$name         = $subscriber->getName();
		$subscription = $this->factory
			->getSubscriber( \WC_Webhook::class )
			->createLocalSubscription(
				new CreateLocalSubscriptionDto( $subscriber->subscriberId, $name, \WC_Webhook::class ),
				$integration,
				IntegrationService::EVENTS
			);
		if ( $previous !== null ) {
			$subscription->setProps( $previous->getProps() );
		}
		return $subscription;
	}

	/** Todos sus webhooks existen en WooCommerce y son de su entidad. */
	private function hasWebhooks( Subscription $subscription, string $name ): bool {
		$ids = $subscription->getLocalIds();
		if ( empty( $ids ) ) {
			return false;
		}
		foreach ( $ids as $id ) {
			$webhook = wc_get_webhook( (int) $id );
			if ( empty( $webhook ) || ! str_starts_with( $webhook->get_topic(), $name . '.' ) ) {
				return false;
			}
		}
		return true;
	}

	/** Integración activa ⇒ webhooks activos; pausada ⇒ webhooks pausados (como al pausar desde el MS). */
	private function applyStatus( Integration $integration, string $status ): void {
		$ids = array();
		foreach ( $integration->getSubscriptions() as $subscription ) {
			foreach ( $subscription->getLocalIds() as $id ) {
				if ( ! empty( wc_get_webhook( (int) $id ) ) ) {
					$ids[] = (int) $id;
				}
			}
		}
		try {
			if ( $status === 'PAUSED' ) {
				$this->wcWebhookService->pauseWebhooks( $ids );
			} else {
				$this->wcWebhookService->resumeWebhooks( $ids );
			}
		} catch ( Throwable $e ) {
			Logger::addLog( 'No se pudo aplicar el estado ' . $status . ' a los webhooks: ' . $e->getMessage() );
		}
	}

	private function deleteWebhooks( array $ids ): void {
		foreach ( $ids as $id ) {
			if ( ! empty( wc_get_webhook( (int) $id ) ) ) {
				$this->wcWebhookService->deleteWCWebhook( (int) $id );
			}
		}
	}

	private function save( Integration $integration ): void {
		if ( ! $this->repository->save( $integration ) ) {
			throw new IntegrationServiceException( 'An error occurred saving integration data' );
		}
	}

	/** @param Subscription[] $subscriptions */
	private function findByExternalId( array $subscriptions, string $externalId ): ?Subscription {
		foreach ( $subscriptions as $subscription ) {
			if ( $subscription->getExternalId() === $externalId ) {
				return $subscription;
			}
		}
		return null;
	}

	/** @param Subscription[] $subscriptions */
	private function findByName( array $subscriptions, string $name ): ?Subscription {
		foreach ( $subscriptions as $subscription ) {
			if ( $subscription->getName() === $name ) {
				return $subscription;
			}
		}
		return null;
	}
}
