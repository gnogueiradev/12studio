import { Head } from '@inertiajs/react';
import { PageHeader } from '@/components/admin/page-header';
import { PricingSettingsPanel } from '@/components/admin/pricing-settings-panel';
import { index, producao } from '@/routes/admin/definicoes';
import type { PricingSettingsForm } from '@/types/pricing';

type Props = {
    pricing: PricingSettingsForm;
};

/**
 * Definições → Preços e produção: os parâmetros da calculadora de preços.
 * Página própria, e não um painel no fundo da Geral: é o formulário mais
 * comprido das Definições, e quem vem mudar a moeda não tem de passar por ele.
 */
export default function ProductionSettings({ pricing }: Props) {
    return (
        <>
            <Head title="Preços e produção" />
            <div className="flex flex-col gap-4">
                <PageHeader
                    title="Preços e produção"
                    description="O que custa operar, quanto vale o teu tempo e que margens queres. A calculadora e os preços sugeridos leem daqui."
                />

                <PricingSettingsPanel pricing={pricing} />
            </div>
        </>
    );
}

ProductionSettings.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Definições', href: index() },
        { title: 'Preços e produção', href: producao() },
    ],
};
