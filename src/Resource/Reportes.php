<?php

declare(strict_types=1);

namespace Facturalo\Resource;

use Facturalo\HttpClient;

/** Reportes de ventas de la empresa del token. Incluidos también en los planes de Facturalo API. */
final class Reportes
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * GET /reportes/ventas: ventas del periodo con su resumen y agrupadas por día (porDia), producto
     * (porProducto), cajero (porCajero) y medio de pago (porMedio), más el detalle en documentos.
     *
     * @param array{desde: string, hasta: string, establecimiento?: string, moneda?: 'PEN'|'USD'} $query
     *        desde/hasta en YYYY-MM-DD (hasta un año); establecimiento: UUID del local.
     * @return array<string, mixed>
     */
    public function ventas(array $query): array
    {
        return $this->http->request('GET', '/reportes/ventas', null, $query);
    }
}
