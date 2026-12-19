![La bodeguita](resources/img/banner.svg)

[![PHP 8.4.28+](https://img.shields.io/badge/PHP-8.4.28%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![SQLite](https://img.shields.io/badge/SQLite-local-003B57?logo=sqlite&logoColor=white)](https://www.sqlite.org/)
[![MySQL](https://img.shields.io/badge/MySQL-production-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Google Identity Services](https://img.shields.io/badge/Auth-Google%20Identity%20Services-4285F4?logo=google&logoColor=white)](https://developers.google.com/identity/gsi/web)
[![Website](https://img.shields.io/website?url=https%3A%2F%2Ffaslatam.000.pe%2Fbodega%2F)](https://faslatam.000.pe/bodega/)

Aplicación web en español para administrar proveedores, compras, ventas, producciones, productos, combos, retiros de inventario, fiados, clientes, usuarios y roles. Está hecha con PHP y PDO; usa SQLite localmente y puede usar MySQL en producción.

## Iniciar en XAMPP

1. Copia la carpeta `bodega` dentro de `C:\xampp\htdocs`.
2. Inicia Apache desde el panel de XAMPP.
3. En Google Cloud Console, crea un cliente OAuth 2.0 de tipo **Aplicación web** y agrega `http://localhost` como origen JavaScript autorizado. No se requiere una URL de redirección: el inicio usa Google Identity Services en modo emergente.
4. Crea `.env.php` en la raíz de `bodega` con el ID de cliente creado:

   ```php
   <?php
   return [
       'google_client_id' => 'TU-ID.apps.googleusercontent.com',
   ];
   ```

   Reemplaza el valor de ejemplo por el ID real. El archivo está excluido de Git y del despliegue automático por FTP; en el servidor, súbelo manualmente una sola vez a la raíz como `.env.php`. Configura el servidor para bloquear el acceso HTTP directo a este archivo. También se admite la variable de entorno `GOOGLE_CLIENT_ID` como alternativa.
5. Abre `http://localhost/bodega/` y usa el botón de Google. La primera cuenta Gmail verificada se registra como administradora; luego el administrador debe agregar los demás usuarios antes de que inicien sesión.

En XAMPP, la base local se crea automáticamente en `database/database.sqlite`. Apache debe poder escribir dentro de `database`; configura el servidor para impedir que el navegador descargue la base de datos. Si ya tienes una base SQLite de una versión anterior, muévela a `database/database.sqlite` antes de actualizar; el despliegue no copia ni mueve archivos de datos. El servidor necesita conexión HTTPS saliente a Google para verificar cada credencial y al servicio BCV cuando solicites actualizar la tasa desde esa fuente; si no está disponible, puedes editarla manualmente.

## MySQL en producción

Crea una base de datos MySQL y un usuario desde el panel de tu hosting, y concédele acceso a esa base. Agrega la configuración `database` al mismo `.env.php` que contiene `google_client_id`:

```php
<?php
return [
    'google_client_id' => 'TU-ID.apps.googleusercontent.com',
    'database' => [
        'driver' => 'mysql',
        'host' => 'HOST_MYSQL_DEL_HOSTING',
        'port' => 3306,
        'name' => 'NOMBRE_DE_LA_BASE',
        'username' => 'USUARIO_MYSQL',
        'password' => 'CONTRASENA_MYSQL',
        'charset' => 'utf8mb4',
    ],
];
```

Reemplaza todos los valores de ejemplo con los datos del panel del hosting. Sube el archivo manualmente por FTP a la raíz como `.env.php`; está excluido del repositorio y de los despliegues automáticos. La aplicación creará las tablas faltantes al conectarse y requiere la extensión PHP `pdo_mysql`; SQLite sigue siendo el valor predeterminado cuando no se configura `database`.

**El cambio de motor no copia datos de SQLite a MySQL.** Si ya tienes registros en producción, conserva una copia de `database/database.sqlite` y migra esos datos antes de cambiar la configuración; al apuntar a una base MySQL vacía, la aplicación iniciará allí con datos vacíos.

## Despliegue por FTPS

El workflow `.github/workflows/deploy.yml` despliega automáticamente cada push a `main` y también se puede iniciar manualmente desde la pestaña **Actions** de GitHub. En **Settings → Secrets and variables → Actions**, crea estos secretos:

- `FTP_SERVER`: host FTP, sin `ftp://` ni `https://`.
- `FTP_USERNAME` y `FTP_PASSWORD`: credenciales de una cuenta FTPS con acceso al directorio web.
- `FTP_SERVER_DIR`: directorio remoto de la aplicación, por ejemplo `public_html/bodega/`; debe terminar en `/`.

El servidor debe admitir FTPS explícito en el puerto 21. El despliegue excluye `.env.php`, `.env.example.php`, `composer.json`, `composer.lock` y las bases SQLite con sus archivos auxiliares en `database/`, además de omitir pruebas y documentación.

## Qué incluye

- Resumen con compras, ventas, inventario, pagos de fiados y saldos por cobrar.
- Nombre de la bodega personalizable desde el botón de edición junto a la marca en el menú lateral.
- Tasa general $ → Bs editable y actualizable desde BCV; se sugiere en adelantos y abonos de fiados, y cada pago conserva la tasa aplicada.
- CRUD de proveedores con nombre y RIF.
- CRUD de marcas; puedes agregarlas desde Marcas o al escribir una marca nueva en la ficha del producto. Al borrar una marca asignada, sus productos se conservan y quedan sin marca.
- Compras relacionadas con un proveedor, ID personalizado, fecha, hora, tasa, cliente, productos con subtotal en $ o Bs, precios de venta y de fiado editables y cálculo del costo unitario en $. Los combos restringidos a Compras no requieren precios para clientes y comprarlos no modifica sus precios guardados. Al escribir un producto nuevo se solicita su código manual y nombre; la descripción usada al crearlo puede añadirse como alias.
- Pagos de compras en $ o Bs con tasa de conversión individual.
- Registro de pagos de compras y fiados directamente desde las acciones de sus historiales.
- Ventas con fecha y cliente obligatorio, productos o combos y uno o varios pagos en $ o Bs; el total debe quedar pagado al registrar o editar la venta. El cliente puede elegirse o agregarse al escribirlo, y las ventas se pueden editar o eliminar.
- Productos con código manual como clave primaria, nombre estable, marca, presentación y alias. Puedes agregarlos desde Productos o al escribirlos en Compras; en ambos casos se pide el código. Puedes eliminar un producto que solo tenga existencias iniciales y ningún movimiento o relación; los productos usados en compras, ventas, producciones, recetas, combos, fiados o retiros no se pueden eliminar.
- Categorías independientes, sin categorías preinstaladas. Puedes escribir una nueva categoría directamente al agregar o editar un producto.
- Combos con varios productos, precios de venta y fiado editables y disponibilidad calculada por el producto incluido con menos unidades completas. Puedes escribir productos nuevos desde el combo, ingresando su código; los combos se pueden marcar como disponibles para clientes o restringidos a Compras. En los combos restringidos, los precios para clientes son opcionales y se conservan sin cambios al registrar compras.
- Producciones genéricas con descripción, fecha, cantidad, insumos consumidos y precios de venta y fiado; la sección Recetas permite crear, editar, reutilizar y eliminar recetas. El costo estimado suma las cantidades consumidas por el costo de compra más alto de cada insumo.
- Registro de retiros de productos o combos por consumo o regalo; cada movimiento guarda fecha y cantidad, y descuenta del inventario los productos que incluye el combo.
- El Resumen muestra la actividad reciente y permite abrir un historial cronológico unificado de compras, ventas, fiados, producciones y retiros, respetando los permisos asignados a cada usuario.
- En la ficha y las sugerencias, los productos se presentan como marca → nombre → presentación. `brand_name` referencia `brands.name`; la marca se puede elegir o escribir en el campo con sugerencias y se registra al guardar. Los nombres alternativos se conservan como alias; las compras muestran el nombre estable del producto, no una descripción de factura independiente. También se puede asignar categoría y unidad de medida (unidad, kilogramo o litro), indicar existencias iniciales y administrar precios de venta y fiado.
- Fiados asociados a clientes, con productos o combos, cantidades, adelantos y pagos en $ o Bs. Puedes crear un cliente escribiendo su apodo al anotar un fiado; cada artículo usa el precio de fiado actual como valor inicial, pero permite indicar otro para ese fiado.
- Las existencias suman existencias iniciales, compras y productos elaborados; restan ventas, insumos consumidos, fiados y retiros. Los combos no tienen existencias independientes: se descuentan los productos que incluyen y cada disponibilidad se recalcula automáticamente; las ventas y los retiros conservan una instantánea de lo que incluye el combo para que editarlo no altere movimientos pasados.
- La tabla de Productos muestra el costo unitario de compra más alto. Cada producción estima su costo usando los insumos del lote y el mayor costo de compra de cada producto.
- CRUD de clientes por apodo y usuarios registrados por Gmail; todos ingresan exclusivamente mediante Google. Los usuarios pueden tener distintos roles y un administrador puede activar o desactivar su acceso.
- CRUD de roles con permisos por sección. El rol Administrador se crea automáticamente con todos los permisos, y no se puede editar ni eliminar; los roles asignados a usuarios tampoco se pueden eliminar.
- Búsqueda en los listados.

Las cantidades admiten fracciones según la unidad y la opción de decimales del producto. Al registrar una producción, puedes elegir un producto existente o escribir uno nuevo con su código manual. Las recetas guardadas en la sección Recetas permiten repetir lotes y se pueden gestionar por separado de las producciones. El costo de un lote se calcula con el costo unitario de compra más alto de cada insumo; no modifica automáticamente sus precios. Registrar una compra o producción puede actualizar los precios de venta y de fiado del producto. Cuando cambia el precio de fiado general de un producto o combo, se actualizan los artículos de los fiados que aún tengan pago pendiente, incluso si tenían un precio particular; los fiados pagados conservan su importe. Al editar la composición de un combo, las ventas, fiados y retiros anteriores conservan la composición original registrada.

La aplicación crea las tablas que falten con el esquema SQL vigente; no importa datos entre motores. `products.code` es la clave primaria; `products.name` es una clave interna única y estable para conservar las relaciones históricas, mientras `official_name` puede repetirse entre marcas y presentaciones. La migración asigna códigos `LEGACY-*` a productos existentes y conserva sus nombres, existencias y movimientos. También guarda el nombre de compra en el producto y la descripción original de cada renglón en `purchase_items.purchase_name`, además de migrar las marcas existentes a `brands`. Al conectarse, convierte `products.category` en referencias a `categories` y conserva las categorías existentes; una instalación nueva no incluye categorías preinstaladas. Las antiguas categorías predeterminadas Leche y Quesos se eliminan si están inactivas y ningún producto las usa; si tienen productos asociados, se conservan. En bases anteriores, el consumo histórico de leche (`productions.milk_quantity`) se convierte en filas de `production_inputs` antes de retirar esa columna. También migra `products.price_usd` a `products.fiado_price_usd` y crea `products.sale_price_usd` conservando el precio anterior en ambos campos; renombra `fiado_items.product_price_usd` a `fiado_items.product_fiado_price_usd` sin perder los precios históricos. Las producciones usan `production_inputs`, `production_recipes` y `production_recipe_inputs`; los combos y sus composiciones se guardan en `combos` y `combo_products`, y sus movimientos históricos en tablas de instantáneas relacionadas. `combos.available_to_customers` determina si se pueden usar en Ventas, Fiados y Retiros; los combos restringidos siguen disponibles para Compras. Los retiros conservan el usuario asociado (`user_email` con clave foránea a `users.email`); los retiros anteriores quedan con usuario nulo. La primera cuenta existente y los usuarios de instalaciones previas reciben el rol Administrador; los permisos se verifican en el servidor y las listas de datos se filtran según las secciones autorizadas.

La descripción del párrafo anterior sobre `official_name` corresponde al esquema anterior. En el esquema vigente, `official_name` se elimina y sus valores se conservan como alias, incluso cuando se repiten; `products.brand_name` es una referencia opcional a `brands.name` y queda en `NULL` al borrar una marca.

Las existencias iniciales se guardan en `products.initial_stock`. La aplicación crea las tablas que falten con el esquema vigente; no ejecuta migraciones de esquemas anteriores, que ya fueron actualizados en producción. Los cambios futuros de esquema deben incluir migraciones que preserven los datos y sean compatibles con SQLite y MySQL.

Las compras separan los combos en `purchase_combos` y los productos recibidos en `purchase_products`; `purchase_products.purchase_combo_id` enlaza los componentes de una compra de combo con la línea correspondiente y queda `NULL` para productos comprados individualmente.

Las ventas separan sus encabezados en `sales`, los combos en `sale_combos`, los productos directos en `sale_products` y las instantáneas de componentes en `sale_combo_products`; los pagos se conservan en `sale_payments`.

Los retiros se guardan en `withdrawals`, `withdrawal_products`, `withdrawal_combos` y `withdrawal_combo_products`. Los componentes de cada combo se conservan por unidad de combo, como en Ventas.

## Desarrollo y pruebas

- `routes/api.php` contiene la API, el esquema y las reglas de negocio; `index.php` prepara la aplicación y sus encabezados; la interfaz vive en `resources/js/app.js` y `resources/css/app.css`.
- Para activar la verificación automática antes de cada commit, ejecuta una vez `git config core.hooksPath .githooks` desde la carpeta del proyecto. El hook ejecuta la sintaxis de PHP y JavaScript, todas las pruebas `tests/*-test.php` y `git diff --cached --check`; si algo falla, Git cancela el commit. Después de clonar el repositorio hay que activar el hook de nuevo, ya que Git no comparte esta configuración local.
- Las pruebas de regresión están en `tests/`. Para ejecutarlas todas en PowerShell:

  ```powershell
  Get-ChildItem tests\*-test.php | ForEach-Object { php $_.FullName; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE } }
  ```

- Sin el hook, valida cambios ejecutando `php -l routes/api.php`, `php -l index.php`, `node --check resources/js/app.js` cuando corresponda y `git diff --check`.
- Los cambios de esquema deben conservar los datos existentes y funcionar tanto con SQLite como con MySQL; las verificaciones deben cubrir las relaciones y los cálculos de inventario afectados.

## Requisitos

- PHP 8.4.28 o superior.
- Extensiones `pdo_sqlite` para desarrollo local y `pdo_mysql` para producción MySQL, además de `mbstring`, `fileinfo` y sesiones de PHP.
- Apache con permiso de escritura en `database` y `AllowOverride` habilitado para respetar las reglas de acceso de `.htaccess`.

La API verifica en el servidor las credenciales de Google y exige que el correo Gmail esté verificado y coincida con el `GOOGLE_CLIENT_ID` configurado. Las cuentas existentes se vinculan automáticamente al iniciar con el mismo Gmail; los usuarios agregados después deben ser dados de alta primero por un administrador. El nombre y el avatar se toman del perfil verificado de Google y se mantienen en la sesión, sin guardarse en la tabla `users`. La sesión usa cookie `HttpOnly` y token CSRF en las operaciones de escritura. Para producción, habilita HTTPS y conserva copias de seguridad periódicas de la base MySQL configurada.