<?php

declare(strict_types=1);

namespace App;

final class InsufficientStock extends \RuntimeException
{
    public function __construct(
        public readonly int $saleId,
        public readonly int $productId,
        public readonly int $missingQty,
        public readonly string $date,
    ) {
        parent::__construct("Не хватает {$missingQty} шт. товара #{$productId} на {$date} для продажи #{$saleId}");
    }
}
