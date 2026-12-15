<?php

namespace App\Marketing;

use App\Services\SettingService;

/**
 * O interruptor do lembrete do carrinho sem consentimento previo (modo
 * `opt_out`: a caixa passa a ser "Nao quero um lembrete"). Nasce desligado:
 * so o dono o liga.
 */
final class CartReminderSwitch
{
    public const KEY = 'marketing.cart_reminder_without_consent';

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
