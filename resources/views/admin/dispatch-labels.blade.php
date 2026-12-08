<!doctype html>
<html lang="pt-PT">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Etiquetas de morada</title>
    <style>
        body { margin: 8mm; color: #151515; font: 14px system-ui, sans-serif; }
        main { display: grid; grid-template-columns: repeat(auto-fit, minmax(80mm, 1fr)); gap: 5mm; }
        article { border: 1px solid #444; padding: 5mm; min-height: 36mm; break-inside: avoid; overflow-wrap: anywhere; }
        h1 { font-size: 19px; } p { margin: 2mm 0; }
        @media print { header { display: none; } main { grid-template-columns: repeat(2, 1fr); } }
    </style>
</head>
<body>
    <header>
        <h1>Etiquetas de morada</h1>
        <p>Usa a opção Imprimir do navegador. Estas etiquetas identificam o destinatário.</p>
    </header>
    <main>
        @foreach ($orders as $order)
            @php($address = $order->shipping_address ?? [])
            <article>
                <p>{{ $order->order_number }}</p>
                <strong>{{ $address['name'] ?? $order->customer_name }}</strong>
                <p>{{ $address['line1'] ?? '' }}</p>
                @if (filled($address['line2'] ?? null))
                    <p>{{ $address['line2'] }}</p>
                @endif
                <p>{{ $address['postalCode'] ?? $address['postal_code'] ?? '' }} {{ $address['city'] ?? '' }}</p>
                <p>{{ $address['country'] ?? '' }}</p>
            </article>
        @endforeach
    </main>
</body>
</html>
