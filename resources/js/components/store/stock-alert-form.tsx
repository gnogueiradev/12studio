import { useForm } from '@inertiajs/react';
import { BellRing } from 'lucide-react';
import { useId } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useLocalizedUrl, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

type FormData = {
    email: string;
    website: string;
};

/**
 * "Avisa-me quando voltar", numa variante esgotada (o `notifyWhenBack` do
 * ProductDetail). A resposta é sempre a mesma (um toast), seja o pedido novo
 * ou repetido — ver StockAlertController.
 *
 * O campo `website` está escondido: só um robô o preenche.
 */
export function StockAlertForm({
    variantId,
    className,
}: {
    variantId: number;
    className?: string;
}) {
    const t = useT();
    const url = useLocalizedUrl();
    const formId = useId();
    const id = (field: string) => `${formId}-${field}`;

    const { data, setData, post, processing, errors, reset } =
        useForm<FormData>({ email: '', website: '' });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (processing) {
            return;
        }

        post(url(`/avisar-stock/${variantId}`), {
            preserveScroll: true,
            onSuccess: () => reset('email'),
        });
    };

    return (
        <form
            onSubmit={submit}
            noValidate
            className={cn(
                'relative flex flex-col gap-3 rounded-xl border border-border/60 bg-card p-4 text-card-foreground',
                className,
            )}
        >
            {/* Só um robô preenche isto. */}
            <div aria-hidden="true" className="absolute -left-[9999px]">
                <label htmlFor={id('website')}>Website</label>
                <input
                    id={id('website')}
                    name="website"
                    tabIndex={-1}
                    autoComplete="off"
                    value={data.website}
                    onChange={(event) => setData('website', event.target.value)}
                />
            </div>

            <div className="flex flex-col gap-1">
                <p className="flex items-center gap-2 font-medium">
                    <BellRing aria-hidden="true" className="size-4" />
                    {t('stock_alert.title')}
                </p>
                <p className="text-sm text-muted-foreground">
                    {t('stock_alert.text')}
                </p>
            </div>

            <div className="grid gap-1.5">
                <Label htmlFor={id('email')} className="sr-only">
                    {t('stock_alert.email')}
                </Label>
                <div className="flex flex-col gap-2 sm:flex-row">
                    <Input
                        id={id('email')}
                        type="email"
                        autoComplete="email"
                        maxLength={255}
                        required
                        placeholder={t('stock_alert.email')}
                        aria-invalid={errors.email ? true : undefined}
                        className="h-11 flex-1"
                        value={data.email}
                        onChange={(event) =>
                            setData('email', event.target.value)
                        }
                    />
                    <Button
                        type="submit"
                        size="lg"
                        className="h-11"
                        disabled={processing}
                    >
                        {processing && <Spinner aria-hidden="true" />}
                        {t('stock_alert.submit')}
                    </Button>
                </div>
                <InputError message={errors.email} />
            </div>
        </form>
    );
}
