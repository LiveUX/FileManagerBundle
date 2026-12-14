# 15 — Modalloze Dropzone-component & multi-tenant gebruikersisolatie (`user_scope`)

> **Geïntroduceerd in:** `v0.3.0` (`<twig:LiveUX:FileManager:Dropzone />` en `user_scope`)

Deze beginnersvriendelijke handleiding legt stap voor stap twee kernfuncties uit die in **`v0.3.0`** zijn toegevoegd:
1. Elke ingelogde Symfony-gebruiker automatisch opsluiten in een eigen privé-submap (**`user_scope`**), terwijl beheerders (`ROLE_ADMIN`) alle gebruikersmappen vanuit de root zien.
2. De lichtgewicht, modalloze **`<twig:LiveUX:FileManager:Dropzone />`** rechtstreeks in formulieren en Symfony UX LiveComponents plaatsen — inclusief een **"Mijn bestanden"**-tab voor 1-klik hergebruik.

<p align="center">
  <img src="../images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal-less Dropzone Component (Light & Dark Mode)" width="100%">
</p>

---

## Stap 1: Profiel met `user_scope` configureren

Open `config/packages/liveux_file_manager.yaml`:

```yaml
liveux_file_manager:
    volumes:
        prints:
            label: 'Klantbestanden'
            driver: LocalFileSystem # of AwsS3 (MinIO / Cloudflare R2 / Backblaze B2)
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
                bypass_roles: ['ROLE_ADMIN'] # Beheerders zien de volledige root
                allow_anonymous: false       # 403 voor niet-ingelogde bezoekers
```

---

## Stap 2: `<twig:LiveUX:FileManager:Dropzone />` in Twig gebruiken

Geen handmatige JS/CSS-imports nodig — Symfony UX `autoimport` laadt `dropzone_controller.js` (`6.4 KB` gzip) en `dropzone.css` (`1.7 KB` gzip) automatisch lazy:

```twig
<form method="post" action="{{ path('order_save_artwork') }}">
    <twig:LiveUX:FileManager:Dropzone
        profile="customer_prints"
        name="box_logo"
        id="box_logo"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="Mijn opgeslagen logo's"
    />
    <button type="submit">Opslaan</button>
</form>
```

---

## Stap 3: JavaScript- & LiveComponent-events

Elke upload of selectie werkt het verborgen `<input>`-veld bij (`input` + `change`) en vuurt `liveux-fm:dropzone-select` af:

```javascript
document.addEventListener('liveux-fm:dropzone-select', (event) => {
    const { value, values, item, items, name, source } = event.detail;
    console.log({ name, value, source, thumb: item?.thumbUrl });
});
```

---

## Stap 4: Beheerdersweergave (`ROLE_ADMIN`)

```twig
<twig:LiveUX:FileManager:Browser profile="customer_prints" height="700px" />
```

---

## Dropzone-varianten (`variant`) & eigen ontwerp

<p align="center">
  <img src="../images/dropzone-variants.png" alt="LiveUX FileManagerBundle — 5 Dropzone Variants (default, compact, minimal, card, avatar)" width="100%">
</p>

- **5 ingebouwde varianten:** `variant="default" | "compact" | "minimal" | "card" | "avatar"` (bijv. `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="minimal" name="logo" />`).
- **Eigen ontwerp:** Pas CSS-variabelen (`--liveux-fm-dz-bg`, `--liveux-fm-dz-primary`, `--liveux-fm-dz-border`, `--liveux-fm-dz-radius`) aan via `class`, of overschrijf `templates/bundles/FileManagerBundle/components/Dropzone.html.twig` en behoud `data-controller` en de Stimulus-targets (`input`, `dropArea`, `fileInput`, `progressBox`, `selectedList`, `libraryGrid`).
- **Uitgestelde upload bij verzenden & veilige rollback (`v0.3.5`):** Gebruik `:autoUpload="false"` om bestanden lokaal in de wachtrij te houden (`0` bytes bij selectie) met lokale preview, automatische `<form>`-submit-onderschepping of `uploadPending()` / `rollbackSessionUploads()` (eenmalige HMAC-tokens), plus driver-onafhankelijke PHP-verwijdering via `UploadRollbackService::deleteByProfilePath()`.
