# Payway para WooCommerce

**Guía completa · Complete guide · Guia completo:** [Español](https://github.com/Pablovildo/payway-woocommerce/blob/main/docs/guia.es.md) · [English](https://github.com/Pablovildo/payway-woocommerce/blob/main/docs/guide.en.md) · [Português](https://github.com/Pablovildo/payway-woocommerce/blob/main/docs/guia.pt-BR.md)

Plugin de WooCommerce para cobrar con tarjeta en Argentina con Payway (ex Decidir). Entrega a [Antifraude ClearSale para WooCommerce](https://github.com/Pablovildo/clearsale-woocommerce) todos los datos que necesita el análisis de fraude. Es un proyecto independiente, no un producto oficial de Payway ni de ClearSale.

**Estado: 0.1.2, en desarrollo.** Probado con los ambientes de prueba reales de Payway y ClearSale. Faltan una compra manual y pruebas con las claves del comercio: no usar en producción.

## Qué hace

- Cobra con crédito, débito y prepagas, con cuotas y recargo por plan.
- Envía el número y el código de la tarjeta directo a Payway: nunca pasan por la tienda.
- Informa a ClearSale BIN, últimos 4 dígitos, titular, DNI, vencimiento, marca, cuotas, cupón e ID del pago, confirmados con Payway.
- En comercios de dos pasos, cobra cuando ClearSale aprueba y anula cuando rechaza.
- Evita cobros dobles aunque se pierda la respuesta de Payway.
- Devuelve todo o una parte desde el pedido.
- Funciona con la página de pago clásica, la de bloques, "Pagar pedido" y HPOS.

No incluye 3D Secure, tarjetas guardadas ni suscripciones. Mira las [limitaciones](https://github.com/Pablovildo/payway-woocommerce/blob/main/docs/guia.es.md#11-limitaciones).

## Requisitos

WordPress 6.5, WooCommerce 8.2 y PHP 7.4 o superiores. Claves pública y privada de Payway.

## Instalación

1. Genera el ZIP con `bin/build.sh` y súbelo en **Plugins > Añadir nuevo > Subir plugin**.
2. Abre **WooCommerce > Ajustes > Pagos > Payway**.
3. Carga las claves de pruebas y los planes de cada tarjeta. Al guardar se comprueba la conexión.
4. En los ajustes de ClearSale, elige **Payway (pwfw)** en "Medios de pago a analizar". Si operas en dos pasos, agrega "En espera" en "Estados que inician el análisis".

## Desarrollo

```bash
WP_PATH=/ruta/a/un/wordpress/de/prueba php tests/integration.php
```

Usa un sitio descartable: la prueba crea pedidos y cambia los ajustes.
