<?php

namespace App\Services;

use App\Exceptions\ReglaNegocioException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente del microservicio Java de firma digital (carpeta /firmador): integración externa de la capa de negocio.
 * Se comunica solo por localhost con la clave compartida FIRMADOR_API_KEY.
 */
class FirmadorService
{
    /**
     * Emite un certificado de la AC de prueba (el equivalente académico de ADSIB).
     *
     * @param  array{nombre: string, email: ?string, cargo: ?string, unidad: ?string, diasVigencia: int, pin: string}  $solicitud
     * @return array{numeroSerie: string, emisor: string, sujeto: string, fechaEmision: string, fechaExpiracion: string, certificadoPem: string}
     */
    public function emitirCertificado(array $solicitud): array
    {
        return $this->procesar(fn () => $this->cliente()->asJson()->post('/certificados', $solicitud))->json();
    }

    /**
     * Firma PAdES del legajo con el certificado del firmante (abierto con su PIN en el microservicio).
     *
     * @param  array{numeroSerie: string, pin: string, nombre: string, razon: string, ubicacion: ?string, contacto: ?string, leyenda: ?string}  $datos
     * @return array{pdfFirmado: string, hashDocumento: string, hashFirmado: string, firmaCms: string, algoritmo: string, numeroSerieCertificado: string, fechaFirma: string}
     */
    public function firmar(string $pdf, array $datos): array
    {
        $respuesta = $this->procesar(fn () => $this->cliente()
            ->attach('pdf', $pdf, 'legajo.pdf', ['Content-Type' => 'application/pdf'])
            ->post('/firmas', array_filter($datos, fn ($valor) => $valor !== null))
        )->json();
        $respuesta['pdfFirmado'] = base64_decode($respuesta['pdfFirmado']);

        return $respuesta;
    }

    /**
     * SF-2: sello institucional de Rectorado, agregado como firma incremental.
     *
     * @param  array{nombre: string, razon: string, ubicacion: ?string, contacto: ?string, leyenda: ?string}  $datos
     * @return array{pdfFirmado: string, hashDocumento: string, hashFirmado: string, firmaCms: string}
     */
    public function sellar(string $pdf, array $datos): array
    {
        $respuesta = $this->procesar(fn () => $this->cliente()
            ->attach('pdf', $pdf, 'legajo_firmado.pdf', ['Content-Type' => 'application/pdf'])
            ->post('/sellos', array_filter($datos, fn ($valor) => $valor !== null))
        )->json();
        $respuesta['pdfFirmado'] = base64_decode($respuesta['pdfFirmado']);

        return $respuesta;
    }

    /**
     * CU6: certificado oficial / constancia en PDF/A-2b con QR, firmado con el sello electrónico del Vicerrectorado.
     *
     * @param  array<string, mixed>  $datos  Ver DatosCertificadoOficial en el microservicio
     * @return array{pdfFirmado: string, hashFirmado: string}
     */
    public function generarCertificadoOficial(array $datos): array
    {
        $respuesta = $this->procesar(fn () => $this->cliente()->asJson()->post('/certificados-oficiales', $datos))->json();
        $respuesta['pdfFirmado'] = base64_decode($respuesta['pdfFirmado']);

        return $respuesta;
    }

    /**
     * Verifica integridad, cadena de confianza y cobertura de cada firma del PDF.
     *
     * @return array{valido: bool, totalFirmas: int, hashSha256: string, firmas: array<int, array<string, mixed>>}
     */
    public function verificar(string $pdf): array
    {
        return $this->procesar(fn () => $this->cliente()
            ->attach('pdf', $pdf, 'documento.pdf', ['Content-Type' => 'application/pdf'])
            ->post('/verificaciones')
        )->json();
    }

