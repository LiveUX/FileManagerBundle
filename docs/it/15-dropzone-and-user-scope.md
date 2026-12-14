# 15 — Componente Dropzone senza modale e isolamento per utente (`user_scope`)

> **Introdotto in:** `v0.3.0` (`<twig:LiveUX:FileManager:Dropzone />` e `user_scope`)

Questa guida passo passo per principianti illustra due funzionalità chiave introdotte in **`v0.3.0`**:
1. Confinare automaticamente ogni utente Symfony autenticato nella propria sottocartella privata (**`user_scope`**), lasciando agli amministratori (`ROLE_ADMIN`) la vista completa dalla radice.
2. Inserire il componente leggero **`<twig:LiveUX:FileManager:Dropzone />`** direttamente in form e Symfony UX LiveComponents senza aprire finestre modali — con la scheda **"I miei file"** per la selezione in 1 clic.

<p align="center">
  <img src="../images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal-less Dropzone Component (Light & Dark Mode)" width="100%">
</p>

---

## Passo 1: Configurare un profilo con `user_scope`

Apri `config/packages/liveux_file_manager.yaml`:

```yaml
liveux_file_manager:
    volumes:
        prints:
            label: 'File di stampa clienti'
            driver: LocalFileSystem # oppure AwsS3 (MinIO / Cloudflare R2 / Backblaze B2)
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
                bypass_roles: ['ROLE_ADMIN'] # Gli admin aggirano l'isolamento e vedono la radice
                allow_anonymous: false       # 403 per utenti non autenticati
```

---

## Passo 2: Inserire `<twig:LiveUX:FileManager:Dropzone />` in Twig

Nessun import JS/CSS manuale necessario — Symfony UX `autoimport` carica in lazy-loading `dropzone_controller.js` (`6.4 KB` gzip) e `dropzone.css` (`1.7 KB` gzip):

```twig
<form method="post" action="{{ path('order_save_artwork') }}">
    <twig:LiveUX:FileManager:Dropzone
        profile="customer_prints"
        name="box_logo"
        id="box_logo"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="I miei loghi salvati"
    />
    <button type="submit">Salva</button>
</form>
```

---

## Passo 3: Eventi JavaScript e LiveComponent

Ogni caricamento o selezione aggiorna `<input type="hidden">` (`input` + `change`) ed emette l'evento `liveux-fm:dropzone-select`:

```javascript
document.addEventListener('liveux-fm:dropzone-select', (event) => {
    const { value, values, item, items, name, source } = event.detail;
    console.log({ name, value, source, thumb: item?.thumbUrl });
});
```

---

## Passo 4: Vista amministratore (`ROLE_ADMIN`)

```twig
<twig:LiveUX:FileManager:Browser profile="customer_prints" height="700px" />
```

---

## Varianti Dropzone (`variant`) e design personalizzato

<p align="center">
  <img src="../images/dropzone-variants.png" alt="LiveUX FileManagerBundle — 5 Dropzone Variants (default, compact, minimal, card, avatar)" width="100%">
</p>

- **5 varianti pronte:** `variant="default" | "compact" | "minimal" | "card" | "avatar"` (es. `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="minimal" name="logo" />`).
- **Design su misura:** Sovrascrivi le variabili CSS (`--liveux-fm-dz-bg`, `--liveux-fm-dz-primary`, `--liveux-fm-dz-border`, `--liveux-fm-dz-radius`) tramite `class`, oppure crea `templates/bundles/FileManagerBundle/components/Dropzone.html.twig` mantenendo `data-controller` e i target Stimulus (`input`, `dropArea`, `fileInput`, `progressBox`, `selectedList`, `libraryGrid`).
- **Caricamento differito all’invio e rollback sicuro (`v0.3.5`):** Usa `:autoUpload="false"` per mantenere i file in coda locale (`0` byte alla selezione) con anteprima locale, intercettazione automatica di `<form>` o chiamate `uploadPending()` / `rollbackSessionUploads()` (token HMAC monouso), e cancellazione fisica PHP tramite `UploadRollbackService::deleteByProfilePath()`.
