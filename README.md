# La bodeguita

Aplicación web en español para administrar proveedores, compras, producción, inventario, fiados, clientes y usuarios. Está hecha con PHP y SQLite, sin bibliotecas PHP de terceros.

## Iniciar en XAMPP

1. Copia la carpeta `bodega` dentro de `C:\xampp\htdocs`.
2. Inicia Apache desde el panel de XAMPP.
3. En Google Cloud Console, crea un cliente OAuth 2.0 de tipo **Aplicación web** y agrega `http://localhost` como origen JavaScript autorizado. No se requiere una URL de redirección: el inicio usa Google Identity Services en modo emergente.
4. Define la variable de entorno `GOOGLE_CLIENT_ID` con el ID de cliente creado, en el entorno de Apache/PHP. En XAMPP puedes usar `SetEnv GOOGLE_CLIENT_ID "tu-id-de-cliente"` en la configuración de Apache y reiniciar Apache.
5. Abre `http://localhost/bodega/` y usa el botón de Google. La primera cuenta Gmail verificada se registra como administradora; luego el administrador debe agregar los demás usuarios antes de que inicien sesión.

La base de datos se crea automáticamente en `storage/bodega.sqlite`. Apache debe poder escribir dentro de `storage`; esa carpeta está protegida con `.htaccess` para impedir que el navegador descargue la base de datos. El servidor necesita conexión HTTPS saliente a Google para verificar cada credencial.

## Qué incluye

- Resumen con compras, inventario, pagos de fiados y saldos por cobrar.
- CRUD de proveedores con nombre y RIF.
- Compras relacionadas con un proveedor, ID personalizado, fecha, hora, tasa, cliente, productos con subtotal en USD o Bs, precio de venta editable y cálculo del costo unitario en USD. Un producto escrito que no exista se agrega automáticamente al catálogo.
- Pagos de compras en USD o Bs con tasa de conversión individual.
- Registro de producción por lote, con producto existente o nuevo, fecha, cantidades y costo total en USD o Bs; el costo en Bs requiere tasa de cambio.
- Productos agregados desde compras o producción, con precio de venta en USD y existencias calculadas automáticamente.
- Fiados asociados a clientes, con productos del catálogo, cantidades y pagos en USD o Bs.
- Las existencias son las cantidades compradas más las producidas menos las fiadas. Al editar o eliminar movimientos, el stock se recalcula y se impide reducirlo por debajo de lo ya fiado.
- Costo unitario de cada lote de producción y costo promedio ponderado en el inventario, combinando compras y producción.
- CRUD de clientes por apodo y usuarios registrados por Gmail; todos ingresan exclusivamente mediante Google.
- Búsqueda en los listados.

Las cantidades admiten fracciones. Los costos de producción se conservan en su moneda original y se convierten a USD para calcular el costo unitario; el inventario muestra el costo promedio ponderado de compras y producción como referencia, sin modificar automáticamente el precio de venta. Registrar compras actualiza los precios de venta. No hay ajuste manual del stock: los productos y sus existencias provienen del historial de compras, producción y fiados.

Al actualizar una base existente, la aplicación migra los identificadores personalizados de compras y las referencias de proveedores, productos y clientes conservando los movimientos y pagos. El esquema actual usa `purchases.purchases_supplier_rif`, `purchases.date`, `purchases.time`, `purchase_items.product_name`, `fiados.client_nickname`, `fiados.date`, `fiado_items.product_name`, `fiado_items.product_price_usd` y `productions.product_name`, `date` y `cost`. También elimina `fiados.note`, `fiados.created_at`, `productions.note` y `productions.created_at`; las notas antiguas se descartan. La aplicación además renombra `businesses` a `suppliers`, hace `users.email` la clave primaria, elimina columnas obsoletas de productos y usuarios, limpia los logos y convierte descripciones antiguas en referencias a productos. Finalmente, `clients.nickname`, `products.name` y `suppliers.rif` son claves primarias naturales; si la base contiene valores vacíos o duplicados (ignorando mayúsculas/minúsculas), la migración se detiene para evitar asociaciones incorrectas.

## Requisitos

- PHP 8.1 o superior.
- Extensiones `pdo_sqlite`, `mbstring`, `fileinfo` y sesiones de PHP.
- Apache con permiso de escritura en `storage` y `AllowOverride` habilitado para respetar la regla de acceso de `.htaccess`.

La API verifica en el servidor las credenciales de Google y exige que el correo Gmail esté verificado y coincida con el `GOOGLE_CLIENT_ID` configurado. Las cuentas existentes se vinculan automáticamente al iniciar con el mismo Gmail; los usuarios agregados después deben ser dados de alta primero por un administrador. La sesión usa cookie `HttpOnly` y token CSRF en las operaciones de escritura. Para producción, habilita HTTPS y conserva copias de seguridad de `storage/bodega.sqlite`.