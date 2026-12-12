# PD SEO Herramientas

Plugin de WordPress de Proyectos Digitales para corregir el SEO de una web página a página desde Claude, por MCP: Rank Math (títulos, descripciones, robots, canónicas, redirecciones, robots.txt), textos alternativos, textos y bloques de Elementor, imágenes externas, categorías y schema. Cada cambio comprueba la página antes y después y, si algo falla, se deshace solo (historial, copias, pausa de seguridad y vigilancia por cron).

También corrige el problema LSSI de Site Kit + Complianz: las etiquetas de Google no se cargan hasta que el visitante acepta las cookies de estadística.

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

## Actualizaciones (desde 1.2.0)

Cada web consulta la última versión publicada en GitHub (Releases) y se actualiza sola. Para publicar una versión: cambiar el número en `pd-seo-herramientas.php` (cabecera y `PD_SEO_VER`), subirlo a `main` y crear la etiqueta `vX.Y.Z`; la acción `.github/workflows/version.yml` crea la versión con el zip y el manifiesto. El repositorio tiene que ser público. Una web concreta se excluye con `define( 'PD_SEO_SIN_AUTO', true );` en `wp-config.php`.

## Versiones

- 1.3.0: abilities `actualizaciones-ver` y `actualizar` (plugins, temas y versiones menores de WordPress, de una en una y con comprobación de la portada).
- 1.3.1: `actualizar` comprueba la versión que queda instalada de verdad y avisa si WordPress no ha aplicado la actualización.
- 1.2.0: actualización automática desde GitHub; abilities `instalar-plugin` (solo carpeta de descargas de la agencia o WordPress.org) y `plugins-ver`; Search Console y Analytics por Site Kit (`medicion-estado`, `preparar-medicion`, `medicion-leer`).
- 1.1.0: paquetes de correcciones en `uploads/pd-seo/paquetes/` y ability `paquete-guardar`; el JSON de Kozinart sale del plugin.
- 1.0.6: bloques y ajustes de Elementor, schema de servicio y FAQ, cookies (LSSI), medición, tema.
- 1.0.3: imágenes externas, categorías, estado de página.
- 1.0.0 a 1.0.2: núcleo, red de seguridad, Rank Math, textos alternativos, redirecciones, robots.txt.
