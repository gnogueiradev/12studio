<?php

namespace App\Marketing;

use App\Services\SettingService;

/**
 * O interruptor do registo das visitas a paginas de produto (o "Viu e nao
 * comprou"). Nasce desligado: a politica de privacidade tem de falar das
 * visitas a produtos antes de o dono o ligar (so no backoffice; o MCP nao o
 * liga). Desligado, nao se escreve nada em `product_views`.
 */
final class ViewTracking
{
    public const KEY = 'marketing.view_tracking';

    public function __construct(private SettingService $settings) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get(self::KEY, false);
    }

    public function enable(): void
    {
        $this->settings->set(self::KEY, true);
    }

    public function disable(): void
    {
        $this->settings->set(self::KEY, false);
    }
}
