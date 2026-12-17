<?php

namespace Stel\Verifactu\Services;

use Stel\Verifactu\Repositories\TaxRepository;

class TaxService {
    private static $instance = null;
    private TaxRepository $taxRepository;

    private function __construct() {
        $this->taxRepository = TaxRepository::getInstance();
    }

    public static function getInstance(): TaxService {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getStandardRates() {
        return $this->taxRepository->getStandardRates();
    }

    public function getTaxCombinations(string $taxClass): array {
        return $this->taxRepository->getTaxCombinations($taxClass);
    }

    /**
     * Devuelve la clase de impuesto que aplica los impuestos de STEL, o null si ninguna los aplica (no sujeto a impuestos).
     * Recorre las clases empezando por la estándar y elige, por este orden:
     * - si STEL no tiene impuestos (0 + 0): la primera clase sin impuestos o solo al 0 %;
     * - la primera combinación exacta de la tienda;
     * - la primera combinación exacta de otra zona;
     * - la primera combinación parcial de la tienda y, si no hay, de otra zona: la que contiene todos los impuestos de
     *   STEL y alguno más (21 + 1,4 coincide con 21 + 5,2 + 1,4, pero no con 21).
     *
     * @param array<float> $rates porcentajes de los impuestos de STEL
     */
    public function getMatchedTaxClass(array $rates): ?string {
        $target = self::ratesKey($rates);
        $targetRates = explode('+', $target);
        $exactOther = $partialBase = $partialOther = null;

        foreach ($this->taxRepository->getAllTaxRates() as $taxClass => $combinations) {
            $taxClass = (string) $taxClass; // Un slug numérico llega como clave int
            $keys = array_map(fn($combination) => self::ratesKey(array_column($combination['taxes'], 'rate')), $combinations);

            if ($target === '') {
                if (array_filter($keys) === []) {
                    return $taxClass;
                }
                continue;
            }

            foreach ($combinations as $i => $combination) {
                if ($keys[$i] === $target) {
                    if ($combination['is_base']) {
                        return $taxClass;
                    }
                    $exactOther ??= $taxClass;
                } elseif (array_diff($targetRates, explode('+', $keys[$i])) === []) {
                    if ($combination['is_base']) {
                        $partialBase ??= $taxClass;
                    } else {
                        $partialOther ??= $taxClass;
                    }
                }
            }
        }
        return $exactOther ?? $partialBase ?? $partialOther;
    }

    /**
     * Suma al precio sin impuestos los porcentajes dados, redondeado a los decimales de precio de WooCommerce.
     *
     * @param array<float> $rates
     */
    public function addTaxes(float $price, array $rates): float {
        return round($price * (1 + array_sum($rates) / 100), wc_get_price_decimals());
    }

    /** Porcentajes redondeados a 2 decimales, sin los 0 y ordenados: "5.2+21". Vacío si no hay impuestos. */
    private static function ratesKey(array $rates): string {
        $percentages = array_filter(array_map(fn($rate) => round((float) $rate, 2), $rates), fn($rate) => $rate > 0);
        sort($percentages);
        return implode('+', $percentages);
    }
}
