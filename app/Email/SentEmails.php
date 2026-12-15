<?php

namespace App\Email;

use App\Models\OutboundEmail;
use App\Models\PromoCode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Os emails que a loja mandou, para a pagina "Emails enviados": a caixa de
 * saida de todas as familias menos a `internal`, sem a equipa (comparada pelo
 * email normalizado), do mais recente para o mais antigo.
 *
 * Os filtros chegam de uma query string: um valor que nao serve ignora-se.
 */
final class SentEmails
{
    public const PER_PAGE = 50;

    /** O `coalesce` por onde se ordena e se filtra por datas. */
    private const WHEN = 'coalesce(outbound_emails.sent_at, outbound_emails.created_at)';

    /**
     * So os filtros validos. Chaves: `q`, `family`, `status`, `kind`,
     * `source`, `from`, `to` e `email`.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, string>
     */
    public static function sanitize(array $raw): array
    {
        $filters = [];

        $q = self::string($raw, 'q');
        $q = $q === null ? null : PromoCode::normalizeEmail($q);

        if ($q !== null) {
            $filters['q'] = $q;
        }

        $family = self::string($raw, 'family');

        if ($family !== null && $family !== EmailFamily::INTERNAL && in_array($family, EmailFamily::ALL, true)) {
            $filters['family'] = $family;
        }

        $status = self::string($raw, 'status');

        if ($status !== null && in_array($status, self::statuses(), true)) {
            $filters['status'] = $status;
        }

        $kind = self::string($raw, 'kind');

        if ($kind !== null && strlen($kind) <= 60 && preg_match('/^[a-z0-9_]+$/', $kind) === 1) {
            $filters['kind'] = $kind;
        }

        $source = self::string($raw, 'source');

        if ($source !== null && preg_match('/^(automation:[a-z0-9_]{1,60}|newsletter:[0-9]{1,18})$/', $source) === 1) {
            $filters['source'] = $source;
        }

        foreach (['from', 'to'] as $key) {
            $day = self::string($raw, $key);

            if ($day !== null && self::day($day) !== null) {
                $filters[$key] = $day;
            }
        }

        $email = self::string($raw, 'email');

        if ($email !== null && PromoCode::normalizeEmail($email) === $email) {
            $filters['email'] = $email;
        }

        return $filters;
    }

    /**
     * @param  array<string, mixed>  $filters  Ver `sanitize`: o que nao serve ignora-se
     * @return LengthAwarePaginator<int, OutboundEmail>
     */
    public function list(array $filters, int $page, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $filters = self::sanitize($filters);

        $query = $this->base()
            ->select('outbound_emails.*')
            ->selectRaw('automation_runs.automation as source_automation, automation_runs.step as source_step, newsletters.subject as source_newsletter')
            ->leftJoin('automation_runs', 'automation_runs.id', '=', 'outbound_emails.automation_run_id')
            ->leftJoin('newsletters', fn ($join) => $join
                ->on('newsletters.id', '=', 'outbound_emails.source_id')
                ->where('outbound_emails.source_type', OutboundEmail::SOURCE_NEWSLETTER))
            // Os cliques por email numa so consulta (sem N+1).
            ->withSum('links as clicks_total', 'clicks')
            ->orderByRaw(self::WHEN.' desc')
            ->orderByDesc('outbound_emails.id');

        $this->filter($query, $filters);

        return $query->paginate($perPage, ['*'], 'page', max(1, $page));
    }

    /**
     * Um email por id, com as mesmas exclusoes da lista; null se nao existe
     * ou e interno ou da equipa.
     */
    public function find(int $id): ?OutboundEmail
    {
        return $this->base()
            ->where('outbound_emails.id', $id)
            ->with('links')
            ->first();
    }

    /**
     * @return Builder<OutboundEmail>
     */
    private function base(): Builder
    {
        $staff = User::query()->staff()
            ->whereNotNull('email')
            ->selectRaw('lower(trim(email))')
            ->toBase();

        return OutboundEmail::query()
            ->where('outbound_emails.family', '!=', EmailFamily::INTERNAL)
            ->whereNotIn(DB::raw('lower(trim(outbound_emails.email))'), $staff);
    }

    /**
     * @param  Builder<OutboundEmail>  $query
     * @param  array<string, string>  $filters
     */
    private function filter(Builder $query, array $filters): void
    {
        if (isset($filters['q'])) {
            $like = addcslashes($filters['q'], '\\%_').'%';

            $query->where(fn (Builder $inner) => $inner
                ->where('outbound_emails.email', $filters['q'])
                ->orWhereRaw("outbound_emails.email like ? escape '\\'", [$like]));
        }

        foreach (['family', 'status', 'kind'] as $column) {
            if (isset($filters[$column])) {
                $query->where('outbound_emails.'.$column, $filters[$column]);
            }
        }

        if (isset($filters['email'])) {
            $query->where('outbound_emails.email', $filters['email']);
        }

        if (isset($filters['source'])) {
            [$type, $value] = explode(':', $filters['source'], 2);

            $type === 'automation'
                ? $query->where('automation_runs.automation', $value)
                : $query->where('outbound_emails.source_type', OutboundEmail::SOURCE_NEWSLETTER)
                    ->where('outbound_emails.source_id', (int) $value);
        }

        $zone = (string) config('app.timezone');

        if (isset($filters['from']) && ($from = self::day($filters['from'])) !== null) {
            $query->whereRaw(self::WHEN.' >= ?', [$from->setTimezone($zone)->format('Y-m-d H:i:s')]);
        }

        if (isset($filters['to']) && ($to = self::day($filters['to'])) !== null) {
            // O dia do "ate" conta inteiro: ate a meia-noite seguinte.
            $query->whereRaw(self::WHEN.' < ?', [$to->addDay()->setTimezone($zone)->format('Y-m-d H:i:s')]);
        }
    }

    /** O inicio do dia `Y-m-d` em hora de Lisboa, ou null se nao e uma data real. */
    private static function day(string $value): ?CarbonImmutable
    {
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $value) !== 1) {
            return null;
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, (string) config('email.timezone'));

        // O 31 de fevereiro "rola" para marco: so serve se voltar igual.
        return $day->format('Y-m-d') === $value ? $day : null;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private static function string(array $raw, string $key): ?string
    {
        $value = $raw[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /** @return list<string> */
    private static function statuses(): array
    {
        return [
            OutboundEmail::STATUS_QUEUED,
            OutboundEmail::STATUS_SENDING,
            OutboundEmail::STATUS_SENT,
            OutboundEmail::STATUS_FAILED,
            OutboundEmail::STATUS_UNKNOWN,
            OutboundEmail::STATUS_SKIPPED,
        ];
    }
}
