# PD SEO Herramientas

Plugin de WordPress de Proyectos Digitales para corregir el SEO de una web página a página desde Claude, por MCP: Rank Math (títulos, descripciones, robots, canónicas, redirecciones, robots.txt), textos alternativos, textos y bloques de Elementor, imágenes externas, categorías y schema. Cada cambio comprueba la página antes y después y, si algo falla, se deshace solo (historial, copias, pausa de seguridad y vigilancia por cron).

También corrige el problema LSSI de Site Kit + Complianz: las etiquetas de Google no se cargan hasta que el visitante acepta las cookies de estadística, y el acceso con Google no se carga en la parte pública hasta que acepta las de preferencias (se desactiva con `add_filter( 'pd_seo_bloquear_acceso_google', '__return_false' );`).

Desde la 1.6.0 lleva las funciones para cumplir la guía de evidencias LSSI de Red.es sin entrar al panel: bloquear terceros hasta el consentimiento, completar los textos legales de Complianz, completar las cookies de la política y corregir enlaces. Las reglas se guardan en la opción `pd_seo_lssi`.

## Requisitos

- WordPress 7.1 o superior (lleva en el núcleo la API de Abilities, el adaptador MCP y el acceso OAuth: no hace falta ningún plugin adaptador).
- PHP 7.4 o superior.
- Rank Math (gratis o PRO) para las funciones de SEO; Elementor para las de bloques.

## Instalación en una web de la flota

1. Descargar el zip de la última versión (carpeta `pd-seo-herramientas`).
2. Plugins › Añadir nuevo › Subir plugin › activar.
3. En claude.ai › Ajustes › Conectores › Añadir conector personalizado: nombre de la web y la URL MCP de la web (la misma forma que la del conector de Kozinart, cambiando el dominio). Iniciar sesión con un usuario administrador de esa web y aprobar.
4. En el chat, pedir «lista las abilities» para comprobar que aparecen las `pd-seo/*`.

## Paquetes de correcciones

Las correcciones propuestas para una web (redirecciones, textos alternativos, textos, etc.) son datos de cliente y no van en el plugin. Se guardan en `wp-content/uploads/pd-seo/paquetes/<nombre>.json` (carpeta protegida), con la ability `pd-seo/paquete-guardar`, y se revisan y aplican con `paquete-ver` y `paquete-aplicar`. La carpeta `data/` del plugin se sigue leyendo por compatibilidad, pero no debe contener JSON de clientes.

## Enlace con la app de clientes (desde 1.4.0)

El portal (PD Portal Clientes) se conecta con un usuario **Editor** y su contraseña de aplicación, nunca con un administrador.

- Entradas del blog: acepta en `wp/v2/posts` el campo `meta` con `rank_math_title`, `rank_math_description` y `rank_math_focus_keyword` (solo entradas, solo quien puede editarlas).
- `GET /wp-json/pd-seo/v1/portal-resumen?desde=N&dias=28&vigilar[]=…`: cambios aplicados del historial con número mayor que N y totales de Search Console con las 100 búsquedas principales, más las vigiladas que estén entre las 1.000 primeras. Solo lectura. Los datos de Google se leen como el administrador que conectó Site Kit (`pd_seo_lector_sitekit`), con informes fijos; el portal no puede pedir otra cosa. 6 horas en caché.
- Conexión en un clic (1.5.0): el usuario «pd-portal» y su contraseña de aplicación «PD Portal» los crea el plugin. Desde la Flota del portal (`POST /wp-json/pd-seo/v1/portal-conectar`, solo administradores) o pegando en Herramientas → PD SEO la clave de conexión de la ficha del cliente (un solo uso, caduca en una hora; solo se acepta el portal clientes.proyectosdigitales.es, filtro `pd_seo_portales`). Cada conexión anula la contraseña anterior. El usuario «pd-portal» tiene permisos recortados (filtro `pd_seo_portal_permisos_vetados`): sin HTML libre (unfiltered_html), sin páginas, sin tocar ni borrar entradas de otros, sin usuarios, temas ni plugins. La clave solo se acepta por https.
- Para apagarlo en una web: `define( 'PD_SEO_SIN_PORTAL', true );` en `wp-config.php`.

