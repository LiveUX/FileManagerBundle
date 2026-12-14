# 15 — Composant Dropzone sans modale & isolation par utilisateur (`user_scope`)

> **Introduit dans :** `v0.3.0` (`<twig:LiveUX:FileManager:Dropzone />` et `user_scope`)

Ce guide pas à pas pour débutants présente deux fonctionnalités majeures introduites dans **`v0.3.0`** :
1. Confiner automatiquement chaque utilisateur Symfony connecté dans son propre sous-dossier privé (**`user_scope`**), tandis que les administrateurs (`ROLE_ADMIN`) voient tous les dossiers depuis la racine.
2. Intégrer le composant léger **`<twig:LiveUX:FileManager:Dropzone />`** directement dans un formulaire ou un Symfony UX LiveComponent sans ouvrir de fenêtre modale — avec l'onglet **"Mes fichiers"** pour réutiliser un fichier en 1 clic.

<p align="center">
  <img src="../images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal-less Dropzone Component (Light & Dark Mode)" width="100%">
</p>

---

## Étape 1 : Configurer un profil avec `user_scope`

Ouvrez `config/packages/liveux_file_manager.yaml` :

```yaml
liveux_file_manager:
    volumes:
        prints:
            label: 'Fichiers clients'
            driver: LocalFileSystem # ou AwsS3 (MinIO / Cloudflare R2 / Backblaze B2)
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
                bypass_roles: ['ROLE_ADMIN'] # Les admins contournent l'isolation et voient la racine
                allow_anonymous: false       # 403 si l'utilisateur n'est pas connecté
```

---

## Étape 2 : Intégrer `<twig:LiveUX:FileManager:Dropzone />` dans Twig

Aucun import JS/CSS manuel requis — Symfony UX `autoimport` charge paresseusement `dropzone_controller.js` (`6.4 KB` gzip) et `dropzone.css` (`1.7 KB` gzip) :

```twig
<form method="post" action="{{ path('order_save_artwork') }}">
    <twig:LiveUX:FileManager:Dropzone
        profile="customer_prints"
        name="box_logo"
        id="box_logo"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="Mes logos enregistrés"
    />
    <button type="submit">Enregistrer</button>
</form>
```

---

## Étape 3 : Événements JavaScript et LiveComponent

Chaque téléversement ou sélection met à jour l'`<input type="hidden">` (`input` + `change`) et déclenche `liveux-fm:dropzone-select` :

```javascript
document.addEventListener('liveux-fm:dropzone-select', (event) => {
    const { value, values, item, items, name, source } = event.detail;
    console.log({ name, value, source, thumb: item?.thumbUrl });
});
```

---

## Étape 4 : Vue administrateur (`ROLE_ADMIN`)

```twig
<twig:LiveUX:FileManager:Browser profile="customer_prints" height="700px" />
```

---

## Variantes Dropzone (`variant`) & design personnalisé

<p align="center">
  <img src="../images/dropzone-variants.png" alt="LiveUX FileManagerBundle — 5 Dropzone Variants (default, compact, minimal, card, avatar)" width="100%">
</p>

- **5 variantes prêtes à l'emploi :** `variant="default" | "compact" | "minimal" | "card" | "avatar"` (ex. `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="minimal" name="logo" />`).
- **Design sur mesure :** Surchargez les tokens CSS (`--liveux-fm-dz-bg`, `--liveux-fm-dz-primary`, `--liveux-fm-dz-border`, `--liveux-fm-dz-radius`) via `class`, ou créez `templates/bundles/FileManagerBundle/components/Dropzone.html.twig` en conservant `data-controller` et les cibles Stimulus (`input`, `dropArea`, `fileInput`, `progressBox`, `selectedList`, `libraryGrid`).
- **Téléversement différé à la soumission et rollback sécurisé (`v0.3.5`) :** Utilisez `:autoUpload="false"` pour conserver les fichiers en file locale (`0` octet à la sélection) avec aperçu local, interception automatique du `<form>` ou appels `uploadPending()` / `rollbackSessionUploads()` (jetons HMAC à usage unique), et suppression physique PHP via `UploadRollbackService::deleteByProfilePath()`.
