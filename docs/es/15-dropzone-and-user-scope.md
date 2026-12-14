# 15 — Componente Dropzone sin modal y aislamiento por usuario (`user_scope`)

> **Introducido en:** `v0.3.0` (`<twig:LiveUX:FileManager:Dropzone />` y `user_scope`)

Esta guía paso a paso para principiantes explica dos funciones clave introducidas en **`v0.3.0`**:
1. Confinar automáticamente a cada usuario autenticado de Symfony a su propia subcarpeta privada (**`user_scope`**), mientras los administradores (`ROLE_ADMIN`) ven todas las carpetas desde la raíz.
2. Insertar el componente ligero **`<twig:LiveUX:FileManager:Dropzone />`** directamente dentro de formularios y Symfony UX LiveComponents sin abrir diálogos modales — con pestaña **"Mis archivos"** para seleccionar en 1 clic.

<p align="center">
  <img src="../images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal-less Dropzone Component (Light & Dark Mode)" width="100%">
</p>

---

## Paso 1: Configurar un perfil con `user_scope`

Abre `config/packages/liveux_file_manager.yaml`:

```yaml
liveux_file_manager:
    volumes:
        prints:
            label: 'Archivos de impresión de clientes'
            driver: LocalFileSystem # o AwsS3 (MinIO / Cloudflare R2 / Backblaze B2)
            path: '%kernel.project_dir%/public/uploads/prints'
            url_prefix: '/uploads/prints'

    profiles:
        customer_prints:
            volumes: ['prints']
            upload_allow: ['image/png', 'image/jpeg', 'image/svg+xml', 'application/pdf']
            upload_max_size: '15M'
            storage_quota: '250M'
            naming:
                slugger: true
            security:
                sanitize_svg: true
                csrf_protection: true
                voter_enabled: true
            user_scope:
                enabled: true
                prefix: 'customers'
                segment_prefix: 'user-'      # => customers/user-42/
                strategy: 'id'               # 'id' | 'identifier' | 'hash'
                bypass_roles: ['ROLE_ADMIN'] # Los admins ven la raíz completa
                allow_anonymous: false       # 403 si no ha iniciado sesión
```

---

## Paso 2: Usar `<twig:LiveUX:FileManager:Dropzone />` en Twig

Sin importaciones manuales de JS/CSS — Symfony UX `autoimport` carga `dropzone_controller.js` (`6.4 KB` gzip) y `dropzone.css` (`1.7 KB` gzip) automáticamente de forma diferida:

```twig
<form method="post" action="{{ path('order_save_artwork') }}">
    <twig:LiveUX:FileManager:Dropzone
        profile="customer_prints"
        name="box_logo"
        id="box_logo"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="Mis logos guardados"
    />
    <button type="submit">Guardar</button>
</form>
```

---

## Paso 3: Eventos de JavaScript y LiveComponent

Cada carga o selección actualiza el `<input type="hidden">` (`input` + `change`) y emite el evento `liveux-fm:dropzone-select`:

```javascript
document.addEventListener('liveux-fm:dropzone-select', (event) => {
    const { value, values, item, items, name, source } = event.detail;
    console.log({ name, value, source, thumb: item?.thumbUrl });
});
```

---

## Paso 4: Vista de administrador (`ROLE_ADMIN`)

```twig
<twig:LiveUX:FileManager:Browser profile="customer_prints" height="700px" />
```

---

## Variantes de Dropzone (`variant`) y diseño personalizado

<p align="center">
  <img src="../images/dropzone-variants.png" alt="LiveUX FileManagerBundle — 5 Dropzone Variants (default, compact, minimal, card, avatar)" width="100%">
</p>

- **5 variantes integradas:** `variant="default" | "compact" | "minimal" | "card" | "avatar"` (ej.: `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="minimal" name="logo" />`).
- **Diseño propio:** Personaliza las variables CSS (`--liveux-fm-dz-bg`, `--liveux-fm-dz-primary`, `--liveux-fm-dz-border`, `--liveux-fm-dz-radius`) mediante `class`, o sobrescribe `templates/bundles/FileManagerBundle/components/Dropzone.html.twig` manteniendo `data-controller` y los targets de Stimulus (`input`, `dropArea`, `fileInput`, `progressBox`, `selectedList`, `libraryGrid`).
- **Subida diferida al enviar y rollback seguro (`v0.3.5`):** Usa `:autoUpload="false"` para mantener los archivos en cola local (`0` bytes al seleccionar) con vista previa local, interceptación automática de `<form>` o llamadas programáticas a `uploadPending()` y `rollbackSessionUploads()` (tokens HMAC de un solo uso), además de borrado físico PHP mediante `UploadRollbackService::deleteByProfilePath()`.
