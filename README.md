# facturalo-pe/facturalo-php

SDK oficial de [Facturalo](https://www.facturalo.pe) para PHP. Emite facturas, boletas, notas de crédito y débito, guías de remisión y liquidaciones de compra ante SUNAT, consulta RUC y DNI, trabaja el SIRE y verifica los webhooks. Funciona en cualquier proyecto PHP 8.1+, incluido Laravel.

Documentación completa de la API: [docs.facturalo.pe](https://docs.facturalo.pe).

```bash
composer require facturalo-pe/facturalo-php
```

## Primera factura

Crea tu empresa en [console.facturalo.pe](https://console.facturalo.pe) y copia su token Demo (`sk_test_...`) desde el menú de la empresa, opción **Tokens**. El token decide el entorno: `sk_test_...` va a SUNAT beta y `sk_live_...` a producción.

```php
use Facturalo\FacturaloClient;

$facturalo = new FacturaloClient(getenv('FACTURALO_TOKEN'));

$envio = $facturalo->documentos->enviar([
    'sunatTransaccion' => '0101',
    'tipoComprobante' => '01',
    'serie' => 'F001',
    'correlativo' => '1',
    'fechaEmision' => '2026-10-30',
    'moneda' => 'PEN',
    'formaPago' => 'CONTADO',
    'cliente' => [
        'tipoDocumento' => '6',
        'numeroDocumento' => '20000000001',
        'denominacion' => 'EMPRESA S.A.C.',
        'direccion' => 'AV. LIMA 123 - LIMA',
    ],
    'items' => [
        // precioUnitario incluye IGV; Facturalo calcula el IGV y los totales.
        ['unidadMedida' => 'NIU', 'descripcion' => 'SERVICIO DE CONSULTORÍA', 'cantidad' => 1, 'precioUnitario' => 118, 'tipoIgv' => '10'],
    ],
]);

if ($envio['estado'] === 'ACEPTADA') {
    echo $envio['enlaces']['pdf'];
} else {
    echo $envio['estado'] . ': ' . ($envio['sunat']['mensaje'] ?? '');
}
```

Un rechazo de SUNAT no lanza excepción: llega con `estado` `RECHAZADA` y el motivo en `sunat`. Las excepciones son para errores de la petición (validación, token, red).

La respuesta solo identifica el comprobante. El detalle completo (cliente, totales, ítems) se obtiene con `$facturalo->documentos->consultar($id)`.

## Exonerada en la Amazonía (Ley 27037)

Empresas de la Amazonía que venden para consumo en la misma región: ítems con `tipoIgv` `20` y `amazonia`, que agrega la leyenda de SUNAT (`bienes` → 2001, `servicios` → 2002, `construccion` → 2003). Sirve en facturas y boletas.

```php
$envio = $facturalo->documentos->enviar(array_merge($documento, [
    'amazonia' => 'bienes',
    'items' => [
        ['unidadMedida' => 'NIU', 'descripcion' => 'ARROZ COSTEÑO 5KG', 'cantidad' => 10, 'precioUnitario' => 25, 'tipoIgv' => '20'],
    ],
]));
```

Sin ningún ítem exonerado la API responde 422 (SUNAT lo rechazaría con 3283/3284/3285).

## Percepción, retención, otros cargos y dólares

```php
// Percepción del IGV (51 = 2%, 52 = 1%, 53 = 0.5%): solo al contado, en facturas y boletas.
// Facturalo pone la operación 2001 y calcula la percepción en soles.
$facturalo->documentos->enviar(array_merge($documento, ['percepcion' => ['tipo' => '51']]));

// Retención del IGV (código 62, 3%): solo facturas a un cliente con RUC.
$facturalo->documentos->enviar(array_merge($documento, ['retencion' => ['tipo' => '62', 'porcentaje' => 3]]));

// Otros cargos globales (código 50): no forman parte de la base del IGV y se suman al total.
$facturalo->documentos->enviar(array_merge($documento, ['totalOtrosCargos' => 15, 'otrosCargosDescripcion' => 'Recargo al consumo 10%']));

// Recargo al consumo y/o propinas (código 46 en vez de 50).
$facturalo->documentos->enviar(array_merge($documento, ['totalOtrosCargos' => 15, 'otrosCargosTipo' => '46']));

// En dólares con bolsas (ICBPER) o percepción, envía el tipo de cambio.
$facturalo->documentos->enviar(array_merge($documento, ['moneda' => 'USD', 'tipoCambio' => 3.75]));
```

- Percepción, retención y detracción no se combinan entre sí: la API responde 422.
- Al crédito, cada cuota lleva `monto` mayor a 0 y `fechaPago` posterior a `fechaEmision`. Con cliente RUC (o con `pagoInicial`) las `cuotas` deben sumar el monto neto pendiente: importe total (con ICBPER y otros cargos) − anticipos − detracción − retención − `pagoInicial`. Si no, la API responde 422.
- `descripcion` del ítem hasta 500 caracteres; `cantidad` y `precioUnitario` admiten hasta 10 decimales. Con cliente RUC la `direccion` es opcional.
- `tipoIgv` `17` es IVAP (arroz pilado, 4%): ese comprobante solo lleva ítems con IVAP.
- El ISC todavía no se emite por la API: `totalIsc` mayor a 0 responde 422.
- IGV: sin `porcentajeIgv` se usa la tasa de la empresa (18%, salvo que la cambies en la consola) y, en una nota, la del comprobante que modifica. MYPE de restaurantes y hoteles que cumplen los requisitos: `10.5` en boletas y facturas de 2026 y `15` en las de 2027 ([guía](https://docs.facturalo.pe/igv-restaurantes)).
- Un ítem gratuito no lleva `descuento`; el descuento debe ser menor que cantidad × precio y no puede dejar el precio neto en 0.00.
- Una línea gravada o IVAP tan pequeña que su impuesto sería 0 responde 422. Con `icbper` (bolsas) la cantidad es entera.
- La factura (01) va a un cliente con RUC, salvo exportación: los ítems `tipoIgv` `40` requieren una `sunatTransaccion` de exportación (`0200` bienes, `0201`, `0202`, `0205` o `0208` servicios; ver [Exportación de servicios](#exportación-de-servicios-hospedaje-0202-y-otros)).
- Notas tipo 11 solo con ítems de exportación (40) y tipo 12 solo con IVAP (17). La nota de crédito 13 solo va sobre una factura, con `formaPago: "CREDITO"` y las `cuotas` del nuevo cronograma (se emite con importe 0).
- Una nota de crédito (salvo las de tipo 03 y 13, que no cambian montos) no puede superar lo que queda por acreditar del comprobante: total + notas de débito − notas de crédito previas. Si lo supera, la API responde 422; para cobrar de más se emite una nota de débito.
- Nota de un comprobante emitido en otro sistema (tu facturador anterior, mismo RUC): agrega `nota.comprobanteExterno` con su `fechaEmision` (AAAA-MM-DD) y su `total` con IGV. En Live la API lo verifica en SUNAT antes de emitir (si no lo registra, 422) y ese total es el tope de las notas de crédito. Los ítems de la nota los envías tú, y sin `porcentajeIgv` se usa la tasa de la empresa.
- Cada anticipo tiene `monto` mayor a 0 y su suma no supera el importe del comprobante.

## Al crédito con pago inicial

Si el cliente paga una parte al emitir (sin un comprobante de anticipo previo), envíala en `pagoInicial` y las `cuotas` llevan solo el saldo:

```php
// Total 1000 (con IGV): 200 al emitir y 800 en una cuota.
$facturalo->documentos->enviar(array_merge($documento, [
    'fechaEmision' => '2026-12-02',
    'formaPago' => 'CREDITO',
    'items' => [
        ['unidadMedida' => 'NIU', 'descripcion' => 'LAPTOP 15 PULGADAS', 'cantidad' => 1, 'precioUnitario' => 1000, 'tipoIgv' => '10'],
    ],
    'pagoInicial' => 200,
    'cuotas' => [['monto' => 800, 'fechaPago' => '2026-12-31']],
]));
```

- Solo en facturas (01) y boletas (03) con `formaPago` `CREDITO`. Con CONTADO, en notas, con un valor menor o igual a 0 o si no deja saldo pendiente, la API responde 422 (si el cliente pagó todo, usa CONTADO).
- Las `cuotas` deben sumar importe total − anticipos − detracción − retención − `pagoInicial`.

## Exportación de servicios: hospedaje (0202) y otros

Todos los ítems van con `tipoIgv` `40` y la `sunatTransaccion` de la operación:

| Código | Operación | Requisitos |
| --- | --- | --- |
| `0200` | Exportación de bienes | `codigoProductoSunat` en cada ítem; factura a un cliente sin RUC |
| `0201` | Servicios prestados en el Perú | `paisUso`; factura a un cliente sin RUC |
| `0202` | Hospedaje a no domiciliados | Solo factura; `huesped` completo en cada ítem |
| `0205` | Paquete turístico | Solo factura; `huesped` con `nombre`, `tipoDocumento`, `numeroDocumento` y `paisDocumento` |
| `0208` | Servicios prestados en parte en el extranjero | `paisUso` |

`paisUso` es el país donde se usa el servicio (ISO 3166-1 alfa-2, distinto de `PE`). En `0202` y `0205` el cliente puede tener RUC (p. ej. una agencia de viajes); en `0202` el huésped no puede residir en el Perú. Fechas en `YYYY-MM-DD`.

```php
$facturalo->documentos->enviar([
    'sunatTransaccion' => '0202',
    'tipoComprobante' => '01',
    'serie' => 'F001',
    'correlativo' => '123',
    'fechaEmision' => '2026-12-04',
    'moneda' => 'USD',
    'formaPago' => 'CONTADO',
    'cliente' => ['tipoDocumento' => '6', 'numeroDocumento' => '20000000001', 'denominacion' => 'AGENCIA DE VIAJES S.A.C.', 'direccion' => 'AV. LIMA 123'],
    'items' => [
        [
            'unidadMedida' => 'ZZ',
            'descripcion' => 'Hospedaje 2 noches habitación doble',
            'cantidad' => 1,
            'precioUnitario' => 150,
            'tipoIgv' => '40',
            'huesped' => [
                'nombre' => 'JOHN SMITH',
                'tipoDocumento' => '7', // pasaporte
                'numeroDocumento' => 'X0000000',
                'paisDocumento' => 'US',
                'paisResidencia' => 'US',
                'fechaIngresoPais' => '2026-12-01',
                'fechaIngreso' => '2026-12-01',
                'fechaSalida' => '2026-12-03',
                'dias' => 2,
                'fechaConsumo' => '2026-12-03',
            ],
        ],
    ],
]);

// Servicio prestado en el Perú a un cliente del exterior (0201): indica dónde se usa.
$facturalo->documentos->enviar(array_merge($documento, [
    'sunatTransaccion' => '0201',
    'paisUso' => 'US',
    'cliente' => ['tipoDocumento' => '0', 'denominacion' => 'CLIENTE DEL EXTERIOR INC.'],
    'items' => [
        ['unidadMedida' => 'ZZ', 'descripcion' => 'CONSULTORÍA', 'cantidad' => 1, 'precioUnitario' => 500, 'tipoIgv' => '40'],
    ],
]));
```

Si falta un dato del huésped o `paisUso`, la API responde 422 indicando el campo.

## Guía remitente (09): compra, venta a terceros y otros

Con serie T... la empresa del token es el remitente. Según el motivo van datos extra: `proveedor` es obligatorio con 02 (Compra) y 07 (Recojo de bienes transformados), `comprador` con 03 (Venta con entrega a terceros), y `descripcionMotivo` (máx. 100) con 13 (Otros) si no hay `observaciones`. Ambos llevan `tipoDocumento` (0, 1, 4, 6, 7 o A), `numeroDocumento` y `denominacion`.

```php
// Compra (02): el destinatario es tu propia empresa y va el proveedor.
$guia = [
    'serie' => 'T001',
    'correlativo' => '1',
    'fechaEmision' => '2026-11-28',
    'tipoTransporte' => '02',
    'motivoTraslado' => '02',
    'cliente' => ['tipoDocumento' => '6', 'numeroDocumento' => '20600000001', 'denominacion' => 'TU EMPRESA S.A.C.'],
    'proveedor' => ['tipoDocumento' => '6', 'numeroDocumento' => '20512345678', 'denominacion' => 'PROVEEDOR S.A.C.'],
    'datosTraslado' => ['fecha' => '2026-11-28', 'pesoBrutoTotal' => 130, 'pesoUnidadMedida' => 'KGM', 'numeroBultos' => 7],
    'datosTransportista' => ['numeroPlaca' => 'ABC123'],
    'datosChofer' => ['tipoDocumento' => '1', 'numeroDocumento' => '45678912', 'numeroLicencia' => 'Q45678912',
                      'nombres' => 'CARLOS', 'apellidos' => 'RAMOS TORRES'],
    'puntoPartida' => ['ubigeo' => '150101', 'direccion' => 'AV. ARGENTINA 1234 - LIMA'],
    'puntoLlegada' => ['ubigeo' => '040101', 'direccion' => 'CALLE MERCADERES 456 - AREQUIPA'],
    'items' => [['codigo' => 'P001', 'descripcion' => 'CAJA DE PRODUCTOS', 'unidadMedida' => 'NIU', 'cantidad' => 5]],
];
$facturalo->guias->enviar($guia);

// Venta con entrega a terceros (03): `cliente` es quien recibe y va el comprador.
$base = $guia;
unset($base['proveedor']);
$facturalo->guias->enviar(array_merge($base, [
    'correlativo' => '2',
    'motivoTraslado' => '03',
    'cliente' => ['tipoDocumento' => '6', 'numeroDocumento' => '20605302379', 'denominacion' => 'ALMACEN DESTINO S.A.C.'],
    'comprador' => ['tipoDocumento' => '6', 'numeroDocumento' => '20111111111', 'denominacion' => 'COMPRADOR S.A.C.'],
]));

// Otros (13): describe el motivo.
$facturalo->guias->enviar(array_merge($base, [
    'correlativo' => '3', 'motivoTraslado' => '13', 'descripcionMotivo' => 'TRASLADO A TALLER DE REPARACION',
]));
```

- `proveedor` y `comprador` solo se aceptan en sus motivos. Con 02, 04, 07 y 18 el destinatario (`cliente`) es la propia empresa.
- Los motivos 08 (Importación) y 09 (Exportación) aún no se emiten por la API: responden 422.
- `observaciones` hasta 250 caracteres; la fecha de traslado no puede ser anterior a `fechaEmision`; `pesoBrutoTotal` y cada `cantidad` mayores a 0; `numeroBultos` entero.
- Con transporte público el transportista no puede tener el RUC de tu empresa. Con el indicador `TrasladoVehiculoM1L` no se exigen la placa ni `datosChofer`.

## Guía transportista (31)

La empresa del token es el transportista: van el remitente (dueño de la carga), el destinatario, la placa con su TUC, el conductor y el registro MTC. Si la guía remitente (09) relacionada es electrónica, `items` va vacío: SUNAT toma el detalle de esa guía. `indicadores` acepta `remitente` o `subcontratador` (quién paga el flete) y `traslado_total`.

```php
$facturalo->guias->enviar([
    'serie' => 'V001',
    'correlativo' => '1',
    'fechaEmision' => '2026-11-24',
    'motivoTraslado' => '01',
    'remitente' => ['tipoDocumento' => '6', 'numeroDocumento' => '20512345678', 'denominacion' => 'COMERCIAL REMITENTE S.A.C.'],
    'destinatario' => ['tipoDocumento' => '6', 'numeroDocumento' => '20605302379', 'denominacion' => 'DISTRIBUIDORA DESTINO S.A.C.'],
    'datosTransportista' => ['numeroMTC' => '1500123456'],
    'datosTraslado' => ['fecha' => '2026-11-24', 'pesoBrutoTotal' => 50, 'pesoUnidadMedida' => 'KGM', 'numeroBultos' => 5,
                        'indicadores' => ['remitente']],
    'datosVehiculo' => ['numeroPlaca' => 'ABC123', 'numeroTUC' => '15M21012345678'],
    'datosChofer' => ['tipoDocumento' => '1', 'numeroDocumento' => '45678912', 'numeroLicencia' => 'Q45678912',
                      'nombres' => 'CARLOS', 'apellidos' => 'RAMOS TORRES'],
    'puntoPartida' => ['ubigeo' => '150101', 'direccion' => 'AV. ARGENTINA 1234 - LIMA'],
    'puntoLlegada' => ['ubigeo' => '040101', 'direccion' => 'CALLE MERCADERES 456 - AREQUIPA'],
    'documentosRelacionados' => [['tipoDocumento' => '09', 'numeroDocumento' => 'T001-00000123']],
    'items' => [],
]);
```

- `datosVehiculo.numeroTUC` es obligatorio: TUC, constancia de inscripción vehicular o certificado de habilitación vehicular (10 a 15 letras y números).
- Con una factura relacionada y `traslado_total`, `items` también puede ir vacío.
- Un indicador que no existe responde 422. Lista completa: [docs.facturalo.pe](https://docs.facturalo.pe).

## Validar una guía sin emitirla

`validar` recibe lo mismo que `enviar` (remitente o transportista) y responde si SUNAT la aceptaría: aplica las reglas de la API (422 como `enviar`), arma el XML y corre las reglas de SUNAT, sin usar el correlativo, guardar ni enviar nada.

```php
$validacion = $facturalo->guias->validar($guia);
if ($validacion['prediccion'] === 'RECHAZADA') {
    foreach ($validacion['errores'] as $e) {
        echo $e['codigo'], ' ', $e['mensaje'], PHP_EOL;
    }
} else {
    $facturalo->guias->enviar($guia);
}
```

Si las reglas de SUNAT no están disponibles lanza `FacturaloApiException` con `getStatus()` 503: la guía se puede enviar igual.

## Liquidación de compra (04)

La emite tu empresa cuando le compra a una persona sin RUC (productores, acopiadores): retienes el IGV y la renta (1.5 % o 5 %) y le pagas el neto. `precioUnitario` es lo que pagas por unidad, con IGV si el ítem es gravado.

```php
$envio = $facturalo->liquidaciones->emitir([
    'serie' => 'L001', // opcional: sin serie, la del local o L001; sin correlativo, el siguiente
    'retencionRenta' => 1.5,
    'vendedor' => [
        'tipoDocumento' => '1',
        'numeroDocumento' => '45678912',
        'nombre' => 'JUAN PEREZ QUISPE',
        'direccion' => 'CASERIO EL PORVENIR S/N',
        'ubigeo' => '130101',
        'condicion' => '02', // producción
    ],
    'items' => [
        ['descripcion' => 'MAIZ AMARILLO DURO', 'unidadMedida' => 'KGM', 'cantidad' => 500, 'precioUnitario' => 1.416, 'tipoIgv' => '10'],
    ],
], idempotencyKey: 'compra-1042');

echo $envio['documento']['serie'], '-', $envio['documento']['correlativo'], ' neto: ', $envio['liquidacion']['netoAPagar'], PHP_EOL; // L001-00000015 neto: 591
```

- `tipoOperacion`: `'0501'` compra interna (por defecto), `'0502'` anticipo o `'0503'` compra de oro. En una compra de oro cada ítem lleva `oro` (`codigoConcesion`, `leyMineral`, `naturaleza`, `nombreDerecho`).
- Para descontar anticipos, pasa en `anticipos` las liquidaciones 0502 aceptadas del mismo vendedor y moneda; se descuentan completas. `$facturalo->liquidaciones->anticipos('45678912')` lista las que tienen saldo (`neto` es lo que se descuenta).
- Se consulta, lista (`'tipo' => '04'`) y descarga con `$facturalo->documentos`. No se anula ni se reenvía: si SUNAT la rechaza, emite otra con otro número. Una serie-número repetida lanza `FacturaloApiException` con status 409.

## Numeración automática

Configura en la consola, en **Desarrolladores → Numeración API**, la serie de cada comprobante por local (p. ej. `B002` para boletas) y, si vienes de otro sistema, desde qué número continuar. Esas series quedan solo para la API.

```php
unset($documento['serie'], $documento['correlativo']); // o simplemente no los pongas
$envio = $facturalo->documentos->enviar($documento, idempotencyKey: 'venta-1042');
echo $envio['documento']['serie'] . '-' . $envio['documento']['correlativo']; // B002-00000124
```

- Sin `correlativo` la clave de idempotencia es obligatoria (usa el id de la venta en tu sistema). Si se corta la conexión, reintenta con la misma clave: recibes el mismo comprobante y no se emite otro.
- Puedes omitir también `serie`: se usa la configurada para el local (`establecimiento`) y el tipo de comprobante. Si la envías, debe ser una serie de Numeración API; si no, la API responde 422 pidiendo el `correlativo`.
- Varios envíos a la vez reciben números distintos y seguidos. El número asignado vuelve en la respuesta (`documento.serie` y `documento.correlativo`).

## Sin esperar a SUNAT

```php
$envio = $facturalo->documentos->enviar(
    $documento,
    webhook: true,
    idempotencyKey: 'orden-1042', // evita duplicar si reintentas el POST
);
// $envio['estado'] === 'EN_PROCESO': el resultado llega a tu webhook como documento.sunat.respuesta
```

## Recursos

```php
// Documentos (factura, boleta, notas)
$facturalo->documentos->enviar($documento, webhook: false, establecimiento: null);
$facturalo->documentos->generarXml($documento);              // firma el XML sin enviarlo
$facturalo->documentos->consultar($id);                      // detalle completo + estado
$facturalo->documentos->buscar('01', 'F001', '1');
$facturalo->documentos->listar(['fechaInicio' => '2026-10-01', 'estado' => 'ACEPTADA', 'pagina' => 1]);
$facturalo->documentos->anular('01', 'F001', '1', 'Error en el monto');
$facturalo->documentos->reenviar($id);
$facturalo->documentos->eventos($id);
$facturalo->documentos->eliminar($id);                       // solo NO_ENVIADA
file_put_contents('F001-1.pdf', $facturalo->documentos->descargar($id, 'pdf')); // pdf | ticket (80 mm) | ticket58 (58 mm) | xml | cdr

// Guías de remisión (serie T... remitente, V... transportista)
$facturalo->guias->enviar($guia, webhook: false);
$facturalo->guias->validar($guia);
$facturalo->guias->consultar($id);
$facturalo->guias->consultarTicket($ticket);
$facturalo->guias->listar(['pagina' => 1]);

// Liquidaciones de compra (serie L..., tipo 04)
$facturalo->liquidaciones->emitir($liquidacion, establecimiento: $local, idempotencyKey: 'compra-1042');
$facturalo->liquidaciones->anticipos('45678912', 'PEN'); // anticipos 0502 con saldo

// Consultas
$facturalo->consultas->ruc('20601476551');
$facturalo->consultas->dni('12345678');
$facturalo->consultas->tipoCambio('2026-10-30');
// Código de producto SUNAT para un ítem, por su descripción
$facturalo->consultas->codigoProductoSunat('laptop core i5', limite: 3);
// ¿Existe en el Catálogo N.° 25? SUNAT observa un código inválido (3496) y lo rechaza desde 2028
$facturalo->consultas->validarCodigoProductoSunat('43211503'); // [codigo, valido, descripcion]

// Webhooks enviados
$facturalo->webhooks->listar(['estado' => 'error']);
$facturalo->webhooks->reenviar($eventoId);
// Si tu endpoint no responde 2xx, Facturalo reintenta el webhook hasta 5 veces.

// SIRE (periodo YYYYMM)
$facturalo->sire->ventas->resumen('202610');
$facturalo->sire->compras->comprobantes('202610', ['page' => 1, 'perPage' => 100]);

// Reportes de ventas (también en los planes de Facturalo API)
$facturalo->reportes->ventas(['desde' => '2026-12-01', 'hasta' => '2026-12-31']);
// ['resumen' => ..., 'porDia' => ..., 'porProducto' => ..., 'porCajero' => ..., 'porMedio' => ..., 'documentos' => ...]
```

## Saldo y uso del plan

```php
$saldo = $facturalo->saldo();
// ['saldo' => 12.4, 'comprobantesConSaldo' => 124, 'disponibles' => 212, 'puedeEmitir' => true, 'plan' => ['cupoMes' => 500, 'usadosMes' => 412, ...], 'recargarUrl' => ...]
if ($saldo['disponibles'] !== null && $saldo['disponibles'] < 50) {
    // avisa para recargar en $saldo['recargarUrl'] antes de recibir un 402
}
```

`disponibles` suma lo que queda del cupo del mes y lo que paga el saldo (`null` = sin límite). Si `puedeEmitir` es `false`, `motivo['codigo']` es el mismo que respondería la emisión (`SALDO_INSUFICIENTE`, `QUOTA_EXCEEDED`…). Solo lee: el saldo se recarga en la consola.

## Recibir webhooks

Facturalo firma cada webhook con `hash_hmac('sha256', $cuerpo, $secret)` en el header `X-Facturalo-Firma`. Verifica siempre con el **cuerpo crudo**:

```php
use Facturalo\Exception\FacturaloSignatureVerificationException;
use Facturalo\Webhook;

// Laravel
Route::post('/webhooks/facturalo', function (Request $request) {
    try {
        $evento = Webhook::construirEvento(
            $request->getContent(),
            $request->header('X-Facturalo-Firma'),
            config('services.facturalo.webhook_secret'),
        );
    } catch (FacturaloSignatureVerificationException) {
        abort(401);
    }

    if ($evento['evento'] === 'documento.sunat.respuesta') {
        // $evento['documento']['id'], $evento['sunat']['estado'], $evento['enlaces']['pdf']...
    }

    return response()->noContent();
});
```

En PHP sin framework usa `file_get_contents('php://input')` y `$_SERVER['HTTP_X_FACTURALO_FIRMA']`. El secreto (`whsec_...`) está en la consola, el menú de la empresa, opción **Webhooks**, y es distinto en Demo y Live.

## Cuenta: empresas y establecimientos

Con el token de usuario (`user_sk_...`) puedes dar de alta empresas desde tu propio software:

```php
use Facturalo\FacturaloCuentaClient;

$cuenta = new FacturaloCuentaClient(getenv('FACTURALO_USER_TOKEN'));
$empresa = $cuenta->empresas->crear([
    'ruc' => $ruc, 'nombre' => $nombre, 'direccion' => $direccion,
    'departamento' => $departamento, 'provincia' => $provincia, 'distrito' => $distrito,
    'codigoPostal' => $ubigeo,
    'sunat' => ['solUsuario' => $usuarioSol, 'solClave' => $claveSol],
]);
$cuenta->empresas->actualizarWebhook($empresa['id'], ['demo' => 'https://mi-sistema.pe/webhooks/facturalo']);
```

Saldo compartido: si registras a tus clientes, una empresa tuya puede pagar sus comprobantes con su saldo (S/ 0.10 + IGV c/u) y ellas no necesitan plan propio. Envía `saldoDe` al crearlas (con `topeComprobantesMes` opcional), o vincúlalas después:

```php
$cuenta->empresas->guardarSaldoCompartido($otraEmpresaId, $miEmpresaId, ['topeComprobantesMes' => 500]); // saldoDe null desvincula
$cuenta->empresas->guardarSaldoCompartido($otraEmpresaId, $miEmpresaId, ['suspendida' => true]); // la frena sin quitarla
$info = $cuenta->empresas->saldoCompartido($miEmpresaId); // saldo y consumo del mes por RUC
```

## Errores

| Excepción | Cuándo |
|---|---|
| `FacturaloValidationException` | 400 / 422. `getErrors()` trae los errores por campo |
| `FacturaloAuthenticationException` | 401: token inválido o regenerado |
| `FacturaloPermissionException` | 403: el token no puede hacer esto. `getErrorCode()` dice por qué (p. ej. `PLAN_SIN_API`) |
| `FacturaloNotFoundException` | 404: no existe en este entorno |
| `FacturaloRateLimitException` | 429 |
| `FacturaloConnectionException` | Red o timeout (default 90 s) |
| `FacturaloApiException` | Clase base de las HTTP, con `getStatus()`, `getErrorCode()` y `getBody()`. Los 402 de plan llegan como esta clase |

Errores de plan (`getErrorCode()`, con constantes en `FacturaloApiException`):

| Código | HTTP | Qué significa |
|---|---|---|
| `PLAN_SIN_API` | 403 | El plan Gratis no incluye la API de producción (`sk_live_`). Está incluida en los planes de pago de Facturalo ERP (Básico, Pro, Negocio) y en los de Facturalo API. En demo (`sk_test_`) la API funciona en todos los planes |
| `PLAN_SOLO_API` | 403 | Tu plan API no incluye los módulos de negocio (punto de venta, cotizaciones, inventario, compras, cuentas). Reportes de ventas y SIRE sí están incluidos |
| `CLAVE_SOLO_WOOCOMMERCE` | 403 | La clave del plugin de WooCommerce solo sirve para emitir y consultar un comprobante |
| `BILLING_REQUIRED` / `BILLING_SUSPENDED` | 402 | Sin plan activo, o pendiente de pago |
| `QUOTA_EXCEEDED` / `SALDO_INSUFICIENTE` | 402 | Se usó el cupo del mes y no hay saldo |
| `PLAN_SIN_GUIAS` | 402 | El plan no incluye guías de remisión |
| `PLAN_NO_DISPONIBLE` | 422 | Una empresa con plan de Facturalo ERP intentó contratar un plan de Facturalo API (su plan de pago ya incluye la API) |

```php
use Facturalo\Exception\FacturaloApiException;
use Facturalo\Exception\FacturaloPermissionException;

try {
    $facturalo->documentos->enviar($documento);
} catch (FacturaloPermissionException $e) {
    if ($e->getErrorCode() === FacturaloApiException::PLAN_SIN_API) {
        // Elige un plan Básico, Pro o Negocio en console.facturalo.pe/plan/planes
    }
    throw $e;
}
```

Las consultas (`GET`) se reintentan solas ante 429/5xx y fallos de red. Los envíos nunca se reintentan automáticamente, para no emitir dos veces el mismo comprobante.

## Licencia

MIT © Consultia Digital S.A.C. (Facturalo)
