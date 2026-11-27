# La bodeguita

Aplicación web en español para administrar proveedores, compras, inventario, fiados, clientes y usuarios. Está hecha con PHP y SQLite, sin dependencias externas.

## Iniciar en XAMPP

1. Copia la carpeta `bodega` dentro de `C:\xampp\htdocs`.
2. Inicia Apache desde el panel de XAMPP.
3. Abre `http://localhost/bodega/`.
4. En el primer ingreso, crea la cuenta administradora con nombre, Gmail y una contraseña de al menos 8 caracteres.

La base de datos se crea automáticamente en `storage/bodega.sqlite`. Apache debe poder escribir dentro de `storage`; esa carpeta está protegida con `.htaccess` para impedir que el navegador descargue la base de datos.

## Qué incluye

- Resumen con compras, inventario, pagos de fiados y saldos por cobrar.
- CRUD de proveedores con logo y RIF; se aceptan imágenes PNG, JPG y WEBP de hasta 2 MB.
- Compras relacionadas con un proveedor, ID personalizado, fecha, hora, tasa, cliente, productos con subtotal en USD o Bs y cálculo del costo unitario en USD.
- Pagos de compras en USD o Bs con tasa de conversión individual.
- Productos con precio de venta en USD y existencias disponibles.
- Fiados asociados a clientes, con productos del catálogo o descripciones manuales, cantidades y pagos en USD o Bs.
- Los fiados de productos del catálogo descuentan existencias. Al editar o eliminar el fiao se restituyen las unidades correspondientes.
- CRUD de clientes por apodo y usuarios con nombre, Gmail y contraseña cifrada.
- Búsqueda en listados y exportación CSV de compras, fiados o productos.

Las cantidades admiten fracciones. Los totales y saldos se calculan y muestran en dólares; se conserva en cada producto y pago la moneda y la tasa utilizadas. El registro de una compra no modifica automáticamente las existencias: el catálogo se ajusta desde Productos y los fiados vinculados a productos descuentan stock.

## Requisitos

- PHP 8.1 o superior.
- Extensiones `pdo_sqlite`, `mbstring`, `fileinfo` y sesiones de PHP.
- Apache con permiso de escritura en `storage` y `AllowOverride` habilitado para respetar la regla de acceso de `.htaccess`.

Las claves se almacenan con `password_hash`; la API usa consultas preparadas, sesión `HttpOnly` y token CSRF en las operaciones de escritura. Para producción, habilita HTTPS y conserva copias de seguridad de `storage/bodega.sqlite`.