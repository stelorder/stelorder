<?php

namespace Stel\Verifactu\Services;

use Stel\Verifactu\Controllers\DTOs\RegisterViewAccessDto;
use Stel\Verifactu\Logs\Logger;
use Stel\Verifactu\Logs\TransientLog;

/**
 * Registro de accesos a las vistas de la SPA del plugin (`POST …/views`).
 *
 * Cada acceso `{view, path}` se guarda como un log más (`type = view`): pasa por
 * `Logger::addLog` y la cola `TransientLog`, que `StelLogActionScheduler` envía al MS
 * cada pocos minutos. La hora es la del servidor al recibir el acceso.
 */
class ViewAccessService {

	public const LOG_TYPE = 'view';

	private static ?ViewAccessService $instance = null;

	public static function getInstance(): ViewAccessService {
		if ( self::$instance === null ) {
			self::$instance = new ViewAccessService();
		}
		return self::$instance;
	}

	private function __construct() {
	}

	/**
	 * @param RegisterViewAccessDto $dto Acceso ya validado (vista conocida y ruta de la SPA).
	 */
	public function record( RegisterViewAccessDto $dto ): void {
		Logger::addLog( array(
			'type'        => self::LOG_TYPE,
			'instance'    => TransientLog::INSTANCE_LOG,
			'message_log' => $dto->view,
			'url'         => $dto->path,
		) );
	}
}
