# 15 — Komponent Dropzone bez modala i izolacja folderów użytkowników (`user_scope`)

> **Dodano w wersji:** `v0.3.0` (`<twig:LiveUX:FileManager:Dropzone />` oraz `user_scope`)

Ten przystępny poradnik krok po kroku omawia dwie kluczowe funkcje wprowadzone w **`v0.3.0`**:
1. Automatyczne zamknięcie każdego zalogowanego użytkownika Symfony w jego prywatnym podfolderze (**`user_scope`**), podczas gdy administratorzy (`ROLE_ADMIN`) widzą wszystkie foldery od katalogu głównego.
2. Osadzenie lekkiego komponentu **`<twig:LiveUX:FileManager:Dropzone />`** bezpośrednio w formularzach i Symfony UX LiveComponents bez otwierania okna modalnego — z zakładką **"Moje pliki"** do wyboru 1 kliknięciem.

<p align="center">
  <img src="../images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal-less Dropzone Component (Light & Dark Mode)" width="100%">
</p>

---

## Krok 1: Konfiguracja profilu z `user_scope`

Otwórz `config/packages/liveux_file_manager.yaml`:

```yaml
liveux_file_manager:
    volumes:
        prints:
            label: 'Pliki do druku klientów'
            driver: LocalFileSystem # lub AwsS3 (MinIO / Cloudflare R2 / Backblaze B2)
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
                bypass_roles: ['ROLE_ADMIN'] # Administratorzy omijają izolację i widzą katalog główny
                allow_anonymous: false       # 403 dla niezalogowanych użytkowników
```

---

## Krok 2: Użycie `<twig:LiveUX:FileManager:Dropzone />` w Twig

Bez ręcznego importowania JS/CSS — Symfony UX `autoimport` leniwie ładuje `dropzone_controller.js` (`6.4 KB` gzip) i `dropzone.css` (`1.7 KB` gzip):

```twig
<form method="post" action="{{ path('order_save_artwork') }}">
    <twig:LiveUX:FileManager:Dropzone
        profile="customer_prints"
        name="box_logo"
        id="box_logo"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="Moje zapisane logotypy"
    />
    <button type="submit">Zapisz</button>
</form>
```

---

## Krok 3: Zdarzenia JavaScript i LiveComponent

Każde przesłanie lub wybór aktualizuje ukryty `<input>` (`input` + `change`) oraz emituje zdarzenie `liveux-fm:dropzone-select`:

```javascript
document.addEventListener('liveux-fm:dropzone-select', (event) => {
    const { value, values, item, items, name, source } = event.detail;
    console.log({ name, value, source, thumb: item?.thumbUrl });
});
```

---

## Krok 4: Widok administratora (`ROLE_ADMIN`)

```twig
<twig:LiveUX:FileManager:Browser profile="customer_prints" height="700px" />
```

---

## Warianty Dropzone (`variant`) i własny wygląd

<p align="center">
  <img src="../images/dropzone-variants.png" alt="LiveUX FileManagerBundle — 5 Dropzone Variants (default, compact, minimal, card, avatar)" width="100%">
</p>

- **5 gotowych wariantów:** `variant="default" | "compact" | "minimal" | "card" | "avatar"` (np. `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="minimal" name="logo" />`).
- **Własny design:** Nadpisz zmienne CSS (`--liveux-fm-dz-bg`, `--liveux-fm-dz-primary`, `--liveux-fm-dz-border`, `--liveux-fm-dz-radius`) przez `class` lub utwórz `templates/bundles/FileManagerBundle/components/Dropzone.html.twig`, zachowując `data-controller` oraz cele Stimulus (`input`, `dropArea`, `fileInput`, `progressBox`, `selectedList`, `libraryGrid`).
- **Odroczone przesyłanie przy wysłaniu i bezpieczny rollback (`v0.3.5`):** Użyj `:autoUpload="false"`, aby trzymać pliki w lokalnej kolejce (`0` bajtów przy wyborze) z lokalnym podglądem, automatycznym przechwytywaniem `<form>` lub wywołaniami `uploadPending()` / `rollbackSessionUploads()` (jednorazowe tokeny HMAC) oraz fizycznym usuwaniem w PHP przez `UploadRollbackService::deleteByProfilePath()`.
