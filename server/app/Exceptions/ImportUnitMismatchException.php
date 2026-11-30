<?php

namespace App\Exceptions;

use InvalidArgumentException;

/**
 * An import row and the operation use different units and no conversion factor was given.
 * The message is kept as before (API contract); units are exposed for the UI.
 */
class ImportUnitMismatchException extends InvalidArgumentException
{
    public function __construct(
        public readonly string $itemUnit,
        public readonly string $operationUnit,
    ) {
        parent::__construct('Единица импорта не совпадает с единицей операции.');
    }
}
