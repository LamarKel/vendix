<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;
use Tests\TestCase;

/** El túnel (Cloudflare) recibe https y entrega http: sin confiar en él, la firma de la subida no cuadra. */
class SubidaDeArchivosDetrasDeTunelTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> */
    private function tunel(string $ip = '172.18.0.1'): array
    {
        return ['HTTP_HOST' => 'demo.trycloudflare.com', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_FOR' => '200.1.2.3', 'REMOTE_ADDR' => $ip];
    }

    private function subir(string $ip)
    {
        Storage::fake('tmp-for-tests');
        URL::forceRootUrl('https://demo.trycloudflare.com');
        URL::forceScheme('https');
        $url = (new GenerateSignedUploadUrl)->forLocal();

        // Llega por http: el https lo dice solo la cabecera del túnel.
        return $this->call('POST', str_replace('https://', 'http://', $url), [], [], ['files' => [UploadedFile::fake()->image('foto.jpg')]], [...$this->tunel($ip), 'HTTP_ACCEPT' => 'application/json']);
    }

    public function test_sube_una_foto_por_el_tunel(): void
    {
        $this->subir('172.18.0.1')->assertOk();
    }

    public function test_las_fotos_no_dependen_de_la_direccion_por_la_que_se_entra(): void
    {
        // Con el dominio de APP_URL, por el túnel o por la IP la foto se quedaba en "Esperando tamaño".
        $this->assertSame('/storage/productos/a.jpg', Storage::disk('public')->url('productos/a.jpg'));
    }

    public function test_no_se_cree_la_cabecera_de_alguien_que_llega_directo_de_internet(): void
    {
        $this->subir('200.9.9.9')->assertUnauthorized();
    }
}
