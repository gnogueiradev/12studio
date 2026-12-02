<?php

namespace App\Mail\Concerns;

use Closure;

/**
 * A lingua de um email para clientes: a do `->locale()`, senao a de omissao
 * (`config('locales.default')`). Nunca a do pedido que o pos na fila: um
 * email montado durante um pedido em `/en/...` sem lingua sai em portugues,
 * no texto (`__('emails.…')`), nos formatos e nos links.
 *
 * Os links, o dinheiro e as datas montam-se com `mailLocale()`, e nunca com
 * `app()->getLocale()`.
 */
trait HasMailLocale
{
    /** A lingua do email. O `$locale` do Mailable diz-se `string`, mas e null ate alguem o pedir. */
    public function mailLocale(): string
    {
        return filled($this->locale) ? (string) $this->locale : (string) config('locales.default');
    }

    /**
     * O `render()`, o `send()` e o `textPart()` montam o email dentro disto:
     * sem lingua, a de omissao, e nao a que estiver em vigor.
     *
     * @template TReturn
     *
     * @param  string|null  $locale
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function withLocale($locale, $callback)
    {
        return parent::withLocale(filled($locale) ? $locale : (string) config('locales.default'), $callback);
    }
}
