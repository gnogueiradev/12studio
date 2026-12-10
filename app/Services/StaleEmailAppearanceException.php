<?php

namespace App\Services;

use RuntimeException;

/**
 * A versao do aspeto dos emails que se leu ja nao e a gravada: outra aba (ou
 * o MCP) gravou entretanto. Nada mudou.
 */
class StaleEmailAppearanceException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(EmailAppearance::STALE_MESSAGE);
    }
}
