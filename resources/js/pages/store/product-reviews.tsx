import { Head, useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';

type Product = { id: number; name: string; submitted: boolean };

export default function ProductReviewsPage({
    products,
    action,
}: {
    products: Product[];
    action: string;
}) {
    const t = useT();

    return (
        <main className="mx-auto w-full max-w-2xl space-y-5 px-4 py-10">
            <Head title={t('reviews.invite')} />
            <h1 className="text-2xl font-semibold">{t('reviews.invite')}</h1>
            {products.length === 0 && <p>{t('reviews.unavailable')}</p>}
            {products.map((product) => (
                <section
                    key={product.id}
                    className="space-y-3 rounded-lg border p-4"
                >
                    <h2 className="font-medium">{product.name}</h2>
                    {product.submitted ? (
                        <p
                            role="status"
                            className="text-sm text-muted-foreground"
                        >
                            {t('reviews.received')}
                        </p>
                    ) : (
                        <ReviewForm productId={product.id} action={action} />
                    )}
                </section>
            ))}
        </main>
    );
}

function ReviewForm({
    productId,
    action,
}: {
    productId: number;
    action: string;
}) {
    const t = useT();
    const form = useForm({ product_id: productId, rating: '', comment: '' });

    return (
        <form
            className="grid gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                form.post(action, {
                    preserveScroll: true,
                    errorBag: 'review-' + productId,
                });
            }}
        >
            <div className="grid w-fit gap-1">
                <Label htmlFor={'rating-' + productId}>
                    {t('reviews.rating')}
                </Label>
                <select
                    id={'rating-' + productId}
                    required
                    className="rounded-md border bg-background px-2 py-1.5 text-sm"
                    value={form.data.rating}
                    onChange={(event) =>
                        form.setData('rating', event.target.value)
                    }
                >
                    <option value="">{t('reviews.select')}</option>
                    {[1, 2, 3, 4, 5].map((rating) => (
                        <option key={rating} value={rating}>
                            {rating}/5
                        </option>
                    ))}
                </select>
            </div>
            <div className="grid gap-1">
                <Label htmlFor={'comment-' + productId}>
                    {t('reviews.comment')}
                </Label>
                <Textarea
                    id={'comment-' + productId}
                    maxLength={1500}
                    value={form.data.comment}
                    onChange={(event) =>
                        form.setData('comment', event.target.value)
                    }
                />
            </div>
            <InputError message={Object.values(form.errors)[0]} />
            <Button className="w-fit" type="submit" disabled={form.processing}>
                {t('reviews.submit')}
            </Button>
        </form>
    );
}
