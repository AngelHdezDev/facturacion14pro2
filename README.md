# Facturación 14

Portal de Sistema 14 para cuentas con rol **Cliente**, **Administrador** o **Administrador B**. La consulta y emisión de documentos se limitan a la cartera y las empresas relacionadas con cada cuenta.

## Configuración

El portal lee su propio `.env`. La copia inicial conserva las credenciales y sigue conectándose a la base de datos actual. Para usar otra instancia, configura en ese archivo la base de datos, las credenciales y la URL del portal. La base de datos debe contener el esquema de Sistema 14 y los datos de las carteras y los permisos de emisión.

La sesión usa su propia cookie y los XML de complementos se guardan en `storage/fiscal/complements`. Los motores de PDF y QR se cargan desde las dependencias instaladas en esta carpeta. Los logos de empresas también se pueden colocar en `assets/company-logos`, con el nombre de archivo registrado.

Cada empresa emisora autorizada puede facturar a las razones sociales registradas en la cartera del usuario.

El portal puede publicarse en la raíz de un sitio o bajo una ruta como `/facturacion_14/`. Con Apache, habilita las reglas de `.htaccess`. En otro servidor, bloquea el acceso HTTP al `.env` y a `config`, `src`, `views`, `vendor` y `storage`. El portal requiere PHP 8.2 o posterior con PDO MySQL, cURL, DOM, GD, MBString, OpenSSL y ZIP. Las dependencias PHP se instalan con `composer install --no-dev`.

### Variables opcionales

- `FACTURACION_COMPLEMENT_STORAGE` permite indicar otro directorio para los XML, preferentemente fuera de la raíz pública.
- `FACTURACION_SESSION_NAME` cambia el nombre de la cookie de sesión independiente.
- `FACTURACION_WEBAUTHN_ORIGIN` y `FACTURACION_WEBAUTHN_RP_ID` configuran el origen HTTPS y el dominio de las passkeys del portal. Si se omiten, se usan `WEBAUTHN_ORIGIN` y `WEBAUTHN_RP_ID`, respectivamente.

### Passkeys en facturacion14.com

Configura estos valores en el `.env` de producción del portal.

```dotenv
APP_URL=https://facturacion14.com
WEBAUTHN_ENABLED=true
FACTURACION_WEBAUTHN_ORIGIN=https://facturacion14.com
FACTURACION_WEBAUTHN_RP_ID=facturacion14.com
SESSION_SECURE_COOKIE=true
SESSION_COOKIE_DOMAIN=""
```

Conserva el valor existente de `WEBAUTHN_HANDLE_SECRET` si ya está configurado. Si falta, configura un secreto aleatorio de al menos 32 caracteres. Las passkeys registradas con el RP ID `sistema14.com` deben registrarse de nuevo en `facturacion14.com`.

## Asistente de cartera

El botón **Asistente de cartera** está disponible para los roles Cliente, Administrador y Administrador B con una cartera asignada. Cada cuenta consulta su propia cartera. El chat usa la conexión del portal, incluidas las credenciales `DB_USERNAME` y `DB_PASSWORD` de su `.env`. Usa la sesión del portal configurada con `FACTURACION_SESSION_NAME` y `APP_TIMEZONE` para interpretar fechas. Configura `APP_TIMEZONE=America/Mexico_City`.

La cuenta del portal necesita `SELECT` en las fuentes de facturación, cartera y STP descritas en `src/ClientChatQueries.php`, además de las tablas que leen `ClientPortalAccess` y los servicios de documentos. El chat escribe solo en las tablas de historial de Sistema 14 (`s14_chat_conversaciones`, `s14_chat_mensajes` y `s14_chat_consultas`). Guarda las conversaciones con alcance `portal-clientes:v1:` seguido de la firma del usuario, cartera y empresas. Las consultas y archivos de facturas y complementos respetan la cartera y las empresas en contexto. Movimientos asignados conserva el alcance por cartera. Mi cartera aplica además las empresas en contexto y el periodo del módulo. La consulta de PPD considera pendiente el saldo mayor a medio centavo, como la selección de facturas para complementos.

