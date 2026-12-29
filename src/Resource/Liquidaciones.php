<?php

declare(strict_types=1);

namespace Facturalo\Resource;

use Facturalo\HttpClient;

/**
 * Liquidaciones de compra (tipo 04): la empresa las emite cuando le compra a una persona sin RUC
 * (productores, acopiadores). Retiene el IGV y la renta y le paga el neto al vendedor.
 * Se consultan, listan (tipo '04') y descargan con $facturalo->documentos. No se anulan ni se reenvían.
 */
final class Liquidaciones
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * POST /documentos/liquidaciones: firma el XML, lo envía a SUNAT y devuelve el resultado con los
     * importes en `liquidacion` (retenciones y netoAPagar). Un rechazo de SUNAT no lanza excepción:
     * llega con `estado` RECHAZADA; esa liquidación no se corrige ni se reenvía, se emite otra con otro
     * número. Si la serie-número ya existe lanza FacturaloApiException con status 409.
     *
     * @param array<string, mixed> $liquidacion Va en `documento`:
     *   `vendedor` {tipoDocumento '1' DNI|'4' carné de extranjería|'7' pasaporte, numeroDocumento, nombre,
     *   direccion, ubigeo (INEI, 6 dígitos), condicion (catálogo 60: '01' punto de venta, '02' producción
     *   por defecto, '03' extracción, '04' explotación, '05' ninguno)} e `items` [{descripcion, unidadMedida,
     *   cantidad, precioUnitario (lo que se paga por unidad, con IGV si es gravado), tipoIgv '10'|'20'|'30',
     *   codigo?, codigoProductoSunat?, oro?}].
     *   Opcionales: `tipoOperacion` '0501' compra interna (por defecto), '0502' anticipo, '0503' compra
     *   de oro (cada ítem lleva `oro` {codigoConcesion, leyMineral, naturaleza, nombreDerecho});
     *   `serie` (L + 3 letras o números; por defecto la del local o L001), `correlativo` (por defecto el
     *   siguiente), `fechaEmision` (no futura), `moneda`, `retencionRenta` 1.5 (por defecto) o 5,
     *   `observaciones`, `lugarOperacion` {direccion, ubigeo, condicion} y `anticipos` [{serie, correlativo}]
     *   (liquidaciones 0502 aceptadas del mismo vendedor y moneda; se descuentan completas).
     * @param string|null $establecimiento UUID del local que emite. Por defecto, el principal.
     * @param string|null $idempotencyKey Header Idempotency-Key (24 h). Misma clave + mismo cuerpo = misma respuesta.
     * @return array{estado: string, entorno: string, documento: array<string, mixed>, sunat?: array<string, mixed>, enlaces: array<string, string>, hash?: string|null, cadenaQr?: string, liquidacion?: array{tipoOperacion: string, valorVenta: float|int, igv: float|int, importeTotal: float|int, retencionIgv: float|int, retencionRenta: float|int, tasaRetencionRenta: float|int, anticipos: float|int, netoAPagar: float|int}}
     */
    public function emitir(
        array $liquidacion,
        ?string $establecimiento = null,
        ?string $idempotencyKey = null,
    ): array {
        $body = ['documento' => $liquidacion];
        if ($establecimiento !== null) {
            $body = ['establecimiento' => $establecimiento] + $body;
        }

        $headers = $idempotencyKey !== null && $idempotencyKey !== ''
            ? ['Idempotency-Key' => $idempotencyKey]
            : [];

        return $this->http->request('POST', '/documentos/liquidaciones', $body, [], $headers);
    }

    /**
     * GET /documentos/anticipos?tipo=04: liquidaciones de anticipo (0502) aceptadas del vendedor, en la
     * moneda dada, que aún tienen saldo para descontar en `anticipos`. `neto` es lo que ya se le pagó al
     * vendedor con ese anticipo: es lo que se descuenta.
     *
     * @param string $vendedor Número de documento del vendedor.
     * @param 'PEN'|'USD' $moneda
     * @return list<array{id: string, serie: string, correlativo: string, fechaEmision: string, total: float|int, neto: float|int, usado: float|int, saldo: float|int}>
     */
    public function anticipos(string $vendedor, string $moneda = 'PEN'): array
    {
        $data = $this->http->request('GET', '/documentos/anticipos', null, [
            'tipo' => '04',
            'cliente' => $vendedor,
            'moneda' => $moneda,
        ]);

        return $data['anticipos'] ?? [];
    }
}
