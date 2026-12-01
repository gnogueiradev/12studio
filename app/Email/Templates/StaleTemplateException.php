<?php

namespace App\Email\Templates;

use RuntimeException;

/**
 * A versao que se leu ja nao e a gravada: outra aba (ou o MCP) gravou entretanto.
 * Nada mudou.
 */
class StaleTemplateException extends RuntimeException
{
    public const MESSAGE = 'Alguém gravou este template entretanto. Recarrega a página.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
