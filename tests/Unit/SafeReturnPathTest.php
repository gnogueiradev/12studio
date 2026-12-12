<?php

namespace Tests\Unit;

use App\Support\SafeReturnPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * O caminho de volta depois de entrar: so um caminho da propria loja. Tudo o
 * que possa levar a outro dominio, ao backoffice ou a paginas de entrada e
 * ignorado, e a pessoa vai para a conta.
 */
class SafeReturnPathTest extends TestCase
{
    /** @return array<string, array{string|null, string|null}> */
    public static function paths(): array
    {
        return [
            'checkout' => ['/checkout', '/checkout'],
            'checkout in english' => ['/en/checkout', '/en/checkout'],
            'with a query' => ['/produtos/x?cor=azul', '/produtos/x?cor=azul'],
            'protocol-relative' => ['//evil.com', null],
            'backslash after the slash' => ['/\\evil.com', null],
            'backslash inside' => ['/a\\b', null],
            'absolute url' => ['https://evil.com', null],
            'colon inside' => ['/a:b', null],
            'admin' => ['/admin', null],
            'admin below' => ['/admin/orders', null],
            'login' => ['/login', null],
            'entrar' => ['/entrar', null],
            'entrar in english' => ['/en/entrar', null],
            'entrar with a token' => ['/entrar/abc', null],
            'registration' => ['/criar-conta', null],
            'registration link in spanish' => ['/es/criar-conta/abc', null],
            'logout' => ['/conta/sair', null],
            'logout in french' => ['/fr/conta/sair', null],
            'javascript' => ['javascript:x', null],
            'no leading slash' => ['produtos', null],
            'a newline' => ["/a\nb", null],
            'empty' => ['', null],
            'null' => [null, null],
            'too long' => ['/'.str_repeat('a', 255), null],
            'a path that only starts like admin' => ['/administracao', '/administracao'],
        ];
    }

    #[DataProvider('paths')]
    public function test_it_accepts_only_a_path_of_the_shop(?string $path, ?string $expected): void
    {
        $this->assertSame($expected, SafeReturnPath::from($path));
    }

    public function test_it_accepts_exactly_255_characters(): void
    {
        $path = '/'.str_repeat('a', 254);

        $this->assertSame($path, SafeReturnPath::from($path));
    }
}
