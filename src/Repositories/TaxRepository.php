<?php

namespace Stel\Verifactu\Repositories;

use WC_Tax;

class TaxRepository {
    // Código de país sin asignar: en find_rates solo coincide con los impuestos de cualquier país ("*")
    private const OTHER_COUNTRIES = 'ZZ';
    // Tablas con miles de códigos postales: limita las consultas de cada clase de impuesto por petición
    private const MAX_LOCATIONS = 500;

    private static $instance = null;
    private array $taxCombinationsByClass = [];

    private function __construct() {
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getStandardRates() {
        $stadardRates = WC_Tax::get_rates() ?? [];
        $dataResult = [];
        foreach ($stadardRates as $key => $rate) {
            $dataResult[] = [
                'id' => $key,
                'rate' => $rate['rate'],
                'label' => $rate['label'],
                'shipping' => $rate['shipping'] === 'yes' ? true : false,
                'compound' => $rate['compound'] === 'yes' ? true : false,
            ];
        }
        return $dataResult;
    }

    /**
     * Devuelve, por clase de impuesto (la estándar, '', en primer lugar), las combinaciones de impuestos que
     * WooCommerce puede aplicar a la vez en cada zona, con la de la ubicación de la tienda en primer lugar.
     *
     * @return array<string|int, array<int, array{is_base: bool, taxes: array<int, array{id: int, name: string, rate: float}>}>>
     */
    public function getAllTaxRates(): array
    {
        $taxClasses = ['', ...(WC_Tax::get_tax_class_slugs() ?? [])]; // '' => standard class
        $taxCombinations = [];
        foreach ($taxClasses as $taxClass) {
            $taxCombinations[$taxClass] = $this->getTaxCombinations($taxClass);
        }
        return $taxCombinations;
    }

    /**
     * Devuelve las combinaciones de impuestos que WooCommerce puede aplicar a la vez en cada zona,
     * con la de la ubicación de la tienda en primer lugar.
     *
     * @return array<int, array{is_base: bool, taxes: array<int, array{id: int, name: string, rate: float}>}>
     */
    public function getTaxCombinations(string $taxClass): array {
        return $this->taxCombinationsByClass[$taxClass] ??= $this->buildTaxCombinations($taxClass);
    }

    private function buildTaxCombinations(string $taxClass): array {
        $combinations = [];
        $baseRates = WC_Tax::get_base_tax_rates($taxClass);
        if (!empty($baseRates)) {
            $combinations[$this->ratesKey($baseRates)] = $this->toCombination($baseRates, true);
        }

        // Si WooCommerce calcula siempre con la dirección de la tienda, el resto de zonas nunca se aplican
        if (get_option('woocommerce_tax_based_on') === 'base') {
            return array_values($combinations);
        }

        foreach ($this->getRateLocations(WC_Tax::get_rates_for_tax_class($taxClass)) as $location) {
            // find_rates aplica las reglas de WooCommerce: provincia, código postal, ciudad y prioridad
            $rates = WC_Tax::find_rates($location + ['tax_class' => $taxClass]);
            $key = $this->ratesKey($rates);
            // Una zona al 0 % no sirve como alternativa: dejaría exento un producto de una tienda con impuestos
            if (empty($rates) || isset($combinations[$key]) || array_sum(array_column($rates, 'rate')) == 0) {
                continue;
            }
            $combinations[$key] = $this->toCombination($rates, false);
        }
        return array_values($combinations);
    }

    /**
     * Genera una ubicación por cada cruce de provincia, código postal y ciudad de cada país: un cliente
     * puede estar sujeto a la vez a un impuesto de su provincia, otro de su código postal y otro de su ciudad.
     */
    private function getRateLocations(array $rates): array {
        $locations = [];
        $countries = array_unique(array_map(
            fn($rate) => $rate->tax_rate_country ?: self::OTHER_COUNTRIES,
            array_values($rates)
        ));

        foreach ($countries as $country) {
            $countryRates = array_filter($rates, fn($rate) => in_array($rate->tax_rate_country, [$country, ''], true));
            $states = array_unique([...array_map(fn($rate) => $rate->tax_rate_state, array_values($countryRates)), '']);

            foreach ($states as $state) {
                $stateRates = array_filter($countryRates, fn($rate) => in_array($rate->tax_rate_state, [$state, ''], true));
                $postcodes = array_map([$this, 'samplePostcode'], array_merge(...array_map(fn($rate) => $rate->postcode ?? [], array_values($stateRates))));
                $cities = array_merge(...array_map(fn($rate) => $rate->city ?? [], array_values($stateRates)));

                foreach (array_unique([...$postcodes, '']) as $postcode) {
                    foreach (array_unique([...$cities, '']) as $city) {
                        // Demasiadas ubicaciones de impuestos: se omiten las combinaciones restantes
                        if (count($locations) >= self::MAX_LOCATIONS) {
                            return $locations;
                        }
                        $locations[] = [
                            'country' => $country,
                            'state' => $state,
                            'postcode' => $postcode,
                            'city' => $city,
                        ];
                    }
                }
            }
        }
        return $locations;
    }

    /** Convierte un comodín (28*) o un rango (28000...28999) en un código postal que coincida con él. */
    private function samplePostcode(string $postcode): string {
        return rtrim(explode('...', $postcode)[0], '*');
    }

    private function ratesKey(array $rates): string {
        $percentages = array_map(fn($rate) => (float) $rate['rate'], array_values($rates));
        sort($percentages);
        return implode('+', $percentages);
    }

    private function toCombination(array $rates, bool $isBase): array {
        $taxes = [];
        foreach ($rates as $taxId => $rate) {
            $taxes[] = [
                'id' => (int) $taxId,
                'name' => $rate['label'],
                'rate' => (float) $rate['rate'],
            ];
        }
        return ['is_base' => $isBase, 'taxes' => $taxes];
    }
}
