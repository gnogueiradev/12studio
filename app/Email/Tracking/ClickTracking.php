<?php

namespace App\Email\Tracking;

use App\Services\SettingService;

/**
 * O interruptor da medicao de cliques nos emails. Nasce desligado: a
 * politica de privacidade tem de falar dos cliques antes de o dono o ligar
 * (so no backoffice; o MCP nao o liga). Desligado, os emails saem como
 * sempre e nao se escreve nada em `email_links`.
 */
final class ClickTracking
{
    public const KEY = 'marketing.click_tracking';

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
