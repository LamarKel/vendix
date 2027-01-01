<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\ConfigurarRespaldoCommand;
use App\Filament\Widgets\RespaldoWidget;
use App\Models\User;
use App\Services\RespaldoNubeService;
use App\Support\AlmacenS3;
use App\Support\ArchivoEnv;
use App\Support\CifradoArchivo;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** Copia cifrada del respaldo en un almacenamiento S3 (Cloudflare R2), con uno de mentira en memoria. */
class RespaldoNubeTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    /** @var array<string, string> */
    private array $bucket = [];

    private int $falla = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/vdx-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir);
        config(['instalacion.respaldo.directorio' => $this->dir, 'instalacion.respaldo.nube' => ['endpoint' => 'https://cuenta.r2.cloudflarestorage.com', 'region' => 'auto',
            'bucket' => 'respaldos', 'llave' => 'LLAVE', 'secreto' => 'SECRETO', 'carpeta' => 'vendix', 'retencion_dias' => 30, 'clave' => CifradoArchivo::claveNueva()]]);

        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            if ($this->falla) {
                return Http::response('', $this->falla);
            }
            $clave = rawurldecode(ltrim(substr((string) parse_url($r->url(), PHP_URL_PATH), strlen('/respaldos')), '/'));
            if ($r->method() === 'PUT') {
                $this->bucket[$clave] = $r->body();
            } elseif ($r->method() === 'DELETE') {
                unset($this->bucket[$clave]);
            } elseif ($clave !== '') {
                return isset($this->bucket[$clave]) ? Http::response($this->bucket[$clave]) : Http::response('', 404);
            } else {
                $xml = implode('', array_map(fn ($k, $v) => "<Contents><Key>{$k}</Key><Size>".strlen($v).'</Size></Contents>', array_keys($this->bucket), $this->bucket));

                return Http::response("<?xml version=\"1.0\"?><ListBucketResult><IsTruncated>false</IsTruncated>{$xml}</ListBucketResult>");
            }

            return Http::response('');
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function archivo(string $nombre, string $texto): string
    {
        file_put_contents($ruta = $this->dir.'/'.$nombre, $texto);

        return $ruta;
    }

    public function test_la_firma_es_la_misma_que_calcula_la_libreria_de_amazon(): void
    {
        // Valores sacados de botocore (S3SigV4Auth) con estos mismos datos.
        $s3 = new AlmacenS3('https://cuenta.r2.cloudflarestorage.com', 'mi-bucket', 'LLAVE', 'SECRETO/+x');
        $momento = CarbonImmutable::parse('2027-01-01 19:00:00', 'UTC');
        $hash = str_repeat('a', 64);

        $this->assertStringEndsWith('ccc88747f48ea1eb56c65b62f9324469cf158c2cf2613080c934fbb41ac42032', $s3->firmar('PUT', '/mi-bucket/prueba.kemenu.app/erp-1.dump', [], $hash, $momento)['Authorization']);
        $this->assertStringEndsWith('1ca2412ae4c2dcd57edbada3ca443088b97424919f2bf9ce381beab6f57e8899',
            $s3->firmar('GET', '/mi-bucket', ['prefix' => 'prueba.kemenu.app/', 'list-type' => '2', 'continuation-token' => 'ab/c=='], $hash, $momento)['Authorization']);
    }

    public function test_cifra_y_abre_y_no_acepta_otra_clave_ni_un_archivo_danado(): void
    {
        $clave = CifradoArchivo::claveNueva();

        foreach ([0, 10, 1048576, 1048577, 3000000] as $largo) {
            $original = $this->archivo('a', $largo === 0 ? '' : random_bytes($largo));
            CifradoArchivo::cifrar($original, $this->dir.'/b', $clave);
            CifradoArchivo::descifrar($this->dir.'/b', $this->dir.'/c', $clave);
            $this->assertSame(hash_file('sha256', $original), hash_file('sha256', $this->dir.'/c'), "{$largo} bytes");
        }

        $bueno = file_get_contents($this->dir.'/b');
        $cambiado = $bueno;
        $cambiado[2000000] = chr(ord($cambiado[2000000]) ^ 1);

        foreach (['cortado' => substr($bueno, 0, 2000000), 'sin el final' => substr($bueno, 0, 10 + 24 + 1048593), 'cambiado' => $cambiado, 'sobra' => $bueno.'x', 'otra cosa' => 'hola'] as $caso => $contenido) {
            try {
                CifradoArchivo::descifrar($this->archivo('malo', $contenido), $this->dir.'/d', $clave);
                $this->fail("Abrió un archivo {$caso}.");
            } catch (RuntimeException) {
                $this->assertFileDoesNotExist($this->dir.'/d', $caso);
            }
        }

        $this->expectExceptionMessage('La clave del respaldo no es la correcta');
        CifradoArchivo::descifrar($this->dir.'/b', $this->dir.'/d', CifradoArchivo::claveNueva());
    }

    public function test_sube_cifrado_y_se_puede_bajar_de_vuelta(): void
    {
        $nube = app(RespaldoNubeService::class);
        $nube->subir([$this->archivo('erp-20270101-043000.dump', 'ventas del cliente'), $this->archivo('erp-20270101-043000-archivos.zip', 'APP_KEY')]);

        $this->assertSame(['vendix/erp-20270101-043000-archivos.zip.cifrado', 'vendix/erp-20270101-043000.dump.cifrado'], array_keys($this->bucket), 'El volcado sube de último.');
        $this->assertStringNotContainsString('ventas del cliente', implode('', $this->bucket));
        $this->assertSame([], glob($this->dir.'/*.cifrado'));
        $this->assertNull($nube->alerta());

        $vuelta = $nube->bajar('erp-20270101-043000', $this->dir.'/vuelta');
        $this->assertSame(['ventas del cliente', 'APP_KEY'], [file_get_contents($vuelta['base']), file_get_contents($vuelta['archivos'])]);
    }

    public function test_si_la_nube_falla_queda_pendiente_avisa_y_se_reintenta(): void
    {
        $nube = app(RespaldoNubeService::class);
        $volcado = $this->archivo('erp-20270101-043000.dump', 'x');
        $nube->subir([$volcado]);
        $this->travel(1)->days();
        $this->falla = 403;

        try {
            $nube->subir([$volcado]);
            $this->fail('No avisó del fallo.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no aceptó la llave', $e->getMessage());
        }

        $this->artisan('erp:respaldo --reintentar')->assertSuccessful()->expectsOutputToContain('Sigue sin subir');
        $this->travel(3)->hours();
        $this->assertStringContainsString('no aceptó la llave', (string) $nube->alerta());

        $this->actingAs(User::factory()->create(['es_super_admin' => false]));
        $this->assertFalse(RespaldoWidget::canView());
        $this->actingAs(User::factory()->create(['es_super_admin' => true]));
        $this->assertTrue(RespaldoWidget::canView());

        $this->falla = 0;
        $this->artisan('erp:respaldo --reintentar')->assertSuccessful()->expectsOutputToContain('Subido');
        $this->assertNull($nube->alerta());
        $this->assertFalse($nube->reintentar());
    }

    public function test_borra_los_viejos_pero_nunca_los_ultimos_tres_ni_lo_ajeno(): void
    {
        $this->travelTo('2027-06-01 05:00:00');
        foreach (['20270101', '20270102', '20270103', '20270104', '20270105'] as $dia) {
            $this->bucket["vendix/erp-{$dia}-043000.dump.cifrado"] = 'x';
            $this->bucket["vendix/erp-{$dia}-043000-archivos.zip.cifrado"] = 'x';
        }
        $this->bucket['vendix/otra-cosa.txt'] = 'x';

        $this->assertSame(2, app(RespaldoNubeService::class)->depurar());
        $this->assertSame(['erp-20270105-043000', 'erp-20270104-043000', 'erp-20270103-043000'], array_keys(app(RespaldoNubeService::class)->listar()));
        $this->assertCount(7, $this->bucket);
    }

    public function test_entiende_el_account_id_y_la_direccion_con_bucket(): void
    {
        $id = str_repeat('ab12', 8);
        $this->assertSame("https://{$id}.r2.cloudflarestorage.com", ConfigurarRespaldoCommand::endpoint(" {$id} "));
        $this->assertSame("https://{$id}.r2.cloudflarestorage.com", ConfigurarRespaldoCommand::endpoint("https://{$id}.r2.cloudflarestorage.com/respaldos"));
        $this->assertNull(ConfigurarRespaldoCommand::endpoint('respaldos'));
        $this->assertNull(ConfigurarRespaldoCommand::endpoint('http://ejemplo.com'));
    }

    public function test_cambia_el_env_sin_tocar_lo_demas(): void
    {
        $env = $this->archivo('env', "APP_KEY=base64:vieja=\n# RESPALDO_CLAVE=ejemplo\nDB_PASSWORD=a\$b\nRESPALDO_CLAVE=\n");
        ArchivoEnv::escribir($env, ['RESPALDO_CLAVE' => 'ab/+c=', 'NUEVA' => 'x y']);

        $this->assertSame("APP_KEY=base64:vieja=\n# RESPALDO_CLAVE=ejemplo\nDB_PASSWORD=a\$b\nRESPALDO_CLAVE=\"ab/+c=\"\nNUEVA=\"x y\"\n", file_get_contents($env));
        $this->assertSame('ab/+c=', ArchivoEnv::leer(file_get_contents($env), 'RESPALDO_CLAVE'));

        $this->expectException(RuntimeException::class);
        ArchivoEnv::escribir($env, ['X' => "a\nAPP_DEBUG=true"]);
    }
}
