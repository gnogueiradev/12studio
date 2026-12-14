<?php

namespace App\Console\Commands;

use App\Marketing\CampaignOrigin;
use App\Models\Checkout;
use App\Models\Order;
use Illuminate\Console\Command;

/**
 * Tira a origem (UTMs e site de onde veio) das encomendas e dos checkouts
 * com mais de CampaignOrigin::RETENTION_MONTHS meses, como promete a politica
 * de privacidade. A encomenda fica igual; so deixa de dizer de onde veio.
 * Escrita direta (`toBase`): o `updated_at` nao mexe, para nao empurrar o
 * prazo fiscal do `orders:anonymize`.
 */
class ForgetCampaignOriginCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'orders:forget-campaign-origin';

    /**
     * @var string
     */
    protected $description = 'Apaga a origem (UTMs) das encomendas antigas (RGPD)';

    public function handle(): int
    {
        $cutoff = now()->subMonths(CampaignOrigin::RETENTION_MONTHS);

        $orders = Order::query()
            ->where('created_at', '<', $cutoff)
            ->where(fn ($query) => $query
                ->whereNotNull('utm_source')->orWhereNotNull('utm_medium')->orWhereNotNull('utm_campaign')
                ->orWhereNotNull('utm_term')->orWhereNotNull('utm_content')->orWhereNotNull('referrer_host'))
            ->toBase()
            ->update(array_fill_keys(CampaignOrigin::COLUMNS, null));

        $checkouts = Checkout::query()
            ->where('created_at', '<', $cutoff)
            ->where(fn ($query) => $query->whereNotNull('campaign_origin')->orWhereNotNull('meta_signals'))
            ->toBase()
            ->update(['campaign_origin' => null, 'meta_signals' => null]);

        $this->info("Origem apagada em {$orders} encomenda(s) e {$checkouts} checkout(s).");

        return self::SUCCESS;
    }
}
