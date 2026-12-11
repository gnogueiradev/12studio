import { useForm, usePage } from '@inertiajs/react';
import { CheckCircle2 } from 'lucide-react';
import { useId, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useLocalizedUrl, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

type FormData = {
    email: string;
    consent: boolean;
    website: string;
    started: string;
};

/**
 * A inscrição na newsletter, no rodapé da montra. A resposta é sempre a mesma
 * (não diz se o email já estava inscrito) e substitui o formulário.
 *
 * O campo `website` está escondido (só um robô o preenche) e o `started` vem
 * das props, como nos formulários de conversa. A caixa do consentimento começa
 * desmarcada: o texto é o da versão 2 (`newsletter.consent`). Sem frase de
 * apresentação: o próprio consentimento diz o que se recebe.
 */
export function NewsletterSignupForm({ className }: { className?: string }) {
    const t = useT();
    const url = useLocalizedUrl();
    const formId = useId();
    const { storefront } = usePage().props;
    const [done, setDone] = useState<string | null>(null);
    const id = (field: string) => `${formId}-${field}`;

    const { data, setData, post, processing, errors, reset, transform } =
        useForm<FormData>({
            email: '',
            consent: false,
            website: '',
            started: storefront?.form.started ?? '',
        });

    const fieldErrors = errors as Record<string, string | undefined>;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (processing) {
            return;
        }

        // O carimbo mais recente das props: um formulário aberto há mais de 2 h
        // recebe um novo com o erro.
        transform((current) => ({
            ...current,
            started: storefront?.form.started ?? current.started,
        }));
        post(url('/newsletter'), {
            preserveScroll: true,
            onSuccess: (page) => {
                const flash = page.flash as {
                    newsletter?: { signup_done: string };
                };

                if (flash.newsletter) {
                    setDone(flash.newsletter.signup_done);
                    reset('email', 'consent');
                }
            },
        });
    };

    if (done) {
        return (
            <div
                role="status"
                aria-live="polite"
                className={cn(
                    'flex items-start gap-2 text-sm text-muted-foreground',
                    className,
                )}
            >
                <CheckCircle2
                    aria-hidden="true"
                    className="mt-0.5 size-4 shrink-0 text-success"
                />
                <p>{done}</p>
            </div>
        );
    }

    return (
        <form
            onSubmit={submit}
            noValidate
            className={cn('@container relative flex flex-col gap-3', className)}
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

            {/* O email e o botão numa linha: o consentimento já diz o que se recebe. */}
            <div className="grid gap-1.5">
                <div className="flex flex-col gap-2 @[18rem]:flex-row">
                    <Label htmlFor={id('email')} className="sr-only">
                        {t('newsletter.signup_email')}
                    </Label>
                    <Input
                        id={id('email')}
                        type="email"
                        autoComplete="email"
                        maxLength={255}
                        required
                        placeholder={t('newsletter.signup_email')}
                        aria-invalid={errors.email ? true : undefined}
                        aria-describedby={
                            errors.email ? id('email-error') : undefined
                        }
                        className="h-11 min-w-0 @[18rem]:flex-1"
                        value={data.email}
                        onChange={(event) =>
                            setData('email', event.target.value)
                        }
                    />
                    <Button
                        type="submit"
                        size="lg"
                        className="h-11 w-fit shrink-0"
                        disabled={processing}
                    >
                        {processing && <Spinner aria-hidden="true" />}
                        {t('newsletter.signup_submit')}
                    </Button>
                </div>
                <InputError id={id('email-error')} message={errors.email} />
            </div>

            <div className="grid gap-1.5">
                <div className="flex items-start gap-3">
                    <Checkbox
                        id={id('consent')}
                        checked={data.consent}
                        onCheckedChange={(checked) =>
                            setData('consent', checked === true)
                        }
                        aria-invalid={errors.consent ? true : undefined}
                        aria-describedby={
                            errors.consent ? id('consent-error') : undefined
                        }
                        className="mt-0.5"
                    />
                    <Label
                        htmlFor={id('consent')}
                        className="text-xs leading-relaxed font-normal text-muted-foreground"
                    >
                        {t('newsletter.consent')}
                    </Label>
                </div>
                <InputError id={id('consent-error')} message={errors.consent} />
                <InputError message={fieldErrors.started} />
            </div>
        </form>
    );
}
