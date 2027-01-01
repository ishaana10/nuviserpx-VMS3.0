<?php

declare(strict_types=1);

namespace App\Support;

/** A product's usual FRCS tax label, as attributes of its option in a sale's product list. */
final class ProductTax
{
    /**
     * @param array<string,array<string,mixed>> $labels the labels FRCS gave: label => [rate, ...]
     * @param array<string,mixed> $product
     */
    public static function attrs(array $labels, array $product): string
    {
        $label = (string)($product['tax_label'] ?? '');
        if ($label === '' || !isset($labels[$label])) {
            return '';
        }
        return ' data-tax-label="' . htmlspecialchars($label, ENT_QUOTES) . '" data-tax-rate="' . (float)($labels[$label]['rate'] ?? 0) . '"';
    }
}
