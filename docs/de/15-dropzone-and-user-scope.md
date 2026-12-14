# 15 — Modallose Dropzone-Komponente & mandantenfähige Benutzerisolation (`user_scope`)

> **Eingeführt in:** `v0.3.0` (`<twig:LiveUX:FileManager:Dropzone />` und `user_scope`)

Diese einsteigerfreundliche Anleitung erklärt Schritt für Schritt zwei Kernfunktionen ab **`v0.3.0`**:
1. Jeden angemeldeten Symfony-Benutzer automatisch auf seinen eigenen Unterordner beschränken (**`user_scope`**), während Administratoren (`ROLE_ADMIN`) alle Benutzerordner im Stammverzeichnis sehen.
2. Die leichtgewichtige, modallose **`<twig:LiveUX:FileManager:Dropzone />`**-Komponente direkt in Formulare und Symfony UX LiveComponents einbetten — inklusive **"Meine Dateien"**-Tab zur 1-Klick-Auswahl.

<p align="center">
  <img src="../images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal-less Dropzone Component (Light & Dark Mode)" width="100%">
</p>

---

## Schritt 1: Profil mit `user_scope` konfigurieren

Öffnen Sie `config/packages/liveux_file_manager.yaml`:

```yaml
liveux_file_manager:
    volumes:
        prints:
            label: 'Kunden-Druckdateien'
            driver: LocalFileSystem # oder AwsS3 (MinIO / Cloudflare R2 / Backblaze B2)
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
                bypass_roles: ['ROLE_ADMIN'] # Admins umgehen die Isolation und sehen das Stammverzeichnis
                allow_anonymous: false       # 403 für nicht angemeldete Benutzer (Fail-Closed)
```

---

## Schritt 2: `<twig:LiveUX:FileManager:Dropzone />` in Twig einbinden

Kein manueller JS/CSS-Import nötig — Symfony UX `autoimport` lädt `dropzone_controller.js` (`6.4 KB` gzip) und `dropzone.css` (`1.7 KB` gzip) automatisch per Lazy-Loading:

```twig
<form method="post" action="{{ path('order_save_artwork') }}">
    <twig:LiveUX:FileManager:Dropzone
        profile="customer_prints"
        name="box_logo"
        id="box_logo"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="Meine gespeicherten Logos"
    />
    <button type="submit">Speichern</button>
</form>
```

---

## Schritt 3: JavaScript- & LiveComponent-Events

Bei jedem Upload oder jeder Auswahl wird das versteckte `<input>` aktualisiert (`input` + `change`) und das Custom-Event `liveux-fm:dropzone-select` ausgelöst:

```javascript
document.addEventListener('liveux-fm:dropzone-select', (event) => {
    const { value, values, item, items, name, source } = event.detail;
    console.log({ name, value, source, thumb: item?.thumbUrl });
});
```

---

## Schritt 4: Admin-Ansicht aller Benutzerordner (`ROLE_ADMIN`)

```twig
<twig:LiveUX:FileManager:Browser profile="customer_prints" height="700px" />
```

---

## Dropzone-Varianten (`variant`) & eigenes Design

<p align="center">
  <img src="../images/dropzone-variants.png" alt="LiveUX FileManagerBundle — 5 Dropzone Variants (default, compact, minimal, card, avatar)" width="100%">
</p>

- **5 fertige Varianten:** `variant="default" | "compact" | "minimal" | "card" | "avatar"` (z. B. `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="minimal" name="logo" />`).
- **Eigenes Design:** Überschreiben Sie CSS-Tokens (`--liveux-fm-dz-bg`, `--liveux-fm-dz-primary`, `--liveux-fm-dz-border`, `--liveux-fm-dz-radius`) über `class`, oder erstellen Sie `templates/bundles/FileManagerBundle/components/Dropzone.html.twig` und behalten Sie `data-controller` sowie die Stimulus-Targets (`input`, `dropArea`, `fileInput`, `progressBox`, `selectedList`, `libraryGrid`) bei.
- **Verzögerter Upload beim Absenden & sicherer Rollback (`v0.3.5`):** Mit `:autoUpload="false"` bleiben Dateien in einer lokalen Warteschlange (`0` Bytes bei Auswahl) mit lokaler Vorschau, automatischem `<form>`-Submit-Handling oder manuellem `uploadPending()` / `rollbackSessionUploads()` (einmalige HMAC-Tokens) sowie treiberunabhängigem PHP-Löschen über `UploadRollbackService::deleteByProfilePath()`.
