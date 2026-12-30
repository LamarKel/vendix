<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EstadoTrabajoImpresion;
use App\Enums\ModuloImpresion;
use App\Enums\TipoConexionImpresora;
use App\Exceptions\ImpresoraInvalidaException;
use App\Filament\Resources\ImpresoraResource\Pages\CreateImpresora;
use App\Filament\Resources\ImpresoraResource\Pages\ListImpresoras;
use App\Filament\Resources\TabletImpresionResource\Pages\ListTabletsImpresion;
use App\Filament\Resources\TrabajoImpresionResource\Pages\ListTrabajosImpresion;
use App\Models\Empresa;
use App\Models\Impresora;
use App\Models\TabletImpresion;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Services\Impresion\ColaImpresionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/** Impresión sin diálogo desde la app de la tablet: cola, API y pantallas. */
class ImpresionTabletTest extends TestCase
{
    use RefreshDatabase;

    private ColaImpresionService $cola;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->cola = app(ColaImpresionService::class);
    }

    private function impresora(?Empresa $empresa = null): Impresora
    {
        return Impresora::create(['empresa_id' => ($empresa ?? $this->empresaDefault)->id, 'nombre' => 'Caja', 'tipo_conexion' => TipoConexionImpresora::TABLET,
            'ip' => '192.168.1.50', 'puerto' => 9100, 'modulo' => ModuloImpresion::FACTURACION, 'predeterminada' => true]);
    }

    private function pedir(string $token, string $ruta = 'trabajos', array $datos = []): TestResponse
    {
        return $this->withToken($token)->post('/api/impresion/v1/'.$ruta, $datos);
    }

    public function test_la_tablet_recoge_el_papel_una_sola_vez_y_avisa_que_salio(): void
    {
        [$tablet, $token] = TabletImpresion::vincular($this->empresaDefault, 'Caja');
        $r = $this->cola->encolar($this->impresora(), "\x1b@Hola", 'Prueba', '/ticket');
        $this->assertSame(['tablet', false], [$r['modo'], $r['exito']], 'La tablet todavía no se ha conectado.');

        $trabajo = TrabajoImpresion::sole();
        [$id, $ip, $puerto, $nombre, $datos] = explode(' ', $this->pedir($token)->assertOk()->getContent());
        $this->assertSame([(string) $trabajo->id, '192.168.1.50', '9100', 'Caja', "\x1b@Hola"], [$id, $ip, $puerto, base64_decode($nombre), base64_decode($datos)]);
        $this->assertSame('', $this->pedir($token)->getContent(), 'Ya lo tiene: no se le da otra vez.');

        $this->pedir($token, "trabajos/{$id}", ['ok' => '1'])->assertOk();
        $this->assertSame(EstadoTrabajoImpresion::IMPRESO, $trabajo->fresh()->estado);
        $this->assertTrue($tablet->fresh()->conectada());
        $this->assertTrue($this->cola->encolar(Impresora::sole(), 'x', 'Otro', '')['exito']);
    }

    public function test_si_la_impresora_falla_reintenta_y_despues_vence(): void
    {
        [, $token] = TabletImpresion::vincular($this->empresaDefault, 'Caja');
        $this->cola->encolar($this->impresora(), 'x', 'Comanda', '');
        $trabajo = TrabajoImpresion::sole();

        $this->pedir($token);
        $this->pedir($token, "trabajos/{$trabajo->id}", ['ok' => '0', 'error' => 'se quedó sin papel.']);
        $this->assertSame([EstadoTrabajoImpresion::PENDIENTE, 1, 'se quedó sin papel.'], [$trabajo->fresh()->estado, $trabajo->fresh()->intentos, $trabajo->fresh()->error]);
        $this->assertSame('', $this->pedir($token)->getContent());

        $this->travel(6)->seconds();
        $this->assertNotSame('', $this->pedir($token)->getContent());

        // La app se cerró sin contestar: al minuto vuelve a la cola.
        $this->travel(61)->seconds();
        $this->assertNotSame('', $this->pedir($token)->getContent());

        // Una comanda vieja no sale de golpe cuando enciendan la impresora.
        $this->travel(20)->minutes();
        $this->assertSame('', $this->pedir($token)->getContent());
        $this->assertSame(EstadoTrabajoImpresion::VENCIDO, $trabajo->fresh()->estado);

        $this->cola->reimprimir($trabajo->fresh(), null);
        $this->assertNotSame('', $this->pedir($token)->getContent());
    }

    public function test_cada_empresa_solo_ve_lo_suyo(): void
    {
        $otra = Empresa::factory()->create();
        [, $ajeno] = TabletImpresion::vincular($otra, 'Ajena');
        [$tablet, $token] = TabletImpresion::vincular($this->empresaDefault, 'Mía');
        $this->cola->encolar($this->impresora(), 'secreto', 'Factura', '');
        $id = TrabajoImpresion::sole()->id;

        $this->assertSame('', $this->pedir($ajeno)->assertOk()->getContent());
        $this->pedir($ajeno, "trabajos/{$id}", ['ok' => '1']);
        $this->assertSame(EstadoTrabajoImpresion::PENDIENTE, TrabajoImpresion::sole()->estado);

        // La predeterminada de otra empresa no apaga la mía.
        $this->impresora($otra);
        $this->assertTrue(Impresora::withoutGlobalScopes()->where('empresa_id', $this->empresaDefault->id)->sole()->predeterminada);

        foreach (['', 'vxt_inventado'] as $malo) {
            $this->pedir($malo)->assertUnauthorized();
        }
        $tablet->update(['activa' => false]);
        $this->pedir($token)->assertUnauthorized();
        $otra->forceFill(['suscripcion_suspendida_en' => now()])->save();
        $this->pedir($ajeno)->assertUnauthorized();
    }

    public function test_solo_acepta_ip_de_la_red_del_local(): void
    {
        $this->actingAs($this->administrador());
        $datos = ['nombre' => 'Caja', 'tipo_conexion' => 'tablet', 'modulo' => 'facturacion', 'puerto' => 9100, 'ancho_papel' => '80'];
        Livewire::test(CreateImpresora::class)->fillForm([...$datos, 'ip' => '8.8.8.8'])->call('create')->assertHasFormErrors(['ip']);
        Livewire::test(CreateImpresora::class)->fillForm([...$datos, 'ip' => '192.168.0.20'])->call('create')->assertHasNoFormErrors();
        $this->assertTrue(Impresora::sole()->esDeTablet());

        $this->expectException(ImpresoraInvalidaException::class);
        Impresora::sole()->update(['ip' => '34.1.2.3']);
    }

    public function test_pantallas(): void
    {
        $this->actingAs($this->administrador());
        $impresora = $this->impresora();

        Livewire::test(ListImpresoras::class)->assertActionHidden('vincularTablet')
            ->callTableAction('probarImpresion', $impresora)->assertDispatched('imprimir-tablet');
        $trabajo = TrabajoImpresion::sole();
        $this->assertStringContainsString('Prueba de impresion', base64_decode($trabajo->datos));

        Livewire::withHeaders(['User-Agent' => 'Android VendixApp/1.0'])->test(ListImpresoras::class)
            ->callAction('vincularTablet', ['nombre' => 'Tablet de caja'])
            ->assertDispatched('vincular-tablet', fn (string $e, array $d) => TabletImpresion::porToken($d['token'])?->empresa_id === $this->empresaDefault->id);

        Livewire::test(ListTrabajosImpresion::class)->assertCanSeeTableRecords([$trabajo])
            ->assertTableActionHidden('reimprimir', $trabajo)->callTableAction('cancelar', $trabajo);
        $this->assertSame(EstadoTrabajoImpresion::CANCELADO, $trabajo->fresh()->estado);
        Livewire::test(ListTrabajosImpresion::class)->callTableAction('reimprimir', $trabajo->fresh());
        $this->assertSame(2, TrabajoImpresion::count());

        $tablet = TabletImpresion::sole();
        Livewire::test(ListTabletsImpresion::class)->assertSee('Sin conexión')->callTableAction('desvincular', $tablet);
        $this->assertFalse($tablet->fresh()->activa);
    }

    public function test_la_app_se_puede_bajar(): void
    {
        $this->get('/app')->assertOk()->assertHeader('Content-Type', 'application/vnd.android.package-archive');
    }

    private function administrador(): User
    {
        setPermissionsTeamId($this->empresaDefault->id);
        $u = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        $u->assignRole('Administrador');

        return $u;
    }
}
