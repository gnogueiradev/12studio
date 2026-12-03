<?php

namespace App\Marketing;

use App\Email\Suppressions;
use App\Models\Product;
use App\Models\ProductView;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * O registo das visitas a paginas de produto. So com o interruptor ligado
 * (`ViewTracking`) e so para um cliente com sessao (nunca convidados nem a
 * equipa); um so upsert, sem cookies, IP, browser nem sessao. Nunca estraga a
 * pagina: um erro vai ao relatorio so com a classe da excecao.
 */
final class ProductViews
{
    public function __construct(private readonly ViewTracking $tracking) {}

    public function record(Request $request, Product $product): void
    {
        try {
            if ($request->isMethod('HEAD') || ! $this->tracking->enabled()) {
                return;
            }

            $user = Auth::guard('customer')->user();

            // Quem recusou ofertas (`marketing_opt_out_at`) ou pediu o
            // apagamento (RGPD, a supressao `erasure`) nao fica com visitas.
            if (! $user instanceof User
                || $user->isStaff()
                || $user->isDisabled()
                || $user->marketing_opt_out_at !== null
                || app(Suppressions::class)->erased((string) $user->email)) {
                return;
            }

            $now = now();

            ProductView::query()->upsert(
                [[
                    'user_id' => $user->id,
                    'product_id' => $product->id,
                    'views' => 1,
                    'first_viewed_at' => $now,
                    'last_viewed_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]],
                ['user_id', 'product_id'],
                ['views' => DB::raw('"views" + 1'), 'last_viewed_at' => $now, 'updated_at' => $now],
            );
        } catch (Throwable $exception) {
            // A excecao original pode trazer dados pessoais (a BD).
            report(new RuntimeException('Visita por registar: '.class_basename($exception)));
        }
    }
}
