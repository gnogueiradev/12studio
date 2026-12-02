import { Head, useForm } from '@inertiajs/react';
import { MailX, Save } from 'lucide-react';

import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useT } from '@/lib/i18n';

/**
 * O /email/preferencias/{subscription}, aberto a partir do rodapé dos emails
 * de marketing. Sem sessão: o endereço assinado (o `action`, que por isso não
 * passa pelo useLocalizedUrl) prova o email, que só aparece mascarado. Abrir
 * não muda nada; quem grava é o botão, e a confirmação aparece na própria
 * página.
 */
export default function NewsletterPreferences({
    action,
    email,
    topics,
    allTopics,
    status,
    saved,
}: {
    action: string;
    email: string;
    topics: string[];
    allTopics: string[];
    status: 'pending' | 'confirmed' | 'unsubscribed';
    saved: boolean;
}) {
    const t = useT();
    const form = useForm<{ topics: string[]; leave_all: boolean }>({
        topics,
        leave_all: false,
    });

    const toggle = (topic: string, checked: boolean) =>
        form.setData(
            'topics',
            allTopics.filter((item) =>
                item === topic ? checked : form.data.topics.includes(item),
            ),
        );

    const submit = (leaveAll: boolean) => {
        form.transform((data) => ({
            ...data,
            topics: leaveAll ? [] : data.topics,
            leave_all: leaveAll,
        }));
        form.post(action, {
            preserveScroll: true,
            onSuccess: () => {
                if (leaveAll) {
                    form.setData('topics', []);
                }
            },
        });
    };

    // Quem saiu (aqui ou antes) vê os temas desmarcados; escolher e guardar volta a inscrevê-lo.
    const unsubscribed = status === 'unsubscribed';

    return (
        <>
            <Head title={t('newsletter.preferences.title')}>
                <meta name="robots" content="noindex" />
            </Head>
            <div className="mx-auto flex w-full max-w-md flex-col gap-4 px-4 py-16">
                <h1 className="text-2xl font-semibold tracking-tight">
                    {t('newsletter.preferences.title')}
                </h1>
                {saved && (
                    <p role="status" className="text-foreground">
                        {unsubscribed
                            ? t('newsletter.preferences.left')
                            : t('newsletter.preferences.saved')}
                    </p>
                )}
                <form
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        submit(false);
                    }}
                >
                    <p className="text-muted-foreground">
                        {t('newsletter.preferences.intro', { email })}
                    </p>
                    <fieldset className="flex flex-col gap-3">
                        <legend className="mb-1 text-sm font-medium">
                            {t('newsletter.preferences.topics_legend')}
                        </legend>
                        {allTopics.map((topic) => (
                            <div key={topic} className="flex items-start gap-3">
                                <Checkbox
                                    id={`topic-${topic}`}
                                    checked={form.data.topics.includes(topic)}
                                    onCheckedChange={(checked) =>
                                        toggle(topic, checked === true)
                                    }
                                    className="mt-0.5"
                                />
                                <Label
                                    htmlFor={`topic-${topic}`}
                                    className="text-sm leading-relaxed font-normal"
                                >
                                    {t(
                                        `newsletter.preferences.topics.${topic}`,
                                    )}
                                </Label>
                            </div>
                        ))}
                    </fieldset>
                    {form.data.topics.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            {t('newsletter.preferences.none_hint')}
                        </p>
                    )}
                    <Button
                        type="submit"
                        disabled={form.processing}
                        className="self-start"
                    >
                        {form.processing ? (
                            <Spinner />
                        ) : (
                            <Save aria-hidden="true" />
                        )}
                        {t('newsletter.preferences.save')}
                    </Button>
                </form>
                <div className="flex flex-col gap-2 border-t pt-4">
                    <p className="text-sm text-muted-foreground">
                        {t('newsletter.preferences.leave_all_hint')}
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={form.processing}
                        onClick={() => submit(true)}
                        className="self-start"
                    >
                        <MailX aria-hidden="true" />
                        {t('newsletter.preferences.leave_all')}
                    </Button>
                </div>
            </div>
        </>
    );
}
