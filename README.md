# Magic Links Router (WordPress)

Crea **enlaces mágicos** (CPT) con **token** y **vencimiento** para permitir acceso semipúblico, propagar cookie y **redirigir** a una URL destino. Incluye **shortcode** de protección de contenido y un **router** que reconoce el token en query/cookie.

- **CPT**: `magic_link` (no público, UI en admin).
- **Token**: `_magic_token` (string).
- **Redirect**: `_magic_redirect` (URL).
- **Payload**: `_magic_payload` (texto/JSON opcional).
- **Vencimiento**: `_magic_expires_at` (timestamp UNIX).
- **Cookie**: `mltk` (guarda token para sesiones posteriores).

> Compatibilidad **legacy**: sin namespaces, sin tipados modernos, sin `static` en closures. Probado en PHP 7.4/8.x.

---

## Índice
1. [Instalación](#instalación)
2. [Uso rápido](#uso-rápido)
3. [Estructura del plugin](#estructura-del-plugin)
4. [Campos del CPT](#campos-del-cpt)
5. [Shortcode](#shortcode)
6. [Router y flujo](#router-y-flujo)
7. [Cookies](#cookies)
8. [Hooks (Filters & Actions)](#hooks-filters--actions)
   - [Listado de filters](#filters)
   - [Listado de actions](#actions)
   - [Ejemplos de uso](#ejemplos)
9. [Troubleshooting](#troubleshooting)
10. [Changelog](#changelog)
11. [Licencia](#licencia)

---

## Instalación

1. Copia la carpeta `magic-links-router` a `wp-content/plugins/`.
2. Activa **Magic Links Router** en **Plugins**.
3. Verás el menú **Magic Links** en el admin.

> Si migras desde una versión con namespaces/Composer, no es necesario `vendor/`. Esta versión carga todo por `require_once`.

---

## Uso rápido

1. Crea un **Magic Link** en **Magic Links → Añadir nuevo**.
2. Define:
   - **Token** (ej. `ABC123`).
   - **Redirect URL** (ej. `https://tusitio.com/curso`).
   - **Días de vigencia** (entre **1** y **365**).
3. Visita/Comparte una URL con `?mltk=ABC123`.  
   - El router guardará una **cookie** con el token.
   - Redirigirá a la **Redirect URL** (si se definió).

**Contenido protegido**:
```text
[magic_valid_semipublic enforce_redirect="false"]
  Este contenido requiere estar logueado o tener token válido.
[/magic_valid_semipublic]
