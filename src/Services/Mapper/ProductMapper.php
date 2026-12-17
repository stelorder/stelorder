<?php

namespace Stel\Verifactu\Services\Mapper;

use Stel\Verifactu\Controllers\DTOs\SaveExternalProduct;
use Stel\Verifactu\Services\TaxService;

class ProductMapper {
    // Valores de Automattic\WooCommerce\Enums\ProductTaxStatus, que solo existe desde WC 9.7;
    // se declaran aquí para mantener la compatibilidad con WC 9.2.1.
    private const TAX_STATUS_TAXABLE = 'taxable';
    private const TAX_STATUS_NONE = 'none';
    private const MAPPING = [
        'name' => 'name',
        'global_unique_id' => 'global_unique_id',
        'sku' => 'sku',
        'description' => 'description',
    ];
    private static ?ProductMapper $instance = null;
    private function __construct() {}
    public static function getInstance(): ProductMapper {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * @throws \WC_Data_Exception
     */
    public function mapWithoutStock(SaveExternalProduct $productDto, \WC_Product $product): \WC_Product {
        foreach (self::MAPPING as $dtoField => $productField) {
            if (isset($productDto->$dtoField)) {
                $setter = 'set_' . $productField;
                if (method_exists($product, $setter)) {
                    $product->$setter($productDto->$dtoField);
                }
            }
        }

        // Con la sincronización de impuestos activa, el MS envía los impuestos de STEL (sin los 0)
        $taxClass = null;
        if (isset($productDto->taxRates)) {
            $taxClass = $this->mapTaxes($productDto->taxRates, $product);
        }

        if (!empty($productDto->price)) {
            $price = $productDto->price;
            // STEL envía el precio sin impuestos: si la tienda los incluye en el precio, se suman los de STEL para conservar
            // el precio final, como en la sincronización hacia STEL. Sin clase (no sujeto) no se suman: WooCommerce
            // trataría todo el precio como base sin impuestos
            if ($taxClass !== null && wc_prices_include_tax() && $product->is_taxable()) {
                $price = TaxService::getInstance()->addTaxes((float) $price, $productDto->taxRates);
            }
            if ($this->isOnSale($product)) {
                $product->set_sale_price($price);
            } else {
                $product->set_regular_price($price);
            }
        }

        return $product;
    }

    /**
     * Asigna la clase de impuesto que aplica los impuestos de STEL o, si ninguna los aplica, marca el producto
     * como no sujeto a impuestos. Devuelve la clase asignada o null si no hay ninguna.
     *
     * @param array<float> $rates
     * @throws \WC_Data_Exception
     */
    private function mapTaxes(array $rates, \WC_Product $product): ?string {
        $taxClass = TaxService::getInstance()->getMatchedTaxClass($rates);
        // Las variaciones heredan el estado de impuestos del producto padre: solo se les asigna la clase
        $isVariation = $product instanceof \WC_Product_Variation;
        if ($taxClass !== null) {
            $product->set_tax_class($taxClass);
            if (!$isVariation) {
                $product->set_tax_status(self::TAX_STATUS_TAXABLE);
            }
        } elseif (!$isVariation) {
            $product->set_tax_status(self::TAX_STATUS_NONE);
        }
        return $taxClass;
    }

    private function isOnSale(\WC_Product $product): bool {
        if (empty($product->get_sale_price())) {
            return false;
        }
        $now = time();
        $from = $product->get_date_on_sale_from() ? $product->get_date_on_sale_from()->getTimestamp() : null;
        $to = $product->get_date_on_sale_to() ? $product->get_date_on_sale_to()->getTimestamp() : null;
        // Oferta indefinida, sin fecha de inicio ni fin
        if (!$from && !$to) {
            return true;
        }
        return ( !$from || $from <= $now ) && ( !$to || $to >= $now );
    }


}