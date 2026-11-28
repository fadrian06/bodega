![La bodeguita](readme-title.svg)

[![PHP 8.4.28+](https://img.shields.io/badge/PHP-8.4.28%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![SQLite](https://img.shields.io/badge/SQLite-local-003B57?logo=sqlite&logoColor=white)](https://www.sqlite.org/)
[![MySQL](https://img.shields.io/badge/MySQL-production-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Google Identity Services](https://img.shields.io/badge/Auth-Google%20Identity%20Services-4285F4?logo=google&logoColor=white)](https://developers.google.com/identity/gsi/web)
[![Website](https://img.shields.io/website?url=https%3A%2F%2Ffaslatam.000.pe%2Fbodega%2F)](https://faslatam.000.pe/bodega/)

Aplicación web en español para administrar proveedores, compras, producciones, productos, fiados, clientes y usuarios. Está hecha con PHP y PDO; usa SQLite localmente y puede usar MySQL en producción.

## Iniciar en XAMPP

1. Copia la carpeta `bodega` dentro de `C:\xampp\htdocs`.
2. Inicia Apache desde el panel de XAMPP.
3. En Google Cloud Console, crea un cliente OAuth 2.0 de tipo **Aplicación web** y agrega `http://localhost` como origen JavaScript autorizado. No se requiere una URL de redirección: el inicio usa Google Identity Services en modo emergente.
4. Crea `storage/config.local.php` con el ID de cliente creado:

   ```php
   <?php
   return [
       'google_client_id' => 'TU-ID.apps.googleusercontent.com',
   ];
   ```

   Reemplaza el valor de ejemplo por el ID real. El archivo está excluido de Git y del despliegue automático por FTP; en el servidor, súbelo manualmente una sola vez a `storage/config.local.php`. La carpeta `storage` ya está protegida contra acceso web. También se admite la variable de entorno `GOOGLE_CLIENT_ID` como alternativa.
5. Abre `http://localhost/bodega/` y usa el botón de Google. La primera cuenta Gmail verificada se registra como administradora; luego el administrador debe agregar los demás usuarios antes de que inicien sesión.

En XAMPP, la base local se crea automáticamente en `storage/bodega.sqlite`. Apache debe poder escribir dentro de `storage`; esa carpeta está protegida con `.htaccess` para impedir que el navegador descargue la base de datos. El servidor necesita conexión HTTPS saliente a Google para verificar cada credencial.

## MySQL en producción

Crea una base de datos MySQL y un usuario desde el panel de tu hosting, y concédele acceso a esa base. Agrega la configuración `database` al mismo `storage/config.local.php` que contiene `google_client_id`:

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

Reemplaza todos los valores de ejemplo con los datos del panel del hosting. Sube el archivo manualmente por FTP a `storage/config.local.php`; está excluido del repositorio y de los despliegues automáticos. La aplicación creará las tablas faltantes al conectarse y requiere la extensión PHP `pdo_mysql`; SQLite sigue siendo el valor predeterminado cuando no se configura `database`.

**El cambio de motor no copia datos de SQLite a MySQL.** Si ya tienes registros en producción, conserva una copia de `storage/bodega.sqlite` y migra esos datos antes de cambiar la configuración; al apuntar a una base MySQL vacía, la aplicación iniciará allí con datos vacíos.

## PWA y uso sin conexión

La aplicación se puede instalar desde el menú del navegador cuando se sirve por HTTPS (o desde `localhost`). Después de abrirla al menos una vez con conexión, el service worker conserva únicamente la interfaz y sus recursos estáticos para volver a abrirla sin internet. Compras, productos, pagos, inicio de sesión y el resto de los datos siguen requiriendo conexión con el servidor; por seguridad, la API y sus respuestas no se guardan en la caché del dispositivo.

## Despliegue por FTPS

El workflow `.github/workflows/deploy.yml` despliega automáticamente cada push a `main` y también se puede iniciar manualmente desde la pestaña **Actions** de GitHub. En **Settings → Secrets and variables → Actions**, crea estos secretos:

- `FTP_SERVER`: host FTP, sin `ftp://` ni `https://`.
- `FTP_USERNAME` y `FTP_PASSWORD`: credenciales de una cuenta FTPS con acceso al directorio web.
- `FTP_SERVER_DIR`: directorio remoto de la aplicación, por ejemplo `public_html/bodega/`; debe terminar en `/`.

El servidor debe admitir FTPS explícito en el puerto 21. El despliegue excluye `storage/config.local.php` y la base SQLite con sus archivos auxiliares, además de omitir pruebas y documentación.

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

La aplicación crea las tablas que falten con el esquema SQL vigente; no ejecuta migraciones históricas ni importa datos entre motores. El esquema incluye `purchases.supplier_rif`, `purchases.date`, `purchases.time`, `purchase_items.product_name`, `fiados.client_nickname`, `fiados.date`, `fiado_items.product_name`, `fiado_items.product_price_usd` y `productions.product_name`, `date` y `cost`. Cuando se requiera un cambio futuro del esquema, se añadirá la migración correspondiente para conservar los datos existentes.

## Requisitos

- PHP 8.4.28 o superior.
- Extensiones `pdo_sqlite` para desarrollo local y `pdo_mysql` para producción MySQL, además de `mbstring`, `fileinfo` y sesiones de PHP.
- Apache con permiso de escritura en `storage` y `AllowOverride` habilitado para respetar la regla de acceso de `.htaccess`.

La API verifica en el servidor las credenciales de Google y exige que el correo Gmail esté verificado y coincida con el `GOOGLE_CLIENT_ID` configurado. Las cuentas existentes se vinculan automáticamente al iniciar con el mismo Gmail; los usuarios agregados después deben ser dados de alta primero por un administrador. La sesión usa cookie `HttpOnly` y token CSRF en las operaciones de escritura. Para producción, habilita HTTPS y conserva copias de seguridad periódicas de la base MySQL configurada.