    /**
     * Compila el legajo foliado (carátula + documentos) a partir de los archivos del trámite.
     *
     * @param  array<string, mixed>  $metadatos
     * @param  array<int, string>  $rutasArchivos  Rutas absolutas en disco
     * @return array{pdf: string, totalFojas: int, hash: string}
     */
    public function compilarLegajo(array $metadatos, array $rutasArchivos): array
    {
        $respuesta = $this->procesar(function () use ($metadatos, $rutasArchivos) {
            $cliente = $this->cliente();
            foreach ($rutasArchivos as $ruta) {
                $cliente->attach('archivos[]', file_get_contents($ruta), basename($ruta));
            }

            return $cliente->post('/legajos', [
                'metadatos' => json_encode($metadatos, JSON_UNESCAPED_UNICODE),
            ]);
        });

        return [
            'pdf' => $respuesta->body(),
            'totalFojas' => (int) $respuesta->header('X-Total-Fojas'),
            'hash' => $respuesta->header('X-Hash-Sha256'),
        ];
    }

    private function cliente(): PendingRequest
    {
        return Http::baseUrl(config('services.firmador.url'))
            ->withHeaders(['X-Api-Key' => config('services.firmador.api_key')])
            ->acceptJson()
            ->connectTimeout(3)
            ->timeout(config('services.firmador.timeout'));
    }

    /**
     * Ejecuta la llamada y traduce los errores del microservicio a respuestas HTTP para el SPA.
     * Si el firmador local está apagado y el auto-arranque está activo, lo inicia en segundo plano y reintenta.
     *
     * @param  callable(): Response  $llamada
     */
    private function procesar(callable $llamada): Response
    {
        try {
            $respuesta = $llamada();
        } catch (ConnectionException) {
            if (! $this->intentarAutoIniciar()) {
                throw ReglaNegocioException::servicioNoDisponible('El microservicio de firma digital no está disponible. Compile target/firmador.jar (mvnw package -DskipTests) o inícielo desde la carpeta firmador.');
            }

            try {
                $respuesta = $llamada();
            } catch (ConnectionException) {
                throw ReglaNegocioException::servicioNoDisponible('El microservicio de firma digital no respondió tras el arranque automático. Revise backend/storage/logs/firmador.log.');
            }
        }

        if ($respuesta->failed()) {
            $mensaje = $respuesta->json('message') ?? 'El microservicio de firma rechazó la solicitud.';
            throw new ReglaNegocioException($mensaje, $respuesta->clientError() ? 422 : 502);
        }

        return $respuesta;
    }

