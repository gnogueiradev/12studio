<?php

namespace App\Email\Locale;

use App\Services\SettingService;

/**
 * O interruptor dos emails noutras linguas. Nasce desligado: as traducoes
 * escritas por nos tem de ser revistas pelo dono antes de sairem para
 * clientes (so no backoffice; o MCP nao o liga). Desligado, todos os emails
 * saem em portugues, como sempre, mesmo que a pessoa tenha outra lingua
 * guardada (`MailLocale::effective`).
 */
final class LocalizedEmails
{
    public const KEY = 'emails.localized';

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
