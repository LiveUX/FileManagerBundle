# 15 — Modal-less Dropzone Component & Multi-Tenant User Isolation (`user_scope`)

> **Introduced in:** `v0.3.0` (`<twig:LiveUX:FileManager:Dropzone />` & `user_scope`) · `v0.3.5` (Deferred Submit Upload `:autoUpload="false"` & Signed Rollback)

This beginner-friendly guide walks you step by step through two core capabilities introduced in **`v0.3.0`**:
1. Locking every logged-in Symfony user to their own private subfolder (**`user_scope`**), while letting administrators (`ROLE_ADMIN`) browse all users' folders from the root.
2. Embedding the lightweight, modal-less **`<twig:LiveUX:FileManager:Dropzone />`** drag-and-drop widget directly inside forms and Symfony UX LiveComponents — complete with a 1-click **"My Files"** library strip.

<p align="center">
  <img src="../images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal-less Dropzone Component (Light & Dark Mode)" width="100%">
</p>

---

## Why Use These Two Features Together?

Imagine a B2B print or merchandise storefront where customers upload their company logo for 3 separate print areas (Box, Bottle, Pen):

- **With `user_scope`:** Customer `#42` is automatically confined to `customers/user-42/`. They can only list, upload, preview, and delete inside their own folder — path traversal (`../`) and cross-tenant access are blocked at the storage layer. Meanwhile, staff with `ROLE_ADMIN` see every customer's folder in `<twig:LiveUX:FileManager:Browser />`.
- **With `<twig:LiveUX:FileManager:Dropzone />`:** Instead of opening a heavy file-manager dialog modal, you drop a compact drag-and-drop box directly into each form field. The customer uploads their logo once, then picks it with **1 click** from the **"My Files"** tab for every other print area!

---

## Step 1: Configure a Profile with `user_scope`

Open `config/packages/liveux_file_manager.yaml` and define a volume and a user-scoped profile:

```yaml
liveux_file_manager:
    volumes:
        prints:
            label: 'Customer Print Artwork'
            driver: LocalFileSystem # or AwsS3 (MinIO / Cloudflare R2 / Backblaze B2)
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
                enabled: true                # Enables per-user isolation
                prefix: 'customers'          # Optional parent directory under volume root
                segment_prefix: 'user-'      # Leaf folder prefix => customers/user-42/
                strategy: 'id'               # 'id' | 'identifier' | 'hash'
                bypass_roles: ['ROLE_ADMIN'] # Roles that bypass isolation and see root
                allow_anonymous: false       # Fail-closed 403 for unauthenticated requests
```

### `user_scope` Reference

| Option | Default | Description |
| :--- | :--- | :--- |
| `enabled` | `false` | When `true`, confines the current Symfony `Security` user to an isolated subfolder. |
| `prefix` | `''` | Optional parent directory grouping all tenant folders (e.g. `'customers'` → `customers/42/`). |
| `segment_prefix` | `''` | Optional prefix prepended to the user folder segment (e.g. `'user-'` → `customers/user-42/`). |
| `strategy` | `'id'` | How the user folder key is derived:<br>• `'id'`: `$user->getId()` (`42`)<br>• `'identifier'`: Collision-safe sanitized `$user->getUserIdentifier()`<br>• `'hash'`: Deterministic non-guessable hash (`u-73475cb4...`) |
| `bypass_roles` | `['ROLE_ADMIN']` | Users granted any listed role bypass isolation and see the full volume root. |
| `allow_anonymous` | `false` | When `false`, unauthenticated requests fail closed (`403`). When `true`, maps to `guest`. |

> **Works Everywhere:** `user_scope` isolates **LocalFileSystem**, **AWS S3 / MinIO / R2 / Backblaze B2** (`driver_options.prefix`), and custom **FlysystemService** volumes (`PrefixedFilesystemOperator`) identically, and forces `private` HTTP cache headers on downloads and thumbnails.

---

## Step 2: Embed `<twig:LiveUX:FileManager:Dropzone />` in Twig

Drop the component into any Twig template, standard HTML `<form>`, or Symfony UX LiveComponent. **Zero manual JS/CSS imports required** — Symfony UX `autoimport` lazy-loads `dropzone_controller.js` (`6.4 KB` gzip) and `dropzone.css` (`1.7 KB` gzip) automatically.

```twig
<form method="post" action="{{ path('order_save_artwork') }}">
    <label for="box_logo-file">Box Print Logo</label>
    <twig:LiveUX:FileManager:Dropzone
        profile="customer_prints"
        name="box_logo"
        id="box_logo"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="My Saved Logos"
    />

    <button type="submit">Save Order</button>
</form>
```

> **Symfony UX LiveComponent Binding:** Pass `data-model="artwork"` directly on `<twig:LiveUX:FileManager:Dropzone data-model="artwork" name="artwork" />` (or pass extra attributes via `:inputAttr="{ 'data-model': 'artwork' }"`) — all `data-model*` attributes are automatically forwarded onto the hidden `<input>`.

