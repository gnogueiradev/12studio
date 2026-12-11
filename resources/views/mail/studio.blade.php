{{--
    O tema dos emails em Markdown (config mail.markdown.theme = studio). O
    Laravel usa esta view no lugar do `mail::themes.default` porque existe, e
    inlina o CSS no HTML (CssToInlineStyles).

    E o default.css do Laravel tal e qual, com as cores, a letra e os cantos do
    aspeto dos emails (App\Services\EmailAppearance::themeTokens). Com os
    valores de origem sai igual ao `default`, e o HTML dos emails tambem. So
    `{!! !!}` de valores ja limpos: hex #rrggbb, pilhas de letras da lista
    fechada e px; nada escrito por alguem chega aqui como texto.

    As cores verde e vermelha dos botoes de sucesso e de erro ficam fixas.
--}}
@php($look = app(\App\Services\EmailAppearance::class)->themeTokens())
/* Base */

body,
body *:not(html):not(style):not(br):not(tr):not(code) {
    box-sizing: border-box;
    font-family: {!! $look['font_stack'] !!};
    position: relative;
}

body {
    -webkit-text-size-adjust: none;
    background-color: {!! $look['card'] !!};
    color: {!! $look['text'] !!};
    height: 100%;
    line-height: 1.4;
    margin: 0;
    padding: 0;
    width: 100% !important;
}

p,
ul,
ol,
blockquote {
    line-height: 1.4;
    text-align: start;
}

a {
    color: {!! $look['link'] !!};
}

a img {
    border: none;
}

/* Typography */

h1 {
    color: {!! $look['heading'] !!};
    font-size: 18px;
    font-weight: bold;
    margin-top: 0;
    text-align: start;
}

h2 {
@if ($look['color_subheadings'])
    color: {!! $look['heading'] !!};
@endif
    font-size: 16px;
    font-weight: bold;
    margin-top: 0;
    text-align: start;
}

h3 {
@if ($look['color_subheadings'])
    color: {!! $look['heading'] !!};
@endif
    font-size: 14px;
    font-weight: bold;
    margin-top: 0;
    text-align: left;
}

p {
    font-size: 16px;
    line-height: 1.5em;
    margin-top: 0;
    text-align: left;
}

p.sub {
    font-size: 12px;
}

img {
    max-width: 100%;
}

/* Layout */

.wrapper {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 100%;
    background-color: {!! $look['background'] !!};
    margin: 0;
    padding: 0;
    width: 100%;
}

.content {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 100%;
    margin: 0;
    padding: 0;
    width: 100%;
}

/* Header */

.header {
    padding: 25px 0;
    text-align: center;
}

.header a {
    color: {!! $look['header_name'] !!};
    font-size: 19px;
    font-weight: bold;
    text-decoration: none;
}

/* Logo */

.logo {
    height: 75px;
    margin-top: 15px;
    margin-bottom: 10px;
    max-height: 75px;
    width: 75px;
}

/* Body */

.body {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 100%;
    background-color: {!! $look['background'] !!};
    border-bottom: 1px solid {!! $look['background'] !!};
    border-top: 1px solid {!! $look['background'] !!};
    margin: 0;
    padding: 0;
    width: 100%;
}

.inner-body {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 570px;
    background-color: {!! $look['card'] !!};
    border-color: {!! $look['border'] !!};
    border-radius: {!! $look['radius_card'] !!};
    border-width: 1px;
    box-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px -1px rgba(0, 0, 0, 0.1);
    margin: 0 auto;
    padding: 0;
    width: 570px;
}

.inner-body a {
    word-break: break-all;
}

/* Subcopy */

.subcopy {
    border-top: 1px solid {!! $look['border'] !!};
    margin-top: 25px;
    padding-top: 25px;
}

.subcopy p {
    font-size: 14px;
}

/* Footer */

.footer {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 570px;
    margin: 0 auto;
    padding: 0;
    text-align: center;
    width: 570px;
}

.footer p {
    color: {!! $look['muted'] !!};
    font-size: 12px;
    text-align: center;
}

.footer a {
    color: {!! $look['muted'] !!};
    text-decoration: underline;
}

/* Tables */

.table table {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 100%;
    margin: 30px auto;
    width: 100%;
}

.table th {
    border-bottom: 1px solid {!! $look['border'] !!};
    margin: 0;
    padding-bottom: 8px;
}

.table td {
    color: {!! $look['text'] !!};
    font-size: 15px;
    line-height: 18px;
    margin: 0;
    padding: 10px 0;
}

.content-cell {
    max-width: 100vw;
    padding: 32px;
}

/* Buttons */

.action {
    -premailer-cellpadding: 0;
    -premailer-cellspacing: 0;
    -premailer-width: 100%;
    margin: 30px auto;
    padding: 0;
    text-align: center;
    width: 100%;
    float: unset;
}

.button {
    -webkit-text-size-adjust: none;
    border-radius: {!! $look['radius_button'] !!};
    color: {!! $look['button_text_css'] !!};
    display: inline-block;
    overflow: hidden;
    text-decoration: none;
}

.button-blue,
.button-primary {
    background-color: {!! $look['button'] !!};
    border-bottom: 8px solid {!! $look['button'] !!};
    border-left: 18px solid {!! $look['button'] !!};
    border-right: 18px solid {!! $look['button'] !!};
    border-top: 8px solid {!! $look['button'] !!};
}

.button-green,
.button-success {
    background-color: #16a34a;
    border-bottom: 8px solid #16a34a;
    border-left: 18px solid #16a34a;
    border-right: 18px solid #16a34a;
    border-top: 8px solid #16a34a;
}

.button-red,
.button-error {
    background-color: #dc2626;
    border-bottom: 8px solid #dc2626;
    border-left: 18px solid #dc2626;
    border-right: 18px solid #dc2626;
    border-top: 8px solid #dc2626;
}

/* Panels */

.panel {
    border-left: {!! $look['button'] !!} solid 4px;
    margin: 21px 0;
}

.panel-content {
    background-color: {!! $look['panel_background'] !!};
    color: {!! $look['text'] !!};
    padding: 16px;
}

.panel-content p {
    color: {!! $look['text'] !!};
}

.panel-item {
    padding: 0;
}

.panel-item p:last-of-type {
    margin-bottom: 0;
    padding-bottom: 0;
}

/* Utilities */

.break-all {
    word-break: break-all;
}
