<?php

namespace Tests\Unit;

use App\Models\User;
use Tests\TestCase;

/**
 * A conta criada numa compra sem sessao nasce com a parte do email antes do @
 * como nome. Nao e um nome: o /finalizar e o /conta mostram o campo vazio, e o
 * cliente escreve o seu (verificacao de 2026-11-30).
 */
class UserGivenNameTest extends TestCase
{
    public function test_the_part_of_the_email_before_the_at_is_not_a_name(): void
    {
        $this->assertSame('', (new User(['name' => 'ana.silva82', 'email' => 'ana.silva82@example.com']))->givenName());
    }

    public function test_a_name_the_customer_wrote_stays(): void
    {
        $this->assertSame('Ana Silva', (new User(['name' => 'Ana Silva', 'email' => 'ana.silva82@example.com']))->givenName());
        $this->assertSame('ana', (new User(['name' => 'ana', 'email' => 'ana.silva@example.com']))->givenName());
    }
}