## Actualizaciones (desde 1.2.0)

Cada web consulta la última versión publicada en GitHub (Releases) y se actualiza sola. Para publicar una versión: cambiar el número en `pd-seo-herramientas.php` (cabecera y `PD_SEO_VER`), subirlo a `main` y crear la etiqueta `vX.Y.Z`; la acción `.github/workflows/version.yml` crea la versión con el zip y el manifiesto. El repositorio tiene que ser público. Una web concreta se excluye con `define( 'PD_SEO_SIN_AUTO', true );` en `wp-config.php`.

## Versiones

- 1.6.2: cookies de Complianz — se vacía la caché de objetos de cada cookie tocada (su asistente pisaba los cambios al sincronizar), `cookies-ver` y `cookies-completar` trabajan en el idioma del sitio o en el que se pida, y se puede asignar servicio y finalidad para quitar el grupo «Misceláneas».
- 1.6.1: `lssi-bloquear` vacía la lista de scripts que Complianz guarda 30 minutos; sin eso la regla nueva no se aplicaba y el cambio se deshacía solo.
- 1.6.0: cumplimiento LSSI sin entrar al panel (guía de evidencias de Red.es): `lssi-estado` (terceros que se cargan sin consentimiento), `lssi-bloquear` (scripts e iframes de terceros retenidos por Complianz hasta el consentimiento), `lssi-texto-legal` (identificación del titular y apartados propios junto a los documentos de Complianz), `cookies-ver` y `cookies-completar` (caducidad y función de las cookies de la política), `enlaces-ver` y `enlace-cambiar` (enlaces de Elementor y de menús). El acceso con Google de Site Kit no se carga en la parte pública hasta aceptar preferencias.
- 1.5.0: conexión con la app de clientes en un clic: crea el usuario «pd-portal» (Editor, o Gestor de la tienda) y su contraseña de aplicación y se la entrega al portal, desde su Flota (`POST pd-seo/v1/portal-conectar`) o con la clave de conexión pegada en Herramientas → PD SEO. Aspecto por defecto de las entradas hechas con la plantilla de la casa si la web no tiene plantilla de entradas de Elementor.
- 1.4.0: enlace con la app de clientes (PD Portal) sin ser administrador: título, descripción y palabra clave de Rank Math en las entradas por la REST (usuario Editor) y resumen de solo lectura `pd-seo/v1/portal-resumen` (historial aplicado y Search Console vía Site Kit). Se apaga con `PD_SEO_SIN_PORTAL`.
- 1.3.0: abilities `actualizaciones-ver` y `actualizar` (plugins, temas y versiones menores de WordPress, de una en una y con comprobación de la portada).
- 1.3.1: `actualizar` comprueba la versión que queda instalada de verdad y avisa si WordPress no ha aplicado la actualización.
- 1.2.0: actualización automática desde GitHub; abilities `instalar-plugin` (solo carpeta de descargas de la agencia o WordPress.org) y `plugins-ver`; Search Console y Analytics por Site Kit (`medicion-estado`, `preparar-medicion`, `medicion-leer`).
- 1.1.0: paquetes de correcciones en `uploads/pd-seo/paquetes/` y ability `paquete-guardar`; el JSON de Kozinart sale del plugin.
- 1.0.6: bloques y ajustes de Elementor, schema de servicio y FAQ, cookies (LSSI), medición, tema.
- 1.0.3: imágenes externas, categorías, estado de página.
- 1.0.0 a 1.0.2: núcleo, red de seguridad, Rank Math, textos alternativos, redirecciones, robots.txt.
