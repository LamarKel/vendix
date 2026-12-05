<?php

namespace Tests\Feature;

use App\Support\Respaldo\EstadoVps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RespaldoPuenteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['respaldo.modo' => 'respaldo', 'respaldo.nube_url' => 'https://vps.test', 'respaldo.token' => 'x']);
        Cache::flush();
    }

    public function test_con_internet_pasa_la_peticion_al_vps_y_adapta_urls_y_cookies(): void
    {
        Http::fake([
            'vps.test/*' => function (PeticionHttp $p) {
                if (str_ends_with($p->url(), '/up')) {
                    return Http::response('ok');
                }
                $this->assertSame('POST', $p->method());
                $this->assertSame('https://vps.test/admin/algo?x=1', $p->url());
                $this->assertSame('a=1', $p->body());
                $this->assertSame('1', $p->header('X-Vendix-Respaldo')[0]);

                return Http::response('<a href="https://vps.test/admin/productos">x</a>', 302, [
                    'Content-Type' => 'text/html',
                    'Location' => 'https://vps.test/admin/login',
                    'Set-Cookie' => 'vendix_session=abc; path=/; secure; httponly',
                ]);
            },
        ]);

        $r = $this->call('POST', 'http://caja.local/admin/algo?x=1', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'a=1');

        $r->assertStatus(302);
        $this->assertSame('http://caja.local/admin/login', $r->headers->get('Location'));
        $this->assertStringContainsString('http://caja.local/admin/productos', $r->getContent());
        $cookie = implode(';', $r->headers->all('set-cookie'));
        $this->assertStringContainsString('vendix_session=abc', $cookie);
        $this->assertStringNotContainsStringIgnoringCase('secure', $cookie);
    }

    public function test_sin_internet_atiende_el_respaldo_con_el_aviso(): void
    {
        Http::fake(['vps.test/*' => fn () => throw new ConnectionException('sin red')]);

        $this->get('/admin/login')->assertOk()->assertSee('Sin internet: trabajando en modo respaldo');
        $this->assertFalse(EstadoVps::enLinea());
    }

    public function test_si_el_vps_se_cae_en_medio_atiende_el_respaldo(): void
    {
        Http::fake([
            'vps.test/*' => fn (PeticionHttp $p) => str_ends_with($p->url(), '/up') ? Http::response('ok') : throw new ConnectionException('se cayó'),
        ]);

        $this->get('/admin/login')->assertOk()->assertSee('modo respaldo');
        $this->assertFalse(Cache::get('respaldo:vps_en_linea'));
    }

    public function test_el_estado_local_nunca_se_pasa_al_vps(): void
    {
        Http::fake(['vps.test/up' => Http::response('ok')]);

        $this->getJson('/respaldo-local/estado')->assertOk()->assertJson(['modo' => 'respaldo', 'en_linea' => true]);
        Http::assertNotSent(fn (PeticionHttp $p) => str_contains($p->url(), 'respaldo-local'));
    }

    public function test_en_la_nube_no_hace_nada(): void
    {
        config(['respaldo.modo' => 'nube']);
        Http::fake();

        $this->get('/admin/login')->assertOk()->assertDontSee('modo respaldo');
        Http::assertNothingSent();
    }
}