---

## Step 3: Component Props Reference

| Prop | Type | Default | Description |
| :--- | :--- | :--- | :--- |
| `profile` | `string` | `'default'` | Profile name defined in `liveux_file_manager.yaml`. |
| `volume` | `?string` | `null` | Specific volume name within the profile (defaults to first volume). |
| `path` | `string` | `''` | Optional subfolder inside the volume/user scope. |
| `name` | `string` | `''` | Hidden `<input>` `name` attribute. |
| `id` | `?string` | auto | Hidden `<input>` `id` attribute. |
| `value` | `string\|array\|null` | `null` | Initial selected path(s) for edit forms. |
| `multiple` | `bool` | `false` | Allows selecting/uploading multiple files (stored as a JSON array in the hidden input). |
| `maxFiles` | `int` | `0` | Max file count when `multiple: true` (`0` = unlimited). |
| `showLibrary` | `bool` | `false` | Adds a compact **"My Files"** tab listing the user's previous uploads for 1-click reuse. |
| `autoUpload` | `bool` | `true` | *(v0.3.5)* When `false`, files stay in a local browser queue (**0 bytes** uploaded) with local image previews until form submit or `uploadPending()`. |
| `returnType` | `string` | `'path'` | Hidden input format: `'path'` \| `'url'` \| `'json'`. |
| `variant` | `string` | `'default'` | Visual layout preset: `'default'` \| `'compact'` \| `'minimal'` \| `'card'` \| `'avatar'`. |
| `label` | `?string` | `null` | Custom drop-area title. |
| `libraryLabel` | `?string` | `null` | Custom library tab label (e.g. `"My Saved Logos"`). |
| `theme` | `?string` | profile theme | Theme token (`shadcn`, `tailwind`, `bootstrap5`, etc.). |
| `colorScheme` | `?string` | `'auto'` | `'auto'` \| `'light'` \| `'dark'`. |
| `locale` | `?string` | profile locale | UI language (`en`, `tr`, `de`, `ar`, etc.). |
| `disabled` | `bool` | `false` | Disables uploads and selection. |
| `readonly` | `bool` | `false` | Locks edits while keeping the hidden input value submitted on POST. |
| `class` | `string` | `''` | Extra CSS classes on the root container. |
| `inputAttr` | `array` | `[]` | Safe HTML attributes (`data-*`, `aria-*`, `required`, `form`) forwarded to the hidden `<input>`. `data-model*` attributes placed on the component are also forwarded automatically. |

---

## Dropzone Variants (`variant` Presets)

Pick any of the **5 built-in variants** with a single prop to match your layout density:

<p align="center">
  <img src="../images/dropzone-variants.png" alt="LiveUX FileManagerBundle — 5 Dropzone Variants (default, compact, minimal, card, avatar)" width="100%">
</p>

| Variant | Best For | Example |
| :--- | :--- | :--- |
| **`default`** | Standard form fields + tabbed "My Files" library | `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="default" :showLibrary="true" name="file" />` |
| **`compact`** | Tight form columns & multi-slot print areas (single horizontal row) | `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="compact" name="pen_logo" />` |
| **`minimal`** | Ultra-clean borderless inline uploader (table cells / compact mobile rows) | `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="minimal" name="attachment" />` |
| **`card`** | Prominent visual preview card (cover images / artwork) | `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="card" :showLibrary="true" name="cover" />` |
| **`avatar`** | Circular profile picture or brand-mark uploader | `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="avatar" name="company_logo" />` |

---

## How to Build Your Own Custom Dropzone Design (3 Levels)

### Level 1: CSS Custom Properties (Fastest)
Pass a custom `class` and override `--liveux-fm-dz-*` tokens to match your brand palette and border radius:

```twig
<twig:LiveUX:FileManager:Dropzone profile="customer_prints" class="my-brand-dz" name="logo" />
```

```css
.my-brand-dz {
    --liveux-fm-dz-bg: #f8fafc;
    --liveux-fm-dz-border: #cbd5e1;
    --liveux-fm-dz-primary: #2563eb;
    --liveux-fm-dz-primary-fg: #ffffff;
    --liveux-fm-dz-radius: 1rem;
}
```

### Level 2: Symfony Twig Template Override
Create `templates/bundles/FileManagerBundle/components/Dropzone.html.twig` by copying the bundle's `templates/components/Dropzone.html.twig`, and restyle the markup with Tailwind, Bootstrap, or your own design system. Keep the `data-controller`, `data-action`, and `data-liveux--file-manager-bundle--dropzone-target` attributes intact so uploads, Direct-to-S3, progress bars, and the library strip keep working automatically.

