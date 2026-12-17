<?php

namespace Stel\Verifactu\Services;

use Stel\Verifactu\Repositories\SiteDetailsRepository;

/**
 * Entorno de la tienda para depuración (`POST …/env`, PL-1) y plugins activos
 * (`POST …/env/plugins`, PL-2).
 *
 * PL-1: `{plugin_version, plugin_url, wordpress{version}, php{version}, woocommerce{active, version},
 *   site{domain, name, home_url}, theme{name, version}, wp_cron{alternate_wp_cron,
 *   disable_wp_cron, last_run, next_run, overdue_events, pending_webhook_deliveries},
 *   generated_at}`. `plugin_url` es la URL pública del plugin, de la que la SPA carga
 *   `assets/locales/{lng}/configuration.json` (el panel comprueba que se pueda descargar).
 *
 * PL-2: `{items[{slug, name, version, incompatible}], total}`.
 *
 * Sólo devuelve datos objetivos del entorno. Los datos que no se pueden calcular
 * se devuelven como `null`.
 */
class EnvironmentService {

	private const PLUGIN_MAIN_FILE = 'stel-order.php';
	private const WEBHOOK_DELIVERY_HOOK = 'woocommerce_deliver_webhook_async';
	private const DATE_FORMAT = 'Y-m-d\TH:i:s\Z';

	/**
	 * Plugins que dan problemas con la integración. Se buscan como subcadena en el slug, en la ruta
	 * del plugin y en su nombre, igual que `warningKeys` del aviso de la SPA (`PluginAlert`), más
	 * Kadence Security y WPML.
	 */
	public const INCOMPATIBLE_PLUGINS = array(
		'woocommerce-multilingual',
		'woocommerce-pdf-invoices-packing-slips',
		'pdf invoices',
		'translatepress',
		'contuplugin',
		'complianz',
		'captcha',
		'kadence-security',
		'kadence security',
		'wpml',
	);

	private static ?EnvironmentService $instance = null;

	public static function getInstance(): EnvironmentService {
		if ( self::$instance === null ) {
			self::$instance = new EnvironmentService();
		}
		return self::$instance;
	}

	private function __construct() {
	}

	public function getEnvironment(): array {
		return array(
			'plugin_version' => self::getPluginVersion(),
			'plugin_url'     => defined( 'STEL_VERIFACTU_PLUGIN_URL' ) ? (string) constant( 'STEL_VERIFACTU_PLUGIN_URL' ) : null,
			'namespace'      => 'stel/verifactu/v1',
			'wordpress'      => array( 'version' => $GLOBALS['wp_version'] ?? null ),
			'php'            => array( 'version' => PHP_VERSION ),
			'woocommerce'    => self::getWooCommerceInfo(),
			'site'           => self::getSiteInfo(),
			'theme'          => self::getThemeInfo(),
			'wp_cron'        => self::getCronInfo(),
			'generated_at'   => gmdate( self::DATE_FORMAT ),
		);
	}

	/**
	 * Plugins activos de la tienda, también los activados para toda la red en un multisitio.
	 * `slug` es la carpeta del plugin (o el fichero, si no tiene carpeta).
	 */
	public function getActivePlugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$active = array_values( array_unique( array_filter( $active, 'is_string' ) ) );

		$installed = get_plugins();
		$items     = array();
		foreach ( $active as $path ) {
			$plugin = $installed[ $path ] ?? null;
			if ( ! is_array( $plugin ) ) {
				continue; // activo en la opción pero ya no instalado
			}
			$name    = isset( $plugin['Name'] ) ? (string) $plugin['Name'] : $path;
			$items[] = array(
				'slug'         => self::slugOf( $path ),
				'name'         => $name,
				'version'      => empty( $plugin['Version'] ) ? null : (string) $plugin['Version'],
				'incompatible' => self::isIncompatible( $path, $name ),
			);
		}
		usort( $items, fn( $a, $b ) => strcasecmp( $a['name'], $b['name'] ) );

