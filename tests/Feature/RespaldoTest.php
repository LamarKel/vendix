<?php

namespace Tests\Feature;

use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoProducto;
use App\Models\BloqueNcfRespaldo;
use App\Models\Empresa;
use App\Models\NodoRespaldo;
use App\Models\Producto;
use App\Models\SecuenciaNcf;
use App\Services\Respaldo\ExportadorRespaldo;
use App\Services\Respaldo\ImportadorRespaldo;
use App\Services\Respaldo\ReservaNcfRespaldo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RespaldoTest extends TestCase
{
    use RefreshDatabase;

    private function producto(Empresa $empresa, string $nombre): Producto
    {
        return Producto::create(['empresa_id' => $empresa->id, 'codigo' => 'R-'.uniqid(), 'nombre' => $nombre,
            'tipo' => TipoProducto::PRODUCTO, 'costo' => 50, 'precio' => 100, 'tasa_itbis' => TasaItbis::DIECIOCHO,
            'controla_stock' => false, 'stock' => 0, 'activo' => true]);
    }

    private function secuencia(Empresa $empresa, int $actual = 10, int $hasta = 1000): SecuenciaNcf
    {
        return SecuenciaNcf::create(['empresa_id' => $empresa->id, 'tipo_comprobante' => TipoComprobante::FACTURA_CONSUMO,
            'prefijo' => 'E32', 'secuencia_desde' => 1, 'secuencia_actual' => $actual, 'secuencia_hasta' => $hasta,
            'vencimiento' => now()->addYear(), 'activa' => true]);
    }

    public function test_la_api_exige_el_token_de_un_nodo_activo(): void
    {
        $this->postJson('/api/respaldo/v1/datos')->assertStatus(401);

        [$nodo, $token] = NodoRespaldo::registrar($this->empresaDefault, 'Caja 1');
        $this->withToken('vxn_falso')->postJson('/api/respaldo/v1/datos')->assertStatus(401);
        $this->withToken($token)->getJson('/api/respaldo/v1/estado')->assertOk()->assertJsonPath('nodo.id', $nodo->id);

        $nodo->update(['activo' => false]);
        $this->withToken($token)->getJson('/api/respaldo/v1/estado')->assertStatus(401);
    }

    public function test_solo_baja_datos_de_su_empresa_sin_secretos_y_de_forma_incremental(): void
    {
        $otra = Empresa::factory()->create();
        $mio = $this->producto($this->empresaDefault, 'Arroz');
        $this->producto($otra, 'Ajeno');
        [, $token] = NodoRespaldo::registrar($this->empresaDefault, 'Caja 1');

        $r = $this->withToken($token)->postJson('/api/respaldo/v1/datos')->assertOk()->json();
        $nombres = collect($r['tablas']['productos']['filas'])->pluck('nombre');
        $this->assertTrue($nombres->contains('Arroz'));
        $this->assertFalse($nombres->contains('Ajeno'));
        $this->assertArrayNotHasKey('dgii_api_key', $r['tablas']['empresa_configuracion']['filas'][0]);
        $this->assertArrayNotHasKey('remember_token', $r['tablas']['users']['filas'][0] ?? ['x' => 1]);
        $this->assertSame([$this->empresaDefault->id], collect($r['tablas']['empresas']['filas'])->pluck('id')->all());

        $cursores = collect($r['tablas'])->map(fn ($t) => $t['cursor'])->all();
        $r2 = $this->withToken($token)->postJson('/api/respaldo/v1/datos', ['cursores' => $cursores])->json();
        $this->assertCount(0, $r2['tablas']['productos']['filas'], 'Sin cambios no debe bajar nada.');

        $this->travel(2)->seconds();
        $mio->update(['precio' => 120]);
        $r3 = $this->withToken($token)->postJson('/api/respaldo/v1/datos', ['cursores' => $cursores])->json();
        $this->assertSame([$mio->id], collect($r3['tablas']['productos']['filas'])->pluck('id')->all());
    }

    public function test_pagina_sin_perder_filas_con_la_misma_fecha(): void
    {
        $this->travelTo(now()->startOfMinute());
        foreach (range(1, 5) as $i) {
            $this->producto($this->empresaDefault, "P{$i}");
        }
        [$nodo] = NodoRespaldo::registrar($this->empresaDefault, 'Caja 1');

        $vistos = [];
        $cursores = [];
        do {
            $t = app(ExportadorRespaldo::class)->exportar($nodo, $cursores, 2)['productos'];
            $vistos = [...$vistos, ...collect($t['filas'])->pluck('id')->all()];
            $cursores['productos'] = $t['cursor'];
        } while ($t['mas']);

        $this->assertCount(5, array_unique($vistos));
    }

    public function test_reservar_ncf_aparta_un_bloque_y_avanza_la_secuencia_del_vps(): void
    {
        $sec = $this->secuencia($this->empresaDefault, 10, 300);
        [$nodo] = NodoRespaldo::registrar($this->empresaDefault, 'Caja 1');
        $servicio = app(ReservaNcfRespaldo::class);

        $b1 = $servicio->reservar($nodo, TipoComprobante::FACTURA_CONSUMO, 200);
        $this->assertSame([10, 209], [$b1->desde, $b1->hasta]);
        $this->assertSame(210, (int) $sec->fresh()->secuencia_actual);

        // Lo que queda (210-300) se reparte sin solaparse.
        $b2 = $servicio->reservar($nodo, TipoComprobante::FACTURA_CONSUMO, 200);
        $this->assertSame([210, 300], [$b2->desde, $b2->hasta]);

        $this->expectException(\RuntimeException::class);
        $servicio->reservar($nodo, TipoComprobante::FACTURA_CONSUMO, 10);
    }

    public function test_el_respaldo_copia_del_vps_y_aparta_ncf(): void
    {
        $producto = $this->producto($this->empresaDefault, 'Habichuelas');
        $this->secuencia($this->empresaDefault);
        [$nodo, $token] = NodoRespaldo::registrar($this->empresaDefault, 'Caja 1');

        config(['respaldo.modo' => 'respaldo', 'respaldo.nube_url' => 'https://vps.test', 'respaldo.token' => $token]);

        // Lo que el "VPS" tiene ahora (en el test, VPS y respaldo comparten la base).
        $delVps = app(ExportadorRespaldo::class)->exportar($nodo, [], 1000);

        Http::fake(function (PeticionHttp $peticion) use ($nodo, $delVps) {
            if (str_ends_with($peticion->url(), '/datos')) {
                return Http::response(['empresa_id' => $nodo->empresa_id, 'tablas' => $delVps]);
            }
            $bloque = app(ReservaNcfRespaldo::class)->reservar($nodo, TipoComprobante::from($peticion['tipo']), (int) $peticion['cantidad']);

            return Http::response(['bloque' => $bloque->only(['id', 'empresa_id', 'nodo_respaldo_id', 'tipo_comprobante', 'prefijo', 'desde', 'hasta', 'usado_hasta', 'vencimiento', 'estado', 'created_at', 'updated_at'])]);
        });

        // La copia local tiene un dato viejo: se corrige con lo del VPS.
        DB::table('productos')->where('id', $producto->id)->update(['nombre' => 'viejo']);

        $r = app(ImportadorRespaldo::class)->sincronizar();

        $this->assertSame('Habichuelas', DB::table('productos')->where('id', $producto->id)->value('nombre'));
        $this->assertGreaterThan(0, $r['filas']);
        $this->assertSame(1, $r['bloques']);
        $this->assertNotNull(DB::table('respaldo_cursores')->where('tabla', 'productos')->value('cursor'));
        $this->assertSame(200, BloqueNcfRespaldo::first()->disponibles());

        // Con NCF suficientes no pide otro bloque.
        $this->assertSame(0, app(ImportadorRespaldo::class)->asegurarBloquesNcf());
    }

    public function test_una_instalacion_en_la_nube_no_sincroniza(): void
    {
        $this->expectException(\RuntimeException::class);
        app(ImportadorRespaldo::class)->sincronizar();
    }
}
