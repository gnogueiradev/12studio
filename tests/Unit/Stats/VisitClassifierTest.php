<?php

namespace Tests\Unit\Stats;

use App\Http\Middleware\CloudflareClientIp;
use App\Stats\VisitClassifier;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VisitClassifierTest extends TestCase
{
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private const IPAD = 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private const ANDROID_PHONE = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36';

    private const ANDROID_TABLET = 'Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

    /**
     * @return array<string, array{0: ?string, 1: bool}>
     */
    public static function userAgents(): array
    {
        return [
            'vazio' => ['', true],
            'nulo' => [null, true],
            'so espacos' => ['   ', true],
            'googlebot' => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', true],
            'bingbot' => ['Mozilla/5.0 (compatible; bingbot/2.0)', true],
            'crawler' => ['SomeCrawler/1.0', true],
            'spider' => ['Baiduspider/2.0', true],
            'slurp' => ['Mozilla/5.0 (compatible; Yahoo! Slurp)', true],
            'headless' => ['Mozilla/5.0 HeadlessChrome/120.0', true],
            'lighthouse' => ['Mozilla/5.0 Chrome-Lighthouse', true],
            'preview' => ['Slack-ImgProxy link preview', true],
            'facebook' => ['facebookexternalhit/1.1', true],
            'curl' => ['curl/8.4.0', true],
            'wget' => ['Wget/1.21', true],
            'python' => ['python-requests/2.31', true],
            'monitor' => ['UptimeMonitor/1.0', true],
            'maiusculas' => ['GOOGLEBOT', true],
            'chrome' => [self::CHROME, false],
            'iphone' => [self::IPHONE, false],
        ];
    }

    #[DataProvider('userAgents')]
    public function test_distingue_robos_de_pessoas(?string $userAgent, bool $expected): void
    {
        $this->assertSame($expected, (new VisitClassifier)->isBot($userAgent));
    }

    /**
     * @return array<string, array{0: ?string, 1: string}>
     */
    public static function devices(): array
    {
        return [
            'chrome no computador' => [self::CHROME, 'desktop'],
            'iphone' => [self::IPHONE, 'mobile'],
            'ipad' => [self::IPAD, 'tablet'],
            'telemovel android' => [self::ANDROID_PHONE, 'mobile'],
            'tablet android' => [self::ANDROID_TABLET, 'tablet'],
            'vazio' => ['', 'desktop'],
            'nulo' => [null, 'desktop'],
        ];
    }

    #[DataProvider('devices')]
    public function test_classifica_o_aparelho(?string $userAgent, string $expected): void
    {
        $this->assertSame($expected, (new VisitClassifier)->device($userAgent));
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string, 2: string}>
     */
    public static function sources(): array
    {
        return [
            'utm tem prioridade' => ['https://www.google.com/', 'Newsletter Dez', 'utm:newsletter-dez'],
            'utm sem referrer' => [null, 'Newsletter Dez', 'utm:newsletter-dez'],
            'utm cortado a 40' => [null, str_repeat('a', 80), 'utm:'.str_repeat('a', 40)],
            'utm cortado num hifen nao acaba em hifen' => [null, str_repeat('a', 39).' bbb', 'utm:'.str_repeat('a', 39)],
            'regresso do login do google e direto' => ['https://accounts.google.com/', null, 'direct'],
            'regresso do checkout do stripe e direto' => ['https://checkout.stripe.com/c/pay/cs_test_x', null, 'direct'],
            'stripe.com e direto' => ['https://stripe.com/', null, 'direct'],
            'dominio parecido com stripe nao conta' => ['https://notstripe.com/', null, 'other'],
            'utm so simbolos cai para o referrer' => ['https://www.bing.com/search?q=x', '!!!', 'bing'],
            'utm vazio cai para o referrer' => ['https://www.bing.com/', '', 'bing'],
            'sem referrer' => [null, null, 'direct'],
            'referrer vazio' => ['', null, 'direct'],
            'o proprio dominio' => ['https://twelvestudio.pt/produtos', null, 'direct'],
            'o proprio dominio com www' => ['https://www.twelvestudio.pt/', null, 'direct'],
            'google' => ['https://www.google.com/', null, 'google'],
            'google.pt' => ['https://www.google.pt/search?q=vaso', null, 'google'],
            'google.co.uk' => ['https://www.google.co.uk/', null, 'google'],
            'bing' => ['https://www.bing.com/', null, 'bing'],
            'duckduckgo' => ['https://duckduckgo.com/', null, 'duckduckgo'],
            'instagram l.' => ['https://l.instagram.com/?u=x', null, 'instagram'],
            'instagram' => ['https://www.instagram.com/', null, 'instagram'],
            'facebook lm.' => ['https://lm.facebook.com/l.php?u=x', null, 'facebook'],
            'facebook m.' => ['https://m.facebook.com/', null, 'facebook'],
            'etsy' => ['https://www.etsy.com/shop/x', null, 'etsy'],
            'pinterest' => ['https://www.pinterest.com/pin/1', null, 'pinterest'],
            'pinterest.pt' => ['https://pt.pinterest.com/', null, 'pinterest'],
            'tiktok' => ['https://www.tiktok.com/@x', null, 'tiktok'],
            'gmail' => ['https://mail.google.com/mail/u/0/', null, 'email'],
            'outlook live' => ['https://outlook.live.com/mail/', null, 'email'],
            'outlook office' => ['https://outlook.office.com/mail/', null, 'email'],
            'yahoo mail' => ['https://mail.yahoo.com/', null, 'email'],
            'sapo mail' => ['https://mail.sapo.pt/', null, 'email'],
            'outro site' => ['https://blog.exemplo.pt/artigo', null, 'other'],
            'dominio parecido nao conta' => ['https://notgoogle.com/', null, 'other'],
            'dominio com google no meio nao conta' => ['https://google.com.evil.example/', null, 'other'],
            'lixo' => ['isto nao e um url', null, 'other'],
            'app gmail' => ['android-app://com.google.android.gm', null, 'email'],
            'app google' => ['android-app://com.google.android.googlequicksearchbox', null, 'google'],
            'app instagram' => ['android-app://com.instagram.android', null, 'instagram'],
            'app facebook' => ['android-app://com.facebook.katana', null, 'facebook'],
            'app messenger' => ['android-app://com.facebook.orca', null, 'facebook'],
            'app pinterest' => ['android-app://com.pinterest', null, 'pinterest'],
            'app desconhecida' => ['android-app://com.exemplo.app', null, 'other'],
        ];
    }

    #[DataProvider('sources')]
    public function test_classifica_a_origem(?string $referrer, ?string $utm, string $expected): void
    {
        $this->assertSame($expected, (new VisitClassifier)->source($referrer, $utm, 'twelvestudio.pt'));
    }

    public function test_a_origem_com_www_no_dominio_proprio_tambem_e_direta(): void
    {
        $this->assertSame('direct', (new VisitClassifier)->source('https://twelvestudio.pt/', null, 'www.twelvestudio.pt'));
    }

    public function test_o_pais_so_conta_com_a_cloudflare_confirmada(): void
    {
        $classifier = new VisitClassifier;

        $trusted = Request::create('/', 'GET', [], [], [], ['HTTP_CF_IPCOUNTRY' => 'pt']);
        $trusted->attributes->set(CloudflareClientIp::TRUSTED, true);
        $this->assertSame('PT', $classifier->country($trusted));

        $untrusted = Request::create('/', 'GET', [], [], [], ['HTTP_CF_IPCOUNTRY' => 'PT']);
        $this->assertSame('XX', $classifier->country($untrusted));
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function badCountries(): array
    {
        return [
            'ausente' => [null],
            'vazio' => [''],
            'uma letra' => ['P'],
            'tres letras' => ['PRT'],
            'numeros' => ['12'],
            'injecao' => ['P<'],
        ];
    }

    #[DataProvider('badCountries')]
    public function test_um_pais_invalido_vira_xx_mesmo_confirmado(?string $header): void
    {
        $server = $header === null ? [] : ['HTTP_CF_IPCOUNTRY' => $header];
        $request = Request::create('/', 'GET', [], [], [], $server);
        $request->attributes->set(CloudflareClientIp::TRUSTED, true);

        $this->assertSame('XX', (new VisitClassifier)->country($request));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function pages(): array
    {
        return [
            'inicio' => ['/', '/', 'home'],
            'inicio sem barra' => ['', '/', 'home'],
            'inicio em ingles' => ['/en', '/', 'home'],
            'inicio em ingles com barra' => ['/en/', '/', 'home'],
            'produto com idioma, query e fragmento' => ['/en/produtos/vaso?utm_source=ig#x', '/produtos/vaso', 'product'],
            'produto em espanhol' => ['/es/produtos/vaso', '/produtos/vaso', 'product'],
            'produto em frances' => ['/fr/produtos/vaso', '/produtos/vaso', 'product'],
            'produto' => ['/produtos/vaso-grande', '/produtos/vaso-grande', 'product'],
            'catalogo' => ['/produtos', '/produtos', 'catalog'],
            'catalogo com barra final' => ['/produtos/', '/produtos', 'catalog'],
            'catalogo com query' => ['/produtos?page=2', '/produtos', 'catalog'],
            'categoria' => ['/categoria/vasos', '/categoria/vasos', 'category'],
            'carrinho' => ['/carrinho', '/carrinho', 'cart'],
            'carrinho em ingles' => ['/en/carrinho', '/carrinho', 'cart'],
            'carrinho subpagina' => ['/carrinho/itens', '/carrinho/*', 'cart'],
            'carrinho remover' => ['/carrinho/itens/5/remover', '/carrinho/*', 'cart'],
            'finalizar' => ['/finalizar', '/finalizar', 'checkout'],
            'finalizar subpagina' => ['/finalizar/pagar', '/finalizar/*', 'checkout'],
            'conta' => ['/conta', '/conta', 'account'],
            'encomenda da conta' => ['/conta/encomendas/x', '/conta/*', 'account'],
            'entrar com token' => ['/entrar/abc123tokensecreto', '/entrar/*', 'account'],
            'compra com token e idioma' => ['/en/compra/abc123tokensecreto', '/compra/*', 'other'],
            'pagina legal' => ['/termos', '/termos', 'other'],
            'produto com subcaminho' => ['/produtos/vaso/extra', '/produtos/*', 'product'],
            'entrar' => ['/entrar', '/entrar', 'account'],
            'criar conta' => ['/criar-conta', '/criar-conta', 'account'],
            'pagina legal privacidade' => ['/privacidade', '/privacidade', 'other'],
            'prefixo que nao e idioma' => ['/xx/produtos/vaso', '/xx/*', 'other'],
            'idioma por omissao nao e prefixo' => ['/pt/produtos/vaso', '/pt/*', 'other'],
            'prefixo colado ao resto nao conta' => ['/english', '/english', 'other'],
            'barras repetidas' => ['//produtos//vaso/', '/produtos/vaso', 'product'],
            'maiusculas' => ['/Produtos/Vaso', '/produtos/vaso', 'product'],
        ];
    }

    #[DataProvider('pages')]
    public function test_normaliza_a_pagina(string $path, string $expectedPath, string $expectedKind): void
    {
        $this->assertSame(
            ['path' => $expectedPath, 'kind' => $expectedKind],
            (new VisitClassifier)->page($path),
        );
    }

    public function test_o_caminho_nunca_passa_de_120_caracteres(): void
    {
        $page = (new VisitClassifier)->page('/produtos/'.str_repeat('a', 500));

        $this->assertSame(120, mb_strlen($page['path']));
        $this->assertSame('product', $page['kind']);
    }
}
