<?php

namespace App\Store;

use App\Marketing\MetaPixel;
use App\Marketing\ViewTracking;
use App\Models\CookieConsentLog;
use App\Stats\VisitStats;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * O consentimento de cookies da montra (o aviso e as "Definições de cookies").
 *
 * Os cookies necessarios (sessao, XSRF-TOKEN, carrinho, conta, tema e este)
 * nao pedem licenca: a Lei 41/2004 (art. 5.º) dispensa-a para o que e
 * estritamente preciso ao servico pedido. Pedem-na as categorias opcionais:
 *
 *   media           — os videos do YouTube e do Vimeo dos blocos de video.
 *                     Sem ela o iframe nem carrega (blocks/video.tsx).
 *   marketing       — o Pixel da Meta e a Conversions API (App\Marketing\MetaPixel).
 *                     So e oferecida com o META_PIXEL_ID posto; sem ela o
 *                     script nao carrega e o servidor nao manda nada.
 *   personalization — o registo das pecas que um cliente com sessao ve (o
 *                     "Viu e nao comprou"). So e oferecida com o interruptor
 *                     ViewTracking ligado; sem ela nada se regista.
 *   statistics      — o percurso de cada visita no site (as paginas por onde
 *                     passa e onde sai), 90 dias. So e oferecida com o
 *                     "Percurso das visitas" ligado (App\Stats\VisitStats);
 *                     sem ela a visita so conta nos totais diarios, anonimos.
 *
 * A escolha vive num cookie encriptado, so do servidor, que dura DAYS dias.
 * Fica sem efeito (volta o aviso) quando o cookie expira, quando a VERSION
 * sobe (a politica mudou) ou quando aparece uma categoria que o visitante
 * ainda nao viu. Cada escolha fica tambem registada (CookieConsentLog): e a
 * prova do consentimento que o RGPD (art. 7.º, n.º 1) pede, sem IP nem browser.
 */
final class CookieConsent
{
    public const COOKIE = '12studio_cookies';

    /** Sobe quando a politica de cookies muda de forma que obrigue a perguntar outra vez. */
    public const VERSION = 1;

    /** Seis meses: o prazo depois do qual se volta a perguntar. */
    public const DAYS = 180;

    public const MEDIA = 'media';

    public const PERSONALIZATION = 'personalization';

    public const MARKETING = 'marketing';

    public const STATISTICS = 'statistics';

    /** De onde veio a escolha: o aviso, o painel ou o botao de um video. */
    public const ACTIONS = ['accept_all', 'reject_all', 'custom', 'video'];

    public function __construct(private readonly ViewTracking $tracking, private readonly VisitStats $stats) {}

    /**
     * As categorias opcionais que a loja tem hoje. Uma categoria sem nada por
     * tras nao se mostra: dizia ao visitante que fazemos o que nao fazemos.
     *
     * @return list<string>
     */
    public function offered(): array
    {
        $offered = [self::MEDIA];

        if ($this->tracking->enabled()) {
            $offered[] = self::PERSONALIZATION;
        }

        // Uma categoria nova nas oferecidas volta a mostrar o aviso a quem ja
        // tinha escolhido (prop()): nao e preciso subir a VERSION.
        if (MetaPixel::enabled()) {
            $offered[] = self::MARKETING;
        }

        if ($this->stats->journeysEnabled()) {
            $offered[] = self::STATISTICS;
        }

        return $offered;
    }

    /**
     * A escolha guardada, ou null quando nao ha, nao se le, expirou ou e de
     * uma versao antiga.
     *
     * @return array{id: string, categories: list<string>, offered: list<string>, at: int}|null
     */
    public function stored(Request $request): ?array
    {
        $raw = $request->cookie(self::COOKIE);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $data = json_decode($raw, true);

        if (! is_array($data)
            || ($data['v'] ?? null) !== self::VERSION
            || ! is_string($data['id'] ?? null) || ! Str::isUuid($data['id'])
            || ! is_int($data['t'] ?? null)
            || ! is_array($data['c'] ?? null)
            || ! is_array($data['o'] ?? null)) {
            return null;
        }

        if ($data['t'] < now()->subDays(self::DAYS)->timestamp) {
            return null;
        }

        return [
            'id' => $data['id'],
            'categories' => self::clean($data['c']),
            'offered' => self::clean($data['o']),
            'at' => $data['t'],
        ];
    }

    /** Se o visitante aceitou esta categoria (a escolha continua a valer mesmo com uma categoria nova por responder). */
    public function allows(Request $request, string $category): bool
    {
        return in_array($category, $this->stored($request)['categories'] ?? [], true);
    }

    /**
     * O que o StoreLayout recebe. Na pre-visualizacao do editor o aviso nao
     * aparece e os videos carregam: e a ferramenta do dono, nao uma visita.
     *
     * @return array{decided: bool, categories: list<string>, offered: list<string>}
     */
    public function prop(Request $request): array
    {
        $offered = $this->offered();

        if ($request->attributes->get(StorePage::PREVIEW) === true) {
            return ['decided' => true, 'categories' => $offered, 'offered' => $offered];
        }

        $stored = $this->stored($request);

        return [
            // Decidido so se o visitante ja viu todas as categorias de hoje.
            'decided' => $stored !== null && array_diff($offered, $stored['offered']) === [],
            'categories' => array_values(array_intersect($stored['categories'] ?? [], $offered)),
            'offered' => $offered,
        ];
    }

    /**
     * Guarda a escolha: regista-a e devolve o cookie. O id continua o mesmo
     * enquanto o cookie viver, para as escolhas do mesmo browser se seguirem
     * no registo.
     *
     * @param  list<string>  $categories  Ja validadas contra offered().
     */
    public function save(Request $request, array $categories, string $action): Cookie
    {
        $offered = $this->offered();
        $categories = array_values(array_intersect(self::clean($categories), $offered));
        $id = $this->stored($request)['id'] ?? (string) Str::uuid();
        $at = now();

        CookieConsentLog::query()->create([
            'consent_id' => $id,
            'version' => self::VERSION,
            'categories' => $categories,
            'offered' => $offered,
            'action' => $action,
            'created_at' => $at,
        ]);

        return new Cookie(
            self::COOKIE,
            (string) json_encode(['v' => self::VERSION, 'id' => $id, 'c' => $categories, 'o' => $offered, 't' => $at->timestamp]),
            $at->copy()->addDays(self::DAYS),
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        );
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private static function clean(array $values): array
    {
        $known = [self::MEDIA, self::PERSONALIZATION, self::MARKETING, self::STATISTICS];

        return array_values(array_unique(array_filter(
            $values,
            fn (mixed $value): bool => is_string($value) && in_array($value, $known, true),
        )));
    }
}
