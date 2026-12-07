<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/LiveUX/FileManagerBundle/main/docs/images/banner-dark.png">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/LiveUX/FileManagerBundle/main/docs/images/banner-light.png">
    <img alt="LiveUX FileManagerBundle — Zero-Dependency File Manager & DAM for Symfony UX" src="https://raw.githubusercontent.com/LiveUX/FileManagerBundle/main/docs/images/banner-light.png" width="100%">
  </picture>
</p>

<p align="center">
  <a href="https://github.com/LiveUX/FileManagerBundle/actions/workflows/ci.yml"><img src="https://github.com/LiveUX/FileManagerBundle/actions/workflows/ci.yml/badge.svg" alt="CI Status"></a>
  <a href="https://packagist.org/packages/liveux/file-manager-bundle"><img src="https://img.shields.io/packagist/v/liveux/file-manager-bundle?style=flat-square&color=0EA5E9" alt="Latest Version"></a>
  <a href="https://packagist.org/packages/liveux/file-manager-bundle"><img src="https://img.shields.io/packagist/dt/liveux/file-manager-bundle?style=flat-square&color=6366F1" alt="Total Downloads"></a>
  <a href="https://symfony.com"><img src="https://img.shields.io/badge/Symfony-6.4%20LTS%20%7C%207.x%20%7C%208.x-000000?style=flat-square&logo=symfony" alt="Symfony 6.4 LTS | 7.x | 8.x"></a>
  <a href="https://www.php.net"><img src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=flat-square&logo=php&logoColor=white" alt="PHP 8.3+"></a>
  <a href="https://github.com/LiveUX/FileManagerBundle/blob/main/LICENSE"><img src="https://img.shields.io/badge/License-MIT-10B981?style=flat-square&logo=opensourceinitiative&logoColor=white" alt="MIT License"></a>
</p>

# LiveUX FileManagerBundle

Modern, high-performance **File Manager, Modal-less Dropzone & Digital Asset Manager (DAM)** for **Symfony 6.4 LTS, 7.2+ and 8.x** (PHP 8.3+) — built with **zero external CSS framework dependencies**, **14 layers of security**, **12 native languages (including Arabic RTL)**, **EasyAdmin 4/5**, and **9 rich-text & page-builder adapters**.