- `DEEPSEEK_API_KEY` habilita la interpretación de preguntas abiertas con el modelo Flash. Las búsquedas directas y el formato de las respuestas se resuelven en PHP.
- `S14_CHAT_REVIEW_WEBHOOK_URL` habilita **Enviar a revisión**. Configura un destino HTTPS autorizado que valide el origen `portal-clientes`, deduplique por `Idempotency-Key` y aplique sus permisos al leer la conversación.

### Chat de Sistema 14 en iframe

Para que el botón de los clientes con una cartera asignada abra el iframe, configura en el servidor de Facturación 14:

```dotenv
S14_CHAT_IFRAME_URL=https://sistema14.ejemplo.com/?chat_iframe=1
S14_CHAT_PORTAL_ORIGIN=https://clientes.ejemplo.com
S14_CHAT_IFRAME_API_KEY=
```

Genera la API key con `bin2hex(random_bytes(32))` y configura el mismo valor en el servidor de Sistema 14. Usa el origen público exacto del portal, con el puerto cuando corresponda. Las URL deben usar HTTPS fuera de loopback. En Laragon, la base indicada para Sistema 14 es `http://localhost/proyec_14/proyect_14/?chat_iframe=1`.

Con Apache, la ruta `GET /api/chat-ticket` se publica bajo la carpeta del portal. En otros servidores, configura esa ruta para que ejecute `index.php?chat_ticket=1`. El portal envía a Sistema 14 únicamente el ID de usuario de la sesión y el origen configurado. Sistema 14 valida la cuenta y su cartera y emite el ticket. El navegador lo entrega al iframe mediante `postMessage`. La CSP permite cargar el iframe desde el origen configurado.

El historial del iframe lo gestiona Sistema 14. Los roles Administrador y Administrador B conservan el chat local. El chat local también se usa para clientes cuando la configuración del iframe está incompleta.

## Carga de documentos de proveedor

Envía `POST index.php?provider_document=upload` con `multipart/form-data`. Incluye el archivo en `provider_document` y el token del formulario en `csrf_token`, junto con la cookie de sesión del portal. Se admiten PDF, JPG y PNG de hasta 10 MB.

La carga guarda el archivo en `storage/10.io/csftemp/` y registra el usuario, la cartera, la ruta relativa y `procesado = 0` en `preingreso_provedores`. Después envía un POST multipart a `https://n8n.srv924237.hstgr.cloud/webhook/analizar-documento` con la URL firmada en `url` y la cartera de la sesión en `id_cliente`.

La API responde con HTTP `201` y los campos `ok`, `preingreso_id`, `path`, `url`, `n8n_notificado`, `clave_corta_id`, `validado` y `message`. El webhook devuelve los datos del proveedor como objeto o como lista de un elemento. Para una constancia aceptada, Facturación 14 busca el RFC en `claves_cortas` dentro de la cartera de la sesión. Si existe, actualiza los datos recibidos en el registro existente y conserva su ID. Si el RFC es nuevo, crea el registro. El campo `fecha` del webhook se guarda en `fecha_mod` cuando viene informado. El preingreso queda procesado después de guardar la clave. Si n8n solo confirma la recepción, `clave_corta_id` es `null` y el preingreso queda pendiente.

La URL firmada dura diez minutos y admite varios `HEAD` y `GET` sin sesión. En el último paso del flujo, n8n puede enviar `DELETE` a la misma URL para eliminar el archivo. Responde con HTTP `204`, incluso si el archivo ya se eliminó. El registro de preingreso se conserva. Si venció el enlace, usa el borrado con token descrito abajo.

Configura la dirección HTTPS pública en `FACTURACION_PROVIDER_PUBLIC_URL` si se usa una dirección distinta de `APP_URL`. Cuando `APP_URL` apunta al portal general `sistema14.com`, se usa `https://dev.facturacion14pro.com.10h.io/` para los documentos. Incluye el subdirectorio del portal, si lo hay. La dirección puede terminar con `/index.php`.

### Acceso con token

Configura `FACTURACION_PROVIDER_API_TOKEN` con un secreto aleatorio de al menos 32 caracteres. En ambas operaciones envía el token en la cabecera `Authorization: Bearer <token>` y el campo `path` como parámetro de consulta.

- **Descargar** mediante `GET index.php?provider_document=download`. Esta operación conserva el archivo.
- **Eliminar** mediante `DELETE index.php?provider_document=delete`. Sirve también para retirar un documento cuyo enlace venció antes de usarse.
