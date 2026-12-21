<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/LiveUX/FileManagerBundle/main/docs/images/banner-dark.png">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/LiveUX/FileManagerBundle/main/docs/images/banner-light.png">
    <img alt="LiveUX FileManagerBundle — Zero-Dependency File Manager & DAM for Symfony UX" src="https://raw.githubusercontent.com/LiveUX/FileManagerBundle/main/docs/images/banner-light.png" width="100%">
  </picture>
</p>

<p align="center">
  <a href="https://liveux.github.io/FileManagerBundle/"><img src="https://img.shields.io/badge/Live_Demo-Playground-0EA5E9?style=flat-square&logo=googlechrome&logoColor=white" alt="Live Playground"></a>
  <a href="https://github.com/LiveUX/FileManagerBundle/actions/workflows/ci.yml"><img src="https://github.com/LiveUX/FileManagerBundle/actions/workflows/ci.yml/badge.svg" alt="CI Status"></a>
  <a href="https://packagist.org/packages/liveux/file-manager-bundle"><img src="https://img.shields.io/packagist/v/liveux/file-manager-bundle?style=flat-square&color=0EA5E9" alt="Latest Version"></a>
  <a href="https://packagist.org/packages/liveux/file-manager-bundle"><img src="https://img.shields.io/packagist/dt/liveux/file-manager-bundle?style=flat-square&color=6366F1" alt="Total Downloads"></a>
  <a href="https://symfony.com"><img src="https://img.shields.io/badge/Symfony-6.4%20LTS%20%7C%207.x%20%7C%208.x-000000?style=flat-square&logo=symfony" alt="Symfony 6.4 LTS | 7.x | 8.x"></a>
  <a href="https://www.php.net"><img src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=flat-square&logo=php&logoColor=white" alt="PHP 8.3+"></a>
  <a href="https://github.com/LiveUX/FileManagerBundle/blob/main/LICENSE"><img src="https://img.shields.io/badge/License-MIT-10B981?style=flat-square&logo=opensourceinitiative&logoColor=white" alt="MIT License"></a>
</p>

# LiveUX FileManagerBundle

Modern, zero-dependency **File Manager, Modal-less Dropzone & Digital Asset Manager (DAM)** for **Symfony 6.4 LTS, 7.2+ and 8.x** (PHP 8.3+).

**Documentation (12 Languages):**
[English](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/en/README.md) · [Türkçe](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/tr/README.md) · [Français](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/fr/README.md) · [Deutsch](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/de/README.md) · [Español](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/es/README.md) · [العربية](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/ar/README.md) · [Italiano](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/it/README.md) · [Português](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/pt/README.md) · [Nederlands](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/nl/README.md) · [Polski](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/pl/README.md) · [日本語](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/ja/README.md) · [简体中文](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/zh_CN/README.md) · [Playground](https://liveux.github.io/FileManagerBundle/) · [Changelog](https://github.com/LiveUX/FileManagerBundle/blob/main/CHANGELOG.md)

---

## Core Features

- **Full File Manager & DAM** — Fast SSR + lazy Stimulus browser with inline image editor, previews (PDF/Video/Audio/Code), trash, ZIP, duplicate detection, and storage quotas.
- **Modal-less Dropzone (`v0.3.0`, Deferred Upload & Rollback `v0.3.5`)** — Embeddable `<twig:LiveUX:FileManager:Dropzone />` with 5 variants (`default`, `compact`, `minimal`, `card`, `avatar`), 1-click **"My Files"** library, deferred submit queue (`:autoUpload="false"`), signed rollback tokens, and LiveComponent sync.
- **Multi-Tenant User Isolation (`v0.3.0`)** — Automatic per-user folders (`user_scope`) across Local, S3/R2/MinIO & Flysystem, with `ROLE_ADMIN` root bypass.
- **Multi-Volume Cloud Storage** — Powered by Flysystem v3: Local, AWS S3, Cloudflare R2, Supabase, Google Cloud Storage, MinIO, Backblaze B2, Azure Blob & SFTP, plus Direct-to-S3 presigned uploads.
- **Zero-Dependency Themes & i18n** — 9 built-in themes (`shadcn`, `tailwind`, `bootstrap5`, `flowbite`, `daisyui`, `tabler`, `preline`, `material`, `unstyled`), Dark Mode, 6 SVG icon sets, and 12 languages with full RTL.
- **Forms, EasyAdmin & 9 Editors** — `FileManagerPickerType` (5 variants + reorderable galleries), EasyAdmin 4/5 `FileManagerField`, and adapters for TinyMCE, CKEditor 5, Tiptap, Quill, Trix, Summernote, Editor.js, GrapesJS & Lexical.
- **Enterprise Security & AI** — 14-layer defense (Voter RBAC, CSRF, symlink confinement, SVG sanitizer, signed Share Links, Usage Guard) plus optional Symfony AI tagging and 6 AI Agent Skills.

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

## Quick Start

```bash
composer require liveux/file-manager-bundle
```

```yaml
# config/routes/liveux_file_manager.yaml
liveux_file_manager:
    resource: '@FileManagerBundle/config/routes.php'
```

```yaml
# config/packages/liveux_file_manager.yaml
liveux_file_manager:
    defaults:
        theme: shadcn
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
```

```twig
{# Full File Manager Browser #}
<twig:LiveUX:FileManager:Browser profile="default" height="680px" />

{# Modal-less Dropzone (v0.3.0) #}
<twig:LiveUX:FileManager:Dropzone profile="default" variant="minimal" :showLibrary="true" name="attachment" />
```

See the [Installation Guide](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/en/01-requirements-and-installation.md) and [Dropzone & User Scope Guide](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/en/15-dropzone-and-user-scope.md).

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

## Contributing & License

Contributions are welcome — see our [Contributing Guide](https://github.com/LiveUX/FileManagerBundle/blob/main/docs/en/11-contributing-and-pr-guide.md).

Released under the [MIT License](https://github.com/LiveUX/FileManagerBundle/blob/main/LICENSE) · Developed by [LiveUX](https://github.com/LiveUX).
