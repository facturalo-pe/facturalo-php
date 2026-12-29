<?php

declare(strict_types=1);

namespace Facturalo\Tests;

use Facturalo\Exception\FacturaloApiException;
use Facturalo\Exception\FacturaloAuthenticationException;
use Facturalo\Exception\FacturaloConnectionException;
use Facturalo\Exception\FacturaloNotFoundException;
use Facturalo\Exception\FacturaloPermissionException;
use Facturalo\Exception\FacturaloValidationException;
use Facturalo\FacturaloClient;
use Facturalo\FacturaloCuentaClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class FacturaloClientTest extends TestCase
{
    private const TOKEN = 'sk_test_abc123';
    private const BASE = 'https://example.test/api/v3';

    /**
     * @param array<int, Response|\Throwable> $responses
     * @param array<int, array{request: RequestInterface}> $history Se llena conforme Guzzle ejecuta.
     */
    private function guzzle(array $responses, array &$history = []): GuzzleClient
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new GuzzleClient(['handler' => $stack]);
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /** @return array<string, mixed> */
    private static function factura(): array
    {
        return [
            'sunatTransaccion' => '0101',
            'tipoComprobante' => '01',
            'serie' => 'F001',
            'correlativo' => '1',
            'fechaEmision' => '2026-10-30',
            'moneda' => 'PEN',
            'formaPago' => 'CONTADO',
            'cliente' => ['tipoDocumento' => '6', 'numeroDocumento' => '20000000001', 'denominacion' => 'EMPRESA S.A.C.', 'direccion' => 'AV. LIMA 123'],
            'items' => [['unidadMedida' => 'NIU', 'descripcion' => 'SERVICIO', 'cantidad' => 1, 'precioUnitario' => 118, 'tipoIgv' => '10']],
        ];
    }

    public function testRechazaUnTokenQueNoEsDeEmpresa(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FacturaloClient('user_sk_abc');
    }

    public function testDeduceElEntornoDelToken(): void
    {
        self::assertSame('demo', (new FacturaloClient('sk_test_x'))->entorno);
        self::assertSame('prod', (new FacturaloClient('sk_live_x'))->entorno);
    }

    public function testSaldoConsultaGetSaldo(): void
    {
        $history = [];
        $data = [
            'entorno' => 'prod', 'moneda' => 'PEN', 'saldo' => 12.4, 'tarifaComprobante' => 0.1,
            'tarifaComprobanteConIgv' => 0.118, 'comprobantesConSaldo' => 124, 'plan' => null,
            'disponibles' => 0, 'puedeEmitir' => false,
            'motivo' => ['codigo' => 'SALDO_INSUFICIENTE', 'mensaje' => 'No tienes saldo para emitir.'],
            'recargarUrl' => 'https://console.facturalo.pe/plan',
        ];
        $guzzle = $this->guzzle([self::json(200, ['success' => true, 'message' => 'Saldo y uso del plan.', 'data' => $data])], $history);

        $saldo = (new FacturaloClient(self::TOKEN, self::BASE, $guzzle))->saldo();

        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame(self::BASE . '/saldo', (string) $history[0]['request']->getUri());
        self::assertSame($data, $saldo);
    }

    public function testReportesVentasConsultaElPeriodo(): void
    {
        $history = [];
        $data = ['periodo' => ['desde' => '2026-12-01', 'hasta' => '2026-12-31', 'moneda' => 'PEN'], 'porDia' => []];
        $guzzle = $this->guzzle([self::json(200, ['success' => true, 'data' => $data])], $history);

        $r = (new FacturaloClient(self::TOKEN, self::BASE, $guzzle))->reportes->ventas(['desde' => '2026-12-01', 'hasta' => '2026-12-31']);

        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame(self::BASE . '/reportes/ventas?desde=2026-12-01&hasta=2026-12-31', (string) $history[0]['request']->getUri());
        self::assertSame($data, $r);
    }

    public function testValidaUnCodigoDeProductoSunat(): void
    {
        $history = [];
        $guzzle = $this->guzzle([self::json(200, [
            'success' => true,
            'data' => ['codigo' => '43211503', 'valido' => true, 'descripcion' => 'Computadores notebook'],
        ])], $history);

        $r = (new FacturaloClient(self::TOKEN, self::BASE, $guzzle))->consultas->validarCodigoProductoSunat('43211503');

        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame(self::BASE . '/catalogos/productos-sunat/43211503', (string) $history[0]['request']->getUri());
        self::assertTrue($r['valido']);
    }

    public function testEnviaElTokenSinBearerYElDocumentoEnvuelto(): void
    {
        $history = [];
        $guzzle = $this->guzzle([self::json(200, [
            'success' => true,
            'message' => 'La Factura numero F001-00000001 ha sido aceptada',
            'data' => [
                'estado' => 'ACEPTADA',
                'entorno' => 'demo',
                'documento' => ['id' => 'uuid-1', 'estado' => 'ACEPTADA', 'serie' => 'F001', 'correlativo' => '00000001', 'tipo' => 'FACTURA'],
                'sunat' => ['estado' => 'ACEPTADA', 'codigo' => '0', 'mensaje' => 'ok', 'notas' => []],
            ],
        ])], $history);

        $envio = (new FacturaloClient(self::TOKEN, self::BASE, $guzzle))->documentos->enviar(self::factura());

        $request = $history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame(self::BASE . '/documentos/enviar', (string) $request->getUri());
        self::assertSame(self::TOKEN, $request->getHeaderLine('Authorization'));
        self::assertSame(['webhook' => false, 'documento' => self::factura()], json_decode((string) $request->getBody(), true));
        self::assertSame('ACEPTADA', $envio['estado']);
        self::assertSame('00000001', $envio['documento']['correlativo']);
    }

    public function testEnviaLaExportacionDeHospedajeConElHuespedTalCual(): void
    {
        $history = [];
        $guzzle = $this->guzzle([self::json(200, ['success' => true, 'message' => 'ok', 'data' => ['estado' => 'ACEPTADA']])], $history);
        $huesped = [
            'nombre' => 'JOHN SMITH',
            'tipoDocumento' => '7',
            'numeroDocumento' => 'X0000000',
            'paisDocumento' => 'US',
            'paisResidencia' => 'US',
            'fechaIngresoPais' => '2026-12-01',
            'fechaIngreso' => '2026-12-01',
            'fechaSalida' => '2026-12-03',
            'dias' => 2,
            'fechaConsumo' => '2026-12-03',
        ];
        $documento = array_merge(self::factura(), [
            'sunatTransaccion' => '0202',
            'moneda' => 'USD',
            'items' => [['unidadMedida' => 'ZZ', 'descripcion' => 'HOSPEDAJE 2 NOCHES', 'cantidad' => 1, 'precioUnitario' => 150, 'tipoIgv' => '40', 'huesped' => $huesped]],
            'totalOtrosCargos' => 15,
            'otrosCargosTipo' => '46',
            'porcentajeIgv' => 15,
        ]);

        (new FacturaloClient(self::TOKEN, self::BASE, $guzzle))->documentos->enviar($documento);

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame('0202', $body['documento']['sunatTransaccion']);
        self::assertSame($huesped, $body['documento']['items'][0]['huesped']);
        self::assertSame('46', $body['documento']['otrosCargosTipo']);
        self::assertSame(15, $body['documento']['porcentajeIgv']);
    }

    public function testEnviaPaisUsoEnLaExportacionDeServiciosTalCual(): void
    {
        $history = [];
        $guzzle = $this->guzzle([self::json(200, ['success' => true, 'message' => 'ok', 'data' => ['estado' => 'ACEPTADA']])], $history);
        $documento = array_merge(self::factura(), [
            'sunatTransaccion' => '0201',
            'paisUso' => 'US',
            'cliente' => ['tipoDocumento' => '0', 'denominacion' => 'CLIENTE DEL EXTERIOR INC.'],
            'items' => [['unidadMedida' => 'ZZ', 'descripcion' => 'CONSULTORÍA', 'cantidad' => 1, 'precioUnitario' => 500, 'tipoIgv' => '40']],
        ]);

        (new FacturaloClient(self::TOKEN, self::BASE, $guzzle))->documentos->enviar($documento);

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame('0201', $body['documento']['sunatTransaccion']);
        self::assertSame('US', $body['documento']['paisUso']);
    }

    public function testEnviaPagoInicialYLasCuotasDelSaldoTalCual(): void
    {
        $history = [];
        $guzzle = $this->guzzle([self::json(200, ['success' => true, 'message' => 'ok', 'data' => ['estado' => 'ACEPTADA']])], $history);
        $documento = array_merge(self::factura(), [
            'fechaEmision' => '2026-12-02',
            'formaPago' => 'CREDITO',
            'items' => [['unidadMedida' => 'NIU', 'descripcion' => 'LAPTOP', 'cantidad' => 1, 'precioUnitario' => 1000, 'tipoIgv' => '10']],
            'pagoInicial' => 200,
            'cuotas' => [['monto' => 800, 'fechaPago' => '2026-12-31']],
        ]);

        (new FacturaloClient(self::TOKEN, self::BASE, $guzzle))->documentos->enviar($documento);

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame(200, $body['documento']['pagoInicial']);
        self::assertSame([['monto' => 800, 'fechaPago' => '2026-12-31']], $body['documento']['cuotas']);
    }

    public function testEnviaIdempotencyKeyAlEmitir(): void
    {
        $history = [];
        $guzzle = $this->guzzle([self::json(200, [
            'success' => true,
            'message' => 'ok',
            'data' => [
                'estado' => 'ACEPTADA',
                'entorno' => 'demo',
                'documento' => ['id' => 'uuid-1', 'estado' => 'ACEPTADA', 'serie' => 'F001', 'correlativo' => '00000001', 'tipo' => 'FACTURA'],
                'sunat' => ['estado' => 'ACEPTADA', 'codigo' => '0', 'mensaje' => 'ok', 'notas' => []],
            ],
        ])], $history);

        (new FacturaloClient(self::TOKEN, self::BASE, $guzzle))->documentos->enviar(
            self::factura(),
            false,
            null,
            'orden-1042',
        );

        self::assertSame('orden-1042', $history[0]['request']->getHeaderLine('Idempotency-Key'));
    }

    public function testUnRechazoDeSunatNoLanza(): void
    {
        $guzzle = $this->guzzle([self::json(200, [
            'success' => false,
            'message' => 'rechazada',
            'data' => ['estado' => 'RECHAZADA', 'sunat' => ['codigo' => '2017', 'mensaje' => 'x', 'notas' => []]],
        ])]);

        $envio = (new FacturaloClient(self::TOKEN, null, $guzzle))->documentos->enviar(self::factura());

        self::assertSame('RECHAZADA', $envio['estado']);
        self::assertSame('2017', $envio['sunat']['codigo']);
    }

    public function testMapea422AValidacionConErroresPorCampo(): void
    {
        $guzzle = $this->guzzle([self::json(422, [
            'success' => false,
            'message' => 'Los datos enviados no son válidos.',
            'errors' => ['documento.items' => ['El campo items es requerido.']],
        ])]);

        try {
            (new FacturaloClient(self::TOKEN, null, $guzzle))->documentos->enviar(self::factura());
            self::fail('Debió lanzar');
        } catch (FacturaloValidationException $e) {
            self::assertSame(422, $e->getStatus());
            self::assertSame(['El campo items es requerido.'], $e->getErrors()['documento.items']);
        }
    }

    public function testMapea401Y404(): void
    {
        $client = new FacturaloClient(self::TOKEN, null, $this->guzzle([
            self::json(401, ['success' => false, 'message' => 'Token de autorización inválido.']),
        ]));
        try {
            $client->documentos->consultar('x');
            self::fail('Debió lanzar');
        } catch (FacturaloAuthenticationException $e) {
            self::assertSame(401, $e->getStatus());
        }

        $client = new FacturaloClient(self::TOKEN, null, $this->guzzle([
            self::json(404, ['success' => false, 'message' => 'No se encontró', 'data' => []]),
        ]));
        $this->expectException(FacturaloNotFoundException::class);
        $client->documentos->consultar('x');
    }

    public function testExponeElCodigoDeErrorDePlan(): void
    {
        $guzzle = $this->guzzle([self::json(403, [
            'success' => false,
            'code' => 'PLAN_SIN_API',
            'message' => 'El plan Gratis no incluye la API. Está incluida en los planes Básico, Pro y Negocio.',
        ])]);

        try {
            (new FacturaloClient('sk_live_x', null, $guzzle))->documentos->enviar(self::factura());
            self::fail('Debió lanzar');
        } catch (FacturaloPermissionException $e) {
            self::assertSame(403, $e->getStatus());
            self::assertSame(FacturaloApiException::PLAN_SIN_API, $e->getErrorCode());
        }
    }

    public function testReintentaConsultasAnte503PeroNuncaUnEnvio(): void
    {
        $history = [];
        $guzzle = $this->guzzle([
            self::json(503, ['success' => false, 'message' => 'busy']),
            self::json(200, ['success' => true, 'data' => ['estado' => 'ACEPTADA']]),
        ], $history);
        (new FacturaloClient(self::TOKEN, null, $guzzle))->documentos->consultar('uuid-1');
        self::assertCount(2, $history);

        $history = [];
        $guzzle = $this->guzzle([
            self::json(503, ['success' => false, 'message' => 'busy']),
            self::json(200, ['success' => true, 'data' => []]),
        ], $history);
        try {
            (new FacturaloClient(self::TOKEN, null, $guzzle))->documentos->enviar(self::factura());
            self::fail('Debió lanzar');
        } catch (\Facturalo\Exception\FacturaloApiException) {
            self::assertCount(1, $history);
        }
    }

    public function testNoReintentaUnEnvioCuandoFallaLaRed(): void
    {
        $history = [];
        $guzzle = $this->guzzle([
            new ConnectException('down', new Request('POST', 'x')),
            self::json(200, ['success' => true, 'data' => []]),
        ], $history);

        try {
            (new FacturaloClient(self::TOKEN, null, $guzzle))->documentos->enviar(self::factura());
            self::fail('Debió lanzar');
        } catch (FacturaloConnectionException) {
            self::assertCount(1, $history);
        }
    }

    public function testBuscarYListarTraducenLosParametros(): void
    {
        $history = [];
        $guzzle = $this->guzzle([
            self::json(200, ['success' => true, 'data' => []]),
            self::json(200, ['success' => true, 'data' => []]),
        ], $history);
        $client = new FacturaloClient(self::TOKEN, self::BASE, $guzzle);

        $client->documentos->buscar('03', 'B001', '12');
        self::assertSame(self::BASE . '/documentos/buscar?tipo_documento=03&serie=B001&correlativo=12', (string) $history[0]['request']->getUri());

        $client->documentos->listar(['pagina' => 2, 'fechaInicio' => '2026-10-01', 'estado' => 'ACEPTADA']);
        self::assertSame(self::BASE . '/empresas/documentos?page=2&fecha_inicio=2026-10-01&estado=ACEPTADA', (string) $history[1]['request']->getUri());
    }

    public function testAnularEnvuelveElCuerpoEnDocumento(): void
    {
        $history = [];
        $guzzle = $this->guzzle([self::json(200, ['success' => true, 'data' => ['estado' => 'ANULADA']])], $history);

        $anulacion = (new FacturaloClient(self::TOKEN, null, $guzzle))->documentos->anular('01', 'F001', '1', 'Error en el monto');

        self::assertSame(
            ['documento' => ['tipoComprobante' => '01', 'serie' => 'F001', 'correlativo' => '1', 'motivo' => 'Error en el monto']],
            json_decode((string) $history[0]['request']->getBody(), true),
        );
        self::assertSame('ANULADA', $anulacion['estado']);
    }

    /** @return array<string, mixed> */
    private static function guiaRemitente(): array
    {
        return [
            'serie' => 'T001',
            'correlativo' => '1',
            'fechaEmision' => '2026-11-28',
            'tipoTransporte' => '02',
            'motivoTraslado' => '02',
            'cliente' => ['tipoDocumento' => '6', 'numeroDocumento' => '20000000001', 'denominacion' => 'EMPRESA S.A.C.'],
            'proveedor' => ['tipoDocumento' => '6', 'numeroDocumento' => '20512345678', 'denominacion' => 'PROVEEDOR S.A.C.'],
            'datosTraslado' => ['fecha' => '2026-11-28', 'pesoBrutoTotal' => 130, 'pesoUnidadMedida' => 'KGM', 'numeroBultos' => 7],
            'datosTransportista' => ['numeroPlaca' => 'ABC123'],
            'puntoPartida' => ['ubigeo' => '150101', 'direccion' => 'AV. ARGENTINA 1234 - LIMA'],
            'puntoLlegada' => ['ubigeo' => '040101', 'direccion' => 'CALLE MERCADERES 456 - AREQUIPA'],
            'items' => [['codigo' => 'P001', 'descripcion' => 'CAJA', 'unidadMedida' => 'NIU', 'cantidad' => 5]],
        ];
    }

    public function testValidarGuiaEnviaLaGuiaEnvueltaYDevuelveLaPrediccion(): void
    {
        $history = [];
        $guzzle = $this->guzzle([self::json(200, ['success' => true, 'message' => 'x', 'data' => [
            'valido' => false,
            'prediccion' => 'RECHAZADA',
            'guia' => ['tipo' => '09', 'serie' => 'T001', 'correlativo' => '1'],
            'errores' => [['codigo' => '3343', 'mensaje' => 'Fecha de traslado anterior a la emisión', 'detalle' => 'x']],
            'observaciones' => [],
        ]])], $history);

        $validacion = (new FacturaloClient(self::TOKEN, self::BASE, $guzzle))->guias->validar(self::guiaRemitente());

        $request = $history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame(self::BASE . '/guias/validar', (string) $request->getUri());
        self::assertSame(['guia' => self::guiaRemitente()], json_decode((string) $request->getBody(), true));
        self::assertSame('RECHAZADA', $validacion['prediccion']);
        self::assertSame('3343', $validacion['errores'][0]['codigo']);
    }

    public function testValidarGuiaMapea422Y503SinReintentar(): void
    {
        $client = new FacturaloClient(self::TOKEN, null, $this->guzzle([
            self::json(422, ['success' => false, 'message' => 'x', 'errors' => ['guia.proveedor' => ['El proveedor es obligatorio.']]]),
        ]));
        try {
            $client->guias->validar(self::guiaRemitente());
            self::fail('Debió lanzar');
        } catch (FacturaloValidationException $e) {
            self::assertSame(['El proveedor es obligatorio.'], $e->getErrors()['guia.proveedor']);
        }

        $history = [];
        $client = new FacturaloClient(self::TOKEN, null, $this->guzzle([
            self::json(503, ['success' => false, 'message' => 'x', 'data' => ['valido' => null]]),
            self::json(200, ['success' => true, 'data' => []]),
        ], $history));
        try {
            $client->guias->validar(self::guiaRemitente());
            self::fail('Debió lanzar');
        } catch (FacturaloApiException $e) {
            self::assertSame(503, $e->getStatus());
        }
        self::assertCount(1, $history);
    }

    /** @return array<string, mixed> */
    private static function liquidacion(): array
    {
        return [
            'serie' => 'L001',
            'correlativo' => '15',
            'fechaEmision' => '2026-12-29',
            'moneda' => 'PEN',
            'retencionRenta' => 1.5,
            'vendedor' => [
                'tipoDocumento' => '1',
                'numeroDocumento' => '45678912',
                'nombre' => 'JUAN PEREZ QUISPE',
                'direccion' => 'CASERIO EL PORVENIR S/N',
                'ubigeo' => '130101',
                'condicion' => '02',
            ],
            'items' => [['descripcion' => 'MAIZ AMARILLO DURO', 'unidadMedida' => 'KGM', 'cantidad' => 500, 'precioUnitario' => 1.416, 'tipoIgv' => '10']],
        ];
    }

    public function testLiquidacionesEmitirEnvuelveElDocumentoConEstablecimientoEIdempotencyKey(): void
    {
        $history = [];
        $data = [
            'estado' => 'ACEPTADA',
            'entorno' => 'demo',
            'documento' => ['id' => 'uuid-l', 'estado' => 'ACEPTADA', 'serie' => 'L001', 'correlativo' => '00000015', 'tipo' => 'LIQUIDACION_COMPRA'],
            'sunat' => ['estado' => 'ACEPTADA', 'codigo' => '0', 'mensaje' => 'ok', 'notas' => []],
            'enlaces' => ['pdf' => 'https://x/uuid-l.pdf'],
            'liquidacion' => ['tipoOperacion' => '0501', 'valorVenta' => 600, 'igv' => 108, 'importeTotal' => 708, 'retencionIgv' => 108, 'retencionRenta' => 9, 'tasaRetencionRenta' => 1.5, 'anticipos' => 0, 'netoAPagar' => 591],
        ];
        $guzzle = $this->guzzle([self::json(200, ['success' => true, 'message' => 'ok', 'data' => $data])], $history);

        $r = (new FacturaloClient(self::TOKEN, self::BASE, $guzzle))->liquidaciones->emitir(
            self::liquidacion(),
            establecimiento: 'est-1',
            idempotencyKey: 'compra-77',
        );

        $req = $history[0]['request'];
        self::assertSame('POST', $req->getMethod());
        self::assertSame(self::BASE . '/documentos/liquidaciones', (string) $req->getUri());
        self::assertSame('compra-77', $req->getHeaderLine('Idempotency-Key'));
        self::assertSame(
            ['establecimiento' => 'est-1', 'documento' => self::liquidacion()],
            json_decode((string) $req->getBody(), true),
        );
        self::assertSame('LIQUIDACION_COMPRA', $r['documento']['tipo']);
        self::assertSame(591, $r['liquidacion']['netoAPagar']);
    }

    public function testLiquidacionesEmitirSinOpcionesY409LanzaSinReintentar(): void
    {
        $history = [];
        $guzzle = $this->guzzle([
            self::json(409, ['success' => false, 'message' => 'Ya emitiste la liquidación L001-00000015.', 'data' => ['documento' => ['id' => 'uuid-l']]]),
            self::json(200, ['success' => true, 'data' => []]),
        ], $history);

        try {
            (new FacturaloClient(self::TOKEN, self::BASE, $guzzle))->liquidaciones->emitir(self::liquidacion());
            self::fail('Debió lanzar FacturaloApiException');
        } catch (FacturaloApiException $e) {
            self::assertSame(409, $e->getStatus());
        }
        self::assertCount(1, $history);
        self::assertSame(['documento' => self::liquidacion()], json_decode((string) $history[0]['request']->getBody(), true));
        self::assertFalse($history[0]['request']->hasHeader('Idempotency-Key'));
    }

    public function testLiquidacionesAnticiposConsultaConTipo04(): void
    {
        $history = [];
        $anticipos = [['id' => 'a1', 'serie' => 'L001', 'correlativo' => '10', 'fechaEmision' => '2026-12-20', 'total' => 200, 'neto' => 197, 'usado' => 0, 'saldo' => 200]];
        $guzzle = $this->guzzle([self::json(200, ['success' => true, 'data' => ['anticipos' => $anticipos]])], $history);

        $r = (new FacturaloClient(self::TOKEN, self::BASE, $guzzle))->liquidaciones->anticipos('45678912');

        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame(self::BASE . '/documentos/anticipos?tipo=04&cliente=45678912&moneda=PEN', (string) $history[0]['request']->getUri());
        self::assertSame($anticipos, $r);
    }

    public function testArmaLasUrlsPublicasDeArchivos(): void
    {
        $client = new FacturaloClient(self::TOKEN, self::BASE);
        self::assertSame(self::BASE . '/documentos/u1.ticket.pdf', $client->documentos->urlArchivo('u1', 'ticket'));
        self::assertSame(self::BASE . '/guias/g1.cdr', $client->guias->urlArchivo('g1', 'cdr'));
    }

    public function testCuentaExigeTokenDeUsuarioYCreaEmpresa(): void
    {
        try {
            new FacturaloCuentaClient('sk_test_abc');
            self::fail('Debió lanzar');
        } catch (\InvalidArgumentException) {
        }

        $history = [];
        $guzzle = $this->guzzle([self::json(201, [
            'success' => true,
            'data' => ['empresa' => ['id' => 'e1', 'ruc' => '20601476551', 'nombre' => 'MI EMPRESA']],
        ])], $history);

        $empresa = (new FacturaloCuentaClient('user_sk_abc', self::BASE, $guzzle))->empresas->crear([
            'ruc' => '20601476551',
            'nombre' => 'MI EMPRESA',
            'sunat' => ['solUsuario' => 'MODDATOS', 'solClave' => 'moddatos'],
        ]);

        self::assertSame(self::BASE . '/empresas', (string) $history[0]['request']->getUri());
        self::assertSame('e1', $empresa['id']);
    }
}