		return array(
			'items' => $items,
			'total' => count( $items ),
		);
	}

	private static function slugOf( string $path ): string {
		$dir = dirname( $path );
		return $dir === '.' ? basename( $path, '.php' ) : $dir;
	}

	private static function isIncompatible( string $path, string $name ): bool {
		$haystack = strtolower( $path . ' ' . $name );
		foreach ( self::INCOMPATIBLE_PLUGINS as $key ) {
			if ( strpos( $haystack, $key ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/** Versión de la cabecera del plugin */
	public static function getPluginVersion(): ?string {
		$headers = get_file_data( STEL_VERIFACTU_PLUGIN_DIR . self::PLUGIN_MAIN_FILE, array( 'Version' => 'Version' ), 'plugin' );
		return empty( $headers['Version'] ) ? null : (string) $headers['Version'];
	}

	private static function getWooCommerceInfo(): array {
		$active = class_exists( 'WooCommerce' );
		return array(
			'active'  => $active,
			'version' => $active && defined( 'WC_VERSION' ) ? (string) constant( 'WC_VERSION' ) : null,
		);
	}

	private static function getSiteInfo(): array {
		$details = SiteDetailsRepository::getInstance()->getSiteDetails();
		return array(
			'domain'   => $details->getDomain(),
			'name'     => $details->getSiteName(),
			'home_url' => home_url(),
		);
	}

	private static function getThemeInfo(): array {
		$theme = wp_get_theme();
		return array(
			'name'    => $theme->get( 'Name' ) ?: null,
			'version' => $theme->get( 'Version' ) ?: null,
		);
	}

	/**
	 * WP-Cron: flags de configuración, próxima ejecución y eventos vencidos
	 * de la cola de WP-Cron, y del Action Scheduler de WooCommerce la última acción
	 * completada (≈ última ejecución del cron) y las entregas de webhooks pendientes.
	 */
	private static function getCronInfo(): array {
		$cron = array(
			'alternate_wp_cron'          => defined( 'ALTERNATE_WP_CRON' ) && (bool) constant( 'ALTERNATE_WP_CRON' ),
			'disable_wp_cron'            => defined( 'DISABLE_WP_CRON' ) && (bool) constant( 'DISABLE_WP_CRON' ),
			'last_run'                   => null,
			'next_run'                   => null,
			'overdue_events'             => null,
			'pending_webhook_deliveries' => null,
		);

		$events = function_exists( '_get_cron_array' ) ? _get_cron_array() : false;
		if ( is_array( $events ) ) {
			$now     = time();
			$overdue = 0;
			$next    = null;
			foreach ( array_keys( $events ) as $timestamp ) {
				if ( ! is_int( $timestamp ) ) {
					continue;
				}
				if ( $timestamp <= $now ) {
					$overdue++;
				} elseif ( $next === null || $timestamp < $next ) {
					$next = $timestamp;
				}
			}
			$cron['overdue_events'] = $overdue;
			$cron['next_run']       = $next === null ? null : gmdate( self::DATE_FORMAT, $next );
		}

		self::addActionSchedulerInfo( $cron );
		return $cron;
	}

	private static function addActionSchedulerInfo( array &$cron ): void {
		if ( ! class_exists( 'ActionScheduler' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return;
		}
		try {
			$store = \ActionScheduler::store();

			$pending = $store->query_actions(
				array(
					'hook'   => self::WEBHOOK_DELIVERY_HOOK,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				),
				'count'
			);
			$cron['pending_webhook_deliveries'] = is_numeric( $pending ) ? (int) $pending : null;

			$lastId = $store->query_action(
				array(
					'status'  => \ActionScheduler_Store::STATUS_COMPLETE,
					'orderby' => 'date',
					'order'   => 'DESC',
				)
			);
			if ( $lastId ) {
				$cron['last_run'] = $store->get_date( $lastId )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::DATE_FORMAT );
			}
		} catch ( \Throwable $e ) {
			// sin Action Scheduler utilizable: los campos quedan a null
		}
	}
}
