<?php

declare(strict_types=1);

namespace Facturalo\Resource;

use Facturalo\HttpClient;

/** Facturas, boletas y notas de crédito y débito. */
final class Documentos
{
    private const EXTENSION = [
        'pdf' => '.pdf',
        'ticket' => '.ticket.pdf',
        'ticket58' => '.ticket.pdf?ancho=58',
        'xml' => '.xml',
        'cdr' => '.cdr',
    ];

    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * POST /documentos/enviar: firma el XML, lo envía a SUNAT y devuelve el resultado.
     * Un rechazo de SUNAT no lanza excepción: llega con `estado` RECHAZADA y el motivo en `sunat`.
     * Con $webhook = true responde al instante con `estado` EN_PROCESO.
     *
     * @param array<string, mixed> $documento Cuerpo del comprobante (tipoComprobante, serie, cliente, items...).
     *   Opcionales: `percepcion` ['tipo' => '51'|'52'|'53'] (solo al contado), `retencion`
     *   ['tipo' => '62', 'porcentaje' => 3] (solo facturas a RUC), `totalOtrosCargos` (código 50,
     *   fuera de la base del IGV; `otrosCargosDescripcion` es su nombre en el PDF) y `tipoCambio` (obligatorio en USD con ICBPER o percepción).
     *   `otrosCargosTipo` '46' (recargo al consumo y/o propinas) o '50' (otros cargos, por defecto).
     *   `totalIsc` mayor a 0 responde 422. `porcentajeIgv`: 18 o la tasa de MYPE de restaurantes y
     *   hoteles (10.5 en 2026, 15 en 2027); si se omite, la tasa de la empresa o, en una nota, la del
     *   comprobante que modifica. Nota de un comprobante emitido en otro sistema (mismo RUC, no está en
     *   Facturalo): `nota['comprobanteExterno']` ['fechaEmision' => 'YYYY-MM-DD', 'total' => 118.0]; en Live
     *   se verifica en SUNAT antes de emitir (si no lo registra, 422) y su total es el tope de las notas de crédito.
     *   Exportación (`sunatTransaccion` 0200 bienes, 0201 servicios prestados en el Perú, 0202 hospedaje
     *   a no domiciliados, 0205 paquete turístico, 0208 servicios prestados en parte en el extranjero;
     *   ítems con tipoIgv 40): `paisUso` (ISO 3166-1 alfa-2, no 'PE') obligatorio en 0201 y 0208, y en
     *   0202/0205 cada ítem lleva `huesped` ['nombre', 'tipoDocumento', 'numeroDocumento', 'paisDocumento',
     *   'paisResidencia', 'fechaIngresoPais', 'fechaIngreso', 'fechaSalida', 'dias', 'fechaConsumo']
     *   (todos en 0202; en 0205 solo los cuatro primeros; fechas YYYY-MM-DD).
     *   `pagoInicial` (> 0, solo facturas y boletas al CREDITO): lo que el cliente pagó al emitir. Las
     *   `cuotas` (monto > 0, fechaPago posterior a la emisión) suman importe total − anticipos −
     *   detracción − retención − pagoInicial. `descripcion` del ítem hasta 500 caracteres.
     *   Sin `serie` ni `correlativo` (series de Numeración API en la consola), Facturalo asigna el siguiente
     *   número; en ese caso $idempotencyKey es obligatoria.
     *   `esAnticipo` true: el comprobante cobra un anticipo (en venta interna equivale a sunatTransaccion
     *   0104; en exportación 0200, 0201, 0202, 0205 y 0208 mantiene su código y se descuenta luego en otra
     *   factura de exportación). Un anticipo no lleva `anticipos`, y el anticipo y el comprobante final
     *   deben tener el mismo tratamiento de IGV: uno con IGV no se descuenta en una exportación (SUNAT 3020).
     * @param string|null $idempotencyKey Header Idempotency-Key (24 h). Misma clave + mismo cuerpo = misma respuesta.
     * @return array{estado: string, entorno: string, documento: array<string, mixed>, sunat?: array<string, mixed>, enlaces: array<string, string>, hash?: string|null, cadenaQr?: string}
     */
    public function enviar(
        array $documento,
        bool $webhook = false,
        ?string $establecimiento = null,
        ?string $idempotencyKey = null,
    ): array {
        $body = ['webhook' => $webhook, 'documento' => $documento];
        if ($establecimiento !== null) {
            $body['establecimiento'] = $establecimiento;
        }

        $headers = $idempotencyKey !== null && $idempotencyKey !== ''
            ? ['Idempotency-Key' => $idempotencyKey]
            : [];

        return $this->http->request('POST', '/documentos/enviar', $body, [], $headers);
    }