### Level 3: Headless (100% Custom Markup + Built-in Stimulus Engine)
Attach `data-controller="liveux--file-manager-bundle--dropzone"` to your own HTML and include only the Stimulus targets you need:

| Target | Purpose |
| :--- | :--- |
| `input` *(Required)* | Hidden `<input>` storing the selected/uploaded value |
| `dropArea` & `fileInput` *(Required)* | Clickable drag-and-drop area + hidden `<input type="file">` |
| `progressBox`, `progressBar`, `progressPct`, `progressName` *(Optional)* | Live `0–100%` upload progress indicator |
| `selectedList` *(Optional)* | Selected file preview / remove chips |
| `libraryPanel`, `libraryGrid`, `libraryCount` *(Optional)* | Personal library strip when `showLibrary: true` |
| `alert` *(Optional)* | Validation & upload error banner |

---

## Step 4: Deferred Atomic Upload on Form Submit & Rollback (`v0.3.5`)

By default (`autoUpload: true`), Dropzone uploads files immediately upon selection. For transactional forms (such as payment receipts, applications, or invoices) where you want **zero orphan files** if the user cancels or your database transaction fails, set `:autoUpload="false"`:

```twig
<form method="post" action="{{ path('payment_receipt_submit') }}">
    <twig:LiveUX:FileManager:Dropzone
        profile="customer_receipts"
        name="receipt_files"
        :multiple="true"
        :maxFiles="3"
        :autoUpload="false"
    />

    <button type="submit">Submit Payment Notification</button>
</form>
```

### How It Works Automatically
1. **Zero bytes on selection:** Dropping or picking files validates MIME/extension/size/count locally, shows local `URL.createObjectURL()` image thumbnails with a **"Pending upload"** badge, and sends **0 bytes** to storage. Removing a file, resetting the form, or navigating away revokes all object URLs with zero network calls.
2. **Automatic `<form>` submit interception:** Clicking Submit intercepts the form, uploads queued files sequentially through XHR, chunked, or Direct-to-S3/R2 pipelines, populates the hidden `<input>`, and re-submits via `form.requestSubmit()` (seamlessly chaining multiple Dropzones in the same form).
3. **Idempotent partial-failure retry:** If file #3 of 3 fails, files #1 and #2 stay marked **"✓ Uploaded"** and are **never re-uploaded** when the user fixes or removes file #3 and submits again.

### Custom AJAX / Stimulus Forms & Rollback (`uploadPending` + `rollbackSessionUploads`)
Add `data-fm-manual-submit` on the Dropzone (or `<form>`) when your own Stimulus/AJAX handler manages submission:

```javascript
// Listen to queue changes to enable/disable your Submit button
dropzoneEl.addEventListener('liveux-fm:dropzone-queue-change', (e) => {
    submitBtn.disabled = !e.detail.canSubmit;
});

// Programmatic upload + atomic DB save with rollback on DB failure
const dz = application.getControllerForElementAndIdentifier(
    dropzoneEl,
    'liveux--file-manager-bundle--dropzone',
);

const upload = await dz.uploadPending();
if (!upload.ok) {
    return; // Failed items remain queued with inline error badges
}

const response = await fetch('/api/receipts', {
    method: 'POST',
    body: JSON.stringify({ files: upload.items.map((i) => i.path) }),
});

if (!response.ok) {
    // DB failed — permanently delete newly uploaded files via signed single-use HMAC tokens
    // (works even when ROLE_USER does not have global delete permission!)
    await dz.rollbackSessionUploads();
}
```

### Backend PHP Physical Delete Service (`deleteByProfilePath`)
To delete a file from a Symfony controller or service (e.g., removing an unapproved receipt or rolling back inside a `try/catch`) across Local, AWS S3, Cloudflare R2, MinIO, or Backblaze B2 while honoring `user_scope`:

```php
use LiveUX\FileManagerBundle\Service\UploadRollbackService;

// Also available as FileOperationsService::deleteByProfilePath()
$deleted = $uploadRollbackService->deleteByProfilePath(
    profileName: 'customer_receipts',
    relativePath: $receipt->getFilePath(),
);
```

---

## Step 5: JavaScript & LiveComponent Events

Every upload, library selection, or removal updates the hidden `<input>` (firing native `input` + `change` events) **and** dispatches a bubbling `liveux-fm:dropzone-select` event:

```javascript
document.addEventListener('liveux-fm:dropzone-select', (event) => {
    const { value, values, item, items, profile, volume, name, source } = event.detail;
    console.log({ name, value, source, thumb: item?.thumbUrl });
});
```

---

## Step 6: Admin View of All Users' Folders

Administrators with `ROLE_ADMIN` can open the exact same `customer_prints` profile in `<twig:LiveUX:FileManager:Browser />` to inspect, manage, or share files across all customers:

```twig
<twig:LiveUX:FileManager:Browser profile="customer_prints" height="700px" />
```
