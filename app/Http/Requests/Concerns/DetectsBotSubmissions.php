<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * O anti-spam sem captcha dos formularios publicos da montra (o CSP nao deixa
 * scripts de terceiros), partilhado pelas conversas e pela newsletter:
 *   - `website` e um campo escondido: so um robo o preenche;
 *   - `started` e a hora a que a pagina abriu, encriptada pelo servidor: um
 *     envio em menos de 3 segundos e de um robo; um formulario aberto ha mais
 *     de 2 horas pede so para enviar outra vez.
 * Um valor que nao e texto (`website[]=x`, `started[]=x`) conta como robo: o
 * campo escondido preenchido, ou o carimbo em falta ou forjado.
 */
trait DetectsBotSubmissions
{
    public const MIN_SECONDS = 3;

    public const MAX_SECONDS = 2 * 60 * 60;

    /** O campo escondido preenchido, ou o carimbo em falta, forjado ou recente demais. */
    protected function looksLikeABot(): bool
    {
        $honeypot = $this->input('website', '');

        if (! is_string($honeypot) && $honeypot !== null) {
            return true;
        }

        $started = $this->startedAt();

        return trim((string) $honeypot) !== ''
            || $started === null
            || now()->getTimestamp() - $started < self::MIN_SECONDS;
    }

    /** O formulario esteve aberto demais: a pessoa so tem de enviar outra vez. */
    protected function startedTooLongAgo(): bool
    {
        $started = $this->startedAt();

        return $started !== null && now()->getTimestamp() - $started > self::MAX_SECONDS;
    }

    protected function startedAt(): ?int
    {
        $token = $this->input('started', '');

        if (! is_string($token)) {
            return null;
        }

        try {
            $value = Crypt::decryptString($token);
        } catch (DecryptException) {
            return null;
        }

        return ctype_digit($value) ? (int) $value : null;
    }
}
