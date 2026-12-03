{{--
    A proposta do template_save (MCP), por gravar. O email vai num iframe
    `sandbox="allow-same-origin"`, como no editor: sem scripts, nada no email
    corre; sem a origem, o `img-src 'self'` do CSP nao reconhecia o site e as
    imagens (logotipo, fotos) apareciam partidas so aqui. A faixa diz o que e.
    Tudo escapado: o `srcdoc` leva o HTML do email como texto de um atributo.
--}}
<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Proposta por gravar — {{ $name }}</title>
    <style>
        html, body { margin: 0; height: 100%; background: #f4f4f5; color: #18181b; font-family: system-ui, -apple-system, 'Segoe UI', sans-serif; }
        body { display: flex; flex-direction: column; }
        .proposal-banner { margin: 0; padding: 12px 16px; background: #fef3c7; border-bottom: 1px solid #f59e0b; font-size: 14px; line-height: 1.4; }
        .proposal-frame { flex: 1; display: block; width: 100%; max-width: 640px; margin: 16px auto; border: 1px solid #d4d4d8; border-radius: 6px; background: #fff; }
    </style>
</head>
<body>
    <p class="proposal-banner" role="status">Proposta por gravar — {{ $name }} · {{ $language }} · Assunto: {{ $subject }}</p>
    <iframe class="proposal-frame" title="Email proposto" sandbox="allow-same-origin" srcdoc="{{ $html }}"></iframe>
</body>
</html>