    /**
     * Levanta firmador.jar en segundo plano si FIRMADOR_URL apunta a localhost/127.0.0.1 y espera a /api/salud.
     */
    private function intentarAutoIniciar(): bool
    {
        if (! config('services.firmador.auto_iniciar', true)) {
            return false;
        }

        $url = (string) config('services.firmador.url');
        $host = parse_url($url, PHP_URL_HOST);
        if (! in_array($host, ['127.0.0.1', 'localhost'], true)) {
            return false;
        }

        $jar = $this->resolverJar();
        if ($jar === null) {
            return false;
        }

        $lockDir = storage_path('framework/cache');
        if (! is_dir($lockDir)) {
            @mkdir($lockDir, 0775, true);
        }
        $lock = @fopen($lockDir.DIRECTORY_SEPARATOR.'firmador_arranque.lock', 'c+');
        if ($lock) {
            @flock($lock, LOCK_EX);
        }

        try {
            if ($this->estaActivo()) {
                return true;
            }

            $puerto = (int) (parse_url($url, PHP_URL_PORT) ?: 8081);
            $java = $this->resolverJava();
            $datosDir = $this->resolverDirectorioDatos($jar);
            $logPath = storage_path('logs'.DIRECTORY_SEPARATOR.'firmador.log');
            $apiKey = (string) config('services.firmador.api_key');

            $this->lanzarProceso($java, $jar, $puerto, $apiKey, $datosDir, $logPath);

            $espera = max(5, (int) config('services.firmador.espera_arranque', 20));
            $limite = microtime(true) + $espera;
            while (microtime(true) < $limite) {
                usleep(400_000);
                if ($this->estaActivo()) {
                    return true;
                }
            }

            return false;
        } finally {
            if ($lock) {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }

    private function estaActivo(): bool
    {
        try {
            return Http::baseUrl((string) config('services.firmador.url'))
                ->connectTimeout(1)
                ->timeout(2)
                ->get('/salud')
                ->successful();
        } catch (ConnectionException) {
            return false;
        }
    }

    private function resolverJar(): ?string
    {
        $configurado = trim((string) config('services.firmador.jar_path'));
        $candidatos = array_filter([
            $configurado !== '' ? $configurado : null,
            base_path('../firmador/target/firmador.jar'),
            base_path('bin/firmador.jar'),
        ]);

        foreach ($candidatos as $ruta) {
            if (is_file($ruta)) {
                return realpath($ruta) ?: $ruta;
            }
        }

        return null;
    }

    private function resolverJava(): string
    {
        $configurado = trim((string) config('services.firmador.java_bin'));
        if ($configurado !== '') {
            return $configurado;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? '');
            $raizUsuario = dirname(dirname(base_path()));
            $candidatos = array_filter([
                $raizUsuario.'/jdk17/bin/java',
                $home !== '' ? rtrim($home, '/').'/jdk17/bin/java' : null,
                '/usr/bin/java',
            ]);
            foreach ($candidatos as $bin) {
                if (is_executable($bin)) {
                    return $bin;
                }
            }
        }

        return 'java';
    }

    private function resolverDirectorioDatos(string $jar): string
    {
        $configurado = trim((string) config('services.firmador.datos_dir'));
        if ($configurado !== '') {
            if (! is_dir($configurado)) {
                @mkdir($configurado, 0775, true);
            }

            return $configurado;
        }

        // Si existe la carpeta firmador/datos y es escribible (local o servidor con permisos), se reutilizan sus certificados
        $datosEnFirmador = dirname(dirname($jar)).DIRECTORY_SEPARATOR.'datos';
        if (is_dir($datosEnFirmador) && is_writable($datosEnFirmador)) {
            return $datosEnFirmador;
        }
        if (! is_dir($datosEnFirmador) && is_writable(dirname($datosEnFirmador))) {
            @mkdir($datosEnFirmador, 0775, true);
            if (is_dir($datosEnFirmador) && is_writable($datosEnFirmador)) {
                return $datosEnFirmador;
            }
        }

        // Respaldo siempre escribible por Apache/PHP: backend/storage/app/firmador
        $enStorage = storage_path('app'.DIRECTORY_SEPARATOR.'firmador');
        if (! is_dir($enStorage)) {
            @mkdir($enStorage, 0775, true);
        }

        return $enStorage;
    }

    private function lanzarProceso(string $java, string $jar, int $puerto, string $apiKey, string $datosDir, string $logPath): void
    {
        $logDir = dirname($logPath);
        if (! is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $javaArg = str_contains($java, ' ') ? "\"{$java}\"" : $java;
            $comando = sprintf(
                'cmd /c start "" /B %s -Xmx256m -DFIRMADOR_PUERTO=%d -DFIRMADOR_API_KEY=%s -DFIRMADOR_DATOS=%s -jar %s >> %s 2>&1 < NUL',
                $javaArg,
                $puerto,
                escapeshellarg($apiKey),
                escapeshellarg($datosDir),
                escapeshellarg($jar),
                escapeshellarg($logPath),
            );
            $proceso = @popen($comando, 'r');
            if (is_resource($proceso)) {
                pclose($proceso);
            }

            return;
        }

        $prefijo = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid nohup' : 'nohup';
        $comando = sprintf(
            '%s %s -Xmx256m -DFIRMADOR_PUERTO=%d -DFIRMADOR_API_KEY=%s -DFIRMADOR_DATOS=%s -jar %s >> %s 2>&1 < /dev/null &',
            $prefijo,
            escapeshellarg($java),
            $puerto,
            escapeshellarg($apiKey),
            escapeshellarg($datosDir),
            escapeshellarg($jar),
            escapeshellarg($logPath),
        );
        @exec($comando);
    }
}