**Documentation (12 Languages):**
[English](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/en/README.md) · [Türkçe](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/tr/README.md) · [Français](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/fr/README.md) · [Deutsch](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/de/README.md) · [Español](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/es/README.md) · [العربية](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/ar/README.md) · [Italiano](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/it/README.md) · [Português](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/pt/README.md) · [Nederlands](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/nl/README.md) · [Polski](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/pl/README.md) · [日本語](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/ja/README.md) · [简体中文](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/zh_CN/README.md) · [Changelog](https://github.com/LiveUX/FileManagerBundle/blob/main/CHANGELOG.md)

---

## Core Features

### 1. Modal-less Dropzone & Personal Library *(Added in `v0.3.0`)*
- **`<twig:LiveUX:FileManager:Dropzone />`:** Embeddable drag-and-drop upload widget directly inside Symfony Forms, B2B product pages, or Symfony UX LiveComponents — **no folder tree or modal dialog required** (`6.4 KB` gzip JS, `1.7 KB` gzip CSS).
- **1-Click "My Files" Library (`showLibrary: true`):** Lists the user's previously uploaded files as a compact thumbnail strip so customers can reuse saved logos/artwork with a single click instead of re-uploading.
- **100% Profile Rule Enforcement:** Inherits `volumes` (Local / S3 / MinIO / R2 / Backblaze), `direct_upload` (presigned S3 upload + server/chunked fallback + `0–100%` progress bar), `upload_allow`, `upload_max_size`, `storage_quota`, `naming.slugger`, `sanitize_svg`, CSRF, Voter RBAC, and thumbnails.
- **Form & LiveComponent Sync:** Automatically updates the hidden `<input>` (`input` + `change` events for `data-model`) and dispatches a bubbling `liveux-fm:dropzone-select` event.
- **Beginner Guide:** [Dropzone & User Scope (EN)](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/en/15-dropzone-and-user-scope.md) · [Dropzone ve Kullanıcı İzolasyonu (TR)](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/tr/15-dropzone-ve-kullanici-izolasyonu.md)

<p align="center">
  <img src="https://raw.githubusercontent.com/LiveUX/FileManagerBundle/main/docs/images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal-less Dropzone Component (Light & Dark Mode)" width="100%">
</p>

### 2. Multi-Tenant User Isolation (`user_scope`) *(Added in `v0.3.0`)*
- **Automatic Per-User Subfolders:** Lock each logged-in Symfony `Security` user to their own private folder (e.g., `uyeler/uye-42/`) using `strategy: 'id' | 'identifier' | 'hash'`.
- **Zero Cross-Tenant Leakage:** Enforced across **Local, AWS S3 / MinIO / R2 / B2, and custom Flysystem services** (`PrefixedFilesystemOperator`), blocking path traversal (`../`) and unauthenticated access (`403` fail-closed by default).
- **Admin Bypass (`bypass_roles`):** Roles such as `ROLE_ADMIN` automatically bypass isolation and browse all users' folders from the volume root via `<twig:LiveUX:FileManager:Browser />`.

### 3. Modern UI, Themes & Global Multilingual Support
- **9 Zero-Dependency Built-in Themes:** `bootstrap5`, `tailwind`, `shadcn`, `flowbite` (Flowbite 4), `daisyui` (DaisyUI 5), `tabler`, `preline`, `material`, and `unstyled` + automatic/manual **Dark Mode** (`auto | light | dark`).
- **3-Tier SVG Icon System:** **6 MIT SVG icon sets** (`classic`, `windows11`, `macos`, `linux`, `minimal`, `vscode`), 49 overridable UI icons, and 14+ folder badge icons.
- **12 Built-in Languages + Native RTL:** `en`, `tr`, `fr`, `de`, `es`, `ar` (full RTL layout & keyboard inversion), `it`, `pt`, `nl`, `pl`, `ja`, `zh_CN` — 100% key-synchronized.

### 4. Full DAM Toolkit & 0ms Hybrid Architecture
- **Fast SSR + Stimulus Runtime:** Compact JSON wire protocol (`compact=1`), smart hybrid pagination (`<= 500` items 0ms client-side, `> 500` server-side), and native HTML5 `<dialog>` Top-Layer Modal & 4-way OffCanvas.
- **Rich Media & File Operations:** Drag & Drop + `Ctrl+V` chunked uploads, Direct-to-S3 presigned multipart uploads, SSRF-safe Remote URL Import, **Inline Canvas Image Editor** (Crop/Rotate/Flip), PDF/Video/Audio/Code preview, Focal Point, Recycle Bin/Trash, ZIP download & safe unzip, Duplicate Detection, and Storage Quota.
- **0 KB Idle Overhead:** All 4 Stimulus controllers (`browser`, `dialog`, `picker`, `dropzone`) use lazy loading + split CSS (`browser.css`, `dialog.css`, `picker.css`, `dropzone.css`) and route-scoped `DialogHost` auto-injection.

### 5. Cloud Storage, Forms, EasyAdmin & 9 Rich-Text Editors
- **Multi-Volume Flysystem v3:** Local, **AWS S3, Cloudflare R2, Supabase Storage, Google Cloud Storage (GCS), MinIO, Backblaze B2, Azure Blob, and SFTP**.
- **Symfony Forms & EasyAdmin 4/5:** `FileManagerPickerType` (`compact`, `card`, `dropzone`, `avatar`, `input`), reorderable multi-file galleries, `CollectionType` & `LiveCollectionType`, plus native EasyAdmin `FileManagerField`.
- **9 Built-in Editor Adapters:** **TinyMCE 5/6/7/8, CKEditor 5, Tiptap 2, Quill 2, Trix, Summernote, Editor.js, GrapesJS, and Meta Lexical**.

### 6. Enterprise Security, AI & Developer Experience
- **14-Layer Security:** Symfony `FileManagerVoter` RBAC, CSRF (`X-LiveUX-FM-CSRF`), `PathNormalizer`, `ConfinedLocalFilesystemAdapter` symlink confinement, 55-tag `SvgSanitizer`, `CSP: sandbox`, `nosniff`, HMAC-signed expiring Share Links, Usage Guard (`warn`/`block`), and Audit Logging.
- **Symfony AI & Agent Skills:** Optional **Symfony AI** vision/text auto-tagging & alt-text enrichment + **6 bundled AI Agent Skills** (`SKILL.md` / `AGENTS.md`).

---

## Interactive Preview & Full HD Video Walkthrough

<p align="center">
  <a href="https://www.youtube.com/watch?v=H2CAf0RiDd8" target="_blank">
    <img src="https://img.shields.io/badge/YouTube-Watch_Full_14--Chapter_1080p_Showcase_(03:52)-FF0000?style=for-the-badge&logo=youtube&logoColor=white" alt="Watch Full 14-Chapter 1080p Showcase on YouTube">
  </a>
</p>

<p align="center">
  <a href="https://www.youtube.com/watch?v=H2CAf0RiDd8" target="_blank">
    <img src="https://img.youtube.com/vi/H2CAf0RiDd8/maxresdefault.jpg" alt="LiveUX FileManagerBundle — Full 14-Chapter 1080p YouTube Showcase" width="100%">
  </a>
</p>

<p align="center">
  <img src="https://raw.githubusercontent.com/LiveUX/FileManagerBundle/main/docs/images/demo-showcase.gif" alt="LiveUX FileManagerBundle Interactive Demo" width="100%">
</p>

---

## Quick Start (Step-by-Step for Beginners)

### 1. Install via Composer
```bash
composer require liveux/file-manager-bundle
```

### 2. Import Routes (`config/routes/liveux_file_manager.yaml`)
```yaml
liveux_file_manager:
    resource: '@FileManagerBundle/config/routes.php'
```

### 3. Configure a Volume & Profile (`config/packages/liveux_file_manager.yaml`)
```yaml
liveux_file_manager:
    defaults:
        theme: shadcn # bootstrap5 | tailwind | shadcn | flowbite | daisyui | tabler | preline | material | unstyled
        locale: en
    volumes:
        uploads:
            label: 'Media Library'
            driver: LocalFileSystem
            path: '%kernel.project_dir%/public/uploads'
            url_prefix: '/uploads'
    profiles:
        default:
            volumes: [uploads]

        # Optional (v0.3.0+): Per-user isolated folder for customer/member uploads
        customer_logos:
            volumes: [uploads]
            upload_allow: ['image/png', 'image/svg+xml', 'application/pdf']
            upload_max_size: '15M'
            user_scope:
                enabled: true
                prefix: 'customers'
                segment_prefix: 'user-'   # -> public/uploads/customers/user-{id}/
                strategy: 'id'
                bypass_roles: ['ROLE_ADMIN']
```

### 4. Render Anywhere in Twig or Symfony Forms
```twig
{# Option A: Full File Manager Browser #}
<twig:LiveUX:FileManager:Browser profile="default" height="680px" />

{# Option B (v0.3.0+): Modal-less Dropzone with 1-Click "My Files" Library #}
<twig:LiveUX:FileManager:Dropzone
    profile="customer_logos"
    :showLibrary="true"
    :multiple="false"
    name="logo_file"
/>
```

```php
// Option C: Inside any Symfony FormType
use LiveUX\FileManagerBundle\Form\FileManagerPickerType;

$builder->add('coverImage', FileManagerPickerType::class, [
    'profile' => 'default',
    'variant' => 'card', // compact | card | dropzone | avatar | input
]);
```

See the complete [Installation Guide](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/en/01-requirements-and-installation.md) or the [Beginner Dropzone & User Scope Guide](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/en/15-dropzone-and-user-scope.md).

---

## Demo Applications (Symfony 6.4 LTS, 7.4 LTS & 8.1)

Explore **4 ready-to-run showcase applications** in [LiveUX/file-manager-demo](https://github.com/LiveUX/file-manager-demo):

| Demo App | Symfony Version | Asset Pipeline | EasyAdmin |
| :--- | :--- | :--- | :--- |
| `demo-sf64-assetmapper` | Symfony **6.4 LTS** | AssetMapper (Zero Node.js) | EasyAdmin 4 |
| `demo-sf74-assetmapper` | Symfony **7.4 LTS** | AssetMapper (Zero Node.js) | EasyAdmin 4 |
| `demo-sf81-assetmapper` | Symfony **8.1** | AssetMapper (Zero Node.js) | EasyAdmin 5 |
| `demo-sf81-encore` | Symfony **8.1** | Webpack Encore (Vite/Node) | EasyAdmin 5 |

---

## Quality & Testing

```bash
composer validate --strict
composer test               # PHPUnit suite (636 tests, 12,446 assertions)
composer test:js            # Frontend security & DOM audit suite (124 tests)
composer phpstan            # PHPStan Level 8 (0 errors)
composer cs:check           # PHP-CS-Fixer PSR-12 check
```

---

## Contributing & License

Contributions, bug reports, and feature requests are welcome! See our [Contributing Guide](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/en/11-contributing-and-pr-guide.md).

Released under the [MIT License](https://github.com/LiveUX/FileManagerBundle/blob/main/LICENSE) · Developed by [LiveUX](https://github.com/LiveUX).
