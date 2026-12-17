<?php

namespace Tests\Feature;

use App\Enums\EstadoSuscripcion;
use App\Exceptions\LicenciaSoloLecturaException;
use App\Http\Middleware\VerificarLicencia;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\User;
use App\Services\SuscripcionService;
use App\Support\LicenciaSoloLectura;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SuscripcionTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private SuscripcionService $servicio;

    protected function setUp(): void
    {
        parent::setUp();

        config(['license.enabled' => false, 'suscripciones.dias_aviso' => 5, 'suscripciones.dias_gracia' => 3]);
        Carbon::setTestNow('2026-12-17 10:00:00');

        $this->empresa = Empresa::create(['razon_social' => 'Boutique Cobro', 'rnc' => '131888777']);
        $this->servicio = app(SuscripcionService::class);
        Filament::setTenant($this->empresa, isQuiet: true);
    }

    protected function tearDown(): void
    {
        app(LicenciaSoloLectura::class)->desactivar();
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function vence(?string $fecha): void
    {
        $this->empresa->forceFill(['suscripcion_vence_en' => $fecha])->save();
    }

    private function requestLivewire(string $metodo): Request
    {
        $request = Request::create('/livewire/update', 'POST', [
            'components' => [[
                'snapshot' => json_encode(['memo' => ['name' => 'app.filament.pages.punto-de-venta']]),
                'calls' => [['method' => $metodo, 'params' => []]],
            ]],
        ]);
        $request->headers->set('X-Livewire', 'true');
        $request->setUserResolver(fn () => User::factory()->make(['es_super_admin' => false]));

        return $request;
    }

    public function test_estado_segun_la_fecha_de_vencimiento(): void
    {
        $this->assertSame(EstadoSuscripcion::SIN_CONTROL, $this->servicio->estado($this->empresa));

        $casos = [
            '2027-01-17' => EstadoSuscripcion::AL_DIA,
            '2026-12-22' => EstadoSuscripcion::POR_VENCER,
            '2026-12-17' => EstadoSuscripcion::POR_VENCER,
            '2026-12-16' => EstadoSuscripcion::EN_GRACIA,
            '2026-12-14' => EstadoSuscripcion::EN_GRACIA,
            '2026-12-13' => EstadoSuscripcion::VENCIDA,
        ];

        foreach ($casos as $fecha => $esperado) {
            $this->vence($fecha);
            $this->assertSame($esperado, $this->servicio->estado($this->empresa->fresh()), $fecha);
        }

        $this->servicio->suspender($this->empresa, 'Falta de pago');
        $this->assertSame(EstadoSuscripcion::SUSPENDIDA, $this->servicio->estado($this->empresa->fresh()));
    }

    public function test_el_pago_corre_el_vencimiento_desde_la_fecha_anterior_y_reactiva(): void
    {
        $this->empresa->forceFill(['suscripcion_vence_en' => '2026-12-10', 'suscripcion_precio' => '1500'])->save();
        $this->servicio->suspender($this->empresa, 'Falta de pago');

        $pago = $this->servicio->registrarPago($this->empresa, 2);

        $this->empresa->refresh();
        $this->assertSame('2027-02-10', $this->empresa->suscripcion_vence_en->toDateString());
        $this->assertNull($this->empresa->suscripcion_suspendida_en);
        $this->assertSame('3000.00', (string) $pago->monto);
        $this->assertSame(EstadoSuscripcion::AL_DIA, $this->servicio->estado($this->empresa));
    }

    public function test_si_llevaba_mas_de_un_mes_vencida_el_pago_arranca_hoy(): void
    {
        $this->vence('2026-09-01');

        $this->servicio->registrarPago($this->empresa, 1, '1500');

        $this->assertSame('2027-01-17', $this->empresa->fresh()->suscripcion_vence_en->toDateString());
    }

    public function test_vencida_pasada_la_gracia_queda_en_solo_lectura(): void
    {
        $this->vence('2026-12-01');

        try {
            app(VerificarLicencia::class)->handle($this->requestLivewire('cobrar'), function () {
                Categoria::create(['empresa_id' => $this->empresa->id, 'nombre' => 'No', 'activo' => true]);

                return new Response;
            });
            $this->fail('La venta debió quedar bloqueada.');
        } catch (LicenciaSoloLecturaException) {
            $this->assertSame(0, Categoria::where('empresa_id', $this->empresa->id)->count());
        }
    }

    public function test_en_gracia_todo_sigue_funcionando(): void
    {
        $this->vence('2026-12-15');

        $respuesta = app(VerificarLicencia::class)->handle($this->requestLivewire('cobrar'), function () {
            Categoria::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Sí', 'activo' => true]);

            return new Response('ok');
        });

        $this->assertSame(200, $respuesta->getStatusCode());
        $this->assertSame(1, Categoria::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_suspendida_no_deja_ni_navegar(): void
    {
        $this->servicio->suspender($this->empresa, 'Falta de pago');
        $this->empresa->refresh();
        Filament::setTenant($this->empresa, isQuiet: true);

        $this->expectException(HttpException::class);
        app(VerificarLicencia::class)->handle($this->requestLivewire('gotoPage'), fn () => $this->fail('No debió llegar al componente.'));
    }

    public function test_el_super_admin_entra_aunque_este_suspendida(): void
    {
        $this->servicio->suspender($this->empresa, 'Falta de pago');
        Filament::setTenant($this->empresa->fresh(), isQuiet: true);

        $request = $this->requestLivewire('gotoPage');
        $request->setUserResolver(fn () => User::factory()->make(['es_super_admin' => true]));

        $respuesta = app(VerificarLicencia::class)->handle($request, fn () => new Response('ok'));

        $this->assertSame(200, $respuesta->getStatusCode());
    }

    public function test_el_nodo_de_respaldo_de_una_empresa_suspendida_no_se_autentica(): void
    {
        [, $token] = \App\Models\NodoRespaldo::registrar($this->empresa, 'Caja 1');
        $this->servicio->suspender($this->empresa, 'Falta de pago');

        $this->getJson('/api/respaldo/v1/estado', ['Authorization' => 'Bearer '.$token])->assertStatus(401);
    }
}
