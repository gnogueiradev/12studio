import { PlayCircle } from 'lucide-react';
import { useState } from 'react';
import { useCookieConsent } from '@/components/store/cookie-consent';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { StoreBlock } from '@/types/store';
import { deviceClasses } from './props';
import type { DeviceClasses } from './props';

type Data = { url: string };

const RATIOS: Record<string, DeviceClasses> = {
    '16:9': [
        'aspect-video max-w-none',
        'md:aspect-video md:max-w-none',
        'lg:aspect-video lg:max-w-none',
    ],
    '4:3': [
        'aspect-[4/3] max-w-none',
        'md:aspect-[4/3] md:max-w-none',
        'lg:aspect-[4/3] lg:max-w-none',
    ],
    '1:1': [
        'aspect-square max-w-none',
        'md:aspect-square md:max-w-none',
        'lg:aspect-square lg:max-w-none',
    ],
    '9:16': [
        'aspect-[9/16] max-w-sm',
        'md:aspect-[9/16] md:max-w-sm',
        'lg:aspect-[9/16] lg:max-w-sm',
    ],
};

/** Quem serve o vídeo: o servidor só guarda estes dois hosts. */
function providerOf(url: string): string {
    return url.includes('vimeo.com') ? 'Vimeo' : 'YouTube';
}

/**
 * O servidor só guarda endereços de embed do YouTube (sem cookies) e do
 * Vimeo (App\PageBuilder\VideoEmbed); o CSP só deixa emoldurar esses.
 *
 * Mesmo o YouTube "sem cookies" guarda dados no browser quando o vídeo
 * toca, e o Vimeo guarda cookies logo ao abrir: sem a categoria `media`
 * aceite no aviso de cookies, o iframe não carrega. Fica um cartão que
 * deixa ver só este vídeo ou permitir os vídeos de vez.
 */
export function VideoBlock({ block }: { block: StoreBlock }) {
    const data = block.data as Data;
    const t = useT();
    const consent = useCookieConsent();
    const [once, setOnce] = useState(false);
    const [busy, setBusy] = useState(false);

    if (!data.url) {
        return null;
    }

    const frame = cn(
        'mx-auto overflow-hidden rounded-lg bg-muted',
        deviceClasses(block, 'ratio', RATIOS, '16:9'),
    );

    if (!once && !consent.allows('media')) {
        const provider = providerOf(data.url);

        const allowAlways = async () => {
            setBusy(true);
            await consent.save(
                [
                    ...consent.state.categories.filter(
                        (category) => category !== 'media',
                    ),
                    'media',
                ],
                'video',
            );
            setBusy(false);
        };

        return (
            <div
                className={cn(
                    frame,
                    'flex flex-col items-center justify-center gap-4 overflow-y-auto p-6 text-center',
                )}
            >
                <PlayCircle
                    aria-hidden="true"
                    className="size-10 shrink-0 text-muted-foreground"
                />
                <p className="max-w-md text-sm text-muted-foreground">
                    {t('video.blocked', { provider })}
                </p>
                <div className="flex flex-wrap justify-center gap-2">
                    <Button onClick={() => setOnce(true)}>
                        {t('video.play_once')}
                    </Button>
                    <Button
                        variant="outline"
                        disabled={busy}
                        onClick={allowAlways}
                    >
                        {t('video.allow_always')}
                    </Button>
                </div>
            </div>
        );
    }

    return (
        <div className={frame}>
            <iframe
                src={data.url}
                title={t('video.title')}
                loading="lazy"
                allow="fullscreen; picture-in-picture"
                referrerPolicy="strict-origin-when-cross-origin"
                className="size-full border-0"
            />
        </div>
    );
}
