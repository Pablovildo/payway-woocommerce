# Guía completa del plugin

**Español** · [English](guide.en.md) · [Português](guia.pt-BR.md)

Versión documentada: 0.1.3. Última actualización: 31 de diciembre de 2026.

## 1. Resumen

Este plugin cobra con tarjeta en tiendas WooCommerce de Argentina a través de [Payway](https://documentacion-ventasonline.payway.com.ar) (ex Decidir). Está pensado para trabajar junto con [Antifraude ClearSale para WooCommerce](https://github.com/Pablovildo/clearsale-woocommerce): le entrega todos los datos de la tarjeta que necesita el análisis de fraude.

**Estado:** listo para que un equipo técnico lo valide. **Todavía no se debe usar en producción**, porque faltan las pruebas de la [sección 10](#10-qué-está-probado-y-qué-falta).

Es un proyecto independiente, escrito desde cero. No es un producto oficial de Payway ni de ClearSale.

## 2. Cómo funciona

1. **El cliente completa la tarjeta.** El número y el código de seguridad van directo del navegador a Payway, que devuelve un token de un solo uso.
2. **La tienda cobra.** El servidor envía a Payway el token, el importe y las cuotas con la clave privada.
3. **Payway responde.** El plugin guarda el resultado, consulta los datos confirmados de la tarjeta y recién entonces marca el pedido como pagado.
4. **ClearSale recibe el pedido** con la tarjeta completa y los datos personales se borran de la tienda.

### Uno o dos pasos

Payway configura cada comercio en una de estas modalidades. El plugin la reconoce por la respuesta: no hay que elegir nada.

| Modalidad | Al pagar | Con ClearSale |
|---|---|---|
| Un paso | Se cobra. El pedido pasa a "Procesando" | El análisis ocurre después del cobro. Si se rechaza, el comercio decide si devuelve |
| Dos pasos | Se autoriza sin cobrar. El pedido queda "En espera" | El análisis ocurre **antes** del cobro. Si se aprueba, se cobra; si se rechaza, se anula |

**Recomendación:** pide a Payway la modalidad de dos pasos. Evita cobrar y devolver compras fraudulentas. Payway da 15 días corridos para cobrar una autorización. Visa Débito no admite esta modalidad.

### Protección contra cobros dobles

- Cada intento lleva una referencia única. Si la respuesta de Payway se pierde, el plugin busca el pago por esa referencia en lugar de cobrar otra vez.
- Si no se sabe qué pasó, el pedido queda "En espera" y se consulta solo durante unas 40 horas: a los 2 minutos la primera vez, y cada vez con más espera. El cliente ve que su pago se está confirmando.
- Si después de tres consultas Payway no conoce el pago, el pedido pasa a "Fallido" y el cliente puede reintentar.
- Un doble clic no genera dos cobros.
- Si el pedido se cancela mientras el pago está en duda y después aparece una autorización, se anula. Si aparece un cobro, el pedido vuelve a "Procesando" con una nota de **ATENCIÓN**: hay que prepararlo o devolver el dinero.
- Si el cliente paga a la vez con otro medio, el pedido conserva ese otro pago. Una autorización de Payway se anula sola; un cobro se avisa con una nota de **ATENCIÓN** para devolverlo desde el panel de Payway.
- Mientras el pago no está confirmado, el pedido no se envía a ClearSale. Una aprobación de ClearSale no da por pagado un pedido sin pago.
- Si la tarea programada se corta o el plugin estuvo desactivado, una revisión diaria retoma las consultas, y también los cobros y anulaciones pendientes.

## 3. Requisitos

- WordPress 6.5, WooCommerce 8.2 y PHP 7.4, o versiones posteriores.
- Tienda en pesos argentinos (ARS) y HTTPS en producción.
- Clave pública y clave privada de Payway para cada ambiente. Las entrega soporte@payway.com.ar.
- WP-Cron en funcionamiento, para confirmar pagos sin respuesta y repetir cobros o anulaciones que fallaron.
- Para el análisis de fraude, Antifraude ClearSale para WooCommerce 0.7.2 o posterior. Actualiza los dos plugins juntos.

Funciona con la página de pago clásica, la de bloques y la página "Pagar pedido", y con HPOS.

## 4. Instalación

1. Sube el ZIP en **Plugins > Añadir nuevo > Subir plugin** y actívalo.
2. Abre **WooCommerce > Ajustes > Pagos > Payway**.
3. Deja activo el ambiente de pruebas y carga sus claves. Al guardar se comprueba la conexión.
4. Completa los planes de las tarjetas que tengas habilitadas.
5. Activa la pasarela y haz una compra de prueba.

Puede convivir con otro plugin de Payway: usa un identificador propio, `pwfw`. Para no mostrar dos veces el mismo medio, activa uno solo.

Para generar el ZIP desde el repositorio, ejecuta `bin/build.sh`. El archivo queda en `dist/`.

## 5. Ajustes

| Ajuste | Uso |
|---|---|
| Activar | Muestra la pasarela en la tienda |
| Título y Descripción | Textos que ve el cliente |
| Ambiente | Pruebas o producción. Un pago se devuelve siempre en el ambiente donde se cobró |
| Claves | Públicas y privadas de cada ambiente. La privada nunca se muestra después de guardarla, tampoco en la API de WooCommerce |
| Nombre en el resumen | Hasta 25 caracteres, para el resumen de la tarjeta |
| Tarjetas y cuotas | Planes de cada tarjeta |
| ClearSale | En dos pasos, cobra al aprobar y anula al rechazar. La pantalla avisa si falta configurar algo |
| Cybersource | Pide a Payway que no use Cybersource. Solo hace falta si los pagos se rechazan con `cybersource_error` |

Las claves también se pueden definir en `wp-config.php`, que es más seguro:

```php
define( 'PWFW_PUBLIC_KEY_LIVE', '…' );
define( 'PWFW_PRIVATE_KEY_LIVE', '…' );
define( 'PWFW_PUBLIC_KEY_TEST', '…' );
define( 'PWFW_PRIVATE_KEY_TEST', '…' );
```

### Planes de cuotas

Cada plan se escribe `cuotas=código:coeficiente`. El código y el coeficiente son opcionales.

| Texto | Qué ofrece |
|---|---|
| `1` | Un pago |
| `1, 3, 6` | 1, 3 y 6 cuotas sin recargo |
| `1, 6:1.15` | 1 pago, o 6 cuotas con 15 % de recargo |
| `3=13` | 3 cuotas, informadas a Payway con el código de plan 13 |
| Vacío | La tarjeta no se ofrece |

- El recargo se agrega al pedido como "Costo de financiación", sin impuestos. Consulta con tu contador si corresponde sumarlos.
- Si el cliente cambia a otro medio de pago, el recargo se quita del pedido.
- Payway y ClearSale reciben el mismo total que muestra el pedido.
- Las tarjetas de débito y prepagas solo admiten 1 cuota.
- El comercio es responsable de informar el costo financiero total que exige la normativa argentina. El plugin muestra cuota y total, no el CFT.

## 6. Uso con ClearSale

1. Instala y configura Antifraude ClearSale para WooCommerce.
2. En sus ajustes, elige **Payway (pwfw)** en "Medios de pago a analizar".
3. Si operas en dos pasos, agrega **En espera** en "Estados que inician el análisis".
4. Desactiva el modo pasivo cuando quieras que las decisiones se apliquen. En modo pasivo, las autorizaciones se cobran o anulan a mano.

### Datos que recibe ClearSale

| Dato | Campo de ClearSale | Origen |
|---|---|---|
| Primeros 6 dígitos (BIN) | `CardBin` | Payway |
| Últimos 4 dígitos | `CardEndNumber` | Payway |
| Titular | `CardHolderName` | Payway |
| DNI del titular | `LegalDocument` | Payway |
| Vencimiento | `CardExpirationDate` | Formulario |
| Marca | `CardType` | Tarjeta elegida, validada por Payway |
| Cuotas | `QtyInstallments` | Plan elegido |
| Cupón | `Nsu` | Payway |
| ID del pago | `TRANSACTION_ID` | Payway |
| Importe con recargo | `Amount`, `TotalOrder` | Pedido |

"Payway" significa que el dato se consulta a Payway después del pago: no se confía en lo que envió el navegador. Si esa consulta falla, se usa el del formulario.

Si en ClearSale se configuró un campo propio para el documento del comprador, ese dato tiene prioridad sobre el DNI del titular.

## 7. Operación diaria

| Tarea | Cómo se hace |
|---|---|
| Devolver todo o una parte | Botón **Reembolsar** del pedido |
| Cobrar una autorización | Acción "Payway: cobrar la autorización", o pasar el pedido a "Procesando" o "Completado" |
| Anular una autorización | Acción "Payway: anular la autorización y cancelar", o cancelar el pedido |
| Averiguar un pago sin confirmar | Acción "Payway: consultar el pago" |

- Se cobra el total actual del pedido. Payway puede rechazar un importe fuera del rango configurado para el comercio.
- Si no se puede cobrar, el pedido vuelve a "En espera" y el motivo queda en las notas. Cuando el cobro o la anulación hacen falta por el estado del pedido o por la decisión de ClearSale, se reintentan solos durante unas 40 horas. Si tampoco se logra, una nota de **ATENCIÓN** pide revisarlo en el panel de Payway.
- Cancelar un pedido ya cobrado **no** devuelve el dinero: usa **Reembolsar**.
- Una decisión de ClearSale no cobra un pedido que ya se canceló, falló o se reembolsó. Si alguien cambió el estado antes, una nota avisa que la autorización sigue sin cobrar ni anular.
- Si el pedido se cancela mientras Payway está cobrando la autorización, el cobro puede quedar hecho. El pedido pasa a "Procesando" con una nota de **ATENCIÓN**: prepáralo o devuelve el dinero.
- Si vuelves a activar "cobrar al aprobar" después de tenerlo apagado, la revisión diaria cobra las autorizaciones vigentes que ClearSale aprobó mientras tanto.
- Si Payway rechaza una devolución o una anulación, no se registra como hecha y el motivo queda a la vista. Al cancelar un pedido autorizado, mira la nota: si la anulación falló, la autorización sigue activa hasta que un reintento la anule. También puedes usar la acción de anular o el panel de Payway.
- Si Payway no confirma una devolución, revisa el pago en su panel antes de repetirla. Al repetirla, el plugin compara el saldo con Payway: si ya estaba hecha, solo la registra; si los importes no coinciden, no devuelve nada.

## 8. Seguridad y privacidad

- El número completo y el código de seguridad nunca llegan a la tienda. Los campos no tienen nombre y WooCommerce no puede enviarlos ni guardarlos.
- El token no se guarda.
- Titular, DNI y vencimiento se guardan solo si ClearSale analiza la pasarela. Se borran cuando ClearSale recibe el pedido, o si el pago falla, se cancela o se devuelve; si el pedido queda abandonado, a los siete días. También al desinstalar.
- En el pedido quedan BIN, últimos 4 dígitos, marca, cuotas, cupón e IDs, como historial.
- Los registros (**WooCommerce > Estado > Registros**, origen `payway`) no contienen datos personales, de tarjeta ni claves.
- La API REST de WooCommerce y sus webhooks no incluyen titular, DNI ni vencimiento. Guardar los ajustes por la API sin clave privada conserva la que ya estaba.
- El formulario está en la página de la tienda, así que el comercio sigue teniendo obligaciones PCI DSS. Confirma con Payway qué cuestionario corresponde.
- Menciona a Payway y a ClearSale en la política de privacidad.

## 9. Problemas frecuentes

| Síntoma | Causa probable |
|---|---|
| La pasarela no aparece | Faltan claves o planes, la moneda no es ARS o producción no tiene HTTPS |
| "No pudimos conectar con Payway" en el formulario | Clave pública incorrecta, sin conexión o una política de seguridad de contenido (CSP) que bloquea a Payway |
| "El número no corresponde a la tarjeta elegida" | El cliente eligió crédito con una tarjeta de débito, o al revés |
| Rechazo con `cybersource_error` | El comercio tiene Cybersource activo: usa el ajuste "Cybersource" o pide a Payway que lo desactive |
| Pedido "En espera" sin cobrar | Comercio en dos pasos, o pago sin confirmar. Mira el bloque "Payway" del pedido |
| ClearSale no recibe el pedido | Mira el aviso del ajuste "ClearSale" |

Si usas CSP, permite en `connect-src`: `https://ventasonline.payway.com.ar` y, para pruebas, `https://developers.decidir.com`.

## 10. Qué está probado y qué falta

| Prueba | Resultado |
|---|---|
| Compra en el ambiente de pruebas real de Payway, página clásica, un paso, 6 cuotas con recargo | Correcta |
| Compra real de prueba en "Pagar pedido" y en bloques, dos pasos | Correcta |
| Cobro y anulación de autorizaciones, devolución parcial y total en Payway | Correctos |
| Envío de esos pedidos al sandbox real de ClearSale | Aceptados con todos los datos de la tabla anterior |
| Ningún envío del navegador a la tienda contiene el número ni el código | Comprobado en las tres páginas |
| Rechazos, respuestas perdidas, doble clic y cortes, con respuestas simuladas | Correctos |
| WordPress 7.2 con WooCommerce 11.4 (con y sin HPOS) y WordPress 6.5 con WooCommerce 8.2 (este último con la versión 0.1.0) | Correctos, con PHP 8.3 |

Dos aclaraciones sobre esas compras:

- Payway bloquea los navegadores automatizados. En la prueba, el pedido del token lo hizo un programa intermediario con los datos exactos del formulario. Falta repetirlo a mano en un navegador común.
- La decisión final de ClearSale se simuló: su sandbox respondió "recibido".

Falta, antes de producción:

- [ ] Compra manual con un navegador de computadora y uno de teléfono.
- [ ] Compra con las claves de prueba del propio comercio.
- [ ] Rechazo real de una tarjeta: el ambiente de pruebas de Payway aprueba todo.
- [ ] Decisión de ClearSale recibida por webhook.
- [ ] Primera compra en producción de bajo importe, con su devolución.
- [ ] Cada tarjeta y plan que se vaya a ofrecer, incluidos los códigos de plan.
- [ ] PHP 7.4.

## 11. Limitaciones

- **3D Secure:** no está incluido. La documentación pública de Payway explica cómo iniciarlo, pero el segundo paso no está disponible con las claves públicas de prueba. Para sumarlo hacen falta claves de un comercio con 3DS habilitado.
- **Cybersource:** no se envían sus datos. El análisis lo hace ClearSale. Se pueden agregar con el filtro `pwfw_payment_request`.
- **No incluye:** tarjetas guardadas, suscripciones, pagos en efectivo, link de pago, pagos divididos ni otras monedas.
- **Sin avisos de Payway:** su documentación no ofrece un webhook. Una devolución hecha en el panel de Payway no se refleja en WooCommerce.
- **Dos tarjetas en una compra:** no se admite.

## 12. Contrato para otros plugins

Los datos se leen del pedido con las funciones de WooCommerce (`$order->get_meta()`), compatibles con HPOS. Ya están guardados cuando el pedido cambia de estado.

| Metadato | Contenido |
|---|---|
| `_pwfw_payment` | `id`, `state` (`captured`, `authorized` o `voided`), `mode`, `reference`, `cents`, `refunded`, `returned`, `method_id`, `brand`, `bin`, `last4`, `installments`, `rate`, `ticket`, `authorization`, `time` |
| `_pwfw_card` | `holder`, `document`, `expiry` (MM/AAAA). Temporal |
| `_pwfw_pending` | Intento abierto. Se borra cuando el pedido termina de cambiar de estado |

| Filtro | Uso |
|---|---|
| `pwfw_payment_request` | Completar el pago antes de enviarlo a Payway |
| `pwfw_cards` | Cambiar tarjetas y planes |
| `pwfw_keep_card_data` | Guardar titular, DNI y vencimiento aunque ClearSale no esté activo |

Con el plugin de ClearSale usa sus puntos de extensión: `csfw_payment_data`, `csfw_legal_document`, `csfw_order_submitted` y `csfw_status_received`.

## 13. Estructura del código

| Archivo | Función |
|---|---|
| `src/Gateway.php` | Pasarela, ajustes y validación del formulario |
| `src/Blocks.php` | Página de pago de bloques |
| `src/Payments.php` | Cobrar, confirmar, capturar, anular y devolver |
| `src/Api.php`, `src/ApiException.php` | Cliente de la API de Payway |
| `src/Cards.php` | Medios de pago y planes |
| `src/CardData.php` | Datos temporales del titular |
| `src/ClearSale.php` | Integración con ClearSale |
| `src/Messages.php` | Mensajes de rechazo |
| `src/OrderAdmin.php` | Bloque y acciones del pedido |
| `assets/` | Formulario de tarjeta |
| `tests/integration.php` | Pruebas automáticas |

```bash
WP_PATH=/ruta/a/un/wordpress/de/prueba php tests/integration.php
```

Usa un sitio descartable: la prueba crea pedidos y cambia los ajustes.