    /**
     * POST /documentos/xml: genera y firma el XML sin enviarlo a SUNAT (`estado` XML_GENERADO).
     *
     * @param array<string, mixed> $documento
     * @return array<string, mixed>
     */
    public function generarXml(array $documento, ?string $establecimiento = null): array
    {
        $body = ['documento' => $documento];
        if ($establecimiento !== null) {
            $body['establecimiento'] = $establecimiento;
        }

        return $this->http->request('POST', '/documentos/xml', $body);
    }

    /**
     * GET /documentos/{id}: el documento completo (cliente, totales, ítems) con su estado en SUNAT.
     *
     * @return array<string, mixed>
     */
    public function consultar(string $id): array
    {
        return $this->http->request('GET', '/documentos/' . rawurlencode($id));
    }

    /**
     * GET /documentos/buscar: lo mismo que consultar(), pero por tipo, serie y correlativo.
     *
     * @return array<string, mixed>
     */
    public function buscar(string $tipoComprobante, string $serie, string $correlativo): array
    {
        return $this->http->request('GET', '/documentos/buscar', null, [
            'tipo_documento' => $tipoComprobante,
            'serie' => $serie,
            'correlativo' => $correlativo,
        ]);
    }

    /**
     * GET /empresas/documentos: documentos del entorno del token, paginados.
     *
     * @param array{pagina?: int, limite?: int, fechaInicio?: string, fechaFin?: string, tipo?: string, estado?: string, buscar?: string, establecimiento?: string} $filtros
     * @return array{entorno: string, paginacion: array{total: int, limite: int, pagina: int, paginas: int}, documentos: array<int, array<string, mixed>>}
     */
    public function listar(array $filtros = []): array
    {
        return $this->http->request('GET', '/empresas/documentos', null, [
            'page' => $filtros['pagina'] ?? null,
            'limite' => $filtros['limite'] ?? null,
            'fecha_inicio' => $filtros['fechaInicio'] ?? null,
            'fecha_fin' => $filtros['fechaFin'] ?? null,
            'tipo' => $filtros['tipo'] ?? null,
            'estado' => $filtros['estado'] ?? null,
            'buscar' => $filtros['buscar'] ?? null,
            'establecimiento' => $filtros['establecimiento'] ?? null,
        ]);
    }

    /**
     * POST /documentos/anular: facturas por Comunicación de Baja, boletas por Resumen Diario.
     * Si SUNAT aún procesa el ticket, vuelve `estado` EN_PROCESO.
     *
     * @return array{estado: string, documento: array<string, string>, sunat: array<string, mixed>}
     */
    public function anular(string $tipoComprobante, string $serie, string $correlativo, string $motivo): array
    {
        return $this->http->request('POST', '/documentos/anular', [
            'documento' => [
                'tipoComprobante' => $tipoComprobante,
                'serie' => $serie,
                'correlativo' => $correlativo,
                'motivo' => $motivo,
            ],
        ]);
    }

    /**
     * POST /documentos/{id}/reenviar: reenvía a SUNAT un documento que quedó sin enviar o pendiente.
     *
     * @return array<string, mixed>
     */
    public function reenviar(string $id): array
    {
        return $this->http->request('POST', '/documentos/' . rawurlencode($id) . '/reenviar');
    }

    /**
     * GET /documentos/{id}/eventos: historial del documento (envíos, respuestas, webhooks, correos).
     *
     * @return array<string, mixed>
     */
    public function eventos(string $id): array
    {
        return $this->http->request('GET', '/documentos/' . rawurlencode($id) . '/eventos');
    }

    /** DELETE /documentos/{id}: solo documentos que nunca llegaron a SUNAT (NO_ENVIADA). */
    public function eliminar(string $id): void
    {
        $this->http->request('DELETE', '/documentos/' . rawurlencode($id));
    }

    /** URL pública del archivo (no requiere token). $formato: pdf, ticket (80 mm), ticket58 (58 mm), xml o cdr. */
    public function urlArchivo(string $id, string $formato = 'pdf'): string
    {
        if (!isset(self::EXTENSION[$formato])) {
            throw new \InvalidArgumentException('Formato no válido. Usa pdf, ticket, ticket58, xml o cdr.');
        }

        return $this->http->fileUrl('/documentos/' . rawurlencode($id) . self::EXTENSION[$formato]);
    }

    /** Descarga el PDF (A4 o ticket de 80 o 58 mm), el XML firmado o el CDR de SUNAT. Devuelve el contenido binario. */
    public function descargar(string $id, string $formato = 'pdf'): string
    {
        return $this->http->download($this->urlArchivo($id, $formato));
    }
}
