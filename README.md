# Facturación 14

Portal de Sistema 14 para cuentas con rol **Cliente**, **Administrador** o **Administrador B**. La consulta y emisión de documentos se limitan a la cartera y las empresas relacionadas con cada cuenta.

## Configuración

El portal lee su propio `.env`. La copia inicial conserva las credenciales y sigue conectándose a la base de datos actual. Para usar otra instancia, configura en ese archivo la base de datos, las credenciales y la URL del portal. La base de datos debe contener el esquema de Sistema 14 y los datos de las carteras y los permisos de emisión.

La sesión usa su propia cookie y los XML de complementos se guardan en `storage/fiscal/complements`. Los motores de PDF y QR se cargan desde las dependencias instaladas en esta carpeta. Los logos de empresas también se pueden colocar en `assets/company-logos`, con el nombre de archivo registrado.

El portal puede publicarse en la raíz de un sitio o bajo una ruta como `/facturacion_14/`. Con Apache, habilita las reglas de `.htaccess`. En otro servidor, bloquea el acceso HTTP al `.env` y a `config`, `src`, `views`, `vendor` y `storage`. El portal requiere PHP 8.2 o posterior con PDO MySQL, cURL, DOM, GD, MBString, OpenSSL y ZIP. Las dependencias PHP se instalan con `composer install --no-dev`.

### Variables opcionales

- `FACTURACION_COMPLEMENT_STORAGE` permite indicar otro directorio para los XML, preferentemente fuera de la raíz pública.
- `FACTURACION_SESSION_NAME` cambia el nombre de la cookie de sesión independiente.
- `FACTURACION_WEBAUTHN_ORIGIN` permite indicar un origen HTTPS específico para el portal, compatible con `WEBAUTHN_RP_ID`. Por defecto se usa `WEBAUTHN_ORIGIN` del `.env` local.

## Carga de documentos de proveedor

Envía `POST index.php?provider_document=upload` con `multipart/form-data`. Incluye el archivo en `provider_document` y el token del formulario en `csrf_token`, junto con la cookie de sesión del portal. Se admiten PDF, JPG y PNG de hasta 10 MB.

Si la base del portal todavía no tiene la tabla, créala con `database/migrations/20261204_create_preingreso_provedores.sql`. Cada carga registra `id_usuario`, `id_cartera`, `ruta_relativa` y `procesado = 0` en `preingreso_provedores`. Los archivos se guardan directamente en `storage/10.io/csftemp/`.

La API responde con HTTP `201` y JSON con `ok: true`, `preingreso_id` y `path`. El campo `path` sigue siendo relativo al proyecto. Los errores se devuelven como JSON con `ok: false` y `message`.

### Descargar y eliminar desde n8n

Configura `FACTURACION_PROVIDER_API_TOKEN` en el servidor con un secreto aleatorio de al menos 32 caracteres. En n8n, guárdalo como credencial y envíalo en la cabecera `Authorization: Bearer <token>`. Estas dos operaciones no usan la sesión del portal.

- **Descargar:** `GET index.php?provider_document=download`. Devuelve el archivo adjunto.
- **Eliminar:** `DELETE index.php?provider_document=delete`. Devuelve HTTP `200` y JSON con `ok: true` y `path`. Si el archivo ya no existe, devuelve `404`.

En ambos casos, envía el campo `ruta_relativa` del registro o el `path` devuelto por la carga como parámetro de consulta `path`. Deja que el nodo HTTP Request de n8n codifique el parámetro. El token permite operar sobre los archivos de `csftemp`. El borrado del archivo conserva el registro de preingreso.